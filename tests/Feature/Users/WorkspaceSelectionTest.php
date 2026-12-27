<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Authorization\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesWorkspaceFixtures;
use Tests\TestCase;

/** Any active membership is selectable. Being selectable never grants a feature. */
class WorkspaceSelectionTest extends TestCase
{
    use CreatesWorkspaceFixtures, RefreshDatabase;

    public static function roles(): array
    {
        return array_combine($roles = ['admin', 'sales', 'team_leader', 'writer', 'va', 'client'], array_map(fn ($r) => [$r], $roles));
    }

    /** No workspace here has an Admin, except when the role under test is Admin. */
    #[DataProvider('roles')]
    public function test_a_single_membership_can_sign_in_and_open_its_workspace(string $role): void
    {
        $workspace = $this->workspace();
        $user = $this->member($workspace, UserRole::from($role));
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/bough/dashboard');
        $payload = $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertSame([[$workspace->id, UserRole::from($role)->label()]], collect($payload['user']['memberships'])->map(fn ($m) => [$m['id'], $m['role']])->all());
        $this->assertSame($role, $payload['user']['role']);
        $this->assertSame($workspace->id, $user->refresh()->last_workspace_id);
    }

    #[DataProvider('roles')]
    public function test_a_role_with_no_permissions_can_still_select_its_workspace(string $role): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $user = $this->member($workspace, UserRole::from($role));
        DB::table('role_permissions')->where('role', $role)->delete();
        $this->actingAs($user)->get('/')->assertRedirect('/bough/dashboard');
        $payload = $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertCount(1, $payload['user']['memberships']);
        $this->assertFalse($payload['abilities']['workspace.clients.view']);
        foreach (['clients', "clients/$client->id", 'tasks', 'documents'] as $path) {
            $this->getJson("/bough/api/$path")->assertNoAccess();
        }
        $this->getJson('/admin/upwork/jobs')->assertNoAccess();
    }

    public function test_all_roles_are_listed_and_each_workspace_resolves_its_own_role(): void
    {
        $user = User::factory()->create(['workspace_id' => null]);
        $expected = [];
        foreach (array_keys(self::roles()) as $role) {
            $user->workspaces()->attach($this->workspace("w-$role"), ['role' => $role]);
            $expected["w-$role"] = UserRole::from($role)->label();
        }
        $user->workspaces()->attach($this->workspace('off-membership'), ['role' => 'admin', 'is_active' => false]);
        $inactive = $this->workspace('off-workspace');
        $inactive->update(['is_active' => false]);
        $user->workspaces()->attach($inactive, ['role' => 'admin']);
        $this->workspace('stranger');

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/choose-workspace');
        $listed = fn (string $path) => collect($this->get($path)->assertOk()->viewData('boughPayload')['user']['memberships'])->pluck('role', 'slug')->all();
        ksort($expected);
        $this->assertSame($expected, $listed('/choose-workspace'));
        foreach (array_keys(self::roles()) as $role) {
            $payload = $this->get("/w-$role/dashboard")->assertOk()->viewData('boughPayload');
            $this->assertSame($role, $payload['user']['role']);
            $this->assertCount(6, $payload['user']['memberships']);
            if ($role !== 'client') {
                foreach (array_keys(PermissionRegistry::all()) as $key) {
                    $this->assertSame($user->hasPermission($key, $payload['workspace']['id']), $payload['abilities'][$key]);
                }
            }
            $this->getJson("/w-$role/api/users")->assertStatus($role === 'admin' ? 200 : 403);
        }
        $this->get('/off-membership/dashboard')->assertForbidden();
        $this->get('/off-workspace/dashboard')->assertNotFound();
        $this->get('/stranger/dashboard')->assertForbidden();
        $user->update(['is_active' => false]);
        Auth::forgetGuards();
        $this->getJson('/w-admin/dashboard')->assertUnauthorized();
    }

    public function test_a_sales_member_opens_only_sales_pages(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $user = $this->member($workspace, UserRole::Sales);
        $this->grantClientAccess($user, $client);
        $payload = $this->actingAs($user)->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertSame('sales', $payload['page']);
        $this->assertSame([], $payload['pageData']);
        $this->assertNotEmpty(array_filter($payload['abilities']));
        foreach (array_keys(array_filter($payload['abilities'])) as $ability) {
            $this->assertMatchesRegularExpression('/^(sales|inbox\.messages|people\.(training|policies|updates))\./', $ability);
        }
        foreach (['clients', "clients/$client->slug", 'tasks', 'documents', 'activity', 'team', 'settings', 'reports', 'accounting', 'writers', 'action-plans', 'uploads', 'content-plan', 'api/portal/overview', 'api/delivery/plan', 'api/money/invoices', 'api/people/writers', 'api/outbox', 'api/clients', "api/clients/$client->id"] as $path) {
            $this->get("/bough/$path")->assertForbidden();
        }
        $this->postJson('/bough/api/clients', ['name' => 'No'])->assertForbidden();
        $this->get('/bough/profile')->assertOk();
        // Without its permissions the role still opens the workspace, with nothing in it.
        DB::table('role_permissions')->where('role', 'sales')->delete();
        $payload = $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload');
        $this->assertSame('workspace-landing', $payload['page']);
        $this->assertArrayNotHasKey('pageData', $payload);
        // A blocked intended page falls back to the workspace instead of an error.
        $this->post('/logout');
        $this->withSession(['url.intended' => '/bough/tasks'])->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/bough/dashboard');
        $token = $user->tokens()->create(['name' => 't', 'token' => hash('sha256', 'plain'), 'abilities' => ['*']]);
        $token->forceFill(['workspace_id' => $workspace->id])->save();
        Auth::forgetGuards();
        $this->withToken("$token->id|plain")->postJson('/mcp/bough', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertForbidden();
    }

    public function test_super_admin_can_assign_any_role_in_any_workspace_without_an_admin(): void
    {
        $owner = User::factory()->create(['role' => UserRole::SuperAdmin, 'workspace_id' => null]);
        $rows = [];
        foreach (array_keys(self::roles()) as $role) {
            $rows[] = ['workspace_id' => $this->workspace("w-$role")->id, 'role' => $role, 'is_active' => true];
        }
        $form = $this->actingAs($owner)->get('/admin/users/create')->assertOk()->viewData('boughPayload')['pageData'];
        $this->assertEqualsCanonicalizing(array_column($rows, 'workspace_id'), array_column($form['form_workspaces'], 'id'));
        $id = $this->postJson('/admin/api/users', ['name' => 'All', 'email' => 'all@example.org', 'memberships' => $rows])->assertCreated()->json('data.id');
        $this->assertSame(6, User::findOrFail($id)->activeWorkspaces()->count());
        $this->patchJson("/admin/api/users/$id", ['memberships' => [$rows[0], [...$rows[0], 'role' => 'writer']]])->assertUnprocessable();
    }
}
