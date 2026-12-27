<?php

namespace Tests\Feature\Portal2027;

use App\Enums\McpScope;
use App\Mcp\Servers\WorkspaceServer;
use App\Models\ArticleScore;
use App\Models\ClientDocument;
use App\Models\Task;
use App\Models\TrackedKeyword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** The tools for clients, documents, content, tasks, writers, keywords and prompts: what they do, and what they refuse. */
class McpToolsFinalTest extends TestCase
{
    use CallsMcpTools, CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_client_settings_and_competitors(): void
    {
        $token = $this->token('team_leader', [McpScope::ClientSettingsRead, McpScope::ClientSettingsWrite, McpScope::ReportsRead]);
        $id = $this->account->id;
        $this->answer($token, 'set_client_ai_config', ['client_id' => $id, 'brand_tone' => 'Warm']);
        $this->answer($token, 'set_client_ai_config', ['client_id' => $id, 'industry_context' => 'Law']);
        $settings = $this->answer($token, 'get_client_ai_settings', ['client_id' => $id])['settings'];
        $this->assertSame(['Warm', 'Law'], [$settings['brand_tone'], $settings['industry_context']]);
        $this->answer($token, 'add_client_competitor', ['client_id' => $id, 'competitor_name' => 'Rival', 'competitor_domain' => 'rival.example', 'tier' => 'primary']);
        $this->assertSame('Rival', $this->answer($token, 'list_competitors', ['client_id' => $id])['competitors'][0]['competitor_name']);
        $this->assertDatabaseHas('activity_log', ['action' => 'client.ai_config_updated', 'source' => 'mcp']);
        foreach (['get_client_ai_settings', 'set_client_ai_config', 'list_competitors', 'get_client_overview'] as $tool) {
            $this->assertRefused($token, $tool, ['client_id' => $this->foreign->id]);
        }

        $this->piece();
        $overview = $this->answer($token, 'get_client_overview', ['client_id' => $id])['overview'];
        $this->assertSame(1, $overview['pieces_by_stage']['writing']);
        $this->assertSame(5000, $overview['words_a_month']);
        $this->assertStringNotContainsStringIgnoringCase('retainer', json_encode($overview));

        $reader = $this->token('writer', [McpScope::ClientSettingsRead]);
        $this->answer($reader, 'get_client_ai_settings', ['client_id' => $id]);
        $this->assertRefused($reader, 'set_client_ai_config', ['client_id' => $id, 'brand_tone' => 'Cold']);
        $this->assertSame('Warm', DB::table('client_ai_configs')->value('brand_tone'));
    }

