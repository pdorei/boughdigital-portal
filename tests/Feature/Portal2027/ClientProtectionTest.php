<?php

namespace Tests\Feature\Portal2027;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\Article;
use App\Models\ClientDocument;
use App\Models\ClientRelease;
use App\Models\EmailSuppression;
use App\Models\OutboxMessage;
use App\Models\OutreachSend;
use App\Models\PlatformIntegration;
use App\Models\Survey;
use App\Models\Task;
use App\Models\UserNotification;
use App\Services\Connectors\GmailService;
use App\Services\Messaging\OutboundMail;
use App\Services\Messaging\OutboxService;
use App\Services\Sales\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Every way something can reach a client or a prospect, and what they may never see. */
class ClientProtectionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const SCORE = ['categories' => ['structure' => 18, 'grammar' => 18, 'eeat' => 17, 'uniqueness' => 18, 'brief' => 19]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        // Inside the sending hours, whenever the tests run.
        $this->travelTo(today('Australia/Sydney')->setTime(10, 0));
        Http::preventStrayRequests();
    }

    /** Email that is sent for real, but into memory. */
    private function live(?string $address = '1 Test Street, Sydney'): void
    {
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array', 'portal.sender.address' => $address]);
        Cache::forget('portal.sender');
    }

    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage())->all();
    }

    public function test_no_admin_speaks_to_a_client_or_for_one(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit', 'revision' => 1]);
        $url = $this->url("delivery/articles/$piece->id");
        $review = $this->piece(['title' => 'In review', 'stage' => 'client_review', 'revision' => 1]);
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson("$url/score", self::SCORE)->assertForbidden();
            $this->postJson("$url/actions/send_to_client")->assertForbidden();
            foreach (['client_approve', 'client_changes'] as $action) {
                $this->postJson($this->url("delivery/articles/$review->id/actions/$action"), ['note' => 'They called'])->assertForbidden();
            }
            $actions = $this->getJson($url)->assertOk()->json('data');
            $this->assertNotContains('send_to_client', $actions['actions']);
            $this->assertStringContainsString('Team Leader', $actions['leader_note']);
            $this->postJson($this->url("clients/{$this->account->id}/articles/$piece->id/scores"), ['score_type' => 'human', 'overall_score' => 90])->assertUnprocessable();
        }
        // A score someone else managed to store is not the Team Leader's.
        $piece->scores()->create(['workspace_id' => $this->space->id, 'score_type' => 'human', 'overall_score' => 95, 'scored_by_user_id' => $this->people['admin']->id, 'article_revision' => 1]);
        $this->as('team_leader')->postJson("$url/actions/send_to_client")->assertUnprocessable()->assertJsonValidationErrors('score');
        $this->assertSame(['tl_edit', 'client_review'], Article::query()->orderBy('id')->get()->map(fn ($row) => $row->stage->value)->all());
        $this->assertSame(0, OutboxMessage::query()->count());
    }

    public function test_a_survey_waits_for_the_team_leader(): void
    {
        $url = $this->url("reporting/clients/{$this->account->id}/survey");
        $this->as('admin')->postJson($url)->assertSuccessful()->assertJsonPath('data.status', 'waiting');
        $this->postJson($url)->assertSuccessful();
        $release = ClientRelease::query()->sole();
        $this->assertSame(0, Survey::query()->count());
        $this->assertFalse(UserNotification::query()->where('user_id', $this->people['client']->id)->exists());
        $this->assertSame(0, OutboxMessage::query()->count());
        $this->as('client')->getJson($this->url('portal/survey'))->assertOk()->assertJsonPath('data.open', false);

        foreach (['admin' => 403, 'owner' => 403, 'writer' => 404, 'va' => 404, 'sales' => 404, 'client' => 403] as $role => $status) {
            $answer = $this->as($role)->postJson($this->url("releases/$release->id/decision"), ['approve' => true]);
            $this->assertContains($answer->status(), [403, 404], $role);
        }
        $this->as('team_leader')->getJson($this->url('releases'))->assertOk()->assertJsonPath('data.0.can.decide', true);
        $this->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertOk()->assertJsonPath('data.status', 'released');
        $this->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertUnprocessable();
        $this->assertSame(1, Survey::query()->count());
        $this->assertSame('waiting', OutboxMessage::query()->sole()->status->value, 'the email still needs its own approval');
        $this->as('client')->getJson($this->url('portal/survey'))->assertJsonPath('data.open', true);
        $this->as('admin')->postJson($url)->assertUnprocessable();
    }

    public function test_without_a_team_leader_a_request_is_held_and_explained(): void
    {
        $this->account->update(['team_leader_id' => null]);
        $this->as('admin')->postJson($this->url("reporting/clients/{$this->account->id}/survey"))->assertSuccessful()->assertJsonPath('data.status', 'waiting');
        $this->getJson($this->url('releases'))->assertOk()->assertJsonPath('data.0.problem', 'No Team Leader is assigned.')->assertJsonPath('data.0.can.decide', false);
        $this->postJson($this->url('releases/'.ClientRelease::query()->sole()->id.'/decision'), ['approve' => true])->assertUnprocessable()->assertJsonValidationErrors('team_leader');
        $this->assertTrue(UserNotification::query()->where('event', 'release.waiting')->where('user_id', $this->people['admin']->id)->exists());
    }

    public function test_documents_and_tasks_are_shown_only_by_the_team_leader(): void
    {
        $document = $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'Report', 'document_type' => 'link', 'folder' => 'seo', 'provider' => 'external_link', 'external_url' => 'https://example.test/a']);
        $url = $this->url("clients/{$this->account->id}/profile/documents/$document->id");
        $this->as('owner')->patchJson($url, ['visible_to_client' => true])->assertOk()->assertJsonPath('data.release_waiting', true);
        $this->as('admin')->postJson($this->url('tasks'), ['title' => 'Photo shoot', 'client_id' => $this->account->id, 'visible_to_client' => true])->assertSuccessful()->assertJsonPath('data.visible_to_client', false);
        $this->assertSame(2, ClientRelease::query()->where('status', 'waiting')->count());
        foreach (ClientRelease::query()->pluck('id') as $id) {
            $this->as('team_leader')->postJson($this->url("releases/$id/decision"), ['approve' => true])->assertOk();
        }
        $this->assertTrue($document->refresh()->visible_to_client);
        $task = Task::query()->sole();
        $this->assertTrue($task->visible_to_client);

        // Dates and progress follow by themselves; another name or address is something new to show.
        $this->as('admin')->patchJson($this->url("tasks/$task->id"), ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.visible_to_client', true);
        $this->patchJson($this->url("tasks/$task->id"), ['title' => 'Something else'])->assertOk()->assertJsonPath('data.visible_to_client', false);
        $this->patchJson($this->url("documents/$document->id"), ['title' => 'Report', 'external_url' => 'https://example.test/other'])->assertOk();
        $this->assertFalse($document->refresh()->visible_to_client);
        $this->assertSame(2, ClientRelease::query()->where('status', 'waiting')->count());

        $declined = ClientRelease::query()->where('status', 'waiting')->where('type', 'task')->sole();
        $this->as('team_leader')->postJson($this->url("releases/$declined->id/decision"), ['approve' => false, 'note' => 'Not yet'])->assertOk();
        $this->assertFalse($task->refresh()->visible_to_client);
        // Hiding needs nobody, and takes back what was asked.
        $this->as('admin')->patchJson($url, ['visible_to_client' => false])->assertOk();
        $this->assertSame(0, ClientRelease::query()->where('status', 'waiting')->count());
    }

    public function test_an_approved_email_never_leaves_without_its_file(): void
    {
        $this->live();
        $document = $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'Plan', 'document_type' => 'General', 'folder' => 'seo', 'provider' => 'upload', 'storage_disk' => 'local', 'storage_path' => 'x/plan.pdf']);
        $email = app(OutboxService::class)->draft($this->account, $this->people['admin'], ['to' => 'kim@acorn.example', 'subject' => 'Plan', 'body' => 'Attached', 'source' => 'manual', 'document_ids' => [$document->id]]);
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk();
        $this->as('admin')->deleteJson($this->url("documents/$document->id"))->assertUnprocessable();
        ClientDocument::query()->whereKey($document->id)->delete();
        $this->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable()->assertJsonValidationErrors('document_ids');
        $this->assertSame('approved', $email->refresh()->status->value);
        $this->assertSame([], $this->sent());
    }

    public function test_every_email_to_a_lead_says_who_and_how_to_stop(): void
    {
        $this->live();
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hello there'])->assertSuccessful();
        [$message] = $this->sent();
        $this->assertStringContainsString('1 Test Street, Sydney', $message->getTextBody());
        $this->assertMatchesRegularExpression('~Unsubscribe: (\S+)~', $message->getTextBody());
        $this->assertTrue($message->getHeaders()->has('List-Unsubscribe'));
        $this->assertSame('sent', $lead->refresh()->status->value);
        $this->assertSame(1, OutreachSend::query()->where('status', 'sent')->count(), 'a first email counts for the daily limit');

        preg_match('~Unsubscribe: (\S+)~', $message->getTextBody(), $match);
        parse_str(parse_url($match[1], PHP_URL_QUERY), $query);
        $this->assertTrue(app(OutreachService::class)->unsubscribe($query['token']));
        $this->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertCount(1, $this->sent());
    }

    public function test_the_daily_limit_and_the_postal_address_hold_for_one_off_email_too(): void
    {
        $this->live(null);
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hello'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->as('admin')->putJson('/admin/api/portal-sender', ['name' => 'Bough', 'address' => 'x'])->assertForbidden();
        $this->as('owner')->putJson('/admin/api/portal-sender', ['name' => 'Bough Digital', 'address' => 'PO Box 1, Testville'])->assertOk()->assertJsonPath('data.address', 'PO Box 1, Testville');
        $this->space->update(['settings' => [...$this->space->settings ?? [], 'sales' => ['review' => false, 'weekends' => true, 'warmup' => ['enabled' => true, 'start' => 1, 'days' => 90, 'since' => now()->toDateString()]]]]);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hello'])->assertSuccessful();
        $next = $this->lead(['company' => 'Second', 'website' => 'https://second.example', 'email' => 'hi@second.example']);
        $this->postJson($this->url("sales/leads/$next->id/reply"), ['body' => 'Hello'])->assertUnprocessable();
        // Someone who wrote to us gets an answer whatever the limit is.
        $next->messages()->create(['workspace_id' => $this->space->id, 'direction' => 'in', 'channel' => 'email', 'body' => 'Tell me more', 'delivery' => 'received']);
        $this->postJson($this->url("sales/leads/$next->id/reply"), ['body' => 'Hello'])->assertSuccessful();
        $this->assertStringContainsString('PO Box 1, Testville', $this->sent()[1]->getTextBody());
    }

    public function test_sales_email_does_not_reach_the_people_of_a_client(): void
    {
        $this->account->contacts()->create(['name' => 'Lee', 'email' => 'lee@gmail.com']);
        $this->account->update(['website_url' => 'https://www.acorn-law.example']);
        foreach (['colleague@acorn.example', 'office@acorn-law.example', 'lee@gmail.com', $this->people['client']->email] as $i => $email) {
            $lead = $this->lead(['company' => "Lead $i", 'website' => "https://lead$i.example", 'email' => $email]);
            $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertUnprocessable();
            $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Hi'])->assertUnprocessable();
        }
        $other = $this->lead(['company' => 'Free', 'website' => 'https://free.example', 'email' => 'someone@gmail.com']);
        $this->postJson($this->url("sales/leads/$other->id/reply"), ['body' => 'Hi'])->assertSuccessful();
    }

    public function test_a_former_client_who_unsubscribed_is_left_alone(): void
    {
        $this->live();
        EmailSuppression::query()->create(['workspace_id' => $this->space->id, 'email' => 'kim@acorn.example', 'reason' => 'unsubscribed']);
        foreach (['follow_up' => 422, 'manual' => 200] as $source => $status) {
            $email = app(OutboxService::class)->draft($this->account, $this->people['admin'], ['to' => 'kim@acorn.example', 'subject' => 'Hi', 'body' => 'Hi', 'source' => $source]);
            $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk();
            $this->postJson($this->url("outbox/$email->id/send"))->assertStatus($status);
        }
    }

    public function test_an_address_that_bounced_is_not_written_to_again(): void
    {
        $lead = $this->lead();
        OutreachSend::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'step' => 1, 'subject' => 'Hi', 'body' => 'Hi', 'status' => 'sent', 'sent_at' => now()]);
        $waiting = OutreachSend::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'step' => 2, 'subject' => 'Hi', 'body' => 'Hi', 'status' => 'queued']);
        PlatformIntegration::query()->create(['provider' => Provider::Google, 'status' => 'connected', 'connected_at' => now()->subDay(), 'credentials' => ['client_secret' => 'x', 'access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp()], 'settings' => ['client_id' => 'a', 'workspace_id' => $this->space->id, 'account_name' => 'sales@agency.example', 'scope' => 'https://www.googleapis.com/auth/gmail.readonly']]);
        $report = fn (string $id, string $to, string $status) => ['id' => $id, 'threadId' => $id, 'payload' => ['mimeType' => 'multipart/report', 'headers' => [['name' => 'From', 'value' => 'Mail <mailer-daemon@googlemail.com>'], ['name' => 'Auto-Submitted', 'value' => 'auto-replied']],
            'parts' => [['mimeType' => 'message/delivery-status', 'body' => ['data' => base64_encode("Final-Recipient: rfc822; $to\nAction: failed\nStatus: $status")]]]]];
        $mails = ['b1' => $report('b1', 'hello@harbour.example', '5.1.1'), 'b2' => $report('b2', 'later@harbour.example', '4.2.2'), 'b3' => $report('b3', 'never-written@other.example', '5.1.1')];
        Http::fake(['gmail.googleapis.com/gmail/v1/users/me/messages?*' => Http::response(['messages' => array_map(fn ($id) => ['id' => $id], array_keys($mails))]), 'gmail.googleapis.com/gmail/v1/users/me/messages/*' => fn ($request) => Http::response($mails[explode('?', basename($request->url()))[0]])]);

        $this->assertSame(0, app(GmailService::class)->poll($this->space));
        $this->assertSame(['hello@harbour.example' => 'bounced'], EmailSuppression::query()->pluck('reason', 'email')->all());
        $this->assertSame('cancelled', $waiting->refresh()->status);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertUnprocessable();
    }

    public function test_contact_details_stay_with_the_people_who_run_the_account(): void
    {
        foreach ([[IntegrationProvider::WhatsApp, '+61400111222'], [IntegrationProvider::Xero, 'Acorn Legal Pty'], [IntegrationProvider::GoogleAnalytics, '123456']] as [$provider, $reference]) {
            $this->account->integrations()->create(['provider' => $provider, 'auth_type' => 'reference', 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['reference' => $reference]]);
        }
        $see = fn (string $role) => $this->as($role)->getJson($this->url("clients/{$this->account->id}/integrations"))->assertOk()->content();
        foreach (['writer', 'va'] as $role) {
            $text = $see($role);
            $this->assertStringNotContainsString('61400111222', $text);
            $this->assertStringNotContainsString('Acorn Legal Pty', $text);
            $this->assertStringContainsString('123456', $text);
            foreach (["/bough/clients/{$this->account->slug}", '/bough/tasks', '/bough/documents', '/bough/dashboard'] as $page) {
                $html = $this->get($page)->assertOk()->content();
                foreach (['kim@acorn.example', '61400111222', 'QA Admin', 'QA Sales'] as $secret) {
                    $this->assertStringNotContainsString($secret, $html, "$role $page");
                }
            }
        }
        $this->assertStringContainsString('61400111222', $see('team_leader'));
        $this->assertStringNotContainsString('Acorn Legal Pty', $see('team_leader'));
        $this->assertStringContainsString('Acorn Legal Pty', $see('admin'));
    }

    public function test_changing_the_email_address_needs_the_password(): void
    {
        $user = $this->people['writer'];
        $before = $user->email;
        $this->as('writer')->post('/bough/profile', ['name' => 'New name', 'email' => $before])->assertSessionHasNoErrors();
        $this->post('/bough/profile', ['name' => 'New name', 'email' => 'other@example.test'])->assertSessionHasErrors('current_password');
        $this->post('/bough/profile', ['name' => 'New name', 'email' => 'other@example.test', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertSame($before, $user->refresh()->email);
        $this->post('/bough/profile', ['name' => 'New name', 'email' => 'other@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('other@example.test', $user->refresh()->email);
        $this->assertFalse(OutboundMail::isLive());
    }
}
