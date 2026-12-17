<?php

namespace App\Services\Upwork;

use App\Enums\UpworkClaudeTask;
use App\Enums\UpworkRunStatus;
use App\Models\UpworkRun;
use App\Services\Claude\RoutineClient;
use App\Services\Claude\RoutineFireException;
use Illuminate\Support\Facades\Cache;

/**
 * Discovery runs. Laravel creates the run row and fires the Claude discovery
 * task with "run_id=<id>"; the task saves jobs and closes the run through the
 * /mcp/upwork tools (UpworkIntakeService).
 *
 * The fire API has no idempotency key, so a fire happens under a lock, only
 * after the run row exists, and is never retried: a lost answer becomes
 * "fire_failed" and the next scheduled time starts a fresh run.
 */
class UpworkRunService
{
    public function __construct(
        private UpworkSettingsService $settings,
        private RoutineClient $routines,
    ) {}

    public function intervalMinutes(): int
    {
        return max((int) config('upwork.discovery.min_interval_minutes', 30), (int) $this->settings->get('run_interval_minutes', 60));
    }

    /**
     * Why a run cannot start now, or null when it can. The scheduler also
     * needs automation on and the interval passed; "Run now" skips those two.
     */
    public function blockedReason(bool $scheduled): ?string
    {
        if ($scheduled && ! $this->settings->get('automation_enabled')) {
            return 'Automation is off.';
        }

        if (! $this->routines->configured(UpworkClaudeTask::Discovery)) {
            return 'Set up the Upwork discovery task in Connections first.';
        }

        $openCutoff = now()->subMinutes((int) config('upwork.discovery.open_run_blocks_minutes', 30));

        if (UpworkRun::query()->where('status', UpworkRunStatus::Fired)->where('started_at', '>', $openCutoff)->exists()) {
            return 'A discovery run is still in progress.';
        }

        if ($scheduled) {
            $last = UpworkRun::query()->latest('started_at')->first();

            // Every run counts, including rate-limited and failed ones: after an
            // Upwork rate limit nothing starts before the next interval.
            if ($last && $last->started_at->gt(now()->subMinutes($this->intervalMinutes())->addSeconds(30))) {
                return 'The next run is not due yet.';
            }
        }

        return null;
    }

    public function isDue(): bool
    {
        return $this->blockedReason(scheduled: true) === null;
    }

    /**
     * Creates a run and fires the discovery task once. Returns null when the
     * run is blocked or another fire holds the lock.
     */
    public function fire(string $trigger): ?UpworkRun
    {
        $scheduled = $trigger === 'schedule';

        return Cache::lock('upwork:discovery-fire', 120)->get(function () use ($scheduled, $trigger): ?UpworkRun {
            if ($this->blockedReason($scheduled) !== null) {
                return null;
            }

            $run = UpworkRun::query()->create([
                'status' => UpworkRunStatus::Fired,
                'trigger' => $trigger,
                'started_at' => now(),
                'api_calls' => 0,
                'search_calls' => 0,
                'detail_calls' => 0,
            ]);

            try {
                $result = $this->routines->fire(UpworkClaudeTask::Discovery, "run_id={$run->id}");
            } catch (RoutineFireException $exception) {
                $run->addError($exception->kind, $exception->getMessage());
                $run->forceFill(['status' => UpworkRunStatus::FireFailed, 'finished_at' => now()])->save();

                return $run;
            }

            $run->forceFill([
                'fired_at' => now(),
                'claude_session_id' => $result->sessionId,
                'claude_session_url' => $result->sessionUrl,
            ])->save();

            return $run;
        }) ?: null;
    }

    /**
     * Runs still open after the timeout become "timed_out".
     */
    public function timeOutStale(): int
    {
        $runs = UpworkRun::query()
            ->where('status', UpworkRunStatus::Fired)
            ->where('started_at', '<', now()->subMinutes((int) config('upwork.discovery.timeout_minutes', 45)))
            ->get();

        foreach ($runs as $run) {
            $run->addError('timed_out', 'The discovery task did not finish the run within '.config('upwork.discovery.timeout_minutes', 45).' minutes. Open the Claude session to see what happened.');
            $run->forceFill(['status' => UpworkRunStatus::TimedOut, 'finished_at' => now()])->save();
        }

        return $runs->count();
    }
}
