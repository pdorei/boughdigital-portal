<?php

namespace App\Services\Retention;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\ClientMetric;
use App\Models\ContentGeneration;
use App\Models\DomainSnapshot;
use App\Models\KeywordPosition;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\RetentionRun;
use App\Models\TrackedKeyword;
use App\Models\UpworkJob;
use App\Models\UpworkJobDecision;
use App\Models\UpworkProposal;
use App\Models\UpworkRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Semrush\SemrushData;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds what was received from Upwork and Semrush too long ago, and removes it when a Super Admin switched that on.
 * Until then it only counts. What people wrote, chose or measured themselves is never touched: letters, bids, answers,
 * imported files, followed keywords and figures of Google.
 */
class ProviderDataSweep
{
    /** Stands where the title of a job was. */
    public const REMOVED = 'Job details removed';

    private const EMPTY_JOB = ['description' => null, 'url' => null, 'search_key' => null, 'keyword' => null, 'match_rule' => null, 'contract_type' => null, 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => null, 'experience_level' => null, 'duration' => null, 'skills' => null, 'proposals_count' => null,
        'client_country' => null, 'client_payment_verified' => null, 'client_total_spent' => null, 'client_hire_rate' => null, 'client_rating' => null, 'client_reviews_count' => null, 'screening_questions' => null, 'raw' => null, 'posted_at' => null];

    public function __construct(private ProviderRetention $retention, private ActivityLogger $activity) {}

    /** Once an hour from the schedule: removes, or counts once a day while removal is off. */
    public function due(): void
    {
        foreach (array_keys(ProviderRetention::PROVIDERS) as $provider) {
            $mode = ProviderRetention::settings($provider)['mode'];
            if ($mode === ProviderRetention::DELETE || ! RetentionRun::query()->where('provider', $provider)->where('mode', ProviderRetention::PREVIEW)->where('created_at', '>', now()->subDay())->exists()) {
                // A problem with one service does not keep the other's data longer than allowed.
                rescue(fn () => $this->run($provider, $mode));
            }
        }
    }

    /** What would go now. Changes nothing. */
    public function preview(string $provider, ?User $user = null): RetentionRun
    {
        return $this->run($provider, ProviderRetention::PREVIEW, $user);
    }

    /** Removes what has expired. Only when a Super Admin switched removal on. */
    public function remove(string $provider, User $user): RetentionRun
    {
        abort_unless($user->isSuperAdmin() && ProviderRetention::settings($provider)['mode'] === ProviderRetention::DELETE, 403);

        return $this->run($provider, ProviderRetention::DELETE, $user);
    }

    /** @return list<array{key: string, label: string, stored: int, expired: int}> */
    public function stock(string $provider): array
    {
        $expired = $this->count($provider, ProviderRetention::expiry($provider));

        return array_map(fn (array $row) => ['key' => $row['key'], 'label' => $row['label'], 'stored' => $row['count'], 'expired' => $expired[$row['key']]['count'] ?? 0], array_values($this->count($provider, now()->addDay()->toImmutable())));
    }

    private function run(string $provider, string $mode, ?User $user = null): RetentionRun
    {
        $lock = Cache::lock("retention:$provider", 600);
        abort_unless($lock->get(), 409, 'This is already running. Try again in a minute.');
        $before = ProviderRetention::expiry($provider);
        $counts = [];
        $error = null;
        try {
            if ($mode === ProviderRetention::DELETE) {
                $this->visit($provider, $before, function (string $key, string $label, Builder $query, Closure $remove) use (&$counts): void {
                    $counts[$key] = ($counts[$key] ?? 0) + $remove($query);
                });
                $this->retention->removed($provider);
            } else {
                $counts = array_map(fn (array $row) => $row['count'], $this->count($provider, $before));
            }
        } catch (Throwable $exception) {
            // The next run goes on where this one stopped.
            $error = class_basename($exception);
            Log::error('Expired outside data was not removed.', ['service' => $provider, 'reason' => $exception->getMessage()]);
        } finally {
            $lock->release();
        }
        $total = array_sum($counts);
        $run = new RetentionRun(['provider' => $provider, 'mode' => $mode, 'hours' => ProviderRetention::settings($provider)['hours'], 'counts' => array_filter($counts) ?: null, 'total' => $total, 'error' => $error, 'user_id' => $user?->id]);
        // An hourly run without anything to do is no news.
        if ($user || $total || $error || $mode === ProviderRetention::PREVIEW) {
            $this->platform($user, fn () => $run->save());
        }
        if ($mode === ProviderRetention::DELETE && $total && ! $error) {
            $this->platform($user, fn () => $this->activity->log(ActivityEvent::ProviderDataRemoved, null, $user, null, ['service' => ProviderRetention::PROVIDERS[$provider], 'records' => $total]));
        }

        return $run;
    }

