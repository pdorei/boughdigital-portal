<?php

namespace Tests\Feature\Portal2027;

use App\Models\KeywordPosition;
use App\Models\Task;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Models\WriterProfile;
use App\Services\Content\ContentTypeService;
use App\Support\WriterTopics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** The action plan, the Team Leader's home page, the client's own lists and writer matching. */
class DeliveryOverviewTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo('2027-03-10 02:00:00');
    }

    private function rows(string $tab = 'all'): array
    {
        return $this->getJson($this->url("delivery/plan?tab=$tab"))->assertOk()->json('data.rows');
    }

    public function test_the_action_plan_logs_what_happened_and_reminds_for_every_active_client(): void
    {
        $this->account->update(['monthly_word_allowance' => null]);
        $piece = $this->piece(['title' => 'Fees', 'stage' => 'approved', 'due_date' => '2027-03-20', 'client_approved_at' => now()]);
        $keyword = TrackedKeyword::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'keyword' => 'lawyer cost']);
        foreach (['2027-02-01' => 15, '2027-02-08' => 9, '2027-02-15' => 2, '2027-02-22' => 2, '2027-03-01' => 12] as $date => $position) {
            KeywordPosition::query()->create(['workspace_id' => $this->space->id, 'tracked_keyword_id' => $keyword->id, 'date' => $date, 'position' => $position, 'source' => 'import']);
        }
        $task = Task::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Broken links', 'status' => 'backlog', 'priority' => 'normal', 'task_type' => 'Audit fix', 'source' => 'manual']);
        $this->as('va')->postJson($this->url("delivery/articles/$piece->id/actions/publish"), ['published_url' => 'https://acorn.example/fees'])->assertOk();
        $this->as('team_leader');
        // Open and undated: listed without a date. Once finished it gets the day it was finished.
        $open = collect($this->rows())->firstWhere('title', 'Broken links');
        $this->assertSame([null, false, null], [$open['due'], $open['done'], $open['flag']]);
        $this->patchJson($this->url("tasks/$task->id/status"), ['status' => 'completed'])->assertSuccessful();
        $rows = collect($this->rows());
        $this->assertSame(['"lawyer cost" entered the top 10', '"lawyer cost" entered the top 3', '"lawyer cost" fell 10 places'], $rows->where('kind', 'ranking')->pluck('title')->all());
        $this->assertSame([['Fees', '2027-03-10', 'Published']], $rows->where('kind', 'event')->map(fn ($row) => [$row['title'], $row['due'], $row['type']])->values()->all());
        $this->assertSame(['2027-03-10', 'Audit fix', true], array_values(array_intersect_key($rows->firstWhere('title', 'Broken links'), array_flip(['due', 'type', 'done']))));
        $this->assertSame('Needs content', $rows->firstWhere('kind', 'reminder')['status'], 'also for a client who pays by the piece');
        $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'April piece', 'status' => 'planned', 'content_type' => 'article', 'due_date' => '2027-04-05']);
        $this->assertNull(collect($this->rows())->firstWhere('kind', 'reminder'));
    }

    public function test_only_open_pieces_can_be_assigned_from_the_plan(): void
    {
        $this->piece(['title' => 'Open', 'stage' => 'not_started', 'due_date' => '2027-03-12', 'assigned_writer_id' => null]);
        $this->piece(['title' => 'Done', 'stage' => 'delivered', 'due_date' => '2027-03-12', 'client_approved_at' => now()]);
        $this->as('team_leader');
        $this->assertSame(['Done' => false, 'Open' => true], collect($this->rows())->where('kind', 'piece')->pluck('can_assign', 'title')->sortKeys()->all());
    }

    public function test_the_client_sees_planned_work_with_flags_and_names_only_when_shown(): void
    {
        $this->piece(['title' => 'Late piece', 'stage' => 'writing', 'due_date' => '2027-03-01', 'word_target' => 900]);
        $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'Planned piece', 'target_keyword' => 'fees', 'notes' => 'INTERNAL', 'angle' => 'INTERNAL', 'status' => 'planned', 'content_type' => 'landing_page', 'due_date' => '2027-03-12', 'assigned_writer_id' => $this->people['writer']->id])->forceFill(['visible_to_client' => true])->save();
        $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'Not released', 'status' => 'planned', 'content_type' => 'article', 'due_date' => '2027-03-12']);
        $plan = $this->as('client')->getJson($this->url('portal/plan'))->assertOk();
        $this->assertSame(['Late piece'], array_column($plan->json('data.overdue'), 'title'));
        $this->assertSame([['Planned piece', 'due_soon']], array_map(fn ($row) => [$row['title'], $row['flag']], $plan->json('data.next')));
        $content = $this->getJson($this->url('portal/content'))->assertOk();
        $this->assertSame([['Late piece', false], ['Planned piece', true]], array_map(fn ($row) => [$row['title'], $row['planned'] ?? false], $content->json('data')));
        foreach ([$plan, $content] as $response) {
            $this->assertStringNotContainsString('INTERNAL', $response->content());
            $this->assertStringNotContainsString('QA Writer', $response->content());
        }
        $this->account->update(['show_writer_names' => true]);
        $this->assertSame('QA Writer', $this->getJson($this->url('portal/plan'))->json('data.next.0.writer'));
    }

    public function test_the_team_leaders_home_page_lists_what_arrived_and_who_has_room(): void
    {
        $this->profile($this->people['writer'], ['hours_per_week' => 10]);
        $piece = $this->piece(['title' => 'Waiting', 'stage' => 'tl_edit', 'word_target' => 1200]);
        $piece->transitions()->create(['workspace_id' => $this->space->id, 'to_stage' => 'tl_edit']);
        $piece->scores()->create(['workspace_id' => $this->space->id, 'score_type' => 'ai', 'overall_score' => 83, 'tier' => 'B', 'article_revision' => $piece->revision]);
        $this->piece(['title' => 'To write', 'stage' => 'writing', 'word_count' => 300, 'word_target' => 1500, 'due_date' => '2027-03-12']);
        $data = $this->as('team_leader')->getJson($this->url('delivery/team'))->assertOk()->json('data');
        $this->assertSame([['Waiting', true, 83, true]], array_map(fn ($row) => [$row['title'], $row['is_new'], $row['ai_score'], $row['ai_score_current']], $data['reviews']));
        $writer = collect($data['writers'])->firstWhere('name', 'QA Writer');
        $this->assertSame([10, 4], [(int) $writer['hours'], $writer['planned_hours']]);
        $this->assertArrayHasKey('satisfaction', $data['clients'][0]);
        $this->travel(2)->days();
        $this->assertFalse($this->getJson($this->url('delivery/team'))->json('data.reviews.0.is_new'));
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('delivery/team'))->assertNoAccess();
        }
    }

    public function test_writers_are_matched_on_what_the_client_calls_its_industry_and_on_free_hours(): void
    {
        $this->account->update(['industry' => 'Family law firm', 'lead_writer_id' => null]);
        $second = User::factory()->create(['name' => 'Second Writer', 'role' => 'writer', 'workspace_id' => $this->space->id]);
        $second->clientAccess()->syncWithoutDetaching([$this->account->id => ['workspace_id' => $this->space->id]]);
        $ratings = ['Industry sector|Legal/ Professional Services' => 8, 'Content type|Blogs (under 2,000 words)' => 6];
        $this->profile($this->people['writer'], ['hours_per_week' => 10, 'preferences' => $ratings]);
        $this->profile($second, ['hours_per_week' => 10, 'preferences' => $ratings]);
        $this->piece(['stage' => 'writing', 'word_count' => 0, 'word_target' => 2400, 'due_date' => '2027-03-12']);
        $piece = $this->piece(['stage' => 'not_started', 'content_type' => 'article', 'assigned_writer_id' => null]);
        $found = $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id/match"))->assertOk()->json('data');
        $this->assertSame([['Second Writer', 8, 6, 10], ['QA Writer', 8, 6, 2]], array_map(fn ($row) => [$row['name'], $row['industry_rating'], $row['type_rating'], $row['free_hours']], $found));
    }

    public function test_industries_and_types_find_their_line_on_the_form(): void
    {
        foreach (['Legal/ Professional Services' => ['Lawyers', 'law', 'Legal services'], 'Health & Beauty' => ['Dental clinic', 'health & beauty'], 'Technology B2B (IT, hosting)' => ['SaaS'], 'DIY/ Home' => ['Lawn and garden care']] as $sector => $names) {
            foreach ($names as $name) {
                $this->assertSame($sector, WriterTopics::sector($name), $name);
            }
        }
        $this->assertNull(WriterTopics::sector('Something else'));
        $this->assertNull(WriterTopics::sector(null));
        $this->assertSame(['Landing Page', 'Pillar Post/ Skyscraper', null], [WriterTopics::type('landing_page'), WriterTopics::type('article', 2500), WriterTopics::type('video')]);
        foreach (['article', 'landing_page', 'category_page', 'white_paper', 'email', 'social'] as $type) {
            $this->assertContains(WriterTopics::type($type), config('writer_preferences')['Content type']);
        }
    }

    public function test_a_type_has_its_standard_process_until_the_workspace_writes_one(): void
    {
        $type = fn () => collect(app(ContentTypeService::class)->all($this->space))->firstWhere('value', 'white_paper');
        $this->assertSame('Fact check, TL edit, design', $type()['steps']);
        app(ContentTypeService::class)->save($this->space, $this->people['admin'], ['name' => 'White paper', 'steps' => 'Ours', 'is_active' => true], 'white_paper');
        $this->assertSame(['Ours', null], [$type()['steps'], $type()['brief']]);
    }

    private function profile(User $user, array $data): void
    {
        WriterProfile::query()->updateOrCreate(['workspace_id' => $this->space->id, 'user_id' => $user->id], $data);
    }
}
