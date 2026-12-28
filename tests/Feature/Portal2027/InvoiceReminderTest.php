<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\ReadXeroPayments;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Messaging\OutboxService;
use App\Services\Money\InvoiceService;
use App\Services\Money\ReminderRules;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** A reminder shows no amount, needs a Super Admin and then the Team Leader, and stops when the invoice is settled. */
class InvoiceReminderTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const AMOUNTS = ['1,234', '1234', '1,122', '1122', '112.', 'AUD'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
        $this->travelTo('2027-03-10 01:00:00');
        $this->mode(true);
    }

    private function mode(bool $live): void
    {
        config(['portal.outbound_mail' => $live ? 'mail' : 'dry_run', 'mail.default' => 'array', 'portal.sender.address' => '1 Test Street, Sydney']);
    }

    private function left(): int
    {
        return count(app('mailer')->getSymfonyTransport()->messages());
    }

    private function invoice(int $overdue = 8, array $more = []): Invoice
    {
        return Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => (string) (501 + Invoice::query()->count()), 'status' => 'issued', 'currency' => 'AUD', 'gst' => true, 'subtotal' => 1122.27, 'gst_amount' => 112.23, 'total' => 1234.50, 'rate_to_aud' => 1, 'issue_date' => now()->subDays($overdue + 7)->toDateString(), 'due_date' => now()->subDays($overdue)->toDateString(), ...$more]);
    }

    private function reminder(?Invoice $invoice = null): OutboxMessage
    {
        $invoice ??= $this->invoice();
        app(InvoiceService::class)->draftReminders($this->space);

        return OutboxMessage::query()->where('source_key', 'like', "invoice:$invoice->id:%")->latest('id')->firstOrFail();
    }

    private function hash(OutboxMessage $message): string
    {
        return app(OutboxService::class)->hash($message->refresh());
    }

    private function first(OutboxMessage $message, string $role = 'owner'): TestResponse
    {
        return $this->as($role)->postJson($this->url("outbox/$message->id/approve-first"), ['content_hash' => $this->hash($message)]);
    }

    private function second(OutboxMessage $message, bool $send = true): TestResponse
    {
        return $this->as('team_leader')->postJson($this->url("outbox/$message->id/approve"), ['send' => $send, 'content_hash' => $this->hash($message)]);
    }

    public function test_nothing_a_team_leader_sees_names_the_amount(): void
    {
        $reminder = $this->reminder();
        $this->first($reminder)->assertOk();
        $seen = [$reminder->subject, $reminder->body];
        $this->as('team_leader');
        foreach (['outbox', 'outbox?to_approve=1', 'inbox', 'notifications', 'dashboard', 'activity'] as $path) {
            $response = $this->getJson($this->url($path));
            $this->assertContains($response->status(), [200, 403, 404], $path);
            $seen[] = $response->status() === 200 ? $response->getContent() : '';
        }
        $this->assertStringContainsString('invoice 501', $seen[2], 'the reminder itself is there');
        $seen[] = UserNotification::query()->where('user_id', $this->people['team_leader']->id)->pluck('text')->implode(' ');
        $seen[] = ActivityLog::query()->where('action', 'like', 'outbox%')->get()->toJson();
        foreach (self::AMOUNTS as $amount) {
            $this->assertStringNotContainsString($amount, implode("\n", $seen));
        }
        $this->getJson($this->url('money/invoices'))->assertForbidden();
    }

    #[DataProvider('texts')]
    public function test_an_amount_cannot_be_written_into_a_reminder(string $text, bool $refused): void
    {
        $reminder = $this->reminder();
        $response = $this->as('owner')->patchJson($this->url("outbox/$reminder->id"), ['body' => $text]);
        $refused ? $response->assertUnprocessable()->assertJsonValidationErrors('body') : $response->assertOk();
    }

    public static function texts(): array
    {
        return [
            ['Please pay AUD 1,234.50 now.', true], ['Please pay $1234.50.', true], ['It is 1,234.50 in total.', true], ['It is 1234.50.', true], ['Without GST it is 1,122.27', true], ['Please pay €20', true], ['It is 1200 dollars.', true],
            ['Invoice 501 was due on 2 March 2027. Call 0400 123 450.', false], ['It is 8 days late, since 02/03/2027.', false],
        ];
    }

    public function test_a_reminder_takes_no_attachment(): void
    {
        $file = $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'Invoice', 'folder' => 'other', 'document_type' => 'other', 'source' => 'upload', 'storage_disk' => 'local', 'storage_path' => 'x', 'original_name' => 'invoice.pdf', 'size_bytes' => 1, 'uploaded_by' => $this->people['owner']->id]);
        $reminder = $this->reminder();
        $this->as('owner')->patchJson($this->url("outbox/$reminder->id"), ['document_ids' => [$file->id]])->assertUnprocessable()->assertJsonValidationErrors('document_ids');
    }

    public function test_the_super_admin_goes_first_and_the_team_leader_second(): void
    {
        $reminder = $this->reminder();
        $told = fn (string $role) => UserNotification::query()->where('event', 'outbox.waiting')->where('user_id', $this->people[$role]->id)->count();
        $this->assertSame([1, 0, 0], [$told('owner'), $told('team_leader'), $told('admin')]);

        // The Team Leader sees it, but it is not their turn.
        $row = $this->as('team_leader')->getJson($this->url('outbox'))->assertJsonPath('data.0.status', 'owner_review')->json('data.0.can');
        $this->assertSame([false, false, false, false], [$row['approve'], $row['approve_send'], $row['send'], $row['approve_first']]);
        $this->getJson($this->url('outbox?to_approve=1'))->assertJsonCount(0, 'data');
        $this->second($reminder)->assertUnprocessable()->assertJsonValidationErrors('approval');
        foreach (['admin', 'team_leader'] as $role) {
            $this->first($reminder, $role)->assertForbidden();
        }
        foreach (['sales', 'writer', 'va', 'client'] as $role) {
            $this->assertContains($this->first($reminder, $role)->status(), [403, 404]);
        }

        $this->as('owner')->getJson($this->url('outbox?to_approve=1'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.can.approve_first', true);
        $this->postJson($this->url("outbox/$reminder->id/approve-first"), ['content_hash' => str_repeat('0', 64)])->assertUnprocessable();
        $this->first($reminder)->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.first_approval.by', $this->people['owner']->name)->assertJsonPath('data.can.approve_first', false);
        $this->assertSame(1, $told('team_leader'));
        $this->postJson($this->url("outbox/$reminder->id/send"))->assertUnprocessable();
        $this->as('owner')->postJson($this->url("outbox/$reminder->id/approve"))->assertForbidden();
        $this->assertSame(0, $this->left());

        $this->as('team_leader')->getJson($this->url('outbox?to_approve=1'))->assertJsonPath('data.0.can.approve_send', true);
        $this->second($reminder)->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame(1, $this->left());
        $this->second($reminder)->assertUnprocessable();
        $this->first($reminder)->assertUnprocessable();
        $this->assertSame(1, $this->left());
    }

    public function test_a_change_needs_both_approvals_again(): void
    {
        $reminder = $this->reminder();
        $this->first($reminder)->assertOk();
        $this->as('team_leader')->patchJson($this->url("outbox/$reminder->id"), ['body' => 'A friendlier text.'])->assertOk()->assertJsonPath('data.status', 'owner_review')->assertJsonPath('data.first_approval', null);
        $this->second($reminder)->assertUnprocessable();
        $this->first($reminder)->assertOk();
        $this->second($reminder, false)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as('admin')->postJson($this->url("outbox/$reminder->id/hold"))->assertOk();
        $this->second($reminder)->assertUnprocessable();
        $this->first($reminder)->assertOk();

        // Changed behind the back of the portal.
        DB::table('outbox_messages')->where('id', $reminder->id)->update(['body' => 'Tampered']);
        $this->second($reminder)->assertUnprocessable();
        $this->assertSame(0, $this->left());
    }

    public function test_the_first_approval_ends_with_the_super_admin_and_with_test_mode(): void
    {
        $reminder = $this->reminder();
        $second = User::factory()->create(['role' => 'super_admin', 'workspace_id' => null]);
        $this->first($reminder)->assertOk();
        $this->people['owner']->update(['is_active' => false]);
        $this->second($reminder)->assertUnprocessable();
        $this->people['other_owner'] = $second;
        $this->first($reminder, 'other_owner')->assertOk();

        $this->mode(false);
        $this->first($reminder, 'other_owner')->assertOk();
        $this->second($reminder)->assertOk()->assertJsonPath('data.status', 'simulated');
        $this->mode(true);
        $this->second($reminder)->assertUnprocessable();
        $this->first($reminder, 'other_owner')->assertOk();
        $this->second($reminder)->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame(1, $this->left());
    }

    public function test_paying_or_voiding_cancels_what_did_not_leave_and_says_why(): void
    {
        foreach ([['paid', ['paid_at' => '2027-03-09'], 'Invoice 501 was paid on 9 March 2027'], ['void', [], 'Invoice 502 was cancelled']] as [$action, $data, $why]) {
            $invoice = $this->invoice();
            $reminder = $this->reminder($invoice);
            $this->first($reminder)->assertOk();
            $this->second($reminder, false)->assertOk();
            $this->as('owner')->postJson($this->url("money/invoices/$invoice->id/$action"), $data)->assertOk();
            $row = collect($this->as('team_leader')->getJson($this->url('outbox?status=cancelled'))->json('data'))->firstWhere('id', $reminder->id);
            $this->assertSame('cancelled', $row['status']);
            $this->assertStringContainsString($why, $row['held_reason']);
            $this->assertSame([false, false, false, false, false, false], array_values($row['can']));
            $this->postJson($this->url("outbox/$reminder->id/send"))->assertUnprocessable();
            $this->first($reminder)->assertUnprocessable();
        }
        $this->assertSame([0, 0], [$this->left(), app(InvoiceService::class)->draftReminders($this->space)]);
    }

    public function test_the_invoice_is_checked_again_at_the_moment_of_sending(): void
    {
        foreach (['approve', 'send', 'first'] as $moment) {
            $invoice = $this->invoice();
            $reminder = $this->reminder($invoice);
            if ($moment !== 'first') {
                $this->first($reminder)->assertOk();
            }
            if ($moment === 'send') {
                $this->second($reminder, false)->assertOk();
            }
            // Without the portal noticing, as another program would do it.
            DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'paid', 'paid_at' => '2027-03-09']);
            $response = match ($moment) {
                'approve' => $this->second($reminder),
                'send' => $this->as('admin')->postJson($this->url("outbox/$reminder->id/send")),
                'first' => $this->first($reminder),
            };
            $response->assertOk()->assertJsonPath('data.status', 'cancelled');
            $this->assertStringContainsString('was paid on 9 March 2027', $response->json('data.held_reason'));
            $this->assertSame([0, 0], [$this->left(), $reminder->approvals()->whereNull('revoked_at')->count()]);
        }
    }

    public function test_a_payment_read_from_xero_cancels_the_reminder(): void
    {
        PlatformIntegration::query()->updateOrCreate(['provider' => Provider::Xero], ['status' => 'connected', 'connected_at' => now(), 'credentials' => ['client_id' => 'id', 'client_secret' => 's', 'access_token' => 'token', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp()], 'settings' => ['workspace_id' => $this->space->id, 'tenant_id' => 'tenant-1']]);
        $reminder = $this->reminder($this->invoice(8, ['xero_id' => 'x-1', 'xero_status' => 'AUTHORISED']));
        Http::fake(['api.xero.com/*' => Http::response(['Invoices' => [['InvoiceID' => 'x-1', 'Status' => 'PAID', 'FullyPaidOnDate' => '/Date(1804550400000+0000)/']]])]);
        ReadXeroPayments::dispatchSync($this->space->id);
        $this->assertSame('cancelled', $reminder->refresh()->status->value);
    }

    public function test_no_step_goes_out_twice(): void
    {
        $invoice = $this->invoice(7);
        $service = app(InvoiceService::class);
        // By hand on the day the automatic one is due: it takes that place.
        $this->as('admin')->postJson($this->url("money/invoices/$invoice->id/remind"))->assertOk();
        $this->postJson($this->url("money/invoices/$invoice->id/remind"))->assertUnprocessable();
        $this->assertSame(0, $service->draftReminders($this->space));
        $seven = OutboxMessage::query()->sole();
        $this->assertSame(7, $seven->reminder_step);
        $this->first($seven)->assertOk();
        $this->second($seven)->assertOk()->assertJsonPath('data.status', 'sent');
        foreach (range(1, 20) as $day) {
            $this->travel(1)->days();
            $service->draftReminders($this->space);
            $service->draftReminders($this->space);
        }
        $this->assertSame([[7, 'sent'], [14, 'cancelled'], [21, 'waiting']], OutboxMessage::query()->orderBy('id')->get()->map(fn ($row) => [$row->reminder_step, $row->status->value])->all());
        $this->assertSame(ReminderRules::REPLACED, OutboxMessage::query()->where('reminder_step', 14)->sole()->held_reason);
        $this->assertSame(1, $this->left());
        $this->expectException(QueryException::class);
        OutboxMessage::query()->create([...$seven->only(['workspace_id', 'client_id', 'invoice_id', 'reminder_step', 'source', 'to', 'subject', 'body']), 'source_key' => 'another']);
    }

    public function test_the_database_refuses_what_the_portal_would_refuse(): void
    {
        $invoice = $this->invoice();
        $reminder = $this->reminder($invoice);
        $try = function (array $values) use ($reminder): bool {
            try {
                DB::transaction(fn () => DB::table('outbox_messages')->where('id', $reminder->id)->update($values));

                return true;
            } catch (QueryException) {
                return false;
            }
        };
        $reminder->approvals()->create(['workspace_id' => $this->space->id, 'approved_by' => $this->people['team_leader']->id, 'content_hash' => $hash = $this->hash($reminder), 'live' => true]);
        $owner = ['owner_approved_by' => $this->people['owner']->id, 'owner_approved_at' => now(), 'owner_approved_hash' => $hash, 'owner_approved_live' => true];
        $this->assertFalse($try(['status' => 'sent']), 'only the Team Leader');
        $this->assertFalse($try(['status' => 'sent', ...$owner, 'owner_approved_by' => $this->people['admin']->id]), 'an Admin is not a Super Admin');
        $this->assertFalse($try(['status' => 'sent', ...$owner, 'owner_approved_hash' => str_repeat('a', 64)]), 'another text');
        $this->assertFalse($try(['status' => 'sent', ...$owner, 'owner_approved_live' => false]), 'an approval of test mode');
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'paid']);
        $this->assertFalse($try(['status' => 'sent', ...$owner]), 'a paid invoice');
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'issued']);
        $this->assertTrue($try(['status' => 'sent', ...$owner]));
        $this->assertFalse($try(['status' => 'waiting']), 'on its way again');
    }

    public function test_a_reminder_of_before_loses_its_amount_and_needs_both_approvals(): void
    {
        $invoice = $this->invoice();
        $text = "Hi Kim,\n\nInvoice 501 for AUD 1,234.50 was due on 2 March 2027. If you have already paid it, please ignore this message.\n\nThank you";
        $old = OutboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'invoice_id' => $invoice->id, 'reminder_step' => 7, 'source' => 'invoice_reminder', 'source_key' => "invoice:$invoice->id:7", 'to' => 'kim@acorn.example', 'subject' => 'Reminder: invoice 501', 'body' => $text, 'status' => 'approved']);
        $body = $this->as('team_leader')->getJson($this->url('outbox'))->json('data.0.body');
        $this->assertSame(str_replace(' for AUD 1,234.50', '', $text), $body);
        $this->first($old)->assertUnprocessable();
        app(InvoiceService::class)->draftReminders($this->space);
        $this->assertStringNotContainsString('1,234', $old->refresh()->body);
        $this->assertSame(1, OutboxMessage::query()->count());
        $this->first($old)->assertOk();
        $this->second($old)->assertOk()->assertJsonPath('data.status', 'sent');
    }

    public function test_another_workspace_cannot_reach_the_reminder(): void
    {
        $reminder = $this->reminder();
        $this->as('owner')->postJson("/elsewhere/api/outbox/$reminder->id/approve-first", ['content_hash' => $this->hash($reminder)])->assertNotFound();
        $this->assertNull($reminder->refresh()->owner_approved_at);
    }
}
