<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\OutboxApproval;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Clients\TeamLeaderService;
use App\Services\Messaging\OutboxService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class TeamLeaderTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function draft(string $subject = 'Update'): OutboxMessage
    {
        return app(OutboxService::class)->draft($this->account->refresh(), null, ['to' => 'kim@acorn.example', 'subject' => $subject, 'body' => 'Hello Kim', 'source' => 'manual'])->refresh();
    }

    private function memberUrl(string $path = ''): string
    {
        return $this->url("users/{$this->people['team_leader']->id}$path");
    }

    public function test_a_client_can_start_without_a_team_leader_and_nobody_is_chosen_for_it(): void
    {
        $id = $this->as('admin')->postJson($this->url('clients'), ['name' => 'Northwind'])->assertCreated()->assertJsonPath('data.team_leader_id', null)->assertJsonPath('data.team_leader_problem', 'No Team Leader is assigned.')->json('data.id');
        $this->client($this->space, 'archived-one', ['status' => 'archived']);
        $rows = $this->getJson($this->url('clients?team_leader=missing&status=active'))->assertOk()->json('data');
        $this->assertSame([$id], array_column($rows, 'id'));
        $this->assertSame(1, app(TeamLeaderService::class)->missingCount($this->space));
        $waiting = $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload')['pageData']['waiting'];
        $this->assertContains(['label' => 'Active clients without a Team Leader', 'count' => 1, 'path' => 'clients?team_leader=missing'], $waiting);
        $this->as('team_leader')->getJson($this->url('clients?team_leader=missing'))->assertForbidden();

        $this->as('admin')->patchJson($this->url("clients/$id"), ['team_leader_id' => $this->people['team_leader']->id])->assertOk()->assertJsonPath('data.team_leader_problem', null);
        $this->assertTrue($this->people['team_leader']->canAccessClient($id, $this->space->id));
        $this->assertSame(0, app(TeamLeaderService::class)->missingCount($this->space));
    }

    public function test_only_an_active_team_leader_of_this_workspace_can_be_chosen(): void
    {
        $away = $this->member($this->other, UserRole::TeamLeader);
        $inactive = $this->member($this->space, UserRole::TeamLeader);
        $inactive->forceFill(['is_active' => false])->save();
        $left = $this->member($this->space, UserRole::TeamLeader);
        $left->memberships()->update(['is_active' => false]);
        foreach ([$away, $inactive, $left, $this->people['admin'], $this->people['writer'], $this->people['owner']] as $person) {
            $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => $person->id])->assertUnprocessable()->assertJsonValidationErrors('team_leader_id');
        }
        $this->as('team_leader')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => null])->assertForbidden();
        $this->assertSame($this->people['team_leader']->id, $this->account->refresh()->team_leader_id);
    }

    public static function losses(): array
    {
        return [
            'membership deactivated' => ['member', fn ($t) => $t->as('admin')->postJson($t->memberUrl('/deactivate'))->assertOk(), 'no longer an active member'],
            'removed from the workspace' => ['member', fn ($t) => $t->as('admin')->deleteJson($t->memberUrl('/membership'))->assertSuccessful(), 'no longer an active member'],
            'role changed' => ['member', fn ($t) => $t->as('admin')->patchJson($t->memberUrl(), ['role' => 'writer'])->assertOk(), 'no longer a Team Leader'],
            'client access removed' => ['member', fn ($t) => $t->as('admin')->patchJson($t->memberUrl(), ['client_ids' => []])->assertOk(), 'can no longer open this client'],
            'account deactivated' => ['member', fn ($t) => $t->as('owner')->postJson("/admin/api/users/{$t->people['team_leader']->id}/deactivate")->assertOk(), 'is inactive'],
            'taken off the client' => ['client', fn ($t) => $t->as('admin')->patchJson($t->url("clients/{$t->account->id}"), ['team_leader_id' => null])->assertOk(), 'No Team Leader is assigned'],
        ];
    }

    #[DataProvider('losses')]
    public function test_when_the_team_leader_is_lost_emails_are_held_and_nobody_can_get_around_it(string $kind, \Closure $lose, string $reason): void
    {
        $approved = $this->draft('Approved');
        $waiting = $this->draft('Waiting');
        $this->as('team_leader')->postJson($this->url("outbox/$approved->id/approve"))->assertOk();
        UserNotification::query()->delete();
        $lose->bindTo($this, self::class)($this);

        foreach ([$approved, $waiting, $later = $this->draft('Later')] as $email) {
            $this->assertSame(['held', OutboxService::NO_LEADER], [$email->refresh()->status->value, $email->held_reason]);
        }
        $approval = OutboxApproval::query()->sole();
        $this->assertNotNull($approval->revoked_at);
        $this->assertSame($this->people['team_leader']->id, $approval->approved_by);
        foreach (['admin', 'owner'] as $role) {
            $this->assertTrue(UserNotification::query()->where('user_id', $this->people[$role]->id)->where('event', 'client.no_team_leader')->where('text', 'like', "%$reason%")->exists(), $role);
            foreach ([$approved, $waiting, $later] as $email) {
                $this->as($role)->postJson($this->url("outbox/$email->id/approve"))->assertForbidden();
                $this->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable()->assertSee($reason);
            }
            $this->getJson($this->url('outbox'))->assertOk()->assertJsonPath('data.0.team_leader', null)->assertSee($reason);
        }
        $this->assertDatabaseHas('activity_log', ['action' => 'client.without_team_leader', 'workspace_id' => $this->space->id]);
        // The service without a person, as a job would call it, and the database underneath it.
        try {
            app(OutboxService::class)->send($approved);
            $this->fail('Sent without a Team Leader.');
        } catch (ValidationException) {
        }
        $approval->update(['revoked_at' => null]);
        try {
            DB::transaction(fn () => DB::table('outbox_messages')->where('id', $approved->id)->update(['status' => 'sent']));
            $this->fail('The database allowed it.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('responsible team leader', $exception->getMessage());
        }
    }

    public function test_work_does_not_go_to_the_client_without_a_team_leader(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit', 'revision' => 1]);
        $score = ['categories' => ['structure' => 17, 'grammar' => 17, 'eeat' => 17, 'uniqueness' => 17, 'brief' => 17]];
        $this->as('admin')->postJson($this->url("delivery/articles/$piece->id/score"), $score)->assertForbidden();
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/score"), $score)->assertSuccessful();
        $this->people['team_leader']->memberships()->update(['is_active' => false]);
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson($this->url("delivery/articles/$piece->id/actions/send_to_client"))->assertUnprocessable()->assertJsonValidationErrors('team_leader');
        }
        $this->assertSame('tl_edit', $piece->refresh()->stage->value);
        $this->assertSame(0, OutboxMessage::query()->count());
        $this->people['team_leader']->memberships()->update(['is_active' => true]);
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson($this->url("delivery/articles/$piece->id/actions/send_to_client"))->assertForbidden();
        }
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/actions/send_to_client"))->assertSuccessful();
        $this->assertSame('client_review', $piece->refresh()->stage->value);
        $this->assertSame('waiting', OutboxMessage::query()->sole()->status->value);
    }

    public function test_a_new_team_leader_reads_everything_again(): void
    {
        $approved = $this->draft();
        $this->as('team_leader')->postJson($this->url("outbox/$approved->id/approve"))->assertOk();
        $next = $this->member($this->space, UserRole::TeamLeader, ['name' => 'QA Next']);
        $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => $next->id])->assertOk();
        $this->assertSame('waiting', $approved->refresh()->status->value);
        $this->assertSame('The Team Leader changed.', OutboxApproval::query()->sole()->revoked_reason);
        $this->as('team_leader')->postJson($this->url("outbox/$approved->id/approve"))->assertForbidden();
        $this->actingAs($next)->postJson($this->url("outbox/$approved->id/approve"))->assertOk();
        $this->as('admin')->postJson($this->url("outbox/$approved->id/send"))->assertOk()->assertJsonPath('data.delivery', 'simulated');
        $this->assertSame(2, OutboxApproval::query()->count());
    }

    public function test_emails_are_released_when_the_same_person_is_reactivated_or_chosen_again(): void
    {
        $email = $this->draft();
        $this->as('admin')->postJson($this->memberUrl('/deactivate'))->assertOk();
        $this->assertSame('held', $email->refresh()->status->value);
        $this->postJson($this->memberUrl('/activate'))->assertOk();
        $this->assertSame('waiting', $email->refresh()->status->value);
        $this->patchJson($this->memberUrl(), ['client_ids' => []])->assertOk();
        $this->assertSame('held', $email->refresh()->status->value);
        $this->patchJson($this->url("clients/{$this->account->id}"), ['team_leader_id' => $this->people['team_leader']->id])->assertOk()->assertJsonPath('data.team_leader_problem', null);
        $this->assertSame('waiting', $email->refresh()->status->value);
        // Holding an email by hand is a decision, so it is not undone.
        $this->postJson($this->url("outbox/$email->id/hold"), ['reason' => 'Wait for Kim'])->assertOk();
        $this->postJson($this->memberUrl('/deactivate'));
        $this->postJson($this->memberUrl('/activate'));
        $this->assertSame('Wait for Kim', $email->refresh()->held_reason);
    }

    public function test_deleting_the_account_holds_the_emails(): void
    {
        $email = $this->draft();
        $this->as('owner')->deleteJson("/admin/api/users/{$this->people['team_leader']->id}")->assertOk();
        $this->assertSame('held', $email->refresh()->status->value);
        $this->assertNull(Client::query()->find($this->account->id)->team_leader_id);
    }

    public function test_the_platform_dashboard_counts_active_clients_without_a_team_leader(): void
    {
        $count = function (): array {
            $data = $this->as('owner')->get('/admin/dashboard')->assertOk()->viewData('boughPayload')['pageData'];

            return [collect($data['stats'])->firstWhere('label', 'No Team Leader')['value'], collect($data['workspaces'])->firstWhere('id', $this->space->id)['without_leader_count']];
        };
        $before = $count();
        $this->account->update(['team_leader_id' => null]);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $count());
        $this->account->update(['status' => 'archived']);
        $this->assertSame($before, $count());
    }
}