    /** @return array<string, array{key: string, label: string, count: int}> */
    private function count(string $provider, CarbonImmutable $before): array
    {
        $rows = [];
        $this->visit($provider, $before, function (string $key, string $label, Builder $query) use (&$rows): void {
            $rows[$key] = ['key' => $key, 'label' => $label, 'count' => ($rows[$key]['count'] ?? 0) + $query->count()];
        });

        return $rows;
    }

    /**
     * Every kind of data in the context that may see it: Upwork for the platform, Semrush one workspace after another.
     *
     * @param  Closure(string, string, Builder, Closure(Builder): int): void  $do
     */
    private function visit(string $provider, CarbonImmutable $before, Closure $do): void
    {
        if ($provider === ProviderRetention::SEMRUSH) {
            foreach (Workspace::query()->orderBy('id')->pluck('id') as $workspace) {
                DatabaseContext::forWorkspace($workspace, fn () => array_map(fn (array $kind) => $do(...$kind), $this->semrush($workspace, $before)));
            }

            return;
        }
        DatabaseContext::forPlatform(fn () => array_map(fn (array $kind) => $do(...$kind), $this->upwork($before)));
        // Only a Super Admin may change the activity log. New entries hold nothing of the job.
        if (auth()->user()?->isSuperAdmin()) {
            $do(...$this->log($before));
        }
    }

    private function upwork(CarbonImmutable $before): array
    {
        return [
            // The decisions about a job go with it.
            ['jobs', 'Jobs without a proposal', UpworkJob::query()->where('first_seen_at', '<', $before)->whereDoesntHave('proposal'), fn (Builder $query) => $query->delete()],
            ['job_details', 'Details of jobs with a proposal', UpworkJob::query()->where('first_seen_at', '<', $before)->whereHas('proposal')->where('title', '!=', self::REMOVED), $this->emptyJobs(...)],
            // They came with the job, however much later the proposal was written.
            ['questions', 'Questions of clients', UpworkProposal::query()->where(fn (Builder $q) => $q->where('created_at', '<', $before)->orWhereHas('job', fn (Builder $job) => $job->where('first_seen_at', '<', $before)))->whereRaw('screening_answers::text ~ ?', ['"question": "[^"]']), fn (Builder $query) => $this->eachRow($query, fn (UpworkProposal $proposal) => $proposal->forceFill(['screening_answers' => array_map(fn (array $row) => [...$row, 'question' => ''], $proposal->screening_answers)])->saveQuietly())],
            ['proposal_states', 'Replies, results and contracts', UpworkProposal::query()->whereRaw('coalesce(upwork_read_at, created_at) < ?', [$before])->where(fn (Builder $q) => $q->whereNotNull('call_log')->orWhere(fn (Builder $any) => $any->whereAny(UpworkProposal::FROM_UPWORK, '!=', null))), fn (Builder $query) => $query->update([...array_fill_keys(UpworkProposal::FROM_UPWORK, null), 'call_log' => null, 'upwork_read_at' => null])],
            ['runs', 'Notes of checks', UpworkRun::query()->where('started_at', '<', $before)->where(fn (Builder $q) => $q->whereNotNull('call_log')->orWhereNotNull('summary')->orWhereRaw("errors::text like '%upwork_job_id%'")), fn (Builder $query) => $this->eachRow($query, fn (UpworkRun $run) => $run->forceFill(['call_log' => null, 'summary' => null, 'errors' => array_map(fn (array $error) => [...$error, 'context' => array_diff_key($error['context'] ?? [], ['upwork_job_id' => 1])], $run->errors ?? [])])->saveQuietly())],
        ];
    }

