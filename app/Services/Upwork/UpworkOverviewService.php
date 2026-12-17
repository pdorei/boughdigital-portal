<?php

namespace App\Services\Upwork;

use App\Enums\UpworkClaudeTask;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Enums\UpworkRunStatus;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\UpworkRun;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Claude\RoutineClient;

/**
 * Counts for the Upwork overview and the sidebar badges. "Today" uses the
 * business timezone (config upwork.timezone), not the viewer's.
 */
class UpworkOverviewService
{
    public function __construct(
        private UpworkSettingsService $settings,
        private UpworkRunService $runs,
        private RoutineClient $routines,
        private UpworkProposalService $proposals,
        private ClaudeClient $claude,
    ) {}

    /**
     * @return array{review: int, proposals: int}
     */
    public function badges(): array
    {
        return [
            'review' => UpworkJob::query()->where('status', UpworkJobStatus::Review)->count(),
            'proposals' => UpworkProposal::query()->whereIn('status', UpworkProposalStatus::open())->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $settings = $this->settings->settings();
        $startOfDay = now(config('upwork.timezone'))->startOfDay()->utc();
        $runsToday = UpworkRun::query()->where('started_at', '>=', $startOfDay);
        $lastRun = UpworkRun::query()->latest('started_at')->first();
        $badges = $this->badges();

        return [
            'stats' => [
                'jobs_found_today' => UpworkJob::query()->where('first_seen_at', '>=', $startOfDay)->count(),
                'runs_today' => (clone $runsToday)->count(),
                'errors_today' => (clone $runsToday)->whereIn('status', [UpworkRunStatus::Failed, UpworkRunStatus::RateLimited, UpworkRunStatus::FireFailed, UpworkRunStatus::TimedOut])->count(),
                'awaiting_review' => $badges['review'],
                'open_proposals' => $badges['proposals'],
                'sent_today' => UpworkProposal::query()->where('status', UpworkProposalStatus::Sent)->where('sent_at', '>=', $startOfDay)->count(),
                'connects_used_today' => $this->proposals->connectsUsedToday(),
            ],
            'automation' => [
                'enabled' => (bool) $settings['automation_enabled'],
                'interval_minutes' => $this->runs->intervalMinutes(),
                'discovery_task_configured' => $this->routines->configured(UpworkClaudeTask::Discovery),
                'apply_task_configured' => $this->routines->configured(UpworkClaudeTask::Apply),
                'submit_via_claude' => (bool) ($settings['submit_via_claude'] ?? false),
                'run_now_blocked' => $this->runs->blockedReason(scheduled: false),
                'claude_connected' => $this->claude->isConfigured(),
                'claude_budget_remaining_usd' => $this->claude->isConfigured() ? $this->claude->budgetRemaining() : null,
                'connects_blocked' => $this->proposals->connectsBlockedReason($settings['bidding']),
                'next_run_at' => $settings['automation_enabled'] && $lastRun
                    ? $lastRun->started_at->copy()->addMinutes($this->runs->intervalMinutes())->toISOString()
                    : null,
            ],
            'warnings' => $this->warnings($settings, $lastRun),
            'last_run' => $lastRun ? $this->run($lastRun) : null,
            'recent_runs' => UpworkRun::query()->latest('started_at')->limit(15)->get()->map(fn (UpworkRun $run) => $this->run($run))->all(),
        ];
    }

    /**
     * Problems worth a banner: runs that timed out or could not start, and no
     * jobs arriving for two or more intervals while automation is on.
     *
     * @param  array<string, mixed>  $settings
     * @return list<array{type: string, message: string}>
     */
    private function warnings(array $settings, ?UpworkRun $lastRun): array
    {
        $warnings = [];

        if ($lastRun?->status === UpworkRunStatus::TimedOut) {
            $warnings[] = ['type' => 'timed_out', 'message' => 'The last discovery run timed out: the Claude task did not finish it. Open its Claude session to see why.'];
        }

        if ($lastRun?->status === UpworkRunStatus::FireFailed) {
            $warnings[] = ['type' => 'fire_failed', 'message' => 'The last discovery run could not be started. Check the discovery task in Connections.'];
        }

        $interval = $this->runs->intervalMinutes();
        $firstRun = UpworkRun::query()->oldest('started_at')->value('started_at');

        if ($settings['automation_enabled'] && $firstRun && now()->diffInMinutes($firstRun, true) >= 2 * $interval) {
            $lastJobAt = UpworkJob::query()->max('first_seen_at');

            if (! $lastJobAt || now()->diffInMinutes($lastJobAt, true) >= 2 * $interval) {
                $warnings[] = ['type' => 'no_jobs', 'message' => 'No jobs have arrived for '.(2 * $interval).' minutes or more. Check the discovery runs and the Claude task.'];
            }
        }

        return $warnings;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(UpworkRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status->value,
            'trigger' => $run->trigger,
            'started_at' => $run->started_at?->toISOString(),
            'finished_at' => $run->finished_at?->toISOString(),
            'fired_at' => $run->fired_at?->toISOString(),
            'claude_session_url' => $run->claude_session_url,
            'summary' => $run->summary,
            'tool_calls' => count($run->call_log ?? []),
            'search_counts' => $run->search_matches['counts'] ?? null,
            'jobs_found' => $run->jobs_found,
            'jobs_new' => $run->jobs_new,
            'claude_tokens_used' => (int) $run->claude_tokens_used,
            'errors' => array_map(fn (array $error) => ['type' => $error['type'] ?? 'error', 'message' => $error['message'] ?? ''], $run->errors ?? []),
        ];
    }
}
