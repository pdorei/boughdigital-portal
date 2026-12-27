<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Task;
use App\Models\User;
use App\Services\Users\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesWorkspaceFixtures;
use Tests\TestCase;

class WorkspaceRoleTest extends TestCase
{
    use CreatesWorkspaceFixtures, RefreshDatabase;

    public function test_assignable_options_and_platform_and_team_apis_agree(): void
    {
        $workspace = $this->workspace();
        $owner = User::factory()->create(['role' => 'super_admin']);
        $admin = $this->member($workspace);
        $roles = ['admin', 'sales', 'team_leader', 'writer', 'va', 'client'];
        $options = $this->actingAs($owner)->get('/admin/users/create')->assertOk()->viewData('boughPayload')['options'];
        $this->assertSame(['super_admin', ...$roles], array_column($options['roles'], 'value'));
        $this->assertSame($roles, array_column($options['workspace_roles'], 'value'));
        $this->assertSame([], $options['pending_workspace_roles']);
        $this->assertFalse($owner->can('assignRole', [User::class, UserRole::SuperAdmin, $workspace]));
        $this->actingAs($admin);
        foreach ($roles as $role) {
            $this->assertTrue($admin->can('assignRole', [User::class, UserRole::from($role), $workspace]));
            $this->postJson('/bough/api/users', ['name' => 'Member', 'email' => "$role@example.test", 'role' => $role])
                ->assertCreated()->assertJsonPath('data.role', $role);
        }
        $this->assertFalse($admin->can('assignRole', [User::class, UserRole::Employee, $workspace]));
        $this->postJson('/bough/api/users', ['name' => 'Member', 'email' => 'new@example.test', 'role' => 'employee'])->assertUnprocessable();
        $this->postJson('/bough/api/users', ['name' => 'Member', 'email' => 'new@example.test', 'role' => 'super_admin'])->assertForbidden();
        $this->actingAs($owner);
        foreach (['super_admin', 'employee'] as $invalid) {
            $this->postJson('/admin/api/users', ['name' => 'Member', 'email' => 'new@example.test', 'memberships' => [
                ['workspace_id' => $workspace->id, 'role' => $invalid, 'is_active' => true],
            ]])->assertUnprocessable()->assertJsonValidationErrors('memberships.0.role');
        }
    }

    public function test_employee_access_and_grants_survive_an_unrelated_membership_edit_but_cannot_be_copied(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $client = $this->client($a);
        $user = $this->member($a, UserRole::Employee);
        $this->grantClientAccess($user, $client);
        $owner = User::factory()->create(['role' => 'super_admin']);
        $old = ['workspace_id' => $a->id, 'role' => 'employee', 'is_active' => true];
        $new = ['workspace_id' => $b->id, 'role' => 'sales', 'is_active' => true];
        $url = "/admin/api/users/{$user->id}";
        $this->actingAs($owner)->patchJson($url, ['workspace_id' => $b->id])->assertUnprocessable();
        $this->patchJson($url, ['memberships' => [$old, $new]])->assertOk()->assertJsonCount(2, 'data.memberships');
        $this->patchJson($url, ['memberships' => [$old, [...$new, 'role' => 'employee']]])->assertUnprocessable();
        $this->assertSame(UserRole::Employee, $user->roleInWorkspace($a));
        $this->assertSame(UserRole::Sales, $user->membershipFor($b)->role);
        $this->actingAs($user)->get('/')->assertRedirect('/choose-workspace');
        $this->getJson("/bough/api/clients/{$client->id}")->assertOk()->assertJsonPath('data.can.update', false);
        $this->getJson('/other/api/clients')->assertForbidden();
        $this->getJson('/bough/api/users')->assertForbidden();
    }

    public static function restrictedRoles(): array
    {
        return [['sales'], ['client']];
    }

