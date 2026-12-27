<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkRunStatus;
use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Retention\ProviderRetention;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * "Check for new jobs": a Super Admin starts one check for all enabled
 * categories or one category. The check is queued (it runs in the worker
 * the scheduler starts every minute) and the page polls status().
 *
 * It cannot start while a check is queued or running, during a rate-limit
 * cooldown, when Upwork is not connected, when today's budget cannot cover
 * the estimate, or within 5 minutes of the last manual check. The server
 * enforces this; the dialog only shows it.
 */
class UpworkManualCheckService
{
    private const LOCK = 'upwork:manual-check';

    public function __construct(
        private UpworkJobDiscoveryService $discovery,
        private UpworkApiBudget $budget,
        private PlatformIntegrationService $integrations,
        private ActivityLogger $activity,
    ) {}

    /**
     * What the dialog shows: estimate, calls left and why it is disabled.
     *
     * @return array<string, mixed>
     */
    public function preview(?int $categoryId, bool $compare = false): array
    {
        $categories = $this->categories($categoryId);
        $searches = $this->discovery->searchCount($categories, $compare);
        $details = $this->estimatedDetails($searches);
        $remaining = $this->budget->remaining('search');

        return [
            'scope' => $categoryId ? 'category' : 'all',
            'categories' => $categories->map(fn (UpworkCategory $category) => ['id' => $category->id, 'name' => $category->name, 'combined_search' => $category->combined_search])->values()->all(),
            // Every enabled category, for the scope picker.
            'all_categories' => $categoryId === null ? null : $this->categories(null)->map(fn (UpworkCategory $category) => ['id' => $category->id, 'name' => $category->name, 'combined_search' => $category->combined_search])->values()->all(),
            'compare' => $compare,
            'estimate' => ['searches' => $searches, 'details' => $details, 'total' => $searches + $details],
            'calls_left_today' => $remaining,
            'blocked_reason' => $this->blockedReason($categoryId, $compare, $categories, $searches + $details, $remaining),
            'active_run' => ($active = $this->activeRun()) ? $this->status($active) : null,
            'last_run' => ($last = UpworkRun::query()->where('trigger', 'manual')->latest('id')->first()) ? $this->status($last) : null,
        ];
    }

