<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesWorkspaceFixtures;
use Tests\TestCase;

/** A workspace Admin is optional and reaches every client in that workspace through the role alone. */
class WorkspaceAdminAccessTest extends TestCase
{
    use CreatesWorkspaceFixtures, RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => UserRole::SuperAdmin, 'workspace_id' => null]);
    }

    private function row(Workspace $workspace, string $role, array $extra = []): array
    {
        return ['workspace_id' => $workspace->id, 'role' => $role, 'is_active' => true, ...$extra];
    }

    private function grants(User $user): array
    {
        return DB::table('user_client_access')->where('user_id', $user->id)->orderBy('client_id')->pluck('client_id')->all();
    }

    public function test_the_last_admin_can_take_any_role_or_leave_and_the_workspace_stays_manageable(): void
    {
        $workspace = $this->workspace();
        $owner = $this->owner();
        $this->actingAs($owner);

        foreach (['writer', 'sales', 'team_leader', 'va', 'client'] as $role) {
            $admin = $this->member($workspace);
            $this->patchJson("/admin/api/users/$admin->id", ['memberships' => [$this->row($workspace, $role)]])->assertOk();
            $this->assertSame($role, $admin->membershipFor($workspace)->role->value);
        }

        $admin = $this->member($workspace);
        $this->patchJson("/admin/api/users/$admin->id", ['memberships' => [$this->row($workspace, 'admin', ['is_active' => false])]])->assertOk();
        $this->assertFalse($admin->membershipFor($workspace)->is_active);
        $this->patchJson("/admin/api/users/$admin->id", ['memberships' => []])->assertOk();
        $this->assertNull($admin->membershipFor($workspace));

        // Nobody is promoted, nothing is deactivated, and the Super Admin still manages everything.
        $this->assertSame(0, $workspace->memberships()->where('role', 'admin')->count());
        $this->assertTrue($workspace->refresh()->is_active);
        $this->get('/bough/dashboard')->assertOk();
        $this->postJson('/bough/api/clients', ['name' => 'Created by owner'])->assertCreated();
        $this->postJson('/bough/api/users', ['name' => 'New', 'email' => 'new@example.org', 'role' => 'writer'])->assertCreated();
        $this->patchJson("/admin/api/workspaces/$workspace->id", ['name' => 'Renamed'])->assertOk();
    }

    public function test_admin_reaches_existing_and_new_clients_without_grants_in_every_module(): void
    {
        $workspace = $this->workspace();
        $other = $this->workspace('other');
        $foreign = $this->client($other, 'foreign');
        $first = $this->client($workspace, 'first');
        $admin = $this->member($workspace);
        $second = $this->client($workspace, 'second');
        $this->actingAs($admin);

        $this->getJson('/bough/api/clients')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/bough/api/clients?search=second')->assertJsonCount(1, 'data');
        $article = null;
        foreach ([$first, $second] as $client) {
            $workspace->tasks()->create(['title' => "Task $client->slug", 'client_id' => $client->id]);
            $api = "/bough/api/clients/$client->id";
            $article = $client->articles()->create(['workspace_id' => $workspace->id, 'title' => 'Draft']);
            foreach ([$api, "$api/articles", "$api/articles/$article->id", "/bough/api/activity?client_id=$client->id"] as $path) {
                $this->getJson($path)->assertOk();
            }
            $this->patchJson($api, ['name' => "Edited $client->slug"])->assertOk();
            $this->patchJson("$api/articles/$article->id", ['title' => 'Edited'])->assertOk();
            $this->get("/bough/clients/$client->slug")->assertOk();
            $this->assertTrue(User::assignableToClient($client)->whereKey($admin->id)->exists());
        }
        $this->getJson('/bough/api/tasks')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/bough/api/documents')->assertOk();
        $this->get('/bough/reports')->assertRedirect('/bough/performance');
        $this->get('/bough/performance')->assertOk();
        $this->assertSame(2, $this->get('/bough/dashboard')->viewData('boughPayload')['pageData']['stats']['clients']);
        $this->assertCount(2, $this->get('/bough/tasks')->viewData('boughPayload')['pageData']['form_options']['clients']);

        $this->getJson("/bough/api/clients/$foreign->id")->assertNotFound();
        $this->getJson("/other/api/clients/$foreign->id")->assertForbidden();
        $this->assertFalse($admin->canAccessClient($foreign->id, $workspace->id) || $admin->canAccessClient($foreign->id, $other->id));
        $this->assertSame([], $this->grants($admin));
        foreach (['/admin/upwork/jobs', '/admin/api/upwork/jobs', '/admin/api/upwork/proposals', '/admin/api/settings/upwork', '/admin/upwork/oauth/connect'] as $path) {
            $this->getJson($path)->assertForbidden();
        }
    }

    public function test_client_scope_does_not_replace_action_permissions(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $this->actingAs($this->member($workspace));
        $url = "/bough/api/clients/$client->id";
        $this->patchJson($url, ['name' => 'Allowed'])->assertOk()->assertJsonPath('data.can.update', true);

        DB::table('role_permissions')->where(['role' => 'admin', 'permission' => 'workspace.clients.update'])->delete();
        $this->patchJson($url, ['name' => 'Blocked'])->assertForbidden();
        $this->getJson($url)->assertOk()->assertJsonPath('data.can.update', false);
        $this->assertSame('Allowed', $client->refresh()->name);
    }

    public function test_mcp_uses_the_same_client_scope(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $this->client($workspace, 'second');
        $admin = $this->member($workspace);
        $writer = $this->member($workspace, UserRole::Writer);
        $call = function (User $user, string $tool, array $arguments = []) use ($workspace) {
            Auth::forgetGuards();
            $token = $user->createToken('t', ['mcp'], workspace: $workspace)->plainTextToken;

            return $this->withToken($token)->postJson('/mcp/bough', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
        };
        $clients = fn ($response) => json_decode($response->json('result.content.0.text'), true)['clients'];
        $this->assertCount(2, $clients($call($admin, 'list_clients')->assertOk()));
        $this->assertFalse((bool) $call($admin, 'get_client', ['client_id' => $client->id])->json('result.isError'));
        $this->assertCount(0, $clients($call($writer, 'list_clients')->assertOk()));
        $denied = $call($writer, 'get_client', ['client_id' => $client->id]);
        $this->assertTrue($denied->status() === 403 || $denied->json('result.isError') === true || $denied->json('error') !== null);
    }

    public function test_role_changes_switch_client_scope_without_touching_stored_grants(): void
    {
        $workspace = $this->workspace();
        $granted = $this->client($workspace, 'granted');
        $open = $this->client($workspace, 'open');
        $user = $this->member($workspace, UserRole::Writer);
        $this->grantClientAccess($user, $granted);
        $owner = $this->owner();
        $save = fn (string $role, array $extra = []) => $this->actingAs($owner)
            ->patchJson("/admin/api/users/$user->id", ['memberships' => [$this->row($workspace, $role, $extra)]])->assertOk();
        $visible = fn () => Client::query()->visibleTo($user->fresh(), $workspace)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$granted->id], $visible());
        // Submitted grants are ignored for an Admin, whether they add or clear.
        foreach ([[], ['client_ids' => []], ['client_ids' => [$granted->id, $open->id]]] as $extra) {
            $save('admin', $extra);
            $this->assertSame([$granted->id, $open->id], $visible());
            $this->assertSame([$granted->id], $this->grants($user));
        }
        $save('writer');
        $this->assertSame([$granted->id], $visible());
        $this->actingAs($user->fresh())->getJson("/bough/api/clients/$open->id")->assertNoAccess();

        $save('admin');
        $save('sales');
        $this->assertSame([], $visible());
        $this->assertFalse($user->fresh()->canAccessClient($open->id, $workspace->id));
        $this->assertSame([$granted->id], $this->grants($user));

        // Without stored grants an Admin changed to Writer has no clients.
        $plain = $this->member($workspace);
        $this->actingAs($owner)->patchJson("/admin/api/users/$plain->id", ['memberships' => [$this->row($workspace, 'writer')]])->assertOk();
        $this->actingAs($plain->fresh())->getJson('/bough/api/clients')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame([], $this->grants($plain));
    }

    public function test_scope_follows_the_role_of_the_requested_workspace_and_active_status(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $this->client($a, 'a-one');
        $this->client($a, 'a-two');
        $shared = $this->client($b, 'b-shared');
        $hidden = $this->client($b, 'b-hidden');
        $id = $this->actingAs($this->owner())->postJson('/admin/api/users', ['name' => 'Both', 'email' => 'both@example.org', 'memberships' => [
            $this->row($a, 'admin'), $this->row($b, 'writer', ['client_ids' => [$shared->id]]),
        ]])->assertCreated()->json('data.id');
        $user = User::findOrFail($id);
        $this->assertSame([$shared->id], $this->grants($user));

        // The new account has its own password hash, so start a fresh session.
        $this->flushSession();
        $this->actingAs($user)->getJson('/bough/api/clients')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/other/api/clients')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shared->id);
        $this->getJson("/other/api/clients/$hidden->id")->assertNoAccess();

        $user->membershipFor($a)->update(['is_active' => false]);
        $this->getJson('/bough/api/clients')->assertNoAccess();
        $user->membershipFor($a)->update(['is_active' => true]);
        $a->update(['is_active' => false]);
        $this->getJson('/bough/api/clients')->assertNotFound();
        $a->update(['is_active' => true]);
        $this->getJson('/bough/api/clients')->assertOk();
        $user->update(['is_active' => false]);
        $this->assertFalse($user->fresh()->canAccessClient($shared->id, $b->id));
        $this->getJson('/bough/api/clients')->assertStatus(401);
    }
}