    #[DataProvider('restrictedRoles')]
    public function test_grants_and_historical_assignments_cannot_expose_internal_data(string $role): void
    {
        $a = $this->workspace();
        $b = $this->workspace('other');
        $user = $this->member($a);
        $user->workspaces()->attach($b, ['role' => $role]);
        $client = $this->client($b);
        $private = $this->client($b, 'private');
        $this->grantClientAccess($user, $client);
        $task = $b->tasks()->create(['title' => 'Internal costs', 'assigned_to' => $user->id, 'created_by' => $user->id, 'client_id' => $client->id]);
        $document = $b->documents()->create(['client_id' => $client->id, 'title' => 'Unapproved report', 'document_type' => 'Report', 'folder' => 'reports', 'provider' => 'upload']);
        $this->assertSame($role, $user->membershipFor($b)->role->value);
        $this->assertFalse($user->can('view', $client));
        $this->assertFalse($user->can('view', $private));
        $this->assertFalse($user->can('view', $document));
        $this->assertFalse($user->can('changeStatus', $task));
        foreach ([Task::class, ClientDocument::class, Client::class] as $model) {
            $this->assertFalse($model::visibleTo($user, $b)->exists());
        }
        $this->assertFalse(User::assignableToClient($client)->whereKey($user->id)->exists());
        $this->assertFalse(User::activeIn($b)->whereKey($user->id)->exists());
        $payload = $this->actingAs($user)->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertTrue($payload['abilities']['team.manage']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], collect($payload['user']['memberships'])->pluck('id')->all());
        if ($role === 'sales') {
            $payload = $this->get('/other/dashboard')->assertOk()->viewData('boughPayload');
            $this->assertSame('sales', $payload['page']);
            $this->assertSame([], $payload['pageData']);
            $this->getJson('/other/api/clients')->assertForbidden();
            $this->getJson("/other/api/clients/{$client->id}")->assertForbidden();
        }
        $this->get('/admin/dashboard')->assertForbidden();
        foreach (['settings', 'team', 'reports', 'activity', 'api/users', 'api/tasks', 'api/documents',
            "api/documents/{$document->id}/download",
            "api/clients/{$client->id}/integrations", "api/activity?client_id={$client->id}"] as $path) {
            $this->getJson("/other/$path")->assertForbidden();
        }
        $this->patchJson("/other/api/users/{$user->id}", ['role' => 'admin'])->assertForbidden();
        $this->getJson("/bough/api/clients/{$client->id}")->assertNotFound();
        $this->getJson('/bough/api/users')->assertOk();
    }

    #[DataProvider('restrictedRoles')]
    public function test_previous_bearer_and_login_fail_closed_after_role_change(string $role): void
    {
        $workspace = $this->workspace();
        $admin = $this->member($workspace);
        $user = $this->member($workspace, UserRole::Writer);
        $token = $user->createToken('existing')->plainTextToken;
        $this->grantClientAccess($user, $this->client($workspace));
        app(UserService::class)->updateMember($workspace, $user, $admin, ['role' => $role]);
        $response = $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $response->assertRedirect('/bough/dashboard');
        $this->getJson('/bough/api/tasks')->assertForbidden();
        $this->post('/logout');
        Auth::forgetGuards();
        $this->withToken($token)->postJson('/mcp/bough', ['jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1, 'params' => ['name' => 'list_clients', 'arguments' => []]])->assertForbidden();
    }

    public function test_client_directory_exposes_only_granted_names_and_websites_on_pages_and_api(): void
    {
        $workspace = $this->workspace();
        $other = $this->workspace('elsewhere');
        $user = $this->member($workspace, UserRole::Client);
        $client = $this->client($workspace, 'shared', ['website_url' => 'https://example.org/info?token=private', 'metadata' => ['notes' => 'Internal notes']]);
        $hidden = $this->client($workspace, 'internal');
        $foreign = $this->client($other, 'elsewhere');
        $this->actingAs($user)->getJson('/bough/api/clients')->assertExactJson(['data' => []]);
        $this->grantClientAccess($user, $client);
        $this->grantClientAccess($user, $foreign);
        $expected = ['name' => 'Shared', 'website_url' => 'https://example.org/info'];
        $this->getJson('/bough/api/clients?status=archived')->assertExactJson(['data' => [$expected]]);
        $this->getJson("/bough/api/clients/{$client->id}")->assertExactJson(['data' => $expected]);
        // The dashboard is the client portal now; the directory stays under /clients.
        $home = $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertSame('client-home', $home['page']);
        $this->assertSame([], $home['pageData']);
        $this->assertNotContains('workspace.clients.view', array_keys($home['abilities']));
        foreach (['/bough/clients', '/bough/clients/shared'] as $path) {
            $payload = $this->get($path)->assertOk()->viewData('boughPayload');
            $this->assertSame('client-directory', $payload['page']);
            $this->assertSame(['clients' => [$expected]], $payload['pageData']);
            $this->assertSame(['clients.directory' => true], $payload['abilities']);
        }
        $this->getJson("/bough/api/clients/{$hidden->id}")->assertNotFound();
        $this->getJson("/bough/api/clients/{$foreign->id}")->assertNotFound();
        $this->get('/bough/clients/internal')->assertNotFound();
        $this->get('/elsewhere/dashboard')->assertForbidden();
        $this->patchJson("/bough/api/clients/{$client->id}", ['name' => 'Changed'])->assertForbidden();
        $this->deleteJson("/bough/api/clients/{$client->id}")->assertForbidden();
        $this->getJson("/bough/api/clients/{$client->id}/articles")->assertForbidden();
        $this->get('/bough/clients/shared/edit')->assertForbidden();
        $this->assertSame('Shared', $client->refresh()->name);
        $user->clientAccess()->detach($client->id);
        $this->getJson("/bough/api/clients/{$client->id}")->assertNotFound();
        $user->membershipFor($workspace)->update(['is_active' => false]);
        $this->getJson('/bough/api/clients')->assertForbidden();
    }

    public function test_workspace_role_constraint_rejects_platform_role(): void
    {
        $workspace = $this->workspace();
        $user = User::factory()->create();
        $this->expectException(QueryException::class);
        $user->workspaces()->attach($workspace, ['role' => 'super_admin']);
    }
}
