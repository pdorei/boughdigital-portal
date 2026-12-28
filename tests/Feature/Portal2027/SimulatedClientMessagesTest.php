<?php

namespace Tests\Feature\Portal2027;

use App\Enums\OutboxStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\InboxMessage;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Messaging\OutboxService;
use App\Services\Money\InvoiceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Test mode never claims that a client received something, and what it left behind never leaves by itself. */
class SimulatedClientMessagesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
        $this->mode(false);
    }

    private function mode(bool $live): void
    {
        config(['portal.outbound_mail' => $live ? 'mail' : 'dry_run', 'mail.default' => 'array', 'portal.sender.address' => '1 Test Street, Sydney']);
    }

    private function left(): int
    {
        return count(app('mailer')->getSymfonyTransport()->messages());
    }

    private function question(string $channel, array $more = []): InboxMessage
    {
        return InboxMessage::query()->create([
            'workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => $channel, 'from_name' => 'Kim', 'from_address' => $channel === 'whatsapp' ? '+61400111222' : 'kim@acorn.example',
            'external_id' => $channel === 'whatsapp' ? 'wamid.'.uniqid() : null, 'body' => 'Can you help?', 'received_at' => now(), 'needs_review' => false, 'category' => 'question', 'status' => 'open',
            'assigned_to' => $this->people['team_leader']->id, 'created_by' => $channel === 'portal' ? $this->people['client']->id : null, ...$more,
        ])->refresh();
    }

    private function reply(InboxMessage $message, string $body = 'Our answer'): OutboxMessage
    {
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/reply"), ['body' => $body])->assertOk()->assertJsonPath('data.status', 'pending');

        return OutboxMessage::query()->where('inbox_message_id', $message->id)->sole();
    }

    private function approve(OutboxMessage $email, bool $send = true): TestResponse
    {
        return $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"), ['send' => $send, 'content_hash' => app(OutboxService::class)->hash($email->refresh())]);
    }

    private function draft(array $data = []): OutboxMessage
    {
        return app(OutboxService::class)->draft($this->account, $this->people['admin'], ['to' => 'kim@acorn.example', 'subject' => 'Update', 'body' => 'Hello Kim', 'source' => 'manual', ...$data])->refresh();
    }

    private function request(InboxMessage $message): array
    {
        return collect($this->as('client')->getJson($this->url('portal/requests'))->assertOk()->json('data'))->firstWhere('id', $message->id);
    }

    public function test_a_simulated_email_or_whatsapp_reply_answers_nobody(): void
    {
        foreach (['email', 'whatsapp'] as $channel) {
            $message = $this->question($channel);
            $reply = $this->reply($message);
            $this->approve($reply)->assertOk()->assertJsonPath('data.status', 'simulated')->assertJsonPath('data.status_label', 'Simulated, not sent')->assertJsonPath('data.sent_at', null)->assertJsonPath('data.portal_at', null)->assertJsonPath('data.can.send', false);

            $reply->refresh();
            $this->assertSame([$channel, 'simulated', 'simulated', null], [$reply->channel, $reply->status->value, $reply->delivery, $reply->sent_at]);
            $this->assertNotNull($reply->simulated_at);
            $this->assertSame(0, $reply->approvals()->whereNull('revoked_at')->count(), 'the approval is used up');
            $this->getJson($this->url("inbox/$message->id"))->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.answer', 'simulated')->assertJsonPath('data.can.reply', true);
            $this->assertSame(['Received', null], [$this->request($message)['status'], $this->request($message)['answer']]);
        }
        $this->as('team_leader')->getJson($this->url('inbox?status=open'))->assertJsonPath('data.0.answer', 'simulated');
        $this->getJson($this->url('outbox?status=sent'))->assertJsonCount(0, 'data');
        $this->getJson($this->url('outbox?status=simulated'))->assertJsonCount(2, 'data');
        $this->assertSame([0, 0], [UserNotification::query()->where('event', 'request.answered')->count(), $this->left()]);
        $this->assertSame([0, 0, 2, 2], array_map(fn (string $action) => ActivityLog::query()->where('action', $action)->count(), ['outbox.sent', 'inbox.replied', 'outbox.simulated', 'inbox.reply_drafted']));
        Http::assertNothingSent();
    }

    public function test_closing_a_message_without_a_real_answer_does_not_tell_the_client_it_was_answered(): void
    {
        $message = $this->question('email');
        $this->approve($this->reply($message))->assertOk();
        $this->postJson($this->url("inbox/$message->id/close"))->assertOk();
        $this->assertSame(['Closed', null], [$this->request($message)['status'], $this->request($message)['answer']]);
    }

    public function test_an_answer_in_the_client_portal_is_real_and_its_email_is_not(): void
    {
        $message = $this->question('portal');
        $reply = $this->reply($message);
        $this->assertSame(['Received', null], [$this->request($message)['status'], $this->request($message)['answer']], 'nothing before the approval');
        $this->approve($reply)->assertOk()->assertJsonPath('data.status', 'simulated')->assertJsonPath('data.sent_at', null)->assertJsonPath('data.can.edit', false)->assertJsonPath('data.can.approve', false);

        $this->assertNotNull($reply->refresh()->portal_at);
        $this->getJson($this->url("inbox/$message->id"))->assertJsonPath('data.status', 'replied')->assertJsonPath('data.answer', 'portal');
        $row = $this->request($message);
        $this->assertSame(['Answered', 'Our answer'], [$row['status'], $row['answer']['body']]);
        $this->assertSame([$this->people['client']->id], UserNotification::query()->where('event', 'request.answered')->pluck('user_id')->all());
        $this->assertSame([1, 1, 0], array_map(fn (string $action) => ActivityLog::query()->where('action', $action)->count(), ['outbox.answered_in_portal', 'outbox.simulated', 'outbox.sent']));

        // What the client has read cannot be changed behind their back.
        $this->as('admin')->patchJson($this->url("outbox/$reply->id"), ['body' => 'Something else'])->assertUnprocessable();

        // Later its email may really leave, for the same text and a new approval. The client is not told twice.
        $this->mode(true);
        $this->postJson($this->url("outbox/$reply->id/send"))->assertUnprocessable();
        $this->approve($reply)->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame([1, 1], [$this->left(), UserNotification::query()->where('event', 'request.answered')->count()]);
    }

    public function test_a_portal_answer_nobody_can_open_is_not_an_answer(): void
    {
        DB::table('workspace_user')->where('user_id', $this->people['client']->id)->update(['is_active' => false]);
        $message = $this->question('portal');
        $reply = $this->reply($message);
        $this->approve($reply)->assertOk();
        $this->assertSame([null, 'open'], [$reply->refresh()->portal_at, $message->refresh()->status]);
    }

    public function test_after_going_live_nothing_old_leaves_without_a_new_approval(): void
    {
        $waiting = $this->draft(['subject' => 'Waiting']);
        $approved = $this->draft(['subject' => 'Approved in test mode']);
        $this->approve($approved, false)->assertOk()->assertJsonPath('data.status', 'approved');
        $simulated = $this->draft(['subject' => 'Simulated']);
        $this->approve($simulated)->assertOk();

        $this->mode(true);
        foreach (['admin', 'owner', 'team_leader'] as $role) {
            foreach ([$waiting, $approved, $simulated] as $email) {
                $this->as($role)->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
            }
        }
        $this->artisan('schedule:run');
        $this->assertSame(0, $this->left());

        // The one approved in test mode waits again, for the count, the list and the button.
        $this->as('team_leader');
        $this->assertEqualsCanonicalizing(['Waiting', 'Approved in test mode'], $this->getJson($this->url('outbox?to_approve=1'))->json('data.*.subject'));
        $this->assertEqualsCanonicalizing(['Waiting', 'Approved in test mode'], $this->getJson($this->url('outbox?status=waiting'))->json('data.*.subject'));
        $this->getJson($this->url('outbox?status=approved'))->assertJsonCount(0, 'data');
        $row = collect($this->getJson($this->url('outbox'))->json('data'))->firstWhere('id', $approved->id);
        $this->assertSame(['waiting', true, false, null], [$row['status'], $row['can']['approve'], $row['can']['send'], $row['approval']]);

        // Only the client's own Team Leader, and only for the exact text.
        $other = $this->member($this->space, UserRole::TeamLeader);
        $this->grantClientAccess($other, $this->account);
        foreach ([$this->people['admin'], $this->people['owner'], $other] as $person) {
            $this->actingAs($person)->postJson($this->url("outbox/$simulated->id/approve"))->assertForbidden();
        }
        $this->as('team_leader')->postJson($this->url("outbox/$simulated->id/approve"), ['send' => true, 'content_hash' => str_repeat('0', 64)])->assertUnprocessable();
        foreach ([$waiting, $approved, $simulated] as $email) {
            $this->approve($email)->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.delivery', 'mail')->assertJsonPath('data.simulated_at', null);
            $this->approve($email)->assertUnprocessable();
        }
        $this->assertSame(3, $this->left());
    }

    public function test_the_database_refuses_what_the_service_would_refuse(): void
    {
        $email = $this->draft();
        $this->approve($email, false)->assertOk();
        $try = function (array $values) use ($email): bool {
            try {
                DB::transaction(fn () => DB::table('outbox_messages')->where('id', $email->id)->update($values));

                return true;
            } catch (QueryException) {
                return false;
            }
        };
        $this->assertFalse($try(['status' => 'sent']), 'an approval of test mode');
        $email->approvals()->update(['revoked_at' => now()]);
        $this->assertFalse($try(['portal_at' => now()]), 'shown to the client without an approval');
        $email->approvals()->update(['revoked_at' => null, 'live' => true]);
        $this->assertTrue($try(['portal_at' => now()]));
        $this->assertTrue($try(['status' => 'sent']));
    }

    public function test_a_new_reply_takes_the_place_of_a_simulated_one(): void
    {
        $message = $this->question('email');
        $first = $this->reply($message, 'First text');
        $this->approve($first)->assertOk();
        $second = $this->reply($message->refresh(), 'Second text');
        $this->assertSame([$first->id, 'Second text', OutboxStatus::Waiting, null, null], [$second->id, $second->body, $second->status, $second->delivery, $second->simulated_at]);
        $this->assertSame(2, UserNotification::query()->where('event', 'outbox.waiting')->count(), 'the Team Leader hears about the new text');

        $this->mode(true);
        $this->approve($second)->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame(['replied', 1], [$message->refresh()->status, $this->left()]);
        $this->assertSame('Second text', $this->request($message)['answer']['body']);
    }

    public function test_a_piece_is_delivered_only_by_an_email_that_really_left(): void
    {
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now()]);
        $url = $this->url("delivery/articles/$piece->id/deliver");
        $this->as('team_leader')->postJson($url, ['method' => 'Email'])->assertOk()->assertJsonPath('data.stage', 'approved');
        $email = OutboxMessage::query()->sole();
        $this->postJson($url, ['method' => 'Email'])->assertUnprocessable();
        $this->approve($email)->assertOk();
        $this->assertSame(['approved', null], [$piece->refresh()->stage->value, $piece->delivered_at]);
        $this->postJson($url, ['method' => 'Word document'])->assertUnprocessable()->assertJsonPath('errors.method.0', 'The email with this piece was simulated, not sent. The Team Leader can approve it again in the outbox.');
        $this->assertSame([1, 0], [OutboxMessage::query()->count(), $this->account->documents()->count()]);

        $this->mode(true);
        $this->approve($email)->assertOk();
        $this->assertSame('delivered', $piece->refresh()->stage->value);
        $this->assertNotNull($piece->delivered_at);

        // An email about an older version says nothing about this one.
        $again = $this->piece(['title' => 'Reopened', 'stage' => 'approved', 'client_approved_at' => now()]);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$again->id/deliver"), ['method' => 'Email'])->assertOk();
        // It went back for a change and was approved again.
        $again->transitions()->create(['workspace_id' => $this->space->id, 'from_stage' => 'revisions', 'to_stage' => 'approved']);
        $this->approve(OutboxMessage::query()->where('article_id', $again->id)->sole())->assertOk();
        $this->assertSame('approved', $again->refresh()->stage->value);
    }

    public function test_a_simulated_review_request_does_not_use_up_the_real_one(): void
    {
        $this->space->update(['settings' => ['google_review_url' => 'https://g.page/r/x/review']]);
        $ask = fn () => $this->as('team_leader')->postJson($this->url("reporting/clients/{$this->account->id}/review-request"));
        $ask()->assertSuccessful();
        $old = OutboxMessage::query()->sole();
        $this->approve($old)->assertOk()->assertJsonPath('data.status', 'simulated');

        $this->mode(true);
        $ask()->assertSuccessful();
        $real = OutboxMessage::query()->latest('id')->first();
        $this->approve($real)->assertOk()->assertJsonPath('data.status', 'sent');
        $ask()->assertUnprocessable();
        $this->approve($old)->assertUnprocessable();
        $this->assertSame(1, $this->left());
    }

    public function test_reminders_and_surveys_say_what_really_happened(): void
    {
        $invoice = Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => 'INV-1', 'status' => 'issued', 'currency' => 'AUD', 'subtotal' => 100, 'gst_amount' => 10, 'total' => 110, 'rate_to_aud' => 1, 'issue_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(8)->toDateString()]);
        $this->assertSame(1, app(InvoiceService::class)->draftReminders($this->space));
        $reminder = OutboxMessage::query()->where('source', 'invoice_reminder')->sole();
        $this->as('owner')->postJson($this->url("outbox/$reminder->id/approve-first"), ['content_hash' => app(OutboxService::class)->hash($reminder)])->assertOk();
        $this->approve($reminder)->assertOk()->assertJsonPath('data.status', 'simulated');
        $this->assertSame(0, app(InvoiceService::class)->draftReminders($this->space), 'one per step');
        $this->assertSame([OutboxStatus::Simulated, 'issued'], [$reminder->refresh()->status, $invoice->refresh()->status->value]);

        // The survey itself opens in the portal, which is real. Only the email about it is simulated.
        $this->as('team_leader')->postJson($this->url("reporting/clients/{$this->account->id}/survey"))->assertSuccessful();
        $this->approve(OutboxMessage::query()->where('source', 'survey')->sole())->assertOk()->assertJsonPath('data.status', 'simulated');
        $this->as('client')->getJson($this->url('portal/survey'))->assertOk()->assertJsonPath('data.open', true);
        $this->assertSame([1, 0], [UserNotification::query()->where('event', 'survey.waiting')->count(), ActivityLog::query()->where('action', 'outbox.sent')->count()]);
    }

    public function test_a_row_of_before_this_change_is_shown_as_simulated(): void
    {
        $email = $this->draft();
        $email->approvals()->create(['workspace_id' => $this->space->id, 'approved_by' => $this->people['team_leader']->id, 'content_hash' => str_repeat('a', 64), 'live' => true]);
        $email->update(['status' => 'sent', 'sent_at' => now(), 'delivery' => 'simulated']);
        $this->as('team_leader')->getJson($this->url('outbox?status=sent'))->assertJsonCount(0, 'data');
        $this->getJson($this->url('outbox?status=simulated'))->assertJsonPath('data.0.status', 'simulated')->assertJsonPath('data.0.sent_at', null);
    }
}