    /**
     * Queues the check and returns its status. Throws a 422 with the reason
     * when it cannot start.
     *
     * @return array<string, mixed>
     */
    public function start(User $user, ?int $categoryId, bool $compare = false): array
    {
        $lock = Cache::lock(self::LOCK, 10);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['check' => 'A check is being started. Try again in a moment.']);
        }

        try {
            $categories = $this->categories($categoryId);
            $searches = $this->discovery->searchCount($categories, $compare);
            $estimate = $searches + $this->estimatedDetails($searches);

            if ($reason = $this->blockedReason($categoryId, $compare, $categories, $estimate, $this->budget->remaining('search'))) {
                throw ValidationException::withMessages(['check' => $reason]);
            }

            $run = UpworkRun::query()->create([
                'status' => UpworkRunStatus::Queued,
                'trigger' => 'manual',
                'upwork_category_id' => $categoryId,
                'requested_by' => $user->id,
                'queued_at' => now(),
                'started_at' => now(),
                'compare_modes' => $compare,
                'api_calls' => 0,
                'search_calls' => 0,
                'detail_calls' => 0,
            ]);
        } finally {
            $lock->release();
        }

        DiscoverUpworkJobs::dispatch('manual', $run->id);

        return $this->status($run);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(UpworkRun $run): array
    {
        $run->loadMissing('category:id,name');
        $summary = $run->search_matches ?? [];
        $stalledAfter = (int) config('upwork.manual_check.worker_stalled_after_seconds', 120);
        $finished = ! in_array($run->status, [UpworkRunStatus::Queued, UpworkRunStatus::Running], true);

        return [
            'id' => $run->id,
            'status' => $run->status->value,
            'finished' => $finished,
            'scope' => $run->category?->name ?? 'All enabled categories',
            'compare' => $run->compare_modes,
            'queued_at' => $run->queued_at?->toISOString(),
            'finished_at' => $run->finished_at?->toISOString(),
            'worker_stalled' => $run->status === UpworkRunStatus::Queued && $run->queued_at !== null && $run->queued_at->lt(now()->subSeconds($stalledAfter)),
            'found' => (int) $run->jobs_found,
            'new' => (int) $run->jobs_new,
            'skipped' => (int) ($summary['skipped_total'] ?? 0),
            'skipped_by_reason' => $summary['skipped'] ?? null,
            'calls_used' => (int) $run->api_calls,
            'compare_result' => $summary['compare'] ?? null,
            'errors' => array_map(fn (array $error) => $error['message'], $run->errors ?? []),
            'result' => $finished ? self::result($run) : null,
        ];
    }

    /** What a finished check means, in one or two sentences. */
    public static function result(UpworkRun $run): ?string
    {
        $summary = $run->search_matches ?? [];
        $labels = ['too_old' => 'too old', 'applied' => 'already applied to', 'filtered' => 'outside the filters', 'already_known' => 'found earlier'];
        $skipped = collect($summary['skipped'] ?? [])->filter()->map(fn (int $count, string $reason) => $count.' '.($labels[$reason] ?? $reason))->implode(', ');

        $text = match (true) {
            $run->status === UpworkRunStatus::RateLimited => 'Upwork asked the portal to slow down, so the check stopped. Jobs found before that are kept.',
            $run->status === UpworkRunStatus::Failed => 'The check failed. Jobs found before that are kept.',
            (int) $run->search_calls === 0 => 'Nothing was searched.',
            (int) $run->jobs_found === 0 => 'Upwork has no jobs for these keywords and filters right now. Try fewer words in a keyword, or wider filters.',
            (int) $run->jobs_new === 0 => "Nothing new. Every job was skipped: $skipped.",
            default => null,
        };
        $more = empty($summary['cut_off']) ? null : 'There were more jobs than the portal reads at once for: '.implode(', ', $summary['cut_off']).'. Use narrower keywords or filters.';

        return implode(' ', array_filter([$text, $more])) ?: null;
    }

    /**
     * Scores jobs a check stored before it broke, so none is left without a decision.
     */
    public function scoreLeftOver(UpworkRun $run): void
    {
        UpworkJob::query()->where('upwork_run_id', $run->id)->where('status', UpworkJobStatus::New)->orderBy('id')->pluck('id')
            ->each(fn (int $id) => ScoreUpworkJob::dispatch($id));
    }

    /**
     * Logs a finished manual check (called by the queued job).
     */
    public function logFinished(UpworkRun $run): void
    {
        if ($run->trigger !== 'manual') {
            return;
        }

        $run->loadMissing(['category:id,name,slug', 'requester']);

        $this->activity->log(ActivityEvent::UpworkSyncManual, null, $run->requester, null, [
            'run_id' => $run->id,
            'scope' => $run->category?->slug ?? 'all',
            'compare' => $run->compare_modes,
            'status' => $run->status->value,
            'found' => (int) $run->jobs_found,
            'new' => (int) $run->jobs_new,
            'skipped' => (int) ($run->search_matches['skipped_total'] ?? 0),
            'calls_used' => (int) $run->api_calls,
        ]);
    }

    /**
     * Ends checks nobody picked up within 30 minutes, and checks that broke
     * off without an answer, so neither blocks checking or looks busy for ever.
     */
    public function abandonStale(): void
    {
        UpworkRun::query()
            ->where('status', UpworkRunStatus::Queued)
            ->where('queued_at', '<', now()->subMinutes(30))
            ->get()
            ->each(function (UpworkRun $run): void {
                $run->addError('worker_not_running', 'Nothing picked up this check within 30 minutes. Check that the cron job runs the scheduler.');
                $run->forceFill(['status' => UpworkRunStatus::Failed, 'finished_at' => now()])->save();
            });

        // A check may take 10 minutes (DiscoverUpworkJobs::$timeout), so after 30 it no longer runs.
        UpworkRun::query()
            ->where('status', UpworkRunStatus::Running)
            ->where('started_at', '<', now()->subMinutes(30))
            ->get()
            ->each(function (UpworkRun $run): void {
                $run->addError('stopped', 'The check stopped before it was finished. The server or the worker may have been restarted.');
                $run->forceFill(['status' => UpworkRunStatus::Failed, 'finished_at' => now(), 'jobs_new' => UpworkJob::query()->where('upwork_run_id', $run->id)->count()])->save();
                $this->scoreLeftOver($run);
            });
    }

    /**
     * @param  Collection<int, UpworkCategory>  $categories
     */
    private function blockedReason(?int $categoryId, bool $compare, Collection $categories, int $estimate, int $remaining): ?string
    {
        if (! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return 'Upwork is not connected. Connect it in Connections first.';
        }

        if ($problem = UpworkDriver::problem()) {
            return $problem;
        }

        if (! UpworkDriver::usesFixtures() && $reason = ProviderRetention::blocked(ProviderRetention::UPWORK)) {
            return $reason;
        }

        if ($compare && $categoryId === null) {
            return 'Compare search modes works on one category at a time.';
        }

        if ($categories->isEmpty()) {
            return $categoryId ? 'This category is disabled.' : 'No category is enabled. Enable one in Upwork > Categories.';
        }

        if ($categories->every(fn (UpworkCategory $category) => $category->keywordList() === [])) {
            return 'The chosen categories have no keywords.';
        }

        $this->abandonStale();

        if ($this->activeRun()) {
            return 'A check is already queued or running.';
        }

        if ($until = $this->budget->coolingDownUntil()) {
            return 'Upwork rate-limited the account. Checking resumes at '.$until->setTimezone(config('upwork.timezone'))->format('H:i').'.';
        }

        if ($estimate > $remaining) {
            return "This check needs about {$estimate} Upwork API calls, but only {$remaining} are left for searches today.";
        }

        $minutes = (int) config('upwork.manual_check.min_minutes_between', 5);
        $last = UpworkRun::query()->where('trigger', 'manual')->whereNotNull('queued_at')->latest('queued_at')->first();

        if ($last && $last->queued_at->gt(now()->subMinutes($minutes))) {
            $wait = (int) ceil(now()->diffInSeconds($last->queued_at->copy()->addMinutes($minutes)) / 60);

            return "The last check was under {$minutes} minutes ago. Try again in {$wait} minute".($wait === 1 ? '' : 's').'.';
        }

        return null;
    }

    private function activeRun(): ?UpworkRun
    {
        return UpworkRun::query()
            ->whereIn('status', [UpworkRunStatus::Queued, UpworkRunStatus::Running])
            // A run marked running for more than 30 minutes crashed; it no longer blocks.
            ->where('started_at', '>', now()->subMinutes(30))
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, UpworkCategory>
     */
    private function categories(?int $categoryId): Collection
    {
        return UpworkCategory::query()->enabled()->ordered()
            ->when($categoryId, fn ($query, $id) => $query->whereKey($id))
            ->get();
    }

    /**
     * Details calls are one per new job that passes the hard rules: the
     * average per search over the last 10 finished checks, capped.
     */
    private function estimatedDetails(int $searches): int
    {
        $runs = UpworkRun::query()
            ->whereNotIn('status', [UpworkRunStatus::Queued->value, UpworkRunStatus::Running->value])
            ->where('search_calls', '>', 0)
            ->latest('id')
            ->limit(10)
            ->get(['search_calls', 'detail_calls']);

        $perSearch = $runs->isEmpty()
            ? (float) config('upwork.manual_check.default_details_per_search', 2)
            : $runs->sum('detail_calls') / max(1, $runs->sum('search_calls'));

        return (int) ceil($searches * min($perSearch, (float) config('upwork.manual_check.max_details_per_search', 5)));
    }
}
