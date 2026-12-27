<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Enums\UpworkRunStatus;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\UpworkRun;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Integrations\PlatformIntegrationService;

/**
 * Counts for the Upwork overview. "Today" uses the configured business timezone.
 */
class UpworkOverviewService
{
    public function __construct(
        private PlatformIntegrationService $integrations,
        private UpworkSettingsService $settings,
        private UpworkProposalService $proposals,
        private ClaudeClient $claude,
        private UpworkApiBudget $budget,
        private UpworkCapabilities $capabilities,
    ) {}

    /** Sidebar counts. @return array{review: int, proposals: int} */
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
        $interval = max((int) config('upwork.min_run_interval_minutes', 60), (int) $settings['run_interval_minutes']);

        return [
            'stats' => [
                'jobs_found_today' => UpworkJob::query()->where('first_seen_at', '>=', $startOfDay)->count(),
                'runs_today' => (clone $runsToday)->count(),
                'errors_today' => (clone $runsToday)->whereIn('status', UpworkRunStatus::withErrors())->count(),
                // Every Upwork call today (discovery, tokens, tests, checks, Apply), not just runs.
                'api_calls_today' => $this->budget->usage()['calls'],
                'awaiting_review' => UpworkJob::query()->where('status', UpworkJobStatus::Review)->count(),
                'open_proposals' => UpworkProposal::query()->whereIn('status', UpworkProposalStatus::open())->count(),
                'unknown_proposals' => UpworkProposal::query()->where('status', UpworkProposalStatus::SubmissionUnknown)->count(),
                'sent_today' => UpworkProposal::query()->where('status', UpworkProposalStatus::Sent)->where('sent_at', '>=', $startOfDay)->count(),
                'connects_used_today' => $this->proposals->connectsUsedToday(),
            ],
            'automation' => [
                // Off unless the server setting allows it (config upwork.automatic_checking).
                'enabled' => (bool) config('upwork.automatic_checking', false) && (bool) $settings['automation_enabled'],
                'automatic_available' => (bool) config('upwork.automatic_checking', false),
                'enabled_categories' => UpworkCategory::query()->enabled()->count(),
                'interval_minutes' => $interval,
                'upwork_connected' => $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected(),
                'claude_connected' => $this->claude->isConfigured(),
                'claude_budget_remaining_usd' => $this->claude->isConfigured() ? $this->claude->budgetRemaining() : null,
                'driver' => UpworkDriver::configured(),
                'driver_problem' => UpworkDriver::problem(),
                'apply_enabled' => (bool) ($settings['apply']['enabled'] ?? false),
                'api_budget' => $this->budget->summary(),
                'connects_blocked' => $this->proposals->connectsBlockedReason($settings['bidding']),
                'next_run_at' => config('upwork.automatic_checking', false) && $settings['automation_enabled'] && $lastRun
                    ? $lastRun->started_at->copy()->addMinutes($interval)->toISOString()
                    : null,
            ],
            'connection' => $this->capabilities->summary(),
            'last_run' => $lastRun ? $this->run($lastRun) : null,
            'recent_runs' => UpworkRun::query()->with('category:id,name')->latest('started_at')->limit(15)->get()->map(fn (UpworkRun $run) => $this->run($run))->all(),
        ];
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
            'api_calls' => $run->api_calls,
            'search_calls' => (int) $run->search_calls,
            'detail_calls' => (int) $run->detail_calls,
            'scope' => $run->category?->name ?? ($run->trigger === 'manual' ? 'All enabled categories' : null),
            'skipped' => (int) ($run->search_matches['skipped_total'] ?? 0),
            'compare' => $run->search_matches['compare'] ?? null,
            'applied_skipped' => (int) ($run->search_matches['applied_skipped'] ?? 0),
            'jobs_found' => $run->jobs_found,
            'jobs_new' => $run->jobs_new,
            'claude_tokens_used' => (int) $run->claude_tokens_used,
            'errors' => array_map(fn (array $error) => ['type' => $error['type'] ?? 'error', 'message' => $error['message'] ?? ''], $run->errors ?? []),
        ];
    }
}
