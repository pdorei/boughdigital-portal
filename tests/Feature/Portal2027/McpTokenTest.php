<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Mcp\Servers\WorkspaceServer;
use App\Models\ActivityLog;
use App\Models\InboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Tokens for Claude: who gets one, what is on it, and that it never does more than its owner may. */
class McpTokenTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function issue(string $role, array $scopes, array $extra = [])
    {
        return $this->as($role)->postJson($this->url('mcp-tokens'), ['name' => 'Claude', 'scopes' => $scopes, 'days' => 30, 'password' => 'password', ...$extra]);
    }

    private function tool(string $token, string $name, array $arguments = [], string $slug = 'bough')
    {
        return $this->call_($token, 'tools/call', ['name' => $name, 'arguments' => $arguments], $slug);
    }

    private function call_(string $token, string $method, array $params = [], string $slug = 'bough')
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($token)->postJson("/mcp/$slug", ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    private function names(string $token): array
    {
        return array_column($this->call_($token, 'tools/list', ['per_page' => 50])->assertOk()->json('result.tools'), 'name');
    }

    public function test_a_token_is_shown_once_and_only_does_what_is_on_it(): void
    {
        $answer = $this->issue('admin', ['clients.read', 'articles.read'])->assertCreated();
        $token = $answer->json('data.token');
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $row = PersonalAccessToken::query()->sole();
        $this->assertSame($this->space->id, $row->workspace_id);
        $this->assertEqualsWithDelta(30, now()->diffInDays($row->expires_at), 0.1);
        $list = $this->getJson($this->url('mcp-tokens'))->assertOk()->assertJsonPath('data.0.scopes', ['Read clients', 'Read articles'])->assertJsonPath('history.0.action', 'Issued');
        $this->assertStringNotContainsString(explode('|', $token)[1], $list->content());
        $this->assertStringNotContainsString($row->token, $list->content());
        $this->assertStringNotContainsString(explode('|', $token)[1], ActivityLog::query()->pluck('details')->toJson());

        $this->assertEqualsCanonicalizing(['list_clients', 'search_clients', 'get_client', 'list_articles', 'get_article'], $this->names($token));
        $piece = $this->piece();
        $this->assertStringContainsString('one two three', $this->tool($token, 'get_article', ['client_id' => $this->account->id, 'article_id' => $piece->id])->content());
        $listed = $this->tool($token, 'list_articles', ['client_id' => $this->account->id])->content();
        $this->assertStringContainsString('How to choose a lawyer', $listed);
        $this->assertStringNotContainsString('one two three', $listed);
        foreach (['create_client' => ['name' => 'New'], 'list_tasks' => [], 'list_inbox_messages' => []] as $name => $arguments) {
            $this->assertNotNull($this->tool($token, $name, $arguments)->json('error'), $name);
        }
        $this->assertSame(0, DB::table('clients')->where('name', 'New')->count());
        // Another workspace, and the end of the token.
        $this->tool($token, 'list_clients', [], 'elsewhere')->assertForbidden();
        $this->travel(31)->days();
        $this->tool($token, 'list_clients')->assertUnauthorized();
    }

    public function test_nobody_puts_more_on_a_token_than_their_role_allows(): void
    {
        $this->issue('writer', ['clients.read', 'inbox.read'])->assertUnprocessable()->assertJsonValidationErrors('scopes');
        $this->issue('writer', ['clients.write'])->assertUnprocessable();
        $this->issue('admin', ['everything'])->assertUnprocessable();
        $this->issue('admin', [])->assertUnprocessable();
        $this->issue('admin', ['clients.read'], ['days' => 3650])->assertUnprocessable();
        $this->issue('admin', ['clients.read'], ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
        foreach (['sales', 'client'] as $role) {
            $this->issue($role, ['clients.read'])->assertForbidden();
            $this->as($role)->getJson($this->url('mcp-tokens'))->assertForbidden();
        }
        $this->as('admin')->postJson('/elsewhere/api/mcp-tokens', ['name' => 'x', 'scopes' => ['clients.read'], 'days' => 7, 'password' => 'password'])->assertForbidden();
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $offered = array_column($this->as('writer')->getJson($this->url('mcp-tokens'))->assertOk()->json('scopes'), 'value');
        $this->assertContains('articles.read', $offered);
        $this->assertNotContains('inbox.read', $offered);
        $this->assertNotContains('reports.read', $offered);
    }

    public function test_a_token_loses_what_its_owner_loses(): void
    {
        $token = $this->issue('team_leader', ['reports.read', 'inbox.read', 'articles.read'])->json('data.token');
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'assigned_to' => $this->people['team_leader']->id, 'channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'A question', 'status' => 'open', 'received_at' => now()]);
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'assigned_to' => $this->people['admin']->id, 'channel' => 'email', 'from_name' => 'Someone', 'from_address' => 'x@y.example', 'body' => 'Not for the leader', 'status' => 'open', 'received_at' => now()]);
        $inbox = $this->tool($token, 'list_inbox_messages')->content();
        $this->assertStringContainsString('A question', $inbox);
        $this->assertStringNotContainsString('Not for the leader', $inbox);
        $this->assertStringNotContainsString('kim@acorn.example', $inbox);
        $this->assertStringContainsString('has_data', $this->tool($token, 'get_performance_report', ['client_id' => $this->account->id])->content());
        $this->assertStringNotContainsString('has_data', $this->tool($token, 'get_performance_report', ['client_id' => $this->foreign->id])->content());

        DB::table('role_permissions')->where('role', 'team_leader')->whereIn('permission', ['reporting.performance.view', 'inbox.messages.view'])->delete();
        $this->assertStringNotContainsString('has_data', $this->tool($token, 'get_performance_report', ['client_id' => $this->account->id])->content());
        $this->assertStringNotContainsString('A question', $this->tool($token, 'list_inbox_messages')->content());
        $this->people['team_leader']->memberships()->update(['is_active' => false]);
        $this->tool($token, 'list_articles', ['client_id' => $this->account->id])->assertForbidden();
    }

    public function test_writers_read_their_own_pieces_and_no_contact_details(): void
    {
        $this->account->update(['metadata' => ['phone' => '+61400111222']]);
        $mine = $this->piece();
        $other = $this->piece(['title' => 'Not theirs', 'assigned_writer_id' => null]);
        $token = $this->issue('writer', ['clients.read', 'articles.read', 'calendar.read'])->json('data.token');
        $this->assertStringContainsString($mine->title, $this->tool($token, 'list_articles', ['client_id' => $this->account->id])->content());
        $this->assertStringNotContainsString('Not theirs', $this->tool($token, 'list_articles', ['client_id' => $this->account->id])->content());
        $this->assertStringNotContainsString('Not theirs', $this->tool($token, 'get_article', ['client_id' => $this->account->id, 'article_id' => $other->id])->content());
        $client = $this->tool($token, 'get_client', ['client_id' => $this->account->id])->content();
        $this->assertStringContainsString('acorn-legal', $client);
        $this->assertStringNotContainsString('61400111222', $client);
        $this->assertStringNotContainsString('kim@acorn.example', $client);
        $this->assertStringContainsString('entries', $this->tool($token, 'list_calendar', ['client_id' => $this->account->id])->assertOk()->content());
    }

    public function test_people_revoke_their_own_and_managers_those_of_their_workspace(): void
    {
        $token = $this->issue('writer', ['articles.read'])->json('data.token');
        $id = PersonalAccessToken::query()->sole()->id;
        $this->as('va')->getJson($this->url('mcp-tokens'))->assertJsonCount(0, 'data')->assertJsonCount(0, 'history');
        $this->deleteJson($this->url("mcp-tokens/$id"))->assertNotFound();
        $elsewhere = $this->member($this->other, UserRole::Admin);
        $this->actingAs($elsewhere)->deleteJson("/elsewhere/api/mcp-tokens/$id")->assertNotFound();
        $this->as('admin')->getJson('/admin/api/mcp-tokens')->assertForbidden();
        $this->as('admin')->getJson($this->url('mcp-tokens'))->assertJsonPath('data.0.owner', 'QA Writer')->assertJsonPath('manages', true);
        $this->deleteJson($this->url("mcp-tokens/$id"))->assertOk();
        $this->tool($token, 'list_articles', ['client_id' => $this->account->id])->assertUnauthorized();
        $this->as('writer')->getJson($this->url('mcp-tokens'))->assertJsonCount(0, 'data')->assertJsonPath('history.0.action', 'Revoked')->assertJsonPath('history.0.by', 'QA Admin');

        $this->issue('writer', ['articles.read'])->assertCreated();
        $rows = $this->as('owner')->getJson('/admin/api/mcp-tokens')->assertOk()->assertJsonCount(1, 'data')->json('data');
        $this->deleteJson("/admin/api/mcp-tokens/{$rows[0]['id']}")->assertOk();
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertCount(count(WorkspaceServer::TOOLS), $this->getJson('/admin/api/mcp')->assertOk()->json('data.0.tools'));
    }
}
