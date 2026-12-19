<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Users\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Super Admin is a platform role: no workspace, only given or removed from
 * /admin, never visible to or editable by a workspace.
 */
class SuperAdminRoleTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::query()->create(['name' => 'Bough Digital', 'slug' => 'bough']);
        $this->superAdmin = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin, 'name' => 'Platform Owner']);
    }

    private function member(UserRole $role = UserRole::Employee, array $attributes = []): User
    {
        return User::factory()->create(['workspace_id' => $this->workspace->id, 'role' => $role, ...$attributes]);
    }

    // --- Create ----------------------------------------------------------------------

    public function test_a_new_super_admin_has_no_workspace_even_if_one_was_sent(): void
    {
        $this->actingAs($this->superAdmin)->postJson('/admin/api/users', [
            'name' => 'Second Owner', 'email' => 'second@example.com', 'role' => 'super_admin',
            'workspace_id' => $this->workspace->id, 'client_ids' => [1, 2],
        ])->assertCreated()
            ->assertJsonPath('data.workspace_id', null)
            ->assertJsonPath('data.is_platform_user', true)
            ->assertJsonPath('data.workspace_label', 'Platform');

        $this->assertNull(User::query()->where('email', 'second@example.com')->value('workspace_id'));
        $this->assertSame(1, Workspace::query()->count(), 'No "Platform" workspace row is created.');
    }

    public function test_other_roles_need_an_existing_workspace(): void
    {
        $this->actingAs($this->superAdmin);

        $this->postJson('/admin/api/users', ['name' => 'No Workspace', 'email' => 'nows@example.com', 'role' => 'employee'])
            ->assertUnprocessable()->assertJsonValidationErrors(['workspace_id' => 'Choose a workspace for this role.']);
        $this->postJson('/admin/api/users', ['name' => 'Null Workspace', 'email' => 'nullws@example.com', 'role' => 'employee', 'workspace_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['workspace_id']);
        $this->postJson('/admin/api/users', ['name' => 'Bad Workspace', 'email' => 'badws@example.com', 'role' => 'employee', 'workspace_id' => 99999])
            ->assertUnprocessable()->assertJsonValidationErrors(['workspace_id']);

        $this->postJson('/admin/api/users', ['name' => 'Good', 'email' => 'good@example.com', 'role' => 'employee', 'workspace_id' => $this->workspace->id])
            ->assertCreated()->assertJsonPath('data.workspace_id', $this->workspace->id)->assertJsonPath('data.is_platform_user', false);
    }

    // --- Only /admin can give or remove the role ---------------------------------------

    public function test_a_workspace_admin_cannot_create_or_promote_a_super_admin(): void
    {
        $admin = $this->member(UserRole::Admin);
        $employee = $this->member();
        $this->actingAs($admin);

        $this->postJson('/bough/api/users', ['name' => 'Bad', 'email' => 'bad@example.com', 'role' => 'super_admin'])->assertForbidden();
        $this->patchJson("/bough/api/users/{$employee->id}", ['role' => 'super_admin'])->assertForbidden();
        $this->postJson('/admin/api/users', ['name' => 'Bad', 'email' => 'bad@example.com', 'role' => 'super_admin'])->assertForbidden();
        $this->patchJson("/admin/api/users/{$employee->id}", ['role' => 'super_admin'])->assertForbidden();

        $this->assertSame(UserRole::Employee, $employee->refresh()->role);
        $this->assertDatabaseMissing('users', ['email' => 'bad@example.com']);
    }

    public function test_the_workspace_team_api_never_grants_super_admin_even_to_a_super_admin(): void
    {
        $employee = $this->member();
        $this->actingAs($this->superAdmin);

        $this->postJson('/bough/api/users', ['name' => 'Sneaky', 'email' => 'sneaky@example.com', 'role' => 'super_admin'])->assertForbidden();
        $this->patchJson("/bough/api/users/{$employee->id}", ['role' => 'super_admin'])->assertForbidden();
        $this->assertSame(UserRole::Employee, $employee->refresh()->role);
    }

    public function test_a_workspace_admin_gets_403_or_404_for_every_action_on_a_super_admin(): void
    {
        $this->actingAs($this->member(UserRole::Admin));
        $id = $this->superAdmin->id;

        foreach ([
            ['getJson', "/bough/api/users/{$id}"],
            ['patchJson', "/bough/api/users/{$id}", ['name' => 'Hijacked', 'password' => 'new-password-123']],
            ['postJson', "/bough/api/users/{$id}/activate"],
            ['postJson', "/bough/api/users/{$id}/deactivate"],
            ['deleteJson', "/bough/api/users/{$id}/membership"],
            ['get', "/bough/team/{$id}"],
            ['get', "/bough/team/{$id}/edit"],
            ['getJson', "/admin/api/users/{$id}"],
            ['patchJson', "/admin/api/users/{$id}", ['role' => 'employee', 'workspace_id' => $this->workspace->id]],
            ['postJson', "/admin/api/users/{$id}/deactivate"],
            ['deleteJson', "/admin/api/users/{$id}"],
        ] as $call) {
            [$method, $uri, $data] = [...$call, []];
            $status = (str_starts_with($method, 'get') ? $this->{$method}($uri) : $this->{$method}($uri, $data))->status();
            $this->assertContains($status, [403, 404], "{$method} {$uri} returned {$status}");
        }

        $this->superAdmin->refresh();
        $this->assertSame('Platform Owner', $this->superAdmin->name);
        $this->assertSame(UserRole::SuperAdmin, $this->superAdmin->role);
        $this->assertTrue($this->superAdmin->is_active);
        $this->assertNull($this->superAdmin->workspace_id);
    }

    // --- Promote and demote ----------------------------------------------------------

    public function test_promoting_to_super_admin_clears_the_workspace_and_client_access(): void
    {
        $this->member(UserRole::Admin);
        $employee = $this->member();
        $client = Client::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Client A', 'slug' => 'client-a']);
        $employee->clientAccess()->attach($client->id, ['workspace_id' => $this->workspace->id]);
        $employee->createToken('mcp');

        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$employee->id}", [
            'role' => 'super_admin', 'workspace_id' => $this->workspace->id, 'client_ids' => [$client->id],
        ])->assertOk()->assertJsonPath('data.workspace_id', null)->assertJsonPath('data.workspace_label', 'Platform');

        $employee->refresh();
        $this->assertSame(UserRole::SuperAdmin, $employee->role);
        $this->assertNull($employee->workspace_id);
        $this->assertSame(0, DB::table('user_client_access')->where('user_id', $employee->id)->count());
        $this->assertSame(0, $employee->tokens()->count());
        $this->assertDatabaseHas('activity_log', ['action' => 'workspace.member_role_changed', 'workspace_id' => $this->workspace->id, 'entity_id' => $employee->id]);
        $details = DB::table('activity_log')->where('action', 'workspace.member_role_changed')->where('entity_id', $employee->id)->value('details');
        $this->assertEqualsCanonicalizing(['name' => $employee->name, 'from' => 'employee', 'to' => 'super_admin', 'from_workspace' => 'Bough Digital', 'to_workspace' => 'Platform', 'api_tokens_revoked' => 1], json_decode($details, true));
    }

    public function test_promoting_the_last_active_admin_of_a_workspace_is_blocked(): void
    {
        $admin = $this->member(UserRole::Admin);

        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$admin->id}", ['role' => 'super_admin'])
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'A workspace must keep at least one active admin.']);

        $this->assertSame($this->workspace->id, $admin->refresh()->workspace_id);
        $this->assertSame(UserRole::Admin, $admin->role);
    }

    public function test_demoting_a_super_admin_needs_a_workspace_in_the_same_request(): void
    {
        $other = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);
        $this->actingAs($this->superAdmin);

        $this->patchJson("/admin/api/users/{$other->id}", ['role' => 'employee'])
            ->assertUnprocessable()->assertJsonValidationErrors(['workspace_id' => 'Choose a workspace for this role.']);
        $this->assertSame(UserRole::SuperAdmin, $other->refresh()->role);

        $this->patchJson("/admin/api/users/{$other->id}", ['role' => 'employee', 'workspace_id' => $this->workspace->id])
            ->assertOk()->assertJsonPath('data.workspace_id', $this->workspace->id)->assertJsonPath('data.is_platform_user', false);
        $this->assertDatabaseHas('activity_log', ['action' => 'workspace.member_role_changed', 'entity_id' => $other->id]);
    }

    public function test_the_last_active_super_admin_keeps_the_role(): void
    {
        $other = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);
        $this->superAdmin->update(['is_active' => false]);
        // Acting as the inactive owner is not possible through the portal, so
        // check the shared service rule directly as MCP or other callers would hit it.
        $service = app(UserService::class);

        try {
            $service->update($other, $this->superAdmin, ['role' => 'employee', 'workspace_id' => $this->workspace->id]);
            $this->fail('The last active Super Admin was demoted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('last active Super Admin', $exception->errors()['user'][0]);
        }

        try {
            $service->setActive($other, $this->superAdmin, false);
            $this->fail('The last active Super Admin was deactivated.');
        } catch (ValidationException) {
        }

        $this->assertSame(UserRole::SuperAdmin, $other->refresh()->role);
        $this->assertTrue($other->is_active);

        // With a second active Super Admin it is allowed.
        $this->superAdmin->update(['is_active' => true]);
        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$other->id}", ['role' => 'employee', 'workspace_id' => $this->workspace->id])->assertOk();
    }

    // --- API tokens follow the membership ----------------------------------------------

    private function loggedDetails(string $action, int $userId): array
    {
        return json_decode((string) DB::table('activity_log')->where('action', $action)->where('entity_id', $userId)->latest('id')->value('details'), true);
    }

    public function test_demoting_a_super_admin_revokes_their_api_tokens(): void
    {
        $other = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);
        $other->createToken('one');
        $other->createToken('two');

        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$other->id}", ['role' => 'employee', 'workspace_id' => $this->workspace->id])->assertOk();

        $this->assertSame(0, $other->tokens()->count());
        $details = $this->loggedDetails('workspace.member_role_changed', $other->id);
        $this->assertSame(2, $details['api_tokens_revoked']);
        $this->assertSame('Platform', $details['from_workspace']);
        $this->assertSame('Bough Digital', $details['to_workspace']);
    }

    public function test_moving_a_user_to_another_workspace_revokes_their_api_tokens(): void
    {
        $other = Workspace::query()->create(['name' => 'Agency Two', 'slug' => 'agency-two']);
        $employee = $this->member();
        $employee->createToken('mcp');

        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$employee->id}", ['workspace_id' => $other->id])->assertOk();

        $this->assertSame(0, $employee->tokens()->count());
        $this->assertSame(1, $this->loggedDetails('workspace.member_removed', $employee->id)['api_tokens_revoked']);
    }

    public function test_a_change_within_the_workspace_keeps_api_tokens(): void
    {
        $employee = $this->member();
        $employee->createToken('mcp');

        $this->actingAs($this->superAdmin)->patchJson("/admin/api/users/{$employee->id}", ['role' => 'writer', 'name' => 'Renamed'])->assertOk();

        $this->assertSame(1, $employee->tokens()->count());
        $this->assertArrayNotHasKey('api_tokens_revoked', $this->loggedDetails('workspace.member_role_changed', $employee->id));
    }

    // --- Deleting a Super Admin --------------------------------------------------------

    public function test_the_last_active_super_admin_cannot_be_deleted(): void
    {
        $this->actingAs($this->superAdmin);

        // Self-delete of the only active Super Admin.
        $this->deleteJson("/admin/api/users/{$this->superAdmin->id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'This is the last active Super Admin.']);

        // Delete by another Super Admin who is no longer active (as MCP or another caller could).
        $last = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);
        $this->superAdmin->update(['is_active' => false]);
        try {
            app(UserService::class)->delete($last, $this->superAdmin);
            $this->fail('The last active Super Admin was deleted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('last active Super Admin', $exception->errors()['user'][0]);
        }

        $this->assertDatabaseHas('users', ['id' => $last->id]);
        $this->assertDatabaseHas('users', ['id' => $this->superAdmin->id]);
    }

    public function test_a_super_admin_cannot_be_deleted_even_when_another_would_remain(): void
    {
        $other = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);

        $this->actingAs($this->superAdmin)->deleteJson("/admin/api/users/{$other->id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'Super Admin accounts cannot be deleted.']);
        $this->actingAs($this->superAdmin)->deleteJson("/admin/api/users/{$this->superAdmin->id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['user' => 'You cannot delete your own account.']);

        $this->assertSame(2, User::query()->where('role', UserRole::SuperAdmin)->count());
    }

    // --- Lists and pickers -----------------------------------------------------------

    public function test_the_users_list_labels_super_admins_as_platform(): void
    {
        $this->member();

        $rows = collect($this->actingAs($this->superAdmin)->getJson('/admin/api/users')->assertOk()->json('data'))->keyBy('name');

        $this->assertTrue($rows['Platform Owner']['is_platform_user']);
        $this->assertSame('Platform', $rows['Platform Owner']['workspace_label']);
        $member = $rows->first(fn ($row) => $row['name'] !== 'Platform Owner');
        $this->assertFalse($member['is_platform_user']);
        $this->assertSame('Bough Digital', $member['workspace_label']);
    }

    public function test_super_admins_never_appear_in_workspace_lists_or_pickers(): void
    {
        $admin = $this->member(UserRole::Admin);
        $client = Client::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Client A', 'slug' => 'client-a']);
        // A stray client-access row from old data must not make a Super Admin visible.
        DB::table('user_client_access')->insert(['user_id' => $this->superAdmin->id, 'client_id' => $client->id, 'workspace_id' => $this->workspace->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutVite()->actingAs($admin);

        $ids = collect($this->getJson('/bough/api/users')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($this->superAdmin->id, $ids);
        $this->assertEmpty($this->getJson('/bough/api/users?search=Platform')->json('data'));

        $payload = $this->get("/bough/clients/{$client->slug}")->assertOk()->viewData('boughPayload')['pageData'];
        $this->assertNotContains($this->superAdmin->id, collect($payload['team'])->pluck('id'));
        $this->assertNotContains($this->superAdmin->id, collect($payload['writers'])->pluck('value')->merge(collect($payload['writers'])->pluck('id')));
        $this->assertNotContains($this->superAdmin->id, collect($payload['form_options']['assignees'])->pluck('value'));

        $tasks = $this->get('/bough/tasks')->assertOk()->viewData('boughPayload')['pageData'];
        $this->assertNotContains($this->superAdmin->id, collect($tasks['form_options']['assignees'])->pluck('value'));
    }
}
