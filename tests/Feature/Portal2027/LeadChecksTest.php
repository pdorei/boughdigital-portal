<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider as Provider;
use App\Enums\UpworkProposalStatus;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Services\Web\PublicPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Every way into the lead database passes the same checks. */
class LeadChecksTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->account->update(['name' => 'Acorn Legal', 'website_url' => 'https://www.acorn.example']);
    }

    private function block(string $address, string $reason = 'unsubscribed'): void
    {
        EmailSuppression::query()->create(['workspace_id' => $this->space->id, 'email' => $address, 'reason' => $reason]);
    }

    private function add(string $role, array $data): TestResponse
    {
        return $this->as($role)->postJson($this->url('sales/leads'), ['company' => 'Quokka', ...$data, ...isset($data['email']) ? ['email_source' => 'referral'] : []]);
    }

    /** @return array<string, mixed> */
    private function import(string $role, string $csv, bool $preview = false): array
    {
        $type = $this->as($role)->getJson($this->url('sales/options'))->json('data.types.0.value');

        return $this->post($this->url('sales/import'), ['file' => UploadedFile::fake()->createWithContent('leads.csv', $csv), 'sales_type_id' => $type, 'email_source' => 'list', 'preview' => $preview ? '1' : '0'], ['Accept' => 'application/json'])->assertOk()->json('data');
    }

    public function test_a_website_and_an_address_must_be_real(): void
    {
        $this->add('sales', ['website' => 'not a website'])->assertUnprocessable()->assertJsonValidationErrorFor('website');
        $this->add('sales', ['email' => 'jo@'])->assertUnprocessable()->assertJsonValidationErrorFor('email');
        $this->assertSame(0, Lead::query()->count());
        $this->add('sales', ['website' => 'n/a'])->assertCreated()->assertJsonPath('data.website', null);
    }

    public function test_who_unsubscribed_or_was_blocked_is_refused_for_everyone_whatever_the_reason(): void
    {
        $this->block('gone@quokka.example');
        $this->block('@wombat.example', 'blocked');
        foreach (['sales', 'admin', 'owner'] as $role) {
            foreach ([['email' => 'Gone@Quokka.example'], ['email' => 'any@wombat.example'], ['website' => 'https://www.wombat.example/about']] as $data) {
                $this->add($role, [...$data, 'override_reason' => 'They asked us to write'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'blocked')->assertJsonPath('checks.0.can_override', false);
            }
        }
        $lead = $this->lead();
        $this->as('admin')->patchJson($this->url("sales/leads/$lead->id"), ['email' => 'gone@quokka.example', 'email_source' => 'referral', 'override_reason' => 'They asked us to write'])->assertUnprocessable();
        $this->assertSame([1, 'hello@harbour.example'], [Lead::query()->count(), $lead->refresh()->email]);
    }

    public function test_the_same_address_shows_the_existing_lead_and_only_an_admin_may_go_on(): void
    {
        $lead = $this->lead(['owner_id' => $this->people['sales']->id]);
        $data = ['website' => 'quokka.example', 'email' => 'HELLO@harbour.example'];
        $this->add('sales', [...$data, 'override_reason' => 'Two companies, one owner'])->assertUnprocessable()
            ->assertJsonPath('checks.0.code', 'same_email')->assertJsonPath('checks.0.can_override', false)->assertJsonPath('checks.0.lead.id', $lead->id)->assertJsonPath('checks.0.lead.company', 'Harbour Plumbing')->assertJsonPath('checks.0.lead.owner', 'QA Sales');
        $this->add('admin', $data)->assertUnprocessable()->assertJsonPath('checks.0.can_override', true);
        $this->add('admin', [...$data, 'override_reason' => 'ok'])->assertUnprocessable()->assertJsonValidationErrorFor('override_reason');
        $id = $this->add('admin', [...$data, 'override_reason' => 'Two companies, one owner'])->assertCreated()->json('data.id');
        $this->getJson($this->url("sales/leads/$id"))->assertJsonPath('data.admitted.reason', 'Two companies, one owner')->assertJsonPath('data.admitted.name', 'QA Admin');
        $this->assertSame(['same_email'], ActivityLog::query()->where('action', 'lead.created')->latest('id')->first()->details['admitted']);

        // The same website is the same lead, so there is nothing to decide.
        $this->add('admin', ['website' => 'https://harbour.example/contact', 'override_reason' => 'Two companies, one owner'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'same_website')->assertJsonPath('checks.0.lead.id', $lead->id);
        $this->assertSame(2, Lead::query()->count());
    }

    public function test_a_client_needs_an_admin_and_sales_learns_nothing_about_it(): void
    {
        foreach ([['website' => 'acorn.example'], ['email' => 'kim@acorn.example'], ['email' => 'new@acorn.example'], ['company' => 'ACORN legal']] as $data) {
            $answer = $this->add('sales', [...$data, 'override_reason' => 'I know them well'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'client')->assertJsonPath('checks.0.can_override', false)->assertJsonPath('checks.0.message', 'An Admin has to check this company before it can be added.');
            $this->assertStringNotContainsStringIgnoringCase('acorn', $answer->getContent());
        }
        $this->assertSame(0, Lead::query()->count());
        $this->assertGreaterThan(0, DB::table('user_notifications')->where('event', 'lead.needs_admin')->where('user_id', $this->people['admin']->id)->count());
        $this->assertSame(0, DB::table('user_notifications')->where('event', 'lead.needs_admin')->whereNotIn('user_id', [$this->people['admin']->id, $this->people['owner']->id])->count());

        $this->add('admin', ['website' => 'acorn.example'])->assertUnprocessable()->assertJsonPath('checks.0.message', 'This looks like a client we work with: Acorn Legal.')->assertJsonPath('checks.0.can_override', true);
        $this->add('admin', ['website' => 'acorn.example', 'override_reason' => 'Another branch of them'])->assertCreated();
    }

    public function test_an_archived_client_is_allowed_and_a_paused_one_is_not(): void
    {
        $this->account->update(['status' => 'paused']);
        $this->add('sales', ['website' => 'acorn.example'])->assertUnprocessable();
        $this->account->update(['status' => 'archived']);
        $this->add('sales', ['website' => 'acorn.example'])->assertCreated();
    }

    public function test_an_archived_client_goes_in_the_queue_through_the_same_checks(): void
    {
        $this->account->update(['status' => 'archived']);
        $url = $this->url("clients/{$this->account->id}/profile/proposal");
        $this->block('@acorn.example', 'blocked');
        $this->as('admin')->postJson($url)->assertUnprocessable()->assertJsonPath('checks.0.code', 'blocked');
        $this->assertSame(0, Lead::query()->count());
        EmailSuppression::query()->delete();
        $this->postJson($url)->assertSuccessful();
        $this->assertSame($this->account->id, Lead::query()->sole()->client_id);
    }

    public function test_another_workspace_is_never_compared(): void
    {
        $this->foreign->update(['website_url' => 'https://quokka.example']);
        EmailSuppression::query()->create(['workspace_id' => $this->other->id, 'email' => 'jo@quokka.example', 'reason' => 'unsubscribed']);
        Lead::query()->create(['workspace_id' => $this->other->id, 'identity' => 'quokka.example', 'company' => 'Theirs', 'status' => 'queued', 'email' => 'jo@quokka.example']);
        $this->add('sales', ['website' => 'quokka.example', 'email' => 'jo@quokka.example'])->assertCreated();
    }

    public function test_an_edit_checks_only_what_changes(): void
    {
        $lead = $this->lead();
        $this->lead(['company' => 'Second', 'website' => 'https://second.example', 'email' => 'a@second.example']);
        $this->block('hello@harbour.example');
        $url = $this->url("sales/leads/$lead->id");
        // It was here before the block. It can still be closed.
        $this->as('sales')->patchJson($url, ['company' => $lead->company, 'website' => $lead->website, 'email' => $lead->email, 'city' => 'Perth'])->assertOk();
        $this->patchJson($url, ['email' => 'a@second.example', 'email_source' => 'referral'])->assertUnprocessable()->assertJsonPath('checks.0.lead.company', 'Second');
        $this->patchJson($url, ['website' => 'second.example'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'same_website');
        $this->patchJson($url, ['website' => 'acorn.example'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'client');
        $this->patchJson($url, ['website' => 'nothing here'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'website');
        $this->assertSame('https://harbour.example', $lead->refresh()->website);
    }

    public function test_an_import_lists_every_refused_row_and_goes_on_with_the_rest(): void
    {
        $this->lead();
        $this->block('gone@quokka.example');
        $csv = "Company,Website,Email\nGood,good.example,a@good.example\n,nameless.example,\nBad mail,badmail.example,nonsense\nBad site,not a site,\nGone,quokka.example,gone@quokka.example\nKnown site,harbour.example,\nKnown mail,other.example,hello@harbour.example\nAcorn Legal,,\nTwice,twice.example,a@good.example\n"
            .implode('', array_map(fn (int $i) => "Broken $i,broken$i.example,wrong$i\n", range(1, 25)))."Last,last.example,\n";
        $rows = [3 => 'company', 4 => 'email', 5 => 'website', 6 => 'blocked', 7 => 'same_website', 8 => 'same_email', 9 => 'client', 10 => 'same_email'];
        $codes = $rows + array_fill(11, 25, 'email');

        $preview = $this->import('sales', $csv, preview: true);
        $this->assertSame([2, $codes], [$preview['new'], array_column($preview['refused'], 'code', 'row')]);
        $this->assertSame(1, Lead::query()->count(), 'a preview adds nothing');
        $done = $this->import('sales', $csv);
        $this->assertSame([2, $codes], [$done['created'], array_column($done['refused'], 'code', 'row')]);
        $this->assertSame(['Good', 'Last'], Lead::query()->where('company', '!=', 'Harbour Plumbing')->orderBy('id')->pluck('company')->all());
        $reasons = array_column($done['refused'], 'reason', 'row');
        $this->assertSame('An Admin has to check this company before it can be added.', $reasons[9]);
        $this->assertStringContainsString('unsubscribed', $reasons[6]);
        $this->assertStringContainsString('row 2', $reasons[10]);
        $this->assertSame('This looks like a client we work with: Acorn Legal.', array_column($this->import('admin', $csv, preview: true)['refused'], 'reason', 'row')[9]);
    }

    public function test_the_search_for_businesses_skips_blocked_websites_and_clients(): void
    {
        config(['portal.semrush.key' => null]);
        PlatformIntegration::query()->updateOrCreate(['provider' => Provider::GooglePlaces], ['status' => 'connected', 'connected_at' => now()->subDay(), 'credentials' => ['api_key' => 'k'], 'settings' => ['workspace_id' => $this->space->id]]);
        $this->block('@blocked.example', 'blocked');
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $this->app->instance(PublicPage::class, new PublicPage(fn (): array => ['93.184.216.34']));
        Http::preventStrayRequests();
        Http::fake([
            'places.googleapis.com/*' => Http::response(['places' => array_map(fn (string $name) => ['id' => "p-$name", 'websiteUri' => "https://$name.example", 'rating' => 5, 'userRatingCount' => 10], ['blocked', 'acorn', 'fresh'])]),
            '*' => Http::response('<title>Fresh Paint</title>'),
        ]);
        $this->postJson($this->url('sales/finder'), ['query' => 'painters', 'count' => 5, 'dry_run' => false, 'sales_type_id' => $type])->assertOk();
        $this->assertSame(['fresh.example'], Lead::query()->pluck('identity')->all());
        $this->assertStringContainsString('1 may not be contacted, 1 need an Admin', DB::table('user_notifications')->where('event', 'leads.found')->value('text'));
        $this->assertSame(1, DB::table('user_notifications')->where('event', 'lead.needs_admin')->where('user_id', $this->people['admin']->id)->count());
    }

    public function test_a_lead_from_upwork_passes_the_same_checks(): void
    {
        $job = UpworkJob::query()->create(['upwork_job_id' => '~01abc', 'title' => 'Blog posts', 'description' => 'Articles.', 'url' => 'https://www.upwork.com/jobs/~01abc', 'track' => 'content', 'job_type' => 'hourly', 'first_seen_at' => now(), 'status' => 'accepted', 'raw' => ['id' => '9001']]);
        $proposal = UpworkProposal::query()->create(['upwork_job_id' => $job->id, 'bid_type' => 'hourly', 'cover_letter' => 'Hello', 'status' => UpworkProposalStatus::Sent, 'sent_at' => now()->subDay()]);
        $client = Client::query()->create(['workspace_id' => $this->space->id, 'name' => "Upwork proposal $proposal->id", 'slug' => 'upwork-x', 'status' => 'active']);
        $url = "/admin/api/upwork/proposals/$proposal->id/lead";
        $this->as('owner')->postJson($url, ['workspace_id' => $this->space->id])->assertUnprocessable()->assertJsonPath('checks.0.code', 'client');
        $client->update(['status' => 'archived']);
        $this->postJson($url, ['workspace_id' => $this->space->id])->assertSuccessful();
        // What a person adds to it later is checked too.
        $this->block('gone@quokka.example');
        $this->patchJson($this->url('sales/leads/'.Lead::query()->sole()->id), ['email' => 'gone@quokka.example', 'email_source' => 'contacted_us'])->assertUnprocessable()->assertJsonPath('checks.0.code', 'blocked');
    }
}