    /** Our letter, bid and result stay. What the client wrote, and what was concluded from it, goes. */
    private function emptyJobs(Builder $query): int
    {
        return DB::transaction(function () use ($query): int {
            $ids = $query->pluck('id');
            UpworkJobDecision::query()->whereIn('upwork_job_id', $ids)->update(['reason' => null, 'red_flags' => null, 'analysis' => null, 'fit_score' => null]);

            return UpworkJob::query()->whereIn('id', $ids)->update([...self::EMPTY_JOB, 'title' => self::REMOVED, 'upwork_job_id' => DB::raw("'removed-' || id")]);
        });
    }

    private function log(CarbonImmutable $before): array
    {
        return ['activity', 'Job titles in older activity', ActivityLog::query()->where('action', 'like', 'upwork.%')->where('created_at', '<', $before)->whereRaw("jsonb_exists_any(details::jsonb, array['job_title', 'upwork_job_id'])"),
            fn (Builder $query) => $query->toBase()->update(['details' => DB::raw("details::jsonb - 'job_title' - 'upwork_job_id'")])];
    }

    private function semrush(int $workspace, CarbonImmutable $before): array
    {
        $gone = fn (Builder $query) => $query->delete();

        return [
            ['positions', 'Keyword positions', KeywordPosition::query()->where('workspace_id', $workspace)->whereIn('source', SemrushData::SOURCES)->where('updated_at', '<', $before), $gone],
            // After the positions, so a keyword that has none left can go as well.
            ['keywords', 'Keywords and their figures', TrackedKeyword::query()->where('workspace_id', $workspace)->where('semrush_at', '<', $before), fn (Builder $query) => $this->eachRow($query, fn (TrackedKeyword $keyword) => $this->expireKeyword($keyword, $before))],
            ['metrics', 'Traffic and keyword counts by day', ClientMetric::query()->where('workspace_id', $workspace)->where('source', 'semrush')->where('updated_at', '<', $before), $gone],
            ['snapshots', 'Monthly figures of domains', DomainSnapshot::query()->where('workspace_id', $workspace)->where('created_at', '<', $before), $gone],
            ['leads', 'Search figures of leads', Lead::query()->where('workspace_id', $workspace)->where('semrush_at', '<', $before), fn (Builder $query) => $this->eachRow($query, fn (Lead $lead) => $lead->forceFill([...array_fill_keys(array_intersect($lead->semrush_fields ?? Lead::SEARCH_FIGURES, Lead::SEARCH_FIGURES), null), 'semrush_at' => null, 'semrush_fields' => null])->saveQuietly())],
            ['proposals', 'Search figures on proposal pages', LeadProposal::query()->where('workspace_id', $workspace)->whereNotNull('semrush_snapshot')->whereRaw("coalesce(nullif(semrush_snapshot->>'checked_at', '')::timestamp, updated_at) < ?", [$before])->where(fn (Builder $q) => $q->where('semrush_snapshot->source', 'semrush')->orWhere('semrush_snapshot->from_semrush', true)), fn (Builder $query) => $query->update(['semrush_snapshot' => null])],
            // The text a person accepted was saved elsewhere. This is what Claude and the portal prepared for it.
            ['drafts', 'Figures behind plans and strategies', ContentGeneration::query()->where('workspace_id', $workspace)->whereIn('kind', ['plan', 'strategy'])->whereIn('status', ['done', 'failed'])->whereNotNull('result')->where('created_at', '<', $before), fn (Builder $query) => $query->update(['result' => null])],
        ];
    }

    private function expireKeyword(TrackedKeyword $keyword, CarbonImmutable $before): void
    {
        SemrushData::expire($keyword, $before);
        // Nobody typed, imported or followed it, and Semrush has not named it again.
        $keyword->from_semrush && ! $keyword->is_tracked && ! $keyword->semrush_fields && ! $keyword->positions()->exists() ? $keyword->delete() : $keyword->saveQuietly();
    }

    private function eachRow(Builder $query, Closure $change): int
    {
        $done = 0;
        $query->chunkById(200, function ($rows) use ($change, &$done): void {
            DB::transaction(fn () => $rows->each(fn ($row) => $change($row)));
            $done += $rows->count();
        });

        return $done;
    }

    private function platform(?User $user, Closure $work): mixed
    {
        return $user ? $work() : DatabaseContext::forPlatform($work);
    }
}
