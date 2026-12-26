<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Users\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesWorkspaceFixtures;
use Tests\TestCase;

class MultiWorkspaceTest extends TestCase
{
    use CreatesWorkspaceFixtures, RefreshDatabase;

    public function test_backfill_preserves_accounts_grants_ownership_and_limits_legacy_tokens(): void
    {
        $a = $this->workspace();
        $client = $this->client($a);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $legacy = User::factory()->create(['role' => 'writer', 'is_active' => false]);
        $legacy->update(['workspace_id' => $a->id]);
        $this->grantClientAccess($legacy, $client);
        $task = $a->tasks()->create(['title' => 'Keep', 'assigned_to' => $legacy->id]);
        $legacy->tokens()->create(['name' => 'existing', 'token' => hash('sha256', 'example'), 'abilities' => ['*']]);
        $migration = require database_path('migrations/2026_12_24_000100_create_workspace_memberships.php');
        $migration->backfill();
        $this->assertFalse($legacy->refresh()->is_active);
        $this->assertFalse($legacy->belongsToWorkspace($a));
        $this->assertSame(UserRole::Writer, $legacy->membershipFor($a)->role);
        $this->assertSame($a->id, $legacy->tokens()->sole()->workspace_id);
        $this->assertSame($legacy->id, $task->refresh()->assigned_to);
        $this->assertSame($client->id, $legacy->clientAccess()->sole()->id);
        $this->assertTrue($admin->refresh()->isSuperAdmin());
        $this->assertEmpty($admin->memberships);
    }

    public function test_duplicate_membership_is_rejected_by_postgres(): void
    {
        $a = $this->workspace();
        $user = $this->member($a);
        $this->expectException(QueryException::class);
        $user->memberships()->create(['workspace_id' => $a->id, 'role' => 'writer']);
    }

    public function test_admin_edits_memberships_atomically_and_team_can_only_see_its_own_grants(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $ca = $this->client($a);
        $cb = $this->client($b);
        $owner = User::factory()->create(['role' => 'super_admin']);
        $manager = $this->member($a);
        $one = ['workspace_id' => $a->id, 'role' => 'admin', 'is_active' => true, 'client_ids' => [$ca->id]];
        $two = ['workspace_id' => $b->id, 'role' => 'team_leader', 'is_active' => true, 'client_ids' => [$cb->id]];
        $data = ['name' => 'Shared', 'email' => 'shared@example.org', 'memberships' => [$one, $two]];
        $id = $this->actingAs($owner)->postJson('/admin/api/users', $data)->assertCreated()->assertJsonCount(2, 'data.memberships')->json('data.id');
        $this->get("/admin/users/$id/edit")->assertOk();
        $user = User::findOrFail($id);
        $this->patchJson("/admin/api/users/$id", ['memberships' => [$one, $one]])->assertUnprocessable();
        $this->patchJson("/admin/api/users/$id", ['memberships' => [array_replace($one, ['role' => 'super_admin'])]])->assertUnprocessable();
        $this->patchJson("/admin/api/users/$id", ['memberships' => [array_replace($one, ['role' => 'va']), array_replace($two, ['client_ids' => [$ca->id]])]])->assertUnprocessable();
        $this->assertSame(UserRole::Admin, $user->roleInWorkspace($a));
        $this->patchJson("/admin/api/users/$id", ['memberships' => [$one, array_replace($two, ['role' => 'writer', 'is_active' => false])]])->assertOk();
        $this->assertNull($user->roleInWorkspace($b));
        $this->assertFalse(User::assignableToClient($cb)->whereKey($id)->exists());
        $this->assertDatabaseHas('activity_log', ['workspace_id' => $b->id, 'action' => 'workspace.member_deactivated', 'entity_id' => $id, 'user_id' => $owner->id]);
        $this->actingAs($manager)->getJson("/bough/api/users/$id")->assertOk()->assertJsonMissingPath('data.memberships')->assertJsonPath('data.client_ids', []);
        $this->patchJson("/bough/api/users/$id", ['memberships' => [$two]])->assertUnprocessable();
        $this->patchJson("/bough/api/users/$id", ['client_ids' => [$cb->id]])->assertUnprocessable();
        $this->deleteJson("/bough/api/users/$id/membership")->assertOk();
        $this->assertSame($cb->id, $user->clientAccess()->sole()->id);
        $this->assertSame(UserRole::Writer, $user->memberships()->sole()->role);
    }

    public function test_team_reuses_email_without_changing_global_account_or_other_workspace(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $user = $this->member($b, UserRole::Admin, ['is_active' => false]);
        $original = $user->refresh()->getRawOriginal();
        $data = ['email' => $user->email, 'role' => 'writer', 'name' => 'Override', 'password' => 'attacker-password', 'is_active' => true];
        $this->actingAs($this->member($a))->postJson('/bough/api/users', $data)->assertSuccessful()->assertJsonPath('data.id', $user->id);
        $this->postJson('/bough/api/users', $data)->assertUnprocessable();
        $this->assertSame($original, $user->refresh()->getRawOriginal());
        $this->assertSame(UserRole::Admin, $user->membershipFor($b)->role);
        $this->assertSame(UserRole::Writer, $user->membershipFor($a)->role);
        $this->patchJson("/bough/api/users/{$user->id}", ['password' => 'attacker-password'])->assertUnprocessable();
    }

