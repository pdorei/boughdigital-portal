<?php

namespace Tests\Feature\Portal2027;

use App\Enums\EmailSource;
use App\Jobs\Sales\SendDueOutreach;
use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Services\Messaging\InboxService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Every address of a lead says where it came from, and nothing leaves to one that does not. */
class AddressOriginTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 09:00', 'Australia/Sydney'));
    }

    /** An address from before the portal asked. */
    private function older(array $attributes = []): Lead
    {
        $lead = $this->lead($attributes);
        DB::table('leads')->where('id', $lead->id)->update(['email_source' => 'unknown', 'email_source_at' => null]);

        return $lead->refresh();
    }

    public function test_a_new_or_changed_address_needs_a_source_and_keeps_who_and_when(): void
    {
        $data = ['company' => 'Quokka', 'website' => 'quokka.example', 'email' => 'jo@quokka.example'];
        $this->as('sales')->postJson($this->url('sales/leads'), $data)->assertUnprocessable()->assertJsonValidationErrorFor('email_source');
        foreach (['unknown', 'collected', 'nonsense'] as $refused) {
            $this->postJson($this->url('sales/leads'), [...$data, 'email_source' => $refused])->assertUnprocessable();
        }
        $this->postJson($this->url('sales/leads'), [...$data, 'email_source' => 'other'])->assertUnprocessable()->assertJsonValidationErrorFor('email_source_note');
        $id = $this->postJson($this->url('sales/leads'), [...$data, 'email_source' => 'referral', 'email_source_note' => 'Kim'])->assertCreated()->json('data.id');
        $this->getJson($this->url("sales/leads/$id"))->assertJsonPath('data.email_source', 'referral')->assertJsonPath('data.email_source_note', 'Kim')->assertJsonPath('data.email_source_by', 'QA Sales')->assertJsonPath('data.email_source_at', '2026-03-09T22:00:00.000000Z');

        // Without an address there is nothing to ask, and other changes leave the source alone.
        $this->postJson($this->url('sales/leads'), ['company' => 'No address'])->assertCreated();
        $this->travel(1)->days();
        $this->as('admin')->patchJson($this->url("sales/leads/$id"), ['city' => 'Perth', 'email' => 'JO@quokka.example', 'email_source' => null])->assertOk()->assertJsonPath('data.email_source_by', 'QA Sales');

        $this->patchJson($this->url("sales/leads/$id"), ['email' => 'new@quokka.example'])->assertUnprocessable()->assertJsonValidationErrorFor('email_source');
        // The same source for another address is a new answer, by another person.
        $this->patchJson($this->url("sales/leads/$id"), ['email' => 'new@quokka.example', 'email_source' => 'referral'])->assertOk()->assertJsonPath('data.email_source_by', 'QA Admin')->assertJsonPath('data.email_source_note', null)->assertJsonPath('data.email_source_at', '2026-03-10T22:00:00.000000Z');
        $details = ActivityLog::query()->where('action', 'lead.updated')->latest('id')->first()->details;
        $this->assertSame('referral', $details['email_source']);
        $this->assertStringNotContainsString('quokka.example', json_encode($details), 'the log holds no address');
        $this->patchJson($this->url("sales/leads/$id"), ['email' => null])->assertOk()->assertJsonPath('data.email_source', null);
    }

    public function test_an_import_asks_once_for_the_whole_file(): void
    {
        $file = fn (string $csv = "Company,Website,Email\nOne,one.example,a@one.example\nTwo,two.example,\n") => UploadedFile::fake()->createWithContent('spring.csv', $csv);
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $import = fn (array $data, ?UploadedFile $other = null) => $this->post($this->url('sales/import'), ['file' => $other ?? $file(), 'sales_type_id' => $type, ...$data], ['Accept' => 'application/json']);
        $import([])->assertUnprocessable()->assertJsonValidationErrorFor('email_source');
        $this->assertSame(0, Lead::query()->count());
        $import(['email_source' => 'list'])->assertOk()->assertJsonPath('data.created', 2);
        $one = Lead::query()->where('company', 'One')->sole();
        $this->assertSame([EmailSource::ReceivedList, 'File spring.csv', $this->people['sales']->id], [$one->email_source, $one->email_source_note, $one->email_source_by]);
        $this->assertNull(Lead::query()->where('company', 'Two')->sole()->email_source);
        // A file without addresses is not asked about them.
        $import([], $file("Company\nThree\n"))->assertOk()->assertJsonPath('data.created', 1);
    }

    public function test_an_older_address_gets_nothing_until_a_person_confirms_it(): void
    {
        $lead = $this->older();
        $this->as('sales')->getJson($this->url('sales/leads?contact=unconfirmed'))->assertJsonPath('data.0.email_unconfirmed', true);
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Hello'])->assertUnprocessable();
        $this->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hello'])->assertUnprocessable();
        $this->assertSame([0, 0], [$lead->sends()->count(), $lead->messages()->count()]);

        $this->patchJson($this->url("sales/leads/$lead->id"), ['confirm_email' => true])->assertUnprocessable()->assertJsonValidationErrorFor('email_source');
        $this->patchJson($this->url("sales/leads/$lead->id"), ['confirm_email' => true, 'email_source' => 'directory'])->assertOk()->assertJsonPath('data.email_unconfirmed', false);
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Hello'])->assertOk();
    }

    public function test_an_email_planned_before_waits_for_the_confirmation_instead_of_leaving(): void
    {
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Hello'])->assertOk();
        DB::table('leads')->where('id', $lead->id)->update(['email_source' => 'unknown']);
        $this->travel(2)->hours();
        SendDueOutreach::dispatchSync($this->space->id);
        $send = OutreachSend::query()->sole();
        $this->assertSame(['draft', 0], [$send->status, $lead->messages()->count()]);
        $this->assertStringContainsString('Confirm it first', $send->failure);
    }

    public function test_a_message_from_them_can_be_answered(): void
    {
        $lead = $this->older();
        app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Jo', 'from_address' => 'hello@harbour.example', 'body' => 'Who are you?']);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'We are Bough'])->assertOk()->assertJsonPath('data.email_unconfirmed', true);
    }

    public function test_an_address_written_without_a_source_is_unknown(): void
    {
        $lead = $this->lead(['email' => null]);
        $lead->update(['email' => 'found@harbour.example']);
        $this->assertSame(EmailSource::Unknown, $lead->refresh()->email_source);
        $other = Lead::query()->create(['workspace_id' => $this->space->id, 'identity' => 'x.example', 'company' => 'X', 'status' => 'queued', 'email' => 'a@x.example']);
        $this->assertSame(EmailSource::Unknown, $other->refresh()->email_source);
        // Someone vouched for the earlier address, not for this one.
        $known = $this->lead(['company' => 'K', 'website' => 'https://k.example', 'email' => 'a@k.example']);
        $known->update(['email' => 'b@k.example']);
        $this->assertSame(EmailSource::Unknown, $known->refresh()->email_source);
    }
}
