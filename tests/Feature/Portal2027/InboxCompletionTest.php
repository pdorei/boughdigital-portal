<?php

namespace Tests\Feature\Portal2027;

use App\Enums\InboxCategory;
use App\Enums\UserRole;
use App\Jobs\Messaging\TriageMessage;
use App\Models\InboxMessage;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Billing owner, the filter by person, approving and sending in one step, and what waits at the top of the inbox. */
class InboxCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Queue::fake([TriageMessage::class]);
    }

    private function message(array $attributes = []): InboxMessage
    {
        return InboxMessage::query()->create(['workspace_id' => $this->space->id, 'channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'Where is my invoice?', 'client_id' => $this->account->id, 'received_at' => now(), ...$attributes])->refresh();
    }

    private function email(array $attributes = []): OutboxMessage
    {
        return app(OutboxService::class)->draft($this->account, $this->people['team_leader'], ['to' => 'kim@acorn.example', 'subject' => 'Your article', 'body' => 'It is ready.', 'source' => 'manual', ...$attributes])->refresh();
    }

    public function test_billing_goes_to_the_chosen_owner_while_that_person_may_do_it(): void
    {
        $url = $this->url('message-settings');
        $owner = $this->people['owner'];
        $settings = ['billing_owner_id' => $owner->id, 'google_review_url' => 'https://g.page/r/abc/review'];
        foreach (['team_leader', 'writer', 'sales', 'client'] as $role) {
            $this->as($role)->getJson($url)->assertForbidden();
            $this->putJson($url, $settings)->assertForbidden();
        }
        $this->as('admin')->putJson($url, [...$settings, 'billing_owner_id' => $this->people['writer']->id])->assertUnprocessable()->assertJsonValidationErrors('billing_owner_id');
        $elsewhere = $this->member($this->other);
        $this->putJson($url, [...$settings, 'billing_owner_id' => $elsewhere->id])->assertUnprocessable();
        foreach (['http://g.page/r/x', 'https://evil.example/google.com', 'https://google.com.evil.example/r'] as $address) {
            $this->putJson($url, [...$settings, 'google_review_url' => $address])->assertUnprocessable()->assertJsonValidationErrors('google_review_url');
        }
        $this->space->update(['settings' => ['timezone' => 'Australia/Perth']]);
        $this->putJson($url, $settings)->assertOk()->assertJsonPath('data.billing_owner_id', $owner->id);
        $this->assertSame('Australia/Perth', $this->space->refresh()->settings['timezone'], 'Other settings stay.');

        $message = $this->message();
        app(InboxService::class)->confirm($message, $this->people['admin'], InboxCategory::Billing);
        $this->assertSame([$owner->id, "Billing goes to $owner->name"], [$message->refresh()->assigned_to, $message->routing_note]);
        $this->assertTrue(UserNotification::query()->where('user_id', $owner->id)->where('event', 'inbox.assigned')->exists());

        $owner->forceFill(['is_active' => false])->save();
        $second = $this->message();
        app(InboxService::class)->confirm($second, $this->people['admin'], InboxCategory::Billing);
        $this->assertSame([$this->people['admin']->id, 'Billing goes to an Admin'], [$second->refresh()->assigned_to, $second->routing_note]);
    }

    public function test_a_message_can_go_to_a_super_admin_and_never_to_someone_outside_its_scope(): void
    {
        $message = $this->message(['assigned_to' => $this->people['team_leader']->id]);
        $names = array_column($this->as('team_leader')->getJson($this->url("inbox/$message->id"))->assertOk()->json('data.assignees'), 'value');
        $this->assertContains($this->people['owner']->id, $names);
        foreach (['writer', 'sales', 'client'] as $role) {
            $this->assertNotContains($this->people[$role]->id, $names, $role);
        }
        $this->postJson($this->url("inbox/$message->id/reassign"), ['assigned_to' => $this->member($this->other)->id])->assertUnprocessable();
        $this->postJson($this->url("inbox/$message->id/reassign"), ['assigned_to' => $this->people['owner']->id])->assertOk();
        $this->assertSame($this->people['owner']->id, $message->refresh()->assigned_to);
    }

    public function test_only_those_who_see_everything_filter_by_person(): void
    {
        $leader = $this->people['team_leader'];
        $this->message(['assigned_to' => $leader->id]);
        $this->message(['assigned_to' => $leader->id, 'status' => 'closed']);
        $this->message(['assigned_to' => $this->people['admin']->id]);
        InboxMessage::query()->create(['workspace_id' => $this->other->id, 'channel' => 'email', 'from_name' => 'X', 'body' => 'x', 'received_at' => now(), 'assigned_to' => $this->people['owner']->id]);

        $rows = collect($this->as('admin')->getJson($this->url('inbox-owners'))->assertOk()->json('data'))->pluck('open', 'value')->all();
        ksort($rows);
        $expected = [$leader->id => 1, $this->people['admin']->id => 1];
        ksort($expected);
        $this->assertSame($expected, $rows);
        $this->getJson($this->url("inbox?assigned_to=$leader->id"))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.from_address', 'kim@acorn.example');
        $this->as('team_leader')->getJson($this->url('inbox-owners'))->assertOk()->assertExactJson(['data' => []]);
        $this->getJson($this->url("inbox?assigned_to={$this->people['admin']->id}"))->assertOk()->assertJsonCount(0, 'data');
        $this->as('writer')->getJson($this->url('inbox-owners'))->assertForbidden();
    }

    public function test_approve_and_send_is_one_step_for_the_exact_text_and_the_right_person_only(): void
    {
        $email = $this->email();
        $url = $this->url("outbox/$email->id/approve");
        $seen = $this->as('team_leader')->getJson($this->url('outbox'))->assertJsonPath('data.0.can.approve_send', true)->json('data.0.content_hash');
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson($url, ['send' => true, 'content_hash' => $seen])->assertForbidden();
        }
        $this->as('writer')->postJson($url, ['send' => true, 'content_hash' => $seen])->assertForbidden();
        $this->as('team_leader')->postJson($url, ['send' => true])->assertUnprocessable()->assertJsonValidationErrors('content_hash');

        // Somebody edits the text while the Team Leader still reads the old one.
        $this->as('admin')->patchJson($this->url("outbox/$email->id"), ['body' => 'Another text.'])->assertOk();
        $this->as('team_leader')->postJson($url, ['send' => true, 'content_hash' => $seen])->assertUnprocessable();
        $this->assertSame(['waiting', 0], [$email->refresh()->status->value, $email->approvals()->count()]);

        $now = $this->getJson($this->url('outbox'))->json('data.0.content_hash');
        $this->postJson($url, ['send' => true, 'content_hash' => $now])->assertOk()->assertJsonPath('data.status', 'simulated')->assertJsonPath('data.sent_at', null);
        $this->assertSame([$this->people['team_leader']->id, $now], [$email->approvals()->sole()->approved_by, $email->approvals()->sole()->content_hash]);
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array']);
        $this->postJson($url, ['send' => true, 'content_hash' => $now])->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson($url, ['send' => true, 'content_hash' => $now])->assertUnprocessable();
    }

    public function test_an_email_that_cannot_leave_is_not_approved_either(): void
    {
        $document = $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'Plan', 'folder' => 'other', 'document_type' => 'Attachment', 'provider' => 'upload', 'storage_disk' => 'local', 'storage_path' => 'x/plan.pdf', 'original_name' => 'plan.pdf']);
        $email = $this->email(['document_ids' => [$document->id]]);
        $seen = app(OutboxService::class)->hash($email);
        $document->delete();
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"), ['send' => true, 'content_hash' => $seen])->assertUnprocessable()->assertJsonValidationErrors('document_ids');
        $this->assertSame(['waiting', 0], [$email->refresh()->status->value, $email->approvals()->count()]);
    }

    public function test_an_attachment_can_be_removed_and_that_cancels_the_approval(): void
    {
        $documents = array_map(fn ($name) => $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => $name, 'folder' => 'other', 'document_type' => 'Attachment', 'provider' => 'upload', 'storage_disk' => 'local', 'storage_path' => "x/$name", 'original_name' => $name])->id, ['wrong.pdf', 'right.pdf']);
        $email = $this->email(['document_ids' => $documents]);
        $url = $this->url("outbox/$email->id");
        $this->as('team_leader')->postJson("$url/approve")->assertOk();
        $this->patchJson($url, ['document_ids' => [$documents[1]]])->assertOk()->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.approval', null);
        $this->patchJson($url, ['subject' => 'Your article', 'no_documents' => true])->assertOk()->assertJsonCount(0, 'data.attachments');
        $this->assertSame([], $email->refresh()->document_ids);
        $this->as('writer')->patchJson($url, ['no_documents' => true])->assertForbidden();
    }

    public function test_the_top_of_the_inbox_shows_what_waits_for_this_person(): void
    {
        $this->email();
        $this->email()->update(['status' => 'held', 'held_reason' => 'Later']);
        $second = $this->member($this->space, UserRole::TeamLeader);
        $theirs = $this->client($this->space, 'birch', ['team_leader_id' => $second->id]);
        $this->grantClientAccess($second, $theirs);
        $this->grantClientAccess($this->people['team_leader'], $theirs);
        app(OutboxService::class)->draft($theirs, $second, ['to' => 'a@birch.example', 'subject' => 'Theirs', 'body' => 'Hi', 'source' => 'manual']);

        $this->as('team_leader')->getJson($this->url('outbox?to_approve=1'))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subject', 'Your article');
        $this->as('admin')->getJson($this->url('outbox?to_approve=1'))->assertOk()->assertJsonPath('meta.total', 2);
        $this->as('client')->getJson($this->url('outbox?to_approve=1'))->assertForbidden();
    }
}
