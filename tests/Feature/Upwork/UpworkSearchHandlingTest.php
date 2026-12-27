<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkRunStatus;
use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Services\Queue\QueueHealth;
use App\Services\Upwork\Client\FakeUpworkClient;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkManualCheckService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Searching: no results, many pages, rate limits, checks that break, and what the overview says about them. */
class UpworkSearchHandlingTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->connectUpwork();
        $this->useKeywords(['seo']);
    }

    /** @param list<int> $minutesAgo */
    private function pages(int $size, array $minutesAgo, ?int $rateLimitAfter = null): FakeUpworkClient
    {
        config(['upwork.driver' => 'fake']);
        $client = $this->fakeUpwork(array_map(fn (int $minutes, int $index) => $this->node("j$index", ['posted_minutes_ago' => $minutes]), $minutesAgo, array_keys($minutesAgo)), $rateLimitAfter);
        $client->pageSize = $size;

        return $client;
    }

    private function check(): UpworkRun
    {
        return app(UpworkJobDiscoveryService::class)->run('manual')['run'];
    }

    public function test_the_next_page_is_read_only_while_jobs_can_be_new_enough(): void
    {
        $client = $this->pages(2, [5, 10, 20, 500, 600, 700]);

        $run = $this->check();

        $this->assertSame(2, $client->searchCalls);
        $this->assertSame([1, 2], array_column($client->queries, 'page'));
        $this->assertSame([2, 3], [$run->search_calls, UpworkJob::query()->count()]);
        $this->assertSame(UpworkRunStatus::Completed, $run->status);
    }

    public function test_a_search_stops_at_the_page_limit_and_says_so(): void
    {
        $client = $this->pages(1, [5, 6, 7, 8, 9]);

        $run = $this->check();

        $this->assertSame(3, $client->searchCalls);
        $this->assertSame(3, $run->jobs_new);
        $this->assertStringContainsString('more jobs than the portal reads at once for: seo', UpworkManualCheckService::result($run));
    }

    public function test_a_page_limit_never_goes_past_the_call_cap(): void
    {
        config(['upwork.max_api_calls_per_run' => 2]);
        $client = $this->pages(1, [5, 6, 7, 8, 9]);

        $run = $this->check();

        $this->assertSame(2, $client->calls);
        $this->assertSame(UpworkRunStatus::Partial, $run->status);
    }

    public function test_a_rate_limit_on_a_later_page_keeps_and_scores_the_first(): void
    {
        $client = $this->pages(2, [5, 6, 7, 8], rateLimitAfter: 2);

        app()->call([new DiscoverUpworkJobs('manual'), 'handle']);

        $run = UpworkRun::query()->sole();
        $this->assertSame(UpworkRunStatus::RateLimited, $run->status);
        $this->assertSame(2, $client->calls);
        $this->assertSame(2, UpworkJob::query()->count());
        Queue::assertPushed(ScoreUpworkJob::class, 2);
        $this->assertStringContainsString('slow down', UpworkManualCheckService::result($run));
    }

    public function test_no_results_and_nothing_new_are_told_apart(): void
    {
        $this->pages(50, []);
        $run = $this->check();
        $this->assertSame(UpworkRunStatus::Completed, $run->status);
        $this->assertStringContainsString('no jobs for these keywords', UpworkManualCheckService::result($run));

        $this->pages(50, [500, 600]);
        $this->assertStringContainsString('Nothing new. Every job was skipped: 2 too old.', UpworkManualCheckService::result($this->check()));
    }

    public function test_the_real_api_is_asked_page_by_page(): void
    {
        config(['upwork.driver' => 'graphql']);
        $sent = [];
        Http::fake(['api.upwork.com/graphql' => function (Request $request) use (&$sent) {
            if (str_contains($request['query'], 'jobDetails')) {
                return Http::response(['data' => ['marketplaceJobPosting' => ['id' => '1']]]);
            }
            $sent[] = $page = $request['variables']['marketPlaceJobFilter']['pagination_eq'];
            $node = $this->node('p'.$page['after']);
            unset($node['details'], $node['posted_minutes_ago']);

            return Http::response(['data' => ['marketplaceJobPostingsSearch' => [
                'totalCount' => 2, 'pageInfo' => ['endCursor' => '50', 'hasNextPage' => $page['after'] === '0'],
                'edges' => [['node' => [...$node, 'publishedDateTime' => now()->subMinutes(5)->toIso8601String()]]],
            ]]]);
        }]);

        $run = $this->runLive();

        $this->assertSame([['after' => '0', 'first' => 50], ['after' => '50', 'first' => 50]], $sent);
        $this->assertSame(2, $run->jobs_new);
        $this->assertSame(UpworkRunStatus::Completed, $run->status);
    }

    public function test_an_answer_without_a_result_list_is_an_error_and_an_empty_list_is_not(): void
    {
        $answers = [['marketplaceJobPostingsSearch' => null], ['marketplaceJobPostingsSearch' => ['totalCount' => 0, 'edges' => null]]];
        config(['upwork.driver' => 'graphql']);
        Http::fake(['api.upwork.com/graphql' => function () use (&$answers) {
            return Http::response(['data' => array_shift($answers)]);
        }]);

        $run = $this->runLive();
        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertStringContainsString('without search results', $run->errors[0]['message']);

        $run = $this->runLive();
        $this->assertSame(UpworkRunStatus::Completed, $run->status);
        $this->assertSame(0, $run->jobs_found);
    }

    private function runLive(): UpworkRun
    {
        app()->forgetInstance(UpworkClient::class);

        return $this->check();
    }

    public function test_a_check_that_breaks_still_scores_what_it_stored(): void
    {
        config(['upwork.driver' => 'fake']);
        $this->useKeywords(['seo', 'blog']);
        $fake = new FakeUpworkClient([$this->node('kept')]);
        $calls = 0;
        $this->mock(UpworkClient::class, function (MockInterface $mock) use ($fake, &$calls): void {
            $mock->shouldReceive('searchJobs')->andReturnUsing(function ($query) use ($fake, &$calls) {
                return ++$calls === 1 ? $fake->searchJobs($query) : throw new RuntimeException('boom');
            });
            $mock->shouldReceive('nextCursor')->andReturn(null);
            $mock->shouldReceive('pullWarnings')->andReturn([]);
        });

        try {
            app()->call([new DiscoverUpworkJobs('manual'), 'handle']);
            $this->fail('The error must still surface.');
        } catch (RuntimeException) {
        }

        $this->assertSame(UpworkRunStatus::Failed, UpworkRun::query()->sole()->status);
        Queue::assertPushed(ScoreUpworkJob::class, 1);
    }

    public function test_a_check_that_was_cut_off_is_ended_and_its_jobs_are_scored(): void
    {
        $run = UpworkRun::query()->create(['trigger' => 'manual', 'status' => UpworkRunStatus::Running, 'started_at' => now()->subMinutes(20), 'api_calls' => 1]);
        UpworkJob::query()->create(['upwork_job_id' => 'left', 'upwork_run_id' => $run->id, 'title' => 'Left over', 'description' => 'x', 'url' => 'https://www.upwork.com/jobs/~01left', 'track' => 'content', 'job_type' => 'hourly', 'first_seen_at' => now(), 'status' => 'new']);

        app(UpworkManualCheckService::class)->abandonStale();
        $this->assertSame(UpworkRunStatus::Running, $run->refresh()->status, 'It may still be working.');

        $this->travel(11)->minutes();
        app(UpworkManualCheckService::class)->abandonStale();
        app(UpworkManualCheckService::class)->abandonStale();

        $this->assertSame(UpworkRunStatus::Failed, $run->refresh()->status);
        $this->assertSame(1, $run->jobs_new);
        $this->assertStringContainsString('stopped before it was finished', $run->errors[0]['message']);
        Queue::assertPushed(ScoreUpworkJob::class, 1);
    }

    public function test_the_overview_shows_the_last_and_next_check_the_error_and_the_workers(): void
    {
        config(['queue.default' => 'database', 'upwork.driver' => 'fake']);
        $admin = $this->superAdmin();
        $run = UpworkRun::query()->create(['trigger' => 'manual', 'status' => UpworkRunStatus::Failed, 'started_at' => now()->subMinutes(3), 'finished_at' => now(), 'api_calls' => 1, 'search_calls' => 1, 'errors' => [['type' => 'api_error', 'message' => 'Upwork API error (HTTP 502).']]]);

        $data = $this->actingAs($admin)->getJson('/admin/api/upwork/overview')->assertOk()->json('data');
        $this->assertSame([$run->id, 'failed', 'Upwork API error (HTTP 502).'], [$data['last_run']['id'], $data['last_run']['status'], $data['last_run']['errors'][0]['message']]);
        $this->assertNull($data['automation']['next_run_at']);
        $this->assertFalse($data['automation']['enabled']);
        $this->assertSame([['Worker', false], ['Scheduler', false]], array_map(fn (array $row) => [$row['label'], $row['ok']], $data['processes']));

        app(QueueHealth::class)->schedulerSeen();
        app(QueueHealth::class)->workerSeen();
        $this->assertSame([true, true], array_column($this->actingAs($admin)->getJson('/admin/api/upwork/overview')->json('data.processes'), 'ok'));
    }
}
