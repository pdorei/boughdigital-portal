<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkRunStatus;
use App\Models\UpworkJob;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class UpworkDiscoveryTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->connectUpwork();
    }

    private function keywords(array $content, array $website = []): void
    {
        $this->useKeywords($content, $website);
    }

    public function test_each_keyword_is_searched_once_per_run(): void
    {
        // The seeded Content and Website categories have 4 keywords each and search per keyword.
        $client = $this->fakeUpwork([]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(8, $client->searchCalls);
        $this->assertSame(8, $run->search_calls);
        $this->assertSame(0, $run->detail_calls);
        $this->assertSame(8, $run->api_calls);
        $this->assertCount(8, collect($client->queries)->map->label()->unique());
    }

    public function test_a_keyword_listed_under_both_categories_is_searched_once(): void
    {
        $this->keywords(['seo', 'WordPress'], ['wordpress']);
        $client = $this->fakeUpwork([]);

        app(UpworkJobDiscoveryService::class)->run('test');

        $this->assertSame(2, $client->searchCalls);
    }

    public function test_default_search_filters_keep_the_old_a_b_c_behaviour(): void
    {
        $this->keywords(['seo']);
        $this->fakeUpwork([
            // Old A: fixed $2,000, US client.
            $this->node('fixed', ['hourlyBudgetMin' => null, 'hourlyBudgetMax' => null, 'amount' => ['rawValue' => '2000']]),
            // Old B and C: hourly $30-50, Australian client.
            $this->node('hourly-au', ['client' => ['location' => ['country' => 'Australia']]]),
            // Old C only: fixed $300 from Australia (below the minimum, focus country).
            $this->node('small-au', ['hourlyBudgetMin' => null, 'hourlyBudgetMax' => null, 'amount' => ['rawValue' => '300'], 'client' => ['location' => ['country' => 'Australia']]]),
            // None: hourly top $18, an entry-level job, and a small fixed job from the US.
            $this->node('low', ['hourlyBudgetMin' => ['rawValue' => '10'], 'hourlyBudgetMax' => ['rawValue' => '18']]),
            $this->node('entry', ['experienceLevel' => 'ENTRY_LEVEL', 'client' => ['location' => ['country' => 'Australia']]]),
            $this->node('small-us', ['hourlyBudgetMin' => null, 'hourlyBudgetMax' => null, 'amount' => ['rawValue' => '300']]),
        ]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(1, $run->search_calls);
        $this->assertSame(6, $run->search_matches['found']);
        $this->assertSame(3, $run->search_matches['skipped']['filtered']);
        $this->assertSame(['content' => 3], $run->search_matches['new_by_category']);
        $this->assertEqualsCanonicalizing(['~01fixed', '~01hourly-au', '~01small-au'], UpworkJob::query()->pluck('upwork_job_id')->all());
        $this->assertSame('focus_country', UpworkJob::query()->where('upwork_job_id', '~01small-au')->value('match_rule'));
        $this->assertSame('filters', UpworkJob::query()->where('upwork_job_id', '~01hourly-au')->value('match_rule'));

        $job = UpworkJob::query()->where('upwork_job_id', '~01fixed')->first();
        $this->assertSame($this->category('content')->id, $job->upwork_category_id);
        $this->assertSame('content', $job->track);
    }

    public function test_disabled_categories_are_never_searched(): void
    {
        $this->keywords(['seo'], ['wordpress']);
        $this->category('website')->update(['enabled' => false]);
        $client = $this->fakeUpwork([]);

        app(UpworkJobDiscoveryService::class)->run('test');

        $this->assertSame(['seo'], collect($client->queries)->map->label()->all());
    }

    public function test_a_combined_category_makes_one_search_for_all_its_keywords(): void
    {
        $this->keywords(['seo', 'blog writer', 'copywriting']);
        $this->category('content')->update(['combined_search' => true]);
        $client = $this->fakeUpwork([$this->node('one', ['title' => 'Copywriting for a SaaS'])]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(1, $client->searchCalls);
        $this->assertSame(1, $run->search_calls);
        $this->assertSame(['seo', 'blog writer', 'copywriting'], $client->queries[0]->keywords);
        $this->assertSame(['orTerms_any' => ['seo', 'blog writer', 'copywriting']], $client->queries[0]->filter()['searchTerm_eq']);
        $this->assertSame(1, $run->jobs_new);
    }

    public function test_supported_filters_are_pushed_to_the_search(): void
    {
        $this->keywords(['seo']);
        app(UpworkSettingsService::class)->update(['search' => [
            'payment_type' => 'hourly', 'experience_levels' => ['expert'], 'client_countries' => ['Australia', 'New Zealand'], 'focus_countries' => ['Australia'],
        ]], $this->superAdmin());
        $client = $this->fakeUpwork([]);

        app(UpworkJobDiscoveryService::class)->run('test');

        $filter = $client->queries[0]->filter();
        $this->assertSame('HOURLY', $filter['jobType_eq']);
        $this->assertSame('EXPERT', $filter['experienceLevel_eq']);
        $this->assertSame(['Australia', 'New Zealand'], $filter['locations_any']);
        $this->assertSame('seo', $filter['searchExpression_eq']);
    }

    public function test_a_category_can_override_the_global_filters(): void
    {
        $this->keywords(['seo']);
        $this->category('content')->update(['filters' => ['payment_type' => 'fixed', 'min_fixed_budget' => 100]]);
        $this->fakeUpwork([
            $this->node('hourly'),
            $this->node('small-fixed', ['hourlyBudgetMin' => null, 'hourlyBudgetMax' => null, 'amount' => ['rawValue' => '150']]),
        ]);

        app(UpworkJobDiscoveryService::class)->run('test');

        $this->assertSame(['~01small-fixed'], UpworkJob::query()->pluck('upwork_job_id')->all());
    }

    public function test_details_are_fetched_only_for_new_jobs_that_pass_the_hard_rules(): void
    {
        $this->keywords(['seo']);
        $client = $this->fakeUpwork([
            $this->node('good', ['details' => ['screeningQuestions' => ['Q1?', 'Q2?'], 'paymentVerified' => true]]),
            $this->node('crowded', ['totalApplicants' => 75]),
            $this->node('cheap', ['hourlyBudgetMin' => ['rawValue' => '25'], 'hourlyBudgetMax' => ['rawValue' => '26']]),
        ]);
        // "cheap" matches search B (top $26 >= $25) but fails the hard rule once the minimum is $27.
        app(UpworkSettingsService::class)->update(['fit' => ['min_hourly_rate' => 27]], $this->superAdmin());

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(['good'], $client->detailRequests);
        $this->assertSame(1, $run->detail_calls);
        $this->assertSame(2, $run->api_calls);

        $good = UpworkJob::query()->where('upwork_job_id', '~01good')->first();
        $this->assertSame(['Q1?', 'Q2?'], $good->screening_questions);
        $this->assertTrue($good->client_payment_verified);
        $this->assertNotNull($good->details_fetched_at);
        $this->assertNull(UpworkJob::query()->where('upwork_job_id', '~01crowded')->first()->details_fetched_at);

        // A second run finds nothing new, so it makes no details calls.
        $second = app(UpworkJobDiscoveryService::class)->run('test')['run'];
        $this->assertSame(0, $second->detail_calls);
        $this->assertSame(0, $second->jobs_new);
        $this->assertSame(1, count($client->detailRequests));
    }

    public function test_jobs_older_than_the_maximum_age_are_dropped(): void
    {
        $this->keywords(['seo']);
        $this->fakeUpwork([
            $this->node('fresh', ['posted_minutes_ago' => 30]),
            $this->node('stale', ['posted_minutes_ago' => 91]),
        ]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(1, $run->jobs_new);
        $this->assertDatabaseHas('upwork_jobs', ['upwork_job_id' => '~01fresh', 'status' => UpworkJobStatus::New->value]);
        $this->assertDatabaseMissing('upwork_jobs', ['upwork_job_id' => '~01stale']);
    }

    public function test_a_rate_limit_during_search_stops_the_run_without_retrying(): void
    {
        $this->keywords(['seo', 'content', 'blog']);
        $client = $this->fakeUpwork([$this->node('a1')], rateLimitAfter: 2);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(2, $client->calls);
        $this->assertSame(UpworkRunStatus::RateLimited, $run->status);
        $this->assertSame(2, $run->search_calls);
        $this->assertSame(0, $run->detail_calls);
        $this->assertSame('rate_limited', $run->errors[0]['type']);
        $this->assertNotNull($run->finished_at);
    }

    public function test_a_rate_limit_during_details_stops_the_run_without_retrying(): void
    {
        $this->keywords(['seo']);
        // Call 1 is the search, call 2 the first details call (rate limited).
        $client = $this->fakeUpwork([$this->node('one'), $this->node('two')], rateLimitAfter: 2);

        $result = app(UpworkJobDiscoveryService::class)->run('test');
        $run = $result['run'];

        $this->assertSame(2, $client->calls);
        $this->assertCount(1, $client->detailRequests);
        $this->assertSame(UpworkRunStatus::RateLimited, $run->status);
        $this->assertSame(1, $run->search_calls);
        $this->assertSame(1, $run->detail_calls);
        $this->assertSame(2, $run->api_calls);
        // Both jobs were stored and are still scored; neither has details.
        $this->assertCount(2, $result['new_job_ids']);
        $this->assertSame(0, UpworkJob::query()->whereNotNull('details_fetched_at')->count());
    }

    public function test_automatic_checking_is_off_so_a_run_is_never_due(): void
    {
        $this->fakeUpwork([]);
        $discovery = app(UpworkJobDiscoveryService::class);

        $this->assertFalse($discovery->isDue(), 'automation is off by default');

        // Even a stored automation_enabled from before cannot start a search.
        app(UpworkSettingsService::class)->update(['automation_enabled' => true, 'run_interval_minutes' => 60], $this->superAdmin());
        $this->travel(2)->days();
        $this->assertFalse($discovery->isDue());
    }

    public function test_the_interval_logic_still_works_when_automatic_checking_is_switched_on_in_code(): void
    {
        config(['upwork.automatic_checking' => true]);
        $this->fakeUpwork([]);
        $discovery = app(UpworkJobDiscoveryService::class);
        app(UpworkSettingsService::class)->update(['automation_enabled' => true, 'run_interval_minutes' => 60], $this->superAdmin());

        $this->assertTrue($discovery->isDue());

        $discovery->run('test');
        $this->assertFalse($discovery->isDue());

        $this->travel(61)->minutes();
        $this->assertTrue($discovery->isDue());
    }
}
