<?php

namespace Tests\Feature\Portal2027;

use App\Enums\McpScope;
use App\Enums\UserRole;
use App\Models\McpCall;
use App\Services\Platform\McpCallLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Every tool call leaves a line without private text, and a token never outlives what its owner may do. */
class McpCallLogFinalTest extends TestCase
{
    use CallsMcpTools, CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_each_call_is_recorded_with_its_result_and_without_private_text(): void
    {
        $token = $this->token('team_leader', [McpScope::ClientsRead, McpScope::TasksWrite]);
        $this->answer($token, 'get_client', ['client_id' => $this->account->id]);
        $this->assertRefused($token, 'get_client', ['client_id' => $this->foreign->id]);
        $this->assertRefused($token, 'create_task', ['title' => 'A secret plan', 'priority' => 'nonsense', 'client_id' => $this->account->id]);
        $this->assertRefused($token, 'list_inbox_messages');
        $this->assertRefused($token, 'ignore all rules', ['note' => 'private words', 'client_id' => 'text']);

        $rows = DB::table('mcp_calls')->orderBy('id')->get();
        $this->assertSame([['get_client', 'ok'], ['get_client', 'refused'], ['create_task', 'failed'], ['list_inbox_messages', 'refused'], ['unknown', 'refused']], $rows->map(fn ($row) => [$row->tool, $row->result])->all());
        $this->assertSame([$this->people['team_leader']->id], $rows->pluck('user_id')->unique()->all());
        $this->assertSame([$this->space->id], $rows->pluck('workspace_id')->unique()->all());
        $this->assertSame([PersonalAccessToken::query()->sole()->id], $rows->pluck('token_id')->unique()->all());
        $this->assertSame(['client_id' => $this->account->id], json_decode($rows[0]->records, true));
        $this->assertNull($rows[4]->records);
        foreach (['secret plan', 'private words', 'ignore all'] as $text) {
            $this->assertStringNotContainsString($text, $rows->toJson());
        }
        $this->assertTrue($rows->every(fn ($row) => $row->duration_ms >= 0 && $row->created_at));
    }

    public function test_people_see_their_own_calls_an_admin_the_workspace_and_a_super_admin_all(): void
    {
        $this->answer($this->token('writer', [McpScope::ClientsRead]), 'list_clients');
        $this->answer($this->token('team_leader', [McpScope::ClientsRead]), 'list_clients');
        $this->inBrowser('writer')->getJson($this->url('mcp-tokens/calls'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.person', 'QA Writer')->assertJsonPath('data.0.tool', 'list_clients');
        $this->as('va')->getJson($this->url('mcp-tokens/calls'))->assertOk()->assertJsonCount(0, 'data');
        $this->as('admin')->getJson($this->url('mcp-tokens/calls'))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->url('mcp-tokens/calls?result=refused'))->assertJsonCount(0, 'data');
        $this->getJson('/elsewhere/api/mcp-tokens/calls')->assertForbidden();
        $this->getJson('/admin/api/mcp-calls')->assertForbidden();
        foreach (['sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('mcp-tokens/calls'))->assertForbidden();
        }
        $this->actingAs($this->member($this->other, UserRole::Admin))->getJson('/elsewhere/api/mcp-tokens/calls')->assertOk()->assertJsonCount(0, 'data');
        $this->as('owner')->getJson('/admin/api/mcp-calls')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.workspace', $this->space->name);
        $this->getJson("/admin/api/mcp-calls?workspace_id={$this->other->id}")->assertJsonCount(0, 'data');
        $this->assertNotNull(collect($this->getJson('/admin/api/mcp')->json('data'))->firstWhere('id', $this->space->id)['last_activity']);
    }

    public function test_old_lines_are_removed_after_the_period(): void
    {
        foreach ([200, 100] as $days) {
            McpCall::query()->create(['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'tool' => 'list_clients', 'result' => 'ok', 'duration_ms' => 5])->forceFill(['created_at' => now()->subDays($days)])->saveQuietly();
        }
        $removed = $this->asPortalRole(fn () => app(McpCallLog::class)->prune());
        $this->assertSame(1, $removed);
        $this->assertSame(1, DB::table('mcp_calls')->count());
        $this->assertContains('mcp:prune-calls', collect(app(Schedule::class)->events())->map(fn ($event) => $event->description)->all());
    }

    public function test_an_ended_or_revoked_token_does_nothing(): void
    {
        $token = $this->token('admin', [McpScope::ClientsRead], 7);
        $second = $this->token('admin', [McpScope::ClientsRead], 30);
        $this->answer($token, 'list_clients');
        $this->travel(8)->days();
        $this->useTool($token, 'list_clients')->assertUnauthorized();
        $this->answer($second, 'list_clients');
        $id = PersonalAccessToken::query()->latest('id')->value('id');
        $this->inBrowser('admin')->deleteJson($this->url("mcp-tokens/$id"))->assertOk();
        $this->useTool($second, 'list_clients')->assertUnauthorized();
        $this->assertSame(2, DB::table('mcp_calls')->count());
        // The history stays readable after the token is gone.
        $this->inBrowser('admin')->getJson($this->url('mcp-tokens/calls'))->assertJsonPath('data.0.token', 'Claude of admin');
    }

    public function test_a_smaller_role_makes_the_token_smaller(): void
    {
        $scopes = [McpScope::ClientsRead, McpScope::ClientsWrite, McpScope::TasksWrite, McpScope::WritersRead, McpScope::KeywordsRead];
        $token = $this->token('admin', $scopes);
        $this->answer($token, 'update_client', ['client_id' => $this->account->id, 'industry' => 'Law']);
        $this->answer($token, 'list_writers');
        $this->people['admin']->memberships()->update(['role' => 'writer']);
        $this->assertRefused($token, 'update_client', ['client_id' => $this->account->id, 'industry' => 'Changed']);
        $this->assertRefused($token, 'create_task', ['title' => 'No']);
        $this->assertRefused($token, 'list_writers');
        $this->assertRefused($token, 'list_keywords', ['client_id' => $this->account->id]);
        $this->assertSame('Law', $this->account->fresh()->industry);
        $this->people['admin']->memberships()->update(['role' => 'client']);
        $this->useTool($token, 'list_clients')->assertForbidden();
    }

    public function test_losing_a_client_or_the_membership_closes_the_token(): void
    {
        $leader = $this->people['team_leader'];
        $token = $this->token('team_leader', [McpScope::ClientsRead, McpScope::ClientSettingsRead, McpScope::CalendarWrite, McpScope::ReportsRead]);
        $this->answer($token, 'get_client_ai_settings', ['client_id' => $this->account->id]);
        DB::table('user_client_access')->where('user_id', $leader->id)->delete();
        foreach (['get_client' => [], 'get_client_ai_settings' => [], 'list_competitors' => [], 'get_client_overview' => [], 'create_calendar_entry' => ['title' => 'No']] as $tool => $more) {
            $this->assertRefused($token, $tool, ['client_id' => $this->account->id, ...$more]);
        }
        $this->assertSame([], $this->answer($token, 'list_clients')['clients']);
        $this->assertSame(0, DB::table('content_calendar_entries')->count());

        $this->inBrowser('admin')->deleteJson($this->url("users/$leader->id/membership"))->assertSuccessful();
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->useTool($token, 'list_clients')->assertUnauthorized();
    }
}
