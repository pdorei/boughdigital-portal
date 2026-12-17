<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkRunStatus;
use App\Jobs\Upwork\FireUpworkDiscovery;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Services\Upwork\UpworkRunService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class UpworkDiscoveryFireTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private function automation(bool $on = true, int $interval = 60): void
    {
        app(UpworkSettingsService::class)->update(['automation_enabled' => $on, 'run_interval_minutes' => $interval], $this->superAdmin());
    }

    /**
     * Runs the per-minute scheduler entry exactly as `schedule:run` would.
     */
    private function tick(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'upwork:discover');
        $this->assertNotNull($event, 'The upwork:discover schedule entry is registered.');
        $event->run($this->app);
    }

    private function routines(): Collection
    {
        return collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), '/claude_code/routines/'));
    }

    public function test_nothing_fires_when_automation_is_off_or_the_task_is_not_set_up(): void
    {
        $this->fakeRoutines();
        $this->configureTasks();
        $this->automation(false);
        $this->tick();

        $this->automation(true);
        $this->configureTasks(discovery: false);
        $this->tick();

        $this->assertCount(0, $this->routines());
        $this->assertDatabaseCount('upwork_runs', 0);
    }

    public function test_a_due_run_fires_the_discovery_task_once_with_the_run_id(): void
    {
        $this->fakeRoutines();
        $this->configureTasks();
        $this->automation();

        $this->tick();
        $this->tick(); // the open run blocks a second fire

        $this->assertCount(1, $this->routines());
        $run = UpworkRun::query()->sole();
        $this->assertSame(UpworkRunStatus::Fired, $run->status);
        $this->assertSame('schedule', $run->trigger);
        $this->assertSame('session_01TEST', $run->claude_session_id);
        $this->assertSame('https://claude.ai/code/session_01TEST', $run->claude_session_url);
        $this->assertNotNull($run->fired_at);

        Http::assertSent(fn (Request $request) => $request->url() === self::DISCOVERY_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer '.self::DISCOVERY_TOKEN)
            && $request->hasHeader('anthropic-version', config('services.anthropic.version'))
            && $request->hasHeader('anthropic-beta', 'experimental-cc-routine-2026-04-01')
            && $request->data() === ['text' => "run_id={$run->id}"]);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::APPLY_URL);
    }

    public function test_the_next_run_waits_for_the_interval(): void
    {
        $this->fakeRoutines();
        $this->configureTasks();
        $this->automation(interval: 60);
        $runs = app(UpworkRunService::class);

        UpworkRun::query()->create(['status' => UpworkRunStatus::Completed, 'trigger' => 'schedule', 'started_at' => now()->subMinutes(50), 'finished_at' => now()->subMinutes(45)]);
        $this->assertSame('The next run is not due yet.', $runs->blockedReason(scheduled: true));
        $this->tick();
        $this->assertCount(0, $this->routines());

        $this->travel(11)->minutes();
        $this->assertTrue($runs->isDue());
        $this->tick();
        $this->assertCount(1, $this->routines());
    }

    public function test_the_interval_never_goes_below_30_minutes(): void
    {
        $this->configureTasks();
        $this->automation(interval: 60);

        $this->actingAs($this->superAdmin())->patchJson('/admin/api/settings/upwork', ['run_interval_minutes' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('run_interval_minutes');

        // A value stored before the minimum existed still counts as 30.
        app(UpworkSettingsService::class)->update(['run_interval_minutes' => 5], $this->superAdmin());
        $this->assertSame(30, app(UpworkRunService::class)->intervalMinutes());
    }

    public function test_a_rate_limited_run_waits_for_the_next_interval(): void
    {
        $this->fakeRoutines();
        $this->configureTasks();
        $this->automation(interval: 60);

        UpworkRun::query()->create(['status' => UpworkRunStatus::RateLimited, 'trigger' => 'schedule', 'started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(15)]);

        $this->tick();
        $this->assertCount(0, $this->routines());
        $this->assertFalse(app(UpworkRunService::class)->isDue());
    }

    public function test_an_open_run_times_out_after_45_minutes_and_the_overview_warns(): void
    {
        $this->fakeRoutines();
        $this->configureTasks();
        $this->automation(interval: 60);
        $run = UpworkRun::query()->create(['status' => UpworkRunStatus::Fired, 'trigger' => 'schedule', 'started_at' => now(), 'fired_at' => now()]);

        $this->travel(44)->minutes();
        $this->tick();
        $this->assertSame(UpworkRunStatus::Fired, $run->refresh()->status);
        $this->assertCount(0, $this->routines());

        $this->travel(2)->minutes();
        $this->tick();
        $this->assertSame(UpworkRunStatus::TimedOut, $run->refresh()->status);
        $this->assertSame('timed_out', $run->errors[0]['type']);

        $warnings = $this->actingAs($this->superAdmin())->getJson('/admin/api/upwork/overview')->assertOk()->json('data.warnings');
        $this->assertContains('timed_out', array_column($warnings, 'type'));
    }

    public function test_a_refused_fire_becomes_fire_failed_and_is_not_retried(): void
    {
        $this->fakeRoutines(401);
        $this->configureTasks();
        $this->automation();

        $this->tick();

        $run = UpworkRun::query()->sole();
        $this->assertSame(UpworkRunStatus::FireFailed, $run->status);
        $this->assertSame('not_started', $run->errors[0]['type']);
        $this->assertStringContainsString('HTTP 401', $run->errors[0]['message']);
        $this->assertStringNotContainsString(self::DISCOVERY_TOKEN, json_encode($run->errors));
        $this->assertCount(1, $this->routines());

        // A failed run counts for the interval: no retry on the next minute.
        $this->tick();
        $this->assertCount(1, $this->routines());
    }

    public function test_a_server_error_says_the_task_may_have_started(): void
    {
        $this->fakeRoutines(500);
        $this->configureTasks();

        $run = app(UpworkRunService::class)->fire('manual');

        $this->assertSame(UpworkRunStatus::FireFailed, $run->status);
        $this->assertSame('maybe_started', $run->errors[0]['type']);
        $this->assertStringContainsString('may or may not have started', $run->errors[0]['message']);
        $this->assertCount(1, $this->routines());
    }

    public function test_run_now_queues_a_fire_or_explains_why_not(): void
    {
        Queue::fake();
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson('/admin/api/upwork/runs')
            ->assertUnprocessable()->assertJsonPath('errors.upwork.0', 'Set up the Upwork discovery task in Connections first.');

        $this->configureTasks();
        // Run now works with automation off.
        $this->actingAs($admin)->postJson('/admin/api/upwork/runs')->assertStatus(202);
        Queue::assertPushed(FireUpworkDiscovery::class, fn (FireUpworkDiscovery $job) => $job->trigger === 'manual');

        $this->openRun();
        $this->actingAs($admin)->postJson('/admin/api/upwork/runs')
            ->assertUnprocessable()->assertJsonPath('errors.upwork.0', 'A discovery run is still in progress.');
        Queue::assertPushed(FireUpworkDiscovery::class, 1);
    }

    public function test_the_overview_warns_when_no_jobs_arrive_for_two_intervals(): void
    {
        $this->configureTasks();
        $this->automation(interval: 60);
        UpworkRun::query()->create(['status' => UpworkRunStatus::Completed, 'trigger' => 'schedule', 'started_at' => now()->subMinutes(130), 'finished_at' => now()->subMinutes(125)]);
        $admin = $this->superAdmin();

        $types = fn () => array_column($this->actingAs($admin)->getJson('/admin/api/upwork/overview')->assertOk()->json('data.warnings'), 'type');
        $this->assertContains('no_jobs', $types());

        UpworkJob::query()->create([
            'upwork_job_id' => '~01recent', 'title' => 'Recent', 'url' => 'https://www.upwork.com/jobs/~01recent', 'track' => 'content',
            'job_type' => 'hourly', 'first_seen_at' => now()->subMinutes(20), 'status' => 'new',
        ]);
        $this->assertNotContains('no_jobs', $types());
    }
}
