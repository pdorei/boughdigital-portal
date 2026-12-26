<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Authorization\PermissionRegistry;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesWorkspaceFixtures;
use Tests\TestCase;

class DynamicPermissionsTest extends TestCase
{
    use CreatesWorkspaceFixtures, RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => UserRole::SuperAdmin, 'workspace_id' => null]);
    }

    public function test_catalogue_matches_frozen_grants_and_platform_is_never_configurable(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace();
        $this->actingAs($owner)->get('/admin/roles')->assertOk();
        $this->getJson('/admin/api/roles/super_admin')->assertNotFound();
        $this->getJson('/admin/api/roles/employee')->assertNotFound();
        foreach (UserRole::workspaceRoles() as $role) {
            $url = '/admin/api/roles/'.$role->value;
            $data = $this->actingAs($owner)->getJson($url)->assertOk()->json();
            $this->assertEqualsCanonicalizing(PermissionRegistry::keys($role, true), $data['selected']);
            $this->putJson($url, ['permissions' => $data['selected'], 'revision' => $data['revision']])->assertOk();
            $member = $this->member($workspace, $role);
            $this->actingAs($member)->get('/admin/roles')->assertForbidden();
            $this->putJson($url, [])->assertForbidden();
            $this->postJson("$url/reset")->assertForbidden();
            foreach (['/admin/upwork/jobs', '/admin/api/upwork/jobs', '/admin/api/upwork/proposals', '/admin/api/settings/upwork', '/admin/upwork/oauth/connect'] as $path) {
                $this->getJson($path)->assertForbidden();
            }
            $this->assertFalse($member->hasPermission('upwork.jobs.view', $workspace));
        }
    }

    public function test_global_changes_apply_immediately_reject_stale_edits_and_survive_initialization(): void
    {
        $a = $this->workspace();
        $b = $this->workspace('west');
        $member = $this->member($a, UserRole::Writer);
        $member->workspaces()->attach($b, ['role' => 'writer']);
        $owner = $this->owner();
        $url = '/admin/api/roles/writer';
        $data = $this->actingAs($owner)->getJson($url)->assertOk()->json();
        foreach ([['fake'], ['upwork.jobs.view'], ['platform.manage'], ['workspace.members.view'], ['delivery.articles.approve'], ['operations.tasks.view', 'operations.tasks.view'], ['delivery.articles.edit']] as $bad) {
            $this->putJson($url, ['revision' => $data['revision'], 'permissions' => $bad])->assertUnprocessable();
        }
        $next = $this->putJson($url, ['revision' => $data['revision'], 'permissions' => []])->assertOk()->assertJsonCount(0, 'selected')->json();
        $this->postJson("$url/reset", ['revision' => $data['revision']])->assertConflict();
        (require database_path('migrations/2026_12_24_000300_create_role_permissions.php'))->up();
        $this->seed(DevelopmentUserSeeder::class);
        $this->assertDatabaseMissing('role_permissions', ['role' => 'writer']);
        $this->actingAs($member)->getJson('/bough/api/tasks')->assertForbidden();
        $this->get('/west/tasks')->assertForbidden();
        $this->getJson('/west/api/clients')->assertForbidden();
        $this->actingAs($owner)->postJson("$url/reset", ['revision' => $next['revision']])->assertOk()->assertJsonCount(2, 'history');
        $this->actingAs($member)->getJson('/bough/api/tasks')->assertOk();
        $this->getJson('/west/api/tasks')->assertOk();
        $this->getJson('/west/api/clients/'.$this->client($b)->id)->assertForbidden();
        $this->assertDatabaseHas('activity_log', ['user_id' => $owner->id, 'action' => 'role.permissions_reset']);
    }

    public function test_denied_reads_suppress_counts_scores_and_directory_access(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $actor = $this->member($workspace);
        $article = $client->articles()->create(['workspace_id' => $workspace->id, 'title' => 'Private grades']);
        $article->scores()->create(['workspace_id' => $workspace->id, 'score_type' => 'human', 'overall_score' => 96]);
        $url = "/bough/api/clients/$client->id";
        $this->actingAs($actor)->getJson("$url/articles/$article->id")->assertJsonPath('data.latest_human_score.overall_score', 96);
        DB::table('role_permissions')->where('role', 'admin')->whereIn('permission', ['delivery.scores.view', 'operations.documents.view', 'operations.tasks.view'])->delete();
        $this->getJson("$url/articles/$article->id")->assertOk()->assertJsonMissingPath('data.latest_human_score');
        $this->getJson("$url/articles/$article->id/scores")->assertForbidden();
        $this->getJson('/bough/api/clients')->assertOk()->assertJsonMissingPath('data.0.tasks_count')->assertJsonMissingPath('data.0.documents_count');
        $this->getJson('/bough/api/documents')->assertForbidden();
        $this->getJson('/bough/api/tasks')->assertForbidden();
        $external = $this->member($workspace, UserRole::Client);
        $this->grantClientAccess($external, $client);
        $this->actingAs($external)->getJson($url)->assertOk();
        DB::table('role_permissions')->where('role', 'client')->delete();
        $this->getJson($url)->assertForbidden();
        $this->getJson('/bough/clients')->assertForbidden();
        $this->assertSame('workspace-landing', $this->get('/bough/dashboard')->assertOk()->viewData('boughPayload')['page']);
        $this->assertTrue($external->activeWorkspaces()->exists());
    }

    public function test_duplicate_grants_are_rejected_by_postgres(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('role_permissions')->insert(['role' => 'admin', 'permission' => 'operations.tasks.view']);
    }

    public function test_workspace_creation_and_both_activation_paths_do_not_need_an_admin(): void
    {
        $owner = $this->owner();
        $url = '/admin/api/workspaces';
        $this->actingAs($owner);
        // An initial Admin is optional, but a supplied one must still be eligible.
        foreach ([$owner->id, User::factory()->create(['is_active' => false])->id] as $id) {
            $this->postJson($url, ['name' => 'Blocked', 'initial_admin_id' => $id, 'is_active' => true])->assertJsonValidationErrors('initial_admin_id');
        }
        $this->assertDatabaseMissing('workspaces', ['slug' => 'blocked']);
        $this->postJson($url, ['name' => 'Default'])->assertCreated()->assertJsonPath('data.is_active', true);
        $id = $this->postJson($url, ['name' => 'Active', 'is_active' => true])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->postJson("$url/$id/deactivate")->assertOk();
        $this->postJson("$url/$id/activate")->assertOk()->assertJsonPath('data.is_active', true);
        $this->patchJson("$url/$id", ['is_active' => false])->assertOk();
        $this->patchJson("$url/$id", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertSame(0, Workspace::findOrFail($id)->memberships()->count());
        $first = User::factory()->create()->id;
        $id = $this->postJson($url, ['name' => 'Staffed', 'initial_admin_id' => $first, 'is_active' => true])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('workspace_user', ['workspace_id' => $id, 'user_id' => $first, 'role' => 'admin']);
    }

    public function test_contributors_cannot_use_generic_writes_for_review_assignment_or_publication(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $leader = $this->member($workspace, UserRole::TeamLeader);
        $this->grantClientAccess($leader, $client);
        foreach ([UserRole::Writer, UserRole::Va] as $role) {
            $writer = $this->member($workspace, $role);
            $this->grantClientAccess($writer, $client);
            $article = $client->articles()->create(['workspace_id' => $workspace->id, 'title' => 'Draft', 'assigned_writer_id' => $writer->id]);
            $url = "/bough/api/clients/$client->id/articles/$article->id";
            $this->actingAs($writer)->patchJson($url, ['content_body' => 'Original'])->assertOk();
            foreach ([['status' => 'approved'], ['status' => 'published'], ['status' => 'archived'], ['published_at' => '2026-12-01'], ['published_url' => 'https://example.org'], ['assigned_writer_id' => $leader->id]] as $data) {
                $this->patchJson($url, $data + ['content_body' => 'Changed'])->assertForbidden();
            }
            foreach (['reviewer_id', 'assigned_reviewer_id', 'internal_score', 'client_approved', 'metadata'] as $key) {
                $this->patchJson($url, [$key => 1])->assertUnprocessable();
            }
            $this->assertSame('Original', $article->fresh()->content_body);
            $this->actingAs($leader)->patchJson($url, ['status' => 'approved'])->assertForbidden();
            $this->actingAs($writer)->patchJson($url, ['status' => 'review'])->assertOk();
            $this->patchJson($url, ['content_body' => 'Changed'])->assertForbidden();
            $this->actingAs($leader)->patchJson($url, ['status' => 'approved'])->assertOk();
            $this->actingAs($writer)->patchJson($url, ['published_url' => 'https://example.org'])->assertForbidden();
            $external = $this->member($workspace, UserRole::Client);
            $this->grantClientAccess($external, $client);
            $this->actingAs($external)->patchJson($url, ['status' => 'approved'])->assertForbidden();
        }
    }

    public function test_scoped_mcp_token_does_not_override_document_or_task_revocation(): void
    {
        $workspace = $this->workspace();
        $client = $this->client($workspace);
        $member = $this->member($workspace);
        $token = $member->createToken('fixture', ['mcp'], workspace: $workspace)->plainTextToken;
        foreach (['list_tasks' => 'operations.tasks.view', 'list_client_documents' => 'operations.documents.view'] as $tool => $key) {
            $call = function () use ($token, $tool, $client) {
                Auth::forgetGuards();

                return $this->withToken($token)->postJson('/mcp/bough', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $tool === 'list_tasks' ? [] : ['client_id' => $client->id]]]);
            };
            $allowed = $call()->assertOk();
            $this->assertNotEmpty($allowed->json('result.content'));
            $this->assertFalse((bool) $allowed->json('result.isError'));
            DB::table('role_permissions')->where(['role' => 'admin', 'permission' => $key])->delete();
            $response = $call();
            $this->assertTrue($response->status() === 403 || $response->json('result.isError') === true || $response->json('error') !== null);
        }
    }
}
