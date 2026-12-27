<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ActivityEvent;
use App\Enums\OutboxStatus;
use App\Models\ActivityLog;
use App\Models\InboxMessage;
use App\Models\OutboxMessage;
use App\Models\Prompt;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Clients\TeamLeaderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Menus, home pages, old addresses, prompts and the settings a workspace Admin may read. */
class PlatformCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_each_role_starts_on_its_own_page(): void
    {
        foreach (['admin' => 'dashboard', 'team_leader' => 'dashboard', 'sales' => 'sales', 'writer' => 'my-work', 'va' => 'uploads', 'client' => 'client-home'] as $role => $page) {
            $this->assertSame($page, $this->as($role)->get('/bough/dashboard')->assertOk()->viewData('boughPayload')['page'], $role);
        }
    }

    public function test_old_addresses_lead_to_the_real_pages_and_open_nothing_new(): void
    {
        foreach (['content' => 'calendar', 'seo' => 'performance', 'outreach' => 'sales', 'reports' => 'performance'] as $old => $new) {
            $this->as('admin')->get("/bough/$old")->assertRedirect("/bough/$new");
            $this->get("/bough/$new")->assertOk();
        }
        $this->as('writer')->get('/bough/content')->assertRedirect('/bough/pieces');
        foreach (['seo', 'outreach', 'reports'] as $old) {
            $this->get("/bough/$old")->assertForbidden();
        }
        $this->as('client')->get('/bough/seo')->assertForbidden();
    }

    public function test_the_menu_counts_only_what_waits_for_this_person(): void
    {
        foreach (['team_leader', 'admin', 'sales'] as $role) {
            InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $role === 'team_leader' ? $this->account->id : null, 'assigned_to' => $this->people[$role]->id, 'channel' => 'email', 'from_name' => 'Kim', 'body' => 'x', 'status' => 'open', 'received_at' => now(), 'suggestion_status' => 'open']);
        }
        OutboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'to' => 'kim@acorn.example', 'subject' => 'x', 'body' => 'x', 'status' => 'waiting', 'source' => 'manual']);
        $this->piece();
        $this->piece(['title' => 'Second', 'stage' => 'approved']);
        foreach (['team_leader' => ['inbox' => 2, 'uploads' => 1], 'admin' => ['inbox' => 1, 'uploads' => 1], 'sales' => ['inbox' => 1], 'writer' => ['my-work' => 1], 'va' => ['uploads' => 1]] as $role => $counts) {
            $this->assertEquals($counts, $this->as($role)->getJson($this->url('nav-badges'))->assertOk()->json('data'), $role);
        }
        $this->as('client')->getJson($this->url('nav-badges'))->assertForbidden();
    }

    public function test_a_workspace_admin_reads_platform_settings_without_secrets(): void
    {
        config(['services.google.client_secret' => 'top-secret']);
        foreach (['services', 'defaults', 'roles', 'prompts'] as $part) {
            foreach (['team_leader', 'writer', 'va', 'sales', 'client'] as $role) {
                $this->as($role)->getJson($this->url("platform/$part"))->assertForbidden();
            }
            $this->as('admin')->getJson('/elsewhere/api/platform/'.$part)->assertForbidden();
            $this->getJson($this->url("platform/$part"))->assertOk()->assertDontSee('top-secret');
        }
        $roles = collect($this->getJson($this->url('platform/roles'))->json('data'))->keyBy('role');
        $this->assertContains('Approve payments', $roles['admin']['off']);
        $this->assertStringNotContainsString('Reveal access details', json_encode($roles['writer']));
        $this->permit('admin', 'money.payments.approve');
        $this->assertNotContains('Approve payments', collect($this->getJson($this->url('platform/roles'))->json('data'))->firstWhere('role', 'admin')['off']);
        // Reading only: the changing addresses stay with Super Admins.
        $this->putJson('/admin/api/portal-defaults', [])->assertForbidden();
        $this->putJson('/admin/api/operations/prompts/delivery.brief', ['system' => 'x', 'template' => 'y'])->assertForbidden();
    }

    public function test_an_earlier_prompt_can_be_read_and_restored(): void
    {
        $url = '/admin/api/operations/prompts/delivery.brief';
        $first = app(AiService::class)->current('delivery.brief');
        $this->as('owner')->putJson($url, ['system' => 'Second text', 'template' => '{{title}}', 'model' => 'claude-haiku-5-5'])->assertOk()->assertJsonPath('data.model_used', 'Claude Haiku 5.5');
        $history = $this->postJson("$url/versions/$first->version/restore")->assertOk()->assertJsonPath('data.system', $first->system)->assertJsonPath('data.verified', false)->json('data.history');
        $this->assertSame([$first->version + 2, $first->version + 1, $first->version], array_column($history, 'version'));
        $this->assertSame('Second text', $history[1]['system']);
        $this->postJson("$url/versions/999/restore")->assertNotFound();
        $this->as('admin')->postJson("$url/versions/$first->version/restore")->assertForbidden();
        $this->assertSame(3, Prompt::query()->where('key', 'delivery.brief')->sole()->versions()->count());
    }

    public function test_strategy_and_audits_use_the_strong_model_unless_someone_chose_another(): void
    {
        $ai = app(AiService::class);
        $this->assertSame('claude-opus-5-5', $ai->model($ai->current('documents.strategy'), 'documents.strategy'));
        $this->assertSame('claude-opus-5-5', $ai->model($ai->current('sales.website_review'), 'sales.website_review'));
        $this->assertSame('claude-sonnet-5-5', $ai->model($ai->current('delivery.brief'), 'delivery.brief'));
        $chosen = $ai->saveVersion($this->people['owner'], $ai->find('documents.strategy'), ['system' => 'a', 'template' => 'b', 'model' => 'claude-haiku-5-5']);
        $this->assertSame('claude-haiku-5-5', $ai->model($chosen, 'documents.strategy'));
    }

    public function test_moves_that_nobody_clicked_are_recorded_with_from_and_to(): void
    {
        OutboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'to' => 'kim@acorn.example', 'subject' => 'Report', 'body' => 'x', 'status' => 'waiting', 'source' => 'manual']);
        $this->people['team_leader']->memberships()->update(['is_active' => false]);
        app(TeamLeaderService::class)->refresh(collect([$this->account->refresh()]));
        $this->assertSame(OutboxStatus::Held, OutboxMessage::query()->sole()->status);
        $line = ActivityLog::query()->where('action', ActivityEvent::OutboxHeld->value)->sole();
        $this->assertSame(['waiting', 'held', true], [$line->details['from'], $line->details['to'], $line->details['automatic']]);
    }

    public function test_a_new_workspace_records_who_made_it(): void
    {
        $this->as('owner')->postJson('/admin/api/workspaces', ['name' => 'Third', 'slug' => 'third'])->assertSuccessful();
        $this->assertSame($this->people['owner']->id, Workspace::query()->where('slug', 'third')->sole()->created_by);
    }
}
