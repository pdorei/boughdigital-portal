<?php

namespace Tests\Feature\Upwork;

use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkRunStatus;
use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Models\User;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * "Check for new jobs": preview and estimate, every disabled state, the
 * queued run the page polls, compare mode, the activity log, and the
 * scheduler that never starts a search on its own.
 */
class UpworkManualCheckTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Queue::fake();
        $this->connectUpwork();
        $this->admin = $this->superAdmin();
    }

    private function preview(array $query = []): array
    {
        return $this->actingAs($this->admin)->getJson('/admin/api/upwork/checks/preview?'.http_build_query($query))->assertOk()->json('data');
    }

    private function start(array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson('/admin/api/upwork/checks', $data);
    }

    /**
     * Runs the queued job the way the worker would.
     */
    private function work(int $runId): void
    {
        app()->call([new DiscoverUpworkJobs('manual', $runId), 'handle']);
    }

    private function checkStatus(int $runId): array
    {
        return $this->actingAs($this->admin)->getJson("/admin/api/upwork/checks/{$runId}")->assertOk()->json('data');
    }

    // --- Preview and estimate ------------------------------------------------------

    public function test_the_preview_estimates_searches_and_details_for_all_or_one_category(): void
    {
        $all = $this->preview();
        // Content and Website: 4 keywords each, one search per keyword, 2 details per search by default.
        $this->assertSame(['searches' => 8, 'details' => 16, 'total' => 24], $all['estimate']);
        $this->assertSame(450, $all['calls_left_today']);
        $this->assertNull($all['blocked_reason']);
        $this->assertSame('all', $all['scope']);

        $this->category('content')->update(['combined_search' => true]);
        $one = $this->preview(['category_id' => $this->category('content')->id]);
        $this->assertSame(['searches' => 1, 'details' => 2, 'total' => 3], $one['estimate']);
        $this->assertCount(2, $one['all_categories']);

        $compare = $this->preview(['category_id' => $this->category('content')->id, 'compare' => 1]);
        $this->assertSame(5, $compare['estimate']['searches'], 'one combined search plus one per keyword');
    }

    public function test_the_estimate_learns_from_recent_runs(): void
    {
        UpworkRun::query()->create(['trigger' => 'manual', 'status' => UpworkRunStatus::Completed, 'started_at' => now()->subDay(), 'search_calls' => 10, 'detail_calls' => 5]);

        $this->assertSame(['searches' => 8, 'details' => 4, 'total' => 12], $this->preview()['estimate']);
    }

    // --- Disabled states -----------------------------------------------------------

    public function test_it_is_blocked_when_upwork_is_not_connected(): void
    {
        PlatformIntegration::query()->where('provider', PlatformIntegrationProvider::Upwork)->update(['status' => IntegrationStatus::Disconnected]);

        $this->assertStringContainsString('not connected', $this->preview()['blocked_reason']);
        $this->start()->assertUnprocessable()->assertJsonValidationErrors(['check']);
        Queue::assertNothingPushed();
    }

    public function test_it_is_blocked_while_a_check_is_queued_or_running(): void
    {
        $this->start()->assertStatus(202);
        $this->travel(6)->minutes();

        $this->assertStringContainsString('already queued or running', $this->preview()['blocked_reason']);
        $this->start()->assertUnprocessable();
        Queue::assertPushed(DiscoverUpworkJobs::class, 1);
    }

    public function test_it_is_blocked_during_a_rate_limit_cooldown(): void
    {
        app(UpworkApiBudget::class)->cooldown();

        $this->assertStringContainsString('rate-limited', $this->preview()['blocked_reason']);
        $this->start()->assertUnprocessable();
    }

    public function test_it_is_blocked_when_the_budget_cannot_cover_the_estimate(): void
    {
        DB::table('upwork_api_usage')->insert(['day' => now(config('upwork.timezone'))->toDateString(), 'calls' => 440, 'discovery_calls' => 440, 'created_at' => now(), 'updated_at' => now()]);

        $all = $this->preview();
        $this->assertSame(10, $all['calls_left_today']);
        $this->assertStringContainsString('needs about 24', $all['blocked_reason']);
        $this->start()->assertUnprocessable();

        // One combined category fits.
        $this->category('content')->update(['combined_search' => true]);
        $this->assertNull($this->preview(['category_id' => $this->category('content')->id])['blocked_reason']);
    }

    public function test_a_second_check_within_five_minutes_is_refused(): void
    {
        $run = $this->start()->assertStatus(202)->json('data.id');
        $this->fakeUpwork([]);
        $this->work($run);

        $this->travel(4)->minutes();
        $this->assertStringContainsString('under 5 minutes', $this->preview()['blocked_reason']);
        $this->start()->assertUnprocessable();

        $this->travel(2)->minutes();
        $this->assertNull($this->preview()['blocked_reason']);
        $this->start()->assertStatus(202);
    }

    public function test_it_is_blocked_without_enabled_categories_or_for_a_disabled_one(): void
    {
        $this->category('website')->update(['enabled' => false]);
        $this->assertStringContainsString('disabled', $this->preview(['category_id' => $this->category('website')->id])['blocked_reason']);
        $this->start(['category_id' => $this->category('website')->id])->assertUnprocessable();

        $this->category('content')->update(['enabled' => false]);
        $this->assertStringContainsString('No category is enabled', $this->preview()['blocked_reason']);
    }

    public function test_compare_needs_one_category(): void
    {
        $this->assertStringContainsString('one category', $this->preview(['compare' => 1])['blocked_reason']);
        $this->start(['compare' => true])->assertUnprocessable();
    }

    public function test_an_unknown_category_is_a_validation_error(): void
    {
        $this->start(['category_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors(['category_id']);
    }

    // --- Queue, polling and result -------------------------------------------------

    public function test_a_check_is_queued_polled_and_finished(): void
    {
        $this->useKeywords(['seo'], ['wordpress']);
        $this->fakeUpwork([
            $this->node('one'),
            $this->node('two', ['title' => 'WordPress site fixes', 'description' => 'Fix a wordpress theme.']),
            $this->node('old', ['posted_minutes_ago' => 500]),
        ]);

        $queued = $this->start()->assertStatus(202)->assertJsonPath('data.status', 'queued')->json('data');
        $this->assertFalse($queued['finished']);
        $this->assertSame('All enabled categories', $queued['scope']);
        Queue::assertPushed(DiscoverUpworkJobs::class, fn (DiscoverUpworkJobs $job) => $job->runId === $queued['id'] && $job->trigger === 'manual');

        $run = UpworkRun::query()->find($queued['id']);
        $this->assertSame($this->admin->id, $run->requested_by);
        $this->assertSame(UpworkRunStatus::Queued, $run->status);

        // The page picks it up after a reload.
        $this->assertSame($queued['id'], $this->preview()['active_run']['id']);

        $this->work($queued['id']);

        $done = $this->checkStatus($queued['id']);
        $this->assertTrue($done['finished']);
        $this->assertSame('completed', $done['status']);
        $this->assertSame(3, $done['found']);
        $this->assertSame(2, $done['new']);
        $this->assertSame(1, $done['skipped']);
        $this->assertSame(1, $done['skipped_by_reason']['too_old']);
        // Two searches and two details calls.
        $this->assertSame(4, $done['calls_used']);
        $this->assertSame(2, UpworkJob::query()->count());
        Queue::assertPushed(ScoreUpworkJob::class, 2);

        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.sync_manual', 'user_id' => $this->admin->id]);
    }

    public function test_a_one_category_check_searches_only_that_category(): void
    {
        $this->useKeywords(['seo'], ['wordpress']);
        $client = $this->fakeUpwork([]);

        $id = $this->start(['category_id' => $this->category('website')->id])->assertStatus(202)->json('data.id');
        $this->assertSame('Website', $this->checkStatus($id)['scope']);
        $this->work($id);

        $this->assertSame(['wordpress'], collect($client->queries)->map->label()->all());
    }

    public function test_the_page_is_told_when_the_worker_does_not_pick_the_check_up(): void
    {
        $id = $this->start()->json('data.id');

        $this->travel(60)->seconds();
        $this->assertFalse($this->checkStatus($id)['worker_stalled']);

        $this->travel(61)->seconds();
        $this->assertTrue($this->checkStatus($id)['worker_stalled']);

        // After 30 minutes it is given up so checking is not blocked for ever.
        $this->travel(30)->minutes();
        $this->assertNull($this->preview()['blocked_reason']);
        $this->assertSame('failed', $this->checkStatus($id)['status']);
    }

    public function test_compare_runs_both_ways_and_reports_the_overlap(): void
    {
        $this->useKeywords(['seo', 'copywriting']);
        $client = $this->fakeUpwork([
            $this->node('both', ['title' => 'SEO copywriting']),
            $this->node('seo-only', ['title' => 'SEO audit', 'description' => 'Audit only.']),
        ]);

        $id = $this->start(['category_id' => $this->category('content')->id, 'compare' => true])->assertStatus(202)->json('data.id');
        $this->work($id);

        $this->assertSame(3, $client->searchCalls, 'one combined search and one per keyword');
        $result = $this->checkStatus($id)['compare_result'];
        $this->assertSame(2, $result['combined']);
        $this->assertSame(2, $result['per_keyword']);
        $this->assertSame(2, $result['overlap']);
        $this->assertSame(0, $result['only_combined']);
        $this->assertSame(0, $result['only_per_keyword']);
        // Each job is stored once.
        $this->assertSame(2, UpworkJob::query()->count());
    }

    public function test_the_old_run_now_endpoint_follows_the_same_rules(): void
    {
        $this->actingAs($this->admin)->postJson('/admin/api/upwork/runs')->assertStatus(202);
        $this->actingAs($this->admin)->postJson('/admin/api/upwork/runs')->assertUnprocessable();
        Queue::assertPushed(DiscoverUpworkJobs::class, 1);
    }

    // --- Scheduler -----------------------------------------------------------------

    public function test_the_scheduler_never_starts_a_search_on_its_own(): void
    {
        // Even with automation switched on in stored settings.
        app(UpworkSettingsService::class)->update(['automation_enabled' => true], $this->admin);

        $this->artisan('schedule:run')->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan('schedule:run')->assertSuccessful();

        Queue::assertNotPushed(DiscoverUpworkJobs::class);
        $this->assertSame(0, UpworkRun::query()->count());
        $this->artisan('schedule:list')->expectsOutputToContain('queue:work --queue=default,outreach,ai,reports,connectors,upwork')->assertSuccessful();
    }
}