    public function test_documents_are_found_only_for_own_clients(): void
    {
        $make = fn ($client, string $title) => ClientDocument::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'title' => $title, 'folder' => 'strategy', 'document_type' => 'Strategy', 'provider' => 'google_drive', 'external_url' => 'https://docs.google.com/document/d/1']);
        $mine = $make($this->account, 'Plan for Acorn');
        $hidden = $make($this->client($this->space, 'hidden'), 'Plan for Hidden');
        $foreign = $make($this->foreign, 'Plan for Foreign');
        $token = $this->token('va', [McpScope::DocumentsRead]);
        $this->assertSame([$mine->id], array_column($this->answer($token, 'search_documents', ['search' => 'plan'])['documents'], 'id'));
        $this->assertSame('Plan for Acorn', $this->answer($token, 'get_document', ['document_id' => $mine->id])['document']['title']);
        $this->assertRefused($token, 'get_document', ['document_id' => $hidden->id]);
        $this->assertRefused($token, 'get_document', ['document_id' => $foreign->id]);
        $this->assertRefused($token, 'create_google_doc', ['client_id' => $this->account->id, 'article_id' => $this->piece()->id, 'kind' => 'draft']);
        // Without a connected account nothing is made, and the answer says so.
        $leader = $this->token('team_leader', [McpScope::DocumentsCreate]);
        $this->assertRefused($leader, 'create_google_doc', ['client_id' => $this->account->id, 'article_id' => $this->piece(['title' => 'Two'])->id, 'kind' => 'draft']);
        $this->assertSame(0, DB::table('articles')->whereNotNull('draft_doc_url')->count());
    }

    public function test_calendar_entries_are_planned_but_not_approved_or_published(): void
    {
        $token = $this->token('team_leader', [McpScope::CalendarWrite]);
        $id = $this->account->id;
        $entry = $this->answer($token, 'create_calendar_entry', ['client_id' => $id, 'title' => 'A plan', 'due_date' => '2027-02-01', 'content_type' => 'article'])['entry'];
        $changed = $this->answer($token, 'update_calendar_entry', ['client_id' => $id, 'entry_id' => $entry['id'], 'topic' => 'Costs'])['entry'];
        $this->assertSame(['A plan', 'planned'], [$changed['title'], $changed['status']]);
        foreach (['published', 'approved', 'scheduled'] as $status) {
            $this->assertRefused($token, 'update_calendar_entry', ['client_id' => $id, 'entry_id' => $entry['id'], 'status' => $status]);
            $this->assertRefused($token, 'create_calendar_entry', ['client_id' => $id, 'title' => 'x', 'status' => $status]);
        }
        $this->assertRefused($token, 'update_calendar_entry', ['client_id' => $id, 'entry_id' => $entry['id'], 'article_id' => $this->piece()->id]);
        $this->assertRefused($token, 'create_calendar_entry', ['client_id' => $this->foreign->id, 'title' => 'x']);
        $this->assertSame(['planned'], DB::table('content_calendar_entries')->pluck('status')->all());
    }

    public function test_drafts_follow_the_stage_and_the_revision(): void
    {
        $id = $this->account->id;
        $token = $this->token('team_leader', [McpScope::ArticlesWrite, McpScope::ArticlesRead]);
        $article = $this->answer($token, 'create_article', ['client_id' => $id, 'title' => 'New one', 'content_body' => 'Four words are here'])['article'];
        $this->assertSame(['draft', 4], [$article['status'], $article['word_count']]);
        // What only a person decides is not taken over, even when it is sent.
        $this->answer($token, 'save_article_draft', ['client_id' => $id, 'article_id' => $article['id'], 'revision' => $article['revision'], 'title' => 'Better', 'status' => 'published', 'published_url' => 'https://x.example']);
        // Outside delivery too: an old copy never replaces newer text.
        $this->assertRefused($token, 'save_article_draft', ['client_id' => $id, 'article_id' => $article['id'], 'revision' => $article['revision'], 'content_body' => 'An old copy']);
        $this->assertRefused($token, 'save_article_draft', ['client_id' => $id, 'article_id' => $article['id'], 'content_body' => 'No revision']);
        $row = DB::table('articles')->find($article['id']);
        $this->assertSame(['Better', 'draft', null], [$row->title, $row->status, $row->published_url]);
        DB::table('articles')->where('id', $article['id'])->update(['status' => 'approved']);
        $this->assertRefused($token, 'save_article_draft', ['client_id' => $id, 'article_id' => $article['id'], 'revision' => $row->revision, 'title' => 'Late']);

        $piece = $this->piece();
        $writer = $this->token('writer', [McpScope::ArticlesWrite, McpScope::ArticlesRead]);
        $where = ['client_id' => $id, 'article_id' => $piece->id];
        $revision = $this->answer($writer, 'get_article', $where)['article']['revision'];
        $this->assertRefused($writer, 'save_article_draft', [...$where, 'content_body' => 'No revision']);
        $saved = $this->answer($writer, 'save_article_draft', [...$where, 'content_body' => 'Six new words from the writer', 'revision' => $revision])['article'];
        $this->assertSame(6, $saved['word_count']);
        $this->assertRefused($writer, 'save_article_draft', [...$where, 'content_body' => 'An old copy', 'revision' => $revision]);
        $piece->refresh()->forceFill(['stage' => 'client_review'])->saveQuietly();
        $this->assertRefused($writer, 'save_article_draft', [...$where, 'content_body' => 'Too late', 'revision' => $piece->revision]);
        $this->assertRefused($token, 'save_article_draft', [...$where, 'content_body' => 'Too late', 'revision' => $piece->revision]);
        $this->assertSame('Six new words from the writer', $piece->fresh()->content_body);
        $other = $this->piece(['title' => 'Of someone else', 'assigned_writer_id' => null]);
        $this->assertRefused($writer, 'save_article_draft', ['client_id' => $id, 'article_id' => $other->id, 'content_body' => 'Mine now', 'revision' => $other->revision]);
        $this->assertRefused($writer, 'create_article', ['client_id' => $id, 'title' => 'Not allowed']);
    }

    public function test_scores_and_writers_without_pay_or_contact_details(): void
    {
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now()]);
        ArticleScore::query()->create(['workspace_id' => $this->space->id, 'article_id' => $piece->id, 'scored_by_user_id' => $this->people['team_leader']->id, 'score_type' => 'human', 'overall_score' => 82, 'tier' => 'Tier 2', 'feedback' => 'Good work']);
        $token = $this->token('admin', [McpScope::ScoresRead, McpScope::WritersRead]);
        $this->assertSame(82, $this->answer($token, 'get_article_scores', ['client_id' => $this->account->id, 'article_id' => $piece->id])['scores'][0]['overall_score']);
        $list = $this->answer($token, 'list_writers')['writers'];
        $this->assertSame([82, 'Tier 2'], [$list[0]['score'], $list[0]['tier']]);
        $this->assertEmpty(array_intersect(['word_rate', 'email', 'phone', 'cost', 'slack'], array_keys($list[0])));
        $match = $this->answer($token, 'suggest_writer_for_client', ['client_id' => $this->account->id])['writers'];
        $this->assertSame('QA Writer', $match[0]['name']);
        $this->assertStringNotContainsString('rate"', str_replace(['industry_rating"', 'type_rating"'], '', json_encode($match)));
        $this->assertRefused($this->token('va', [McpScope::ScoresRead]), 'list_writers');
    }

    public function test_tasks_and_hours(): void
    {
        $token = $this->token('team_leader', [McpScope::TasksWrite, McpScope::TimeLog]);
        $task = $this->answer($token, 'create_task', ['title' => 'Fix titles', 'client_id' => $this->account->id, 'assigned_to' => $this->people['va']->id])['task'];
        $this->assertSame('in_progress', $this->answer($token, 'update_task', ['task_id' => $task['id'], 'status' => 'in_progress'])['task']['status']);
        $this->assertRefused($token, 'update_task', ['task_id' => $task['id'], 'visible_to_client' => true]);
        $this->assertRefused($token, 'create_task', ['title' => 'Elsewhere', 'client_id' => $this->foreign->id]);
        $this->assertFalse(Task::query()->sole()->visible_to_client);

        $va = $this->token('va', [McpScope::TimeLog]);
        $day = now('Australia/Sydney')->toDateString();
        $this->answer($va, 'log_time', ['task_id' => $task['id'], 'hours' => 1.5, 'worked_on' => $day]);
        $this->assertRefused($va, 'update_task', ['task_id' => $task['id'], 'title' => 'Mine']);
        $this->assertSame(1.5, (float) $this->answer($va, 'get_time_totals', ['month' => substr($day, 0, 7)])['totals']['hours']);
        $this->assertSame('QA VA', $this->answer($token, 'get_time_totals', ['month' => substr($day, 0, 7)])['totals']['people'][0]['label']);
        $hidden = Task::query()->create(['workspace_id' => $this->space->id, 'title' => 'Not theirs', 'status' => 'backlog', 'priority' => 'normal', 'source' => 'manual', 'created_by' => $this->people['admin']->id]);
        $this->assertRefused($va, 'log_time', ['task_id' => $hidden->id, 'hours' => 1, 'worked_on' => $day]);
    }

    public function test_keywords_and_prompts(): void
    {
        TrackedKeyword::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'keyword' => 'family lawyer', 'volume' => 900, 'is_tracked' => true]);
        $token = $this->token('team_leader', [McpScope::KeywordsRead]);
        $this->assertSame('family lawyer', $this->answer($token, 'list_keywords', ['client_id' => $this->account->id, 'search' => 'LAWYER'])['keywords'][0]['keyword']);
        $this->assertSame(0, $this->answer($token, 'list_keywords', ['client_id' => $this->account->id, 'search' => 'dentist'])['total']);
        $this->assertArrayHasKey('rows', $this->answer($token, 'get_keyword_gaps', ['client_id' => $this->account->id])['gaps']);
        $this->assertRefused($token, 'list_keywords', ['client_id' => $this->foreign->id]);

        $prompts = array_column($this->answer($this->token('owner', [McpScope::PromptsRead]), 'list_prompts')['prompts'], 'key');
        $this->assertContains('delivery.brief', $prompts);
        $this->assertEmpty(array_filter($prompts, fn (string $key) => str_starts_with($key, 'upwork')));
        $this->inBrowser('admin')->postJson($this->url('mcp-tokens'), ['name' => 'x', 'scopes' => ['prompts.read'], 'days' => 7, 'password' => 'password'])->assertUnprocessable();
    }

    public function test_every_tool_describes_its_input_and_none_touches_upwork_money_or_sending(): void
    {
        $names = [];
        foreach (WorkspaceServer::TOOLS as $class) {
            $tool = app($class)->toArray();
            $names[] = $tool['name'];
            $this->assertNotEmpty($tool['description']);
            $this->assertInstanceOf(McpScope::class, $class::scope());
        }
        $this->assertSame($names, array_unique($names));
        foreach ($names as $name) {
            $this->assertDoesNotMatchRegularExpression('/upwork|invoice|pay|price|send|approve|release|publish|delete|remove/', $name);
        }
        // A token from before scopes does not get the newer tools by itself.
        $this->assertNotContains(McpScope::ArticlesWrite, McpScope::on(['mcp']));
        $this->assertContains(McpScope::ClientsRead, McpScope::on(['mcp']));
    }
}
