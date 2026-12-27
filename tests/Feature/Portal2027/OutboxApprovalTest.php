<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\OutboxApproval;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Messaging\OutboxService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class OutboxApprovalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function draft(array $data = []): OutboxMessage
    {
        return app(OutboxService::class)->draft($this->account, $this->people['admin'], ['to' => 'kim@acorn.example', 'subject' => 'Update', 'body' => 'Hello Kim', 'source' => 'manual', ...$data])->refresh();
    }

    public function test_an_email_leaves_only_after_the_responsible_team_leader_approves_it(): void
    {
        Mail::fake();
        config(['portal.outbound_mail' => 'mail']);
        $id = $this->draft()->id;
        foreach (['admin', 'owner', 'team_leader'] as $role) {
            $this->as($role)->postJson($this->url("outbox/$id/send"))->assertUnprocessable();
        }
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson($this->url("outbox/$id/approve"))->assertForbidden();
        }
        $second = $this->member($this->space, UserRole::TeamLeader);
        $this->grantClientAccess($second, $this->account);
        $this->actingAs($second)->postJson($this->url("outbox/$id/approve"))->assertForbidden();
        foreach (['sales', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->postJson($this->url("outbox/$id/approve"))->assertForbidden();
            $this->as($role)->getJson($this->url('outbox'))->assertForbidden();
        }
        $this->assertSame(0, OutboxApproval::query()->count());

        $this->as('team_leader')->postJson($this->url("outbox/$id/approve"))->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approval.by', $this->people['team_leader']->name);
        $this->as('admin')->postJson($this->url("outbox/$id/send"))->assertOk()->assertJsonPath('data.status', 'sent');
        $this->postJson($this->url("outbox/$id/send"))->assertUnprocessable();
        $this->assertSame(1, OutboxMessage::query()->where('status', 'sent')->count());
    }

    public function test_a_team_leaders_own_email_still_needs_their_explicit_approval(): void
    {
        $id = $this->as('team_leader')->postJson($this->url('outbox'), ['client_id' => $this->account->id, 'to' => 'kim@acorn.example', 'subject' => 'Hi', 'body' => 'Text'])->assertCreated()->assertJsonPath('data.status', 'waiting')->json('data.id');
        $this->postJson($this->url("outbox/$id/send"))->assertUnprocessable();
        $this->postJson($this->url("outbox/$id/approve"))->assertOk();
        $this->postJson($this->url("outbox/$id/send"))->assertOk()->assertJsonPath('data.delivery', 'simulated');
    }

    public function test_changing_an_approved_email_cancels_the_approval(): void
    {
        $email = $this->draft();
        foreach ([['body' => 'New text'], ['subject' => 'New'], ['to' => 'someone@else.example']] as $change) {
            $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk();
            $this->patchJson($this->url("outbox/$email->id"), $change)->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.approval', null);
            $this->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
        }
        // Even a change made behind the service's back is caught when sending.
        $this->postJson($this->url("outbox/$email->id/approve"))->assertOk();
        DB::table('outbox_messages')->where('id', $email->id)->update(['body' => 'Tampered']);
        $this->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
    }

    public function test_an_approval_ends_when_the_client_changes_team_leader_or_the_leader_leaves(): void
    {
        $email = $this->draft();
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk();
        $next = $this->member($this->space, UserRole::TeamLeader);
        $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => $next->id])->assertOk();
        $this->assertTrue($next->canAccessClient($this->account->id, $this->space->id), 'the new team leader gets access');
        $this->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
        $this->actingAs($next)->postJson($this->url("outbox/$email->id/approve"))->assertOk();
        $next->membershipFor($this->space)->update(['is_active' => false]);
        $this->expectException(ValidationException::class);
        app(OutboxService::class)->send($email->refresh());
    }

    public function test_without_a_team_leader_the_email_is_held_and_reported(): void
    {
        $this->account->update(['team_leader_id' => null]);
        $email = $this->draft();
        $this->assertSame('held', $email->status->value);
        $this->assertStringContainsString('no team leader', $email->held_reason);
        $this->assertTrue(UserNotification::query()->where('event', 'outbox.waiting')->where('user_id', $this->people['admin']->id)->exists());
        $this->as('owner')->postJson($this->url("outbox/$email->id/approve"))->assertForbidden();
        $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => $this->people['team_leader']->id])->assertOk();
        $this->assertSame('waiting', $email->refresh()->status->value);
    }

    public function test_the_database_refuses_to_mark_an_unapproved_email_as_sent(): void
    {
        $email = $this->draft();
        $this->expectException(QueryException::class);
        DB::table('outbox_messages')->where('id', $email->id)->update(['status' => 'sent']);
    }

    public function test_a_client_reply_becomes_a_draft_and_automatic_emails_are_drafted_once(): void
    {
        Mail::fake();
        $id = $this->as('team_leader')->postJson($this->url('inbox'), ['channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'When is the next article due?'])->assertCreated()->json('data.id');
        $this->getJson($this->url("inbox/$id"))->assertOk()->assertJsonPath('data.client.id', $this->account->id)->assertJsonPath('data.assignee.id', $this->people['team_leader']->id);
        $this->postJson($this->url("inbox/$id/reply"), ['body' => 'On Friday.'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame('waiting', OutboxMessage::query()->sole()->status->value);
        $this->postJson($this->url("inbox/$id/reply"), ['body' => 'Again'])->assertUnprocessable();
        Mail::assertNothingOutgoing();
        foreach ([1, 2] as $ignored) {
            app(OutboxService::class)->draft($this->account, null, ['to' => 'a@b.example', 'subject' => 's', 'body' => 'b', 'source' => 'x', 'source_key' => 'same']);
        }
        $this->assertSame(1, OutboxMessage::query()->where('source_key', 'same')->count());
    }

    public function test_attachments_and_clients_of_another_workspace_are_refused(): void
    {
        $document = $this->other->documents()->create(['client_id' => $this->foreign->id, 'title' => 'Secret', 'document_type' => 'Report', 'folder' => 'reports', 'provider' => 'upload']);
        $this->as('team_leader')->postJson($this->url('outbox'), ['client_id' => $this->account->id, 'to' => 'a@b.example', 'subject' => 's', 'body' => 'b', 'document_ids' => [$document->id]])->assertUnprocessable();
        $this->postJson($this->url('outbox'), ['client_id' => $this->foreign->id, 'to' => 'a@b.example', 'subject' => 's', 'body' => 'b'])->assertNotFound();
    }
}
