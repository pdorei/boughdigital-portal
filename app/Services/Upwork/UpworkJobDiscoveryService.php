<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkRunStatus;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Retention\ProviderRetention;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\Client\UpworkJobData;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\Client\UpworkScopeException;
use App\Services\Upwork\Client\UpworkSearchQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * One discovery run (a manual "Check for new jobs"; automatic runs are off by default),
 * in two phases:
 *
 * 1. Search: for each enabled category (or the one chosen), either one
 *    combined search with all its keywords (category switch "One combined
 *    search") or one search per keyword. A keyword shared by two categories
 *    is searched once (the first category wins). Results are filtered in code
 *    with the category's search filters (UpworkSearchFilters), de-duplicated
 *    by upwork_job_id across searches and runs, and old jobs are dropped.
 *    "Compare search modes" runs one category both ways and records found /
 *    overlap / only-in-each.
 * 2. Details: each new job that passes the hard rules gets one job-details
 *    call (screening questions, payment verification, contract type).
 *
 * Jobs Upwork marks as already applied to (search result "applied") are
 * skipped, so nothing is drafted for a job sent directly on Upwork.
 *
 * Both kinds of call are counted on the run and in the daily API budget
 * (UpworkApiBudget): discovery stops at 450 calls a day, leaving the rest of
 * the 500 for token refreshes, tests, checks and Apply. A rate limit in either
 * phase ends the run at once, with no retry, and starts a cooldown during
 * which no run starts. Before any call, the schema-check lock must be open
 * for discovery.
 *
 * A search reads the next page only while its jobs can still be new enough, up
 * to upwork.max_pages_per_search. Every page is one call.
 *
 * Final status: Failed when every search failed, the token was rejected, a
 * scope is missing or something unexpected broke; Partial when the run
 * finished but recorded errors (failed keywords or details, partial data,
 * the call cap); RateLimited; otherwise Completed.
 */
class UpworkJobDiscoveryService
{
    public function __construct(
        private UpworkClient $client,
        private UpworkSettingsService $settings,
        private PlatformIntegrationService $integrations,
        private UpworkHardRules $rules,
        private UpworkApiBudget $budget,
        private UpworkSchemaCheck $schema,
    ) {}

    /**
     * Why a run cannot start now (cooldown, budget, driver), or null. Used by
     * the scheduler and by "Run now".
     */
    public function blockedReason(): ?string
    {
        if ($problem = UpworkDriver::problem()) {
            return $problem;
        }

        // Fixtures are invented, so the terms of Upwork do not apply to them.
        if (! UpworkDriver::usesFixtures() && $reason = ProviderRetention::blocked(ProviderRetention::UPWORK)) {
            return $reason;
        }

        if ($until = $this->budget->coolingDownUntil()) {
            return 'Upwork rate limit: no run until '.$until->setTimezone(config('upwork.timezone'))->format('H:i').'.';
        }

        if (! $this->budget->allows('search')) {
            return 'Discovery has used its share of today\'s Upwork API budget ('.$this->budget->discoveryLimit().' calls).';
        }

        return null;
    }

    /**
     * Whether the scheduler should start a run now.
     */
    public function isDue(): bool
    {
        // Off on the server by default: only manual checks run.
        if (! config('upwork.automatic_checking', false)) {
            return false;
        }

        $settings = $this->settings->settings();

        if (! $settings['automation_enabled'] || ! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return false;
        }

        if ($this->blockedReason() !== null) {
            return false;
        }

        $last = UpworkRun::query()->latest('started_at')->first();

        if (! $last) {
            return true;
        }

        // A run that is still marked running blocks a new one for up to 30 minutes.
        if ($last->status === UpworkRunStatus::Running && $last->started_at->gt(now()->subMinutes(30))) {
            return false;
        }

        return $last->started_at->lte(now()->subMinutes($this->intervalMinutes($settings))->addSeconds(30));
    }

    /**
     * The configured interval, never below the minimum (stored settings from
     * before the minimum was raised are clamped here too).
     *
     * @param  array<string, mixed>  $settings
     */
    public function intervalMinutes(array $settings): int
    {
        return max((int) config('upwork.min_run_interval_minutes', 60), (int) $settings['run_interval_minutes']);
    }

    /**
     * Runs one check. $run is the queued row of a manual check; without it a
     * new row is created (tests, the scheduler).
     *
     * @return array{run: UpworkRun, new_job_ids: list<int>}
     */
    public function run(string $trigger = 'manual', ?UpworkRun $run = null): array
    {
        $settings = $this->settings->settings();
        $attributes = ['status' => UpworkRunStatus::Running, 'started_at' => now(), 'api_calls' => 0, 'search_calls' => 0, 'detail_calls' => 0];
        if ($run) {
            $run->forceFill($attributes)->save();
        } else {
            $run = UpworkRun::query()->create(['trigger' => $trigger, ...$attributes]);
        }

        $maxCalls = (int) config('upwork.max_api_calls_per_run', 60);
        $maxAge = (int) $settings['fit']['max_job_age_minutes'];
        $stats = new UpworkRunStats;
        if ((bool) $run->compare_modes) {
            $stats->compared();
        }
        /** @var list<UpworkJob> $newJobs */
        $newJobs = [];
        $status = UpworkRunStatus::Completed;
        $searchesOk = 0;

        if ($blocked = $this->blockedReason()) {
            $run->addError($this->budget->coolingDownUntil() ? 'rate_limited' : 'daily_budget', $blocked);
            $this->finish($run, $this->budget->coolingDownUntil() ? UpworkRunStatus::RateLimited : UpworkRunStatus::Partial, $stats, []);

            return ['run' => $run, 'new_job_ids' => []];
        }

        $categories = $this->categoriesFor($run);

        if ($categories->isEmpty()) {
            $run->addError('no_categories', $run->upwork_category_id ? 'The chosen category is disabled or was removed.' : 'No category is enabled.');
            $this->finish($run, UpworkRunStatus::Failed, $stats, []);

            return ['run' => $run, 'new_job_ids' => []];
        }

        try {
            if ($locked = $this->schema->lockReason('discovery', UpworkSchemaCheck::JOB_SECONDS)) {
                $run->addError('schema_locked', $locked);
                $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, $locked);
                $this->finish($run, UpworkRunStatus::Failed, $stats, []);

                return ['run' => $run, 'new_job_ids' => []];
            }

            $queries = $this->queries($settings, $categories, (bool) $run->compare_modes);
            while ($query = array_shift($queries)) {
                if ($run->api_calls >= $maxCalls) {
                    $run->addError('api_call_cap', "Stopped after {$maxCalls} API calls (per-run cap).");
                    break;
                }

                if (! $this->budget->allows('search')) {
                    $run->addError('daily_budget', 'Stopped: discovery reached its share of today\'s Upwork API budget ('.$this->budget->discoveryLimit().' calls).');
                    break;
                }

                $run->api_calls++;
                $run->search_calls++;

                try {
                    $results = $this->client->searchJobs($query);
                } catch (UpworkRateLimitedException|UpworkAuthenticationException|UpworkScopeException $exception) {
                    // A missing scope affects every keyword the same way, so the run stops.
                    throw $exception;
                } catch (UpworkBudgetExceededException $exception) {
                    // Nothing was sent: undo the count and stop the run.
                    $run->api_calls--;
                    $run->search_calls--;
                    $run->addError('daily_budget', $exception->getMessage());
                    break;
                } catch (UpworkApiException $exception) {
                    $run->addError('api_error', $exception->getMessage(), ['keyword' => $query->label(), 'category' => $query->category->slug]);

                    continue;
                }

                $searchesOk++;
                $cursor = $this->client->nextCursor();
                $this->recordWarnings($run, ['keyword' => $query->label()]);
                $filters = UpworkSearchFilters::effective($settings, $query->category);

                foreach ($results as $job) {
                    $stats->returned($query, $job->upworkJobId);

                    if (! $stats->firstSighting($job->upworkJobId)) {
                        continue;
                    }

                    if (! $this->isFresh($job, $maxAge)) {
                        $stats->skip('too_old');

                        continue;
                    }

                    if ($job->applied) {
                        $stats->skip('applied');

                        continue;
                    }

                    $rule = UpworkSearchFilters::match($job, $filters);

                    if ($rule === null) {
                        $stats->skip('filtered');

                        continue;
                    }

                    if ($stored = $this->store($job, $query, $rule, $run)) {
                        $newJobs[] = $stored;
                        $stats->added($query->category->slug);
                    } else {
                        $stats->skip('already_known');
                    }
                }

                // Newest first: when the last job of a page is still new enough, the next page can hold more.
                if ($cursor !== null && $results !== [] && $this->isFresh($results[array_key_last($results)], $maxAge)) {
                    if ($query->page < (int) config('upwork.max_pages_per_search', 3)) {
                        array_unshift($queries, $query->next($cursor));
                    } else {
                        $stats->cutOff($query->label());
                    }
                }
            }

            $this->fetchDetails($newJobs, $settings, $run, $maxCalls);
        } catch (UpworkRateLimitedException $exception) {
            $status = UpworkRunStatus::RateLimited;
            $run->addError('rate_limited', $exception->getMessage());
        } catch (UpworkAuthenticationException $exception) {
            $status = UpworkRunStatus::Failed;
            $run->addError('authentication', $exception->getMessage());
            $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());
        } catch (UpworkScopeException $exception) {
            // The token is valid: keep the connection, but show the problem on it too.
            $status = UpworkRunStatus::Failed;
            $run->addError('missing_scope', $exception->getMessage(), ['fields' => $exception->fields]);
            $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, $exception->getMessage());
        } catch (UpworkBudgetExceededException $exception) {
            // Only reachable from the schema check; nothing was sent.
            $status = UpworkRunStatus::Partial;
            $run->addError('daily_budget', $exception->getMessage());
        } catch (Throwable $exception) {
            // Never leave the run marked "running"; the job still fails visibly.
            $run->addError('unexpected', class_basename($exception).': '.$exception->getMessage());
            $this->finish($run, UpworkRunStatus::Failed, $stats, $newJobs);

            throw $exception;
        }

        if ($status === UpworkRunStatus::Completed) {
            $status = match (true) {
                $run->search_calls > 0 && $searchesOk === 0 => UpworkRunStatus::Failed,
                ($run->errors ?? []) !== [] => UpworkRunStatus::Partial,
                default => UpworkRunStatus::Completed,
            };
        }

        $this->finish($run, $status, $stats, $newJobs);

        return ['run' => $run, 'new_job_ids' => array_map(fn (UpworkJob $job) => $job->id, $newJobs)];
    }

    /**
     * @param  list<UpworkJob>  $newJobs
     */
    private function finish(UpworkRun $run, UpworkRunStatus $status, UpworkRunStats $stats, array $newJobs): void
    {
        $run->forceFill([
            'status' => $status,
            'finished_at' => now(),
            'jobs_found' => $stats->found(),
            'jobs_new' => count($newJobs),
            'search_matches' => $stats->summary(),
        ])->save();
    }

    /**
     * The categories a run searches: the chosen one if it is enabled,
     * otherwise every enabled category.
     *
     * @return Collection<int, UpworkCategory>
     */
    private function categoriesFor(UpworkRun $run): Collection
    {
        return UpworkCategory::query()->enabled()->ordered()
            ->when($run->upwork_category_id, fn ($query, $id) => $query->whereKey($id))
            ->get();
    }

    /**
     * Records errors Upwork returned alongside usable data (the data was kept).
     *
     * @param  array<string, mixed>  $context
     */
    private function recordWarnings(UpworkRun $run, array $context): void
    {
        foreach ($this->client->pullWarnings() as $warning) {
            $run->addError($warning['type'], $warning['message'], [...$context, 'fields' => $warning['fields']]);
        }
    }

    /**
     * The searches for $categories: one combined search per category when its
     * switch is on, otherwise one per keyword. A keyword already searched for
     * an earlier category is not searched again. With $compare (one category)
     * the category is searched both ways.
     *
     * @param  array<string, mixed>  $settings
     * @param  iterable<UpworkCategory>  $categories
     * @return list<UpworkSearchQuery>
     */
    public function queries(array $settings, iterable $categories, bool $compare = false): array
    {
        $queries = [];
        $seen = [];

        foreach ($categories as $category) {
            $server = UpworkSearchFilters::serverFilters(UpworkSearchFilters::effective($settings, $category));
            $keywords = array_values(array_filter($category->keywordList(), function (string $keyword) use (&$seen, $compare): bool {
                $key = Str::lower($keyword);

                if (! $compare && isset($seen[$key])) {
                    return false;
                }

                return $seen[$key] = true;
            }));

            if ($keywords === []) {
                continue;
            }

            if ($compare || $category->combined_search) {
                $queries[] = new UpworkSearchQuery($keywords, $category, true, $server);
            }

            if ($compare || ! $category->combined_search) {
                foreach ($keywords as $keyword) {
                    $queries[] = new UpworkSearchQuery([$keyword], $category, false, $server);
                }
            }
        }

        return $queries;
    }

    /**
     * Searches a check will make, without calling Upwork.
     *
     * @param  iterable<UpworkCategory>  $categories
     */
    public function searchCount(iterable $categories, bool $compare = false): int
    {
        return count($this->queries($this->settings->settings(), $categories, $compare));
    }

    public function isFresh(UpworkJobData $job, int $maxAgeMinutes): bool
    {
        return $job->postedAt === null || $job->postedAt->gte(now()->subMinutes($maxAgeMinutes));
    }

    /**
     * @param  list<UpworkJob>  $jobs
     * @param  array<string, mixed>  $settings
     */
    private function fetchDetails(array $jobs, array $settings, UpworkRun $run, int $maxCalls): void
    {
        foreach ($jobs as $job) {
            if ($this->rules->evaluate($job, $settings['fit'], UpworkSearchFilters::effective($settings, $job->category))->skips()) {
                continue;
            }

            if ($run->api_calls >= $maxCalls) {
                $run->addError('api_call_cap', "Stopped job details after {$maxCalls} API calls (per-run cap).");

                return;
            }

            if (! $this->budget->allows('details')) {
                $run->addError('daily_budget', 'Stopped job details: discovery reached its share of today\'s Upwork API budget ('.$this->budget->discoveryLimit().' calls).');

                return;
            }

            $run->api_calls++;
            $run->detail_calls++;

            try {
                // docs: marketplaceJobPosting takes the search result's id (upwork-graphql-docs.html:4138).
                $details = $this->client->jobDetails((string) ($job->raw['id'] ?? $job->upwork_job_id));
            } catch (UpworkRateLimitedException|UpworkAuthenticationException $exception) {
                throw $exception;
            } catch (UpworkBudgetExceededException $exception) {
                $run->api_calls--;
                $run->detail_calls--;
                $run->addError('daily_budget', $exception->getMessage());

                return;
            } catch (UpworkScopeException $exception) {
                // Every details call would fail the same way: record it once and stop.
                $run->addError('missing_scope', $exception->getMessage(), ['fields' => $exception->fields, 'call' => 'job_details']);
                $this->integrations->recordProblem(PlatformIntegrationProvider::Upwork, $exception->getMessage());

                return;
            } catch (UpworkApiException $exception) {
                $run->addError('details_error', $exception->getMessage(), ['job' => $job->id]);

                continue;
            }

            $this->recordWarnings($run, ['job' => $job->id]);

            if ($details === null) {
                $run->addError('details_missing', 'Job details were not returned.', ['job' => $job->id]);

                continue;
            }

            $job->forceFill([...$details->toAttributes(), 'details_fetched_at' => now()])->save();
        }
    }

    /**
     * Stores a job seen for the first time; returns null when it already exists.
     */
    private function store(UpworkJobData $job, UpworkSearchQuery $query, string $rule, UpworkRun $run): ?UpworkJob
    {
        $model = UpworkJob::query()->createOrFirst(
            ['upwork_job_id' => $job->upworkJobId],
            [
                ...$job->toAttributes(),
                'upwork_run_id' => $run->id,
                // track keeps the category slug, as it kept the track before.
                'track' => $query->category->slug,
                'upwork_category_id' => $query->category->id,
                'match_rule' => $rule,
                'keyword' => Str::limit($query->label(), 250, ''),
                'first_seen_at' => now(),
                'status' => UpworkJobStatus::New,
            ],
        );

        if (! $model->wasRecentlyCreated) {
            return null;
        }

        return $model->setRelation('category', $query->category);
    }
}