    public function test_same_session_switches_roles_and_honours_only_safe_intended_destinations(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $user = $this->member($a);
        $user->workspaces()->attach($b, ['role' => 'team_leader']);
        $hidden = $this->client($b);
        $login = ['email' => $user->email, 'password' => 'password'];
        $this->post('/login', $login)->assertRedirect('/choose-workspace');
        $this->assertCount(2, $this->get('/choose-workspace')->assertOk()->viewData('boughPayload')['user']['memberships']);
        foreach (['bough' => true, 'other' => false] as $slug => $admin) {
            $payload = $this->get("/$slug/dashboard")->assertOk()->viewData('boughPayload');
            $this->assertSame($admin, $payload['abilities']['team.manage']);
            $this->assertTrue($payload['abilities']['tasks.create']);
        }
        $this->getJson('/bough/api/users')->assertOk();
        $this->getJson('/other/api/users')->assertForbidden();
        $this->getJson('/other/api/clients')->assertJsonCount(0, 'data');
        $this->getJson("/other/api/clients/{$hidden->id}")->assertForbidden();
        $this->getJson("/bough/api/clients/{$hidden->id}")->assertNotFound();
        $this->post('/logout');
        $this->withSession(['url.intended' => 'https://untrusted.invalid/bough/dashboard'])->post('/login', $login)->assertRedirect('/other/dashboard');
        $this->post('/logout');
        $this->withSession(['url.intended' => '/bough/clients'])->post('/login', $login)->assertRedirect('/bough/clients');
        $user->membershipFor($a)->update(['is_active' => false]);
        $this->get('/bough/dashboard')->assertForbidden();
        $this->get('/other/dashboard')->assertOk();
        $user->membershipFor($b)->delete();
        $this->post('/logout');
        $this->post('/login', $login)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_global_changes_to_the_only_admin_of_several_workspaces_are_allowed(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $owner = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($owner);
        foreach ([['is_active' => false], ['role' => 'super_admin'], ['memberships' => []], null] as $change) {
            $user = $this->member($a);
            $user->workspaces()->attach($b, ['role' => 'admin']);
            $url = "/admin/api/users/{$user->id}";
            ($change === null ? $this->deleteJson($url) : $this->patchJson($url, $change))->assertSuccessful();
            $this->assertFalse(User::activeIn($a)->whereKey($user->id)->exists() || User::activeIn($b)->whereKey($user->id)->exists());
        }
        $this->assertTrue($a->refresh()->is_active && $b->refresh()->is_active);
    }

    public function test_admin_changes_hold_workspace_lock_until_transaction_commit(): void
    {
        // Only the workspace needs to be visible to both connections.
        config(['database.connections.lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('lock_probe');
        $this->assertSame('boughdigital_testing', $probe->selectOne('select current_database() as db')->db);
        $id = $probe->table('workspaces')->insertGetId(['slug' => 'probe-'.uniqid(), 'name' => 'Lock test']);
        DB::beginTransaction();
        try {
            $workspace = Workspace::findOrFail($id);
            $first = $this->member($workspace);
            $second = $this->member($workspace);
            $owner = User::factory()->create(['role' => 'super_admin']);
            // FK key-share locks allow NO KEY UPDATE. FOR UPDATE must block it.
            $lock = fn () => $probe->selectOne('select id from workspaces where id=? for no key update nowait', [$id]);
            $this->assertSame($id, $lock()->id);
            app(UserService::class)->updateMember($workspace, $first, $owner, ['is_active' => false]);
            try {
                $lock();
                $this->fail('Workspace lock released before commit.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', $e->getCode());
            }
            $this->actingAs($owner)->postJson("/{$workspace->slug}/api/users/{$second->id}/deactivate")->assertOk();
        } finally {
            DB::rollBack();
            $probe->table('workspaces')->where('id', $id)->delete();
            DB::purge('lock_probe');
        }
    }

    public function test_command_promotion_of_the_only_admin_revokes_memberships(): void
    {
        $user = $this->member($this->workspace());
        app(UserService::class)->promoteFromConsole($user->email, 'Owner', 'new-password-example');
        $this->assertTrue($user->refresh()->isSuperAdmin());
        $this->assertEmpty($user->memberships);
        $this->assertTrue(Hash::check('new-password-example', $user->password));
    }

    public function test_bearer_token_stays_scoped_and_is_revoked_on_removal(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $user = $this->member($a, UserRole::Writer);
        $token = $user->createToken('existing')->plainTextToken;
        $user->workspaces()->attach($b, ['role' => 'admin']);
        $other = $user->createToken('other', ['mcp'], workspace: $b)->plainTextToken;
        $restricted = $user->createToken('restricted', ['unrelated'], workspace: $b)->plainTextToken;
        $call = function ($slug, $token) {
            Auth::forgetGuards();

            return $this->withToken($token)->postJson("/mcp/$slug", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        };
        $call('bough', $token)->assertOk();
        $call('other', $token)->assertForbidden();
        $call('other', $restricted)->assertForbidden();
        app(UserService::class)->updateMember($a, $user, $this->member($a), null);
        $call('bough', $token)->assertUnauthorized();
        $call('other', $other)->assertOk();
    }
}
