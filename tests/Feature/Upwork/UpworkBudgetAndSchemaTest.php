<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkRunStatus;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkJobData;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkOAuthService;
use App\Services\Upwork\UpworkSchemaCheck;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesUpworkSchema;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * The daily API budget, the rate-limit cooldown, the schema-check lock and
 * the discovery changes of Step 5, on the real-API path with every HTTP call
 * faked.
 */
class UpworkBudgetAndSchemaTest extends TestCase
{
    use FakesUpworkSchema;
    use RefreshDatabase;
    use UpworkFixtures;

    private const TOKEN_URL = 'www.upwork.com/api/v3/oauth2/token';

    private const GRAPHQL_URL = 'api.upwork.com/graphql';

    protected function setUp(): void
    {
        parent::setUp();

        config(['upwork.driver' => 'graphql', 'upwork.schema_check.pause_ms' => 0]);
        Http::preventStrayRequests();
    }

    private function upwork(): PlatformIntegration
    {
        return PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
    }

    private function budget(): UpworkApiBudget
    {
        return app(UpworkApiBudget::class);
    }

    private function keywords(string ...$keywords): void
    {
        $this->useKeywords(array_values($keywords));
    }

    private function seedUsage(int $calls, int $discoveryCalls): void
    {
        DB::table('upwork_api_usage')->insert([
            'day' => now(config('upwork.timezone'))->toDateString(),
            'calls' => $calls,
            'discovery_calls' => $discoveryCalls,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function searchNode(string $id, array $overrides = []): array
    {
        $node = $this->node($id, $overrides);
        unset($node['details'], $node['posted_minutes_ago']);
        $node['publishedDateTime'] = now()->subMinutes(10)->toIso8601String();

        return $node;
    }

    /**
     * Search answers with $nodes; job details answer with $details.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, mixed>  $details
     */
    private function fakeSearch(array $nodes, array $details = []): void
    {
        Http::fake([self::GRAPHQL_URL => function (Request $request) use ($nodes, $details) {
            if (str_contains($request['query'], 'marketplaceJobPosting(')) {
                return Http::response(['data' => ['marketplaceJobPosting' => [
                    'id' => $request['variables']['id'],
                    'clientCompanyPublic' => ['paymentVerification' => ['paymentVerified' => true]],
                    ...$details,
                ]]]);
            }

            return Http::response(['data' => ['marketplaceJobPostingsSearch' => ['edges' => array_map(fn ($node) => ['node' => $node], $nodes)]]]);
        }]);
    }

    // --- Budget: every call is counted ----------------------------------------

    public function test_every_kind_of_upwork_call_is_counted(): void
    {
        $this->connectUpwork();
        $integration = $this->upwork();
        $integration->credentials = [...$integration->credentials, 'expires_at' => now()->subMinute()->getTimestamp()];
        $integration->settings = [...$integration->settings, 'schema_check' => null];
        $integration->save();

        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'new-SECRET-access', 'refresh_token' => 'new-SECRET-refresh', 'expires_in' => 86400]),
            self::GRAPHQL_URL => function (Request $request) {
                if (str_contains($request['query'], '__type')) {
                    return $this->schemaAnswer($request);
                }

                return Http::response(['data' => ['user' => ['id' => 'u1', 'name' => 'Robert Test']]]);
            },
        ]);

        $admin = $this->superAdmin();
        // Token refresh (expired token) + connection test.
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/test')->assertOk();
        // Schema check.
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/schema-check')->assertOk()->assertJson(['ok' => true]);
        // OAuth code exchange + account name lookup.
        app(UpworkOAuthService::class)->completeAuthorization('code-123', $admin);

        $usage = $this->budget()->usage();
        $byKind = $usage['by_kind'];
        ksort($byKind);
        $this->assertSame(['account' => 1, 'connection_test' => 1, 'schema_check' => 28, 'token' => 2], $byKind);
        $this->assertSame(32, $usage['calls']);
        $this->assertSame(0, $usage['discovery_calls']);
        Http::assertSentCount(32);
    }

    public function test_searches_and_details_count_as_discovery(): void
    {
        $this->connectUpwork();
        $this->keywords('seo writer');
        $this->fakeSearch([$this->searchNode('1')]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(UpworkRunStatus::Completed, $run->status);
        $usage = $this->budget()->usage();
        $this->assertSame(['search' => 1, 'details' => 1], $usage['by_kind']);
        $this->assertSame(2, $usage['discovery_calls']);
    }

    public function test_discovery_stops_at_450_calls(): void
    {
        $this->connectUpwork();
        $this->seedUsage(449, 449);
        $this->keywords('seo writer', 'blog writer');
        $this->fakeSearch([]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        Http::assertSentCount(1);
        $this->assertSame(UpworkRunStatus::Partial, $run->status);
        $this->assertSame(450, $this->budget()->usage()['discovery_calls']);
        $this->assertFalse($this->budget()->allows('search'));
        $this->assertTrue($this->budget()->allows('submit'), 'Calls above 450 stay free for other kinds.');

        $next = app(UpworkJobDiscoveryService::class)->run('test')['run'];
        Http::assertSentCount(1);
        $this->assertSame('daily_budget', $next->errors[0]['type']);
    }

    public function test_no_call_of_any_kind_is_made_after_500(): void
    {
        $this->connectUpwork();
        $this->seedUsage(500, 300);
        Http::fake();

        try {
            $this->budget()->reserve('submit');
            $this->fail('The 501st call must be refused.');
        } catch (UpworkBudgetExceededException) {
        }

        $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/test')->assertOk()->assertJson(['ok' => false]);
        Http::assertNothingSent();
        $this->assertSame(500, $this->budget()->usage()['calls']);
    }

    // --- Rate limit cooldown ---------------------------------------------------

    public function test_a_rate_limit_starts_a_cooldown_that_blocks_runs(): void
    {
        $this->connectUpwork();
        $this->keywords('seo writer');
        app(UpworkSettingsService::class)->update(['automation_enabled' => true], $this->superAdmin());
        Http::fake([self::GRAPHQL_URL => Http::response(['message' => 'Too many requests'], 429)]);

        $discovery = app(UpworkJobDiscoveryService::class);
        $run = $discovery->run('test')['run'];

        $this->assertSame(UpworkRunStatus::RateLimited, $run->status);
        $this->assertNotNull($this->budget()->coolingDownUntil());
        $this->travel(61)->minutes();
        $this->travelBack();
        $this->assertFalse($discovery->isDue());
        $this->assertNotNull($discovery->blockedReason());

        $this->actingAs($this->superAdmin())->postJson('/admin/api/upwork/runs')->assertUnprocessable();
        Http::assertSentCount(1);

        $this->travel(61)->minutes();
        $this->assertNull($discovery->blockedReason());
    }

    // --- Run interval ----------------------------------------------------------

    public function test_the_run_interval_is_at_least_60_minutes(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->patchJson('/admin/api/settings/upwork', ['run_interval_minutes' => 59])
            ->assertUnprocessable()->assertJsonValidationErrors(['run_interval_minutes']);
        $this->actingAs($admin)->patchJson('/admin/api/settings/upwork', ['run_interval_minutes' => 60])->assertOk();

        // A value stored before the minimum existed is clamped.
        $discovery = app(UpworkJobDiscoveryService::class);
        $this->assertSame(60, $discovery->intervalMinutes(['run_interval_minutes' => 15]));
        $this->assertSame(90, $discovery->intervalMinutes(['run_interval_minutes' => 90]));
    }

    // --- Schema-check lock -----------------------------------------------------

    public function test_a_missing_field_locks_discovery_without_searching(): void
    {
        $this->connectUpwork();
        $integration = $this->upwork();
        $integration->settings = [...$integration->settings, 'schema_check' => null];
        $integration->save();
        $this->keywords('seo writer');

        $this->droppedFields = ['MarketplaceJobPostingSearchResult.applied'];
        $this->fakeUpworkSchema();

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertSame('schema_locked', $run->errors[0]['type']);
        $this->assertStringContainsString('MarketplaceJobPostingSearchResult.applied', $run->errors[0]['message']);
        Http::assertNotSent(fn (Request $request) => ! str_contains($request['query'], '__type'));
        $this->assertSame(['schema_check' => 20], $this->budget()->usage()['by_kind'], 'A search checks only what a search needs.');

        $check = $this->upwork()->setting('schema_check');
        $this->assertFalse($check['groups']['discovery']['ok']);
        $this->assertSame('missing', $check['groups']['discovery']['state']);
        $this->assertArrayNotHasKey('apply', $check['groups']);
    }

    public function test_a_refused_introspection_keeps_everything_locked(): void
    {
        $this->connectUpwork();
        $integration = $this->upwork();
        $integration->settings = [...$integration->settings, 'schema_check' => null];
        $integration->save();

        Http::fake([self::GRAPHQL_URL => Http::response(['errors' => [['message' => 'Introspection is disabled']]])]);

        $result = app(UpworkSchemaCheck::class)->check();

        $this->assertSame('unchecked', $result['groups']['discovery']['state']);
        $this->assertStringContainsString('Introspection is disabled', $result['groups']['discovery']['problem']);
        // Each group stops at its first refused type.
        Http::assertSentCount(2);
        $this->assertFalse($result['groups']['discovery']['ok']);
        $this->assertFalse($result['groups']['apply']['ok']);
        $this->assertNotNull(app(UpworkSchemaCheck::class)->storedLockReason('apply'));
    }

    public function test_a_stale_check_is_treated_as_locked_until_it_runs_again(): void
    {
        $this->connectUpwork();
        $this->travel(25)->hours();

        $this->assertNotNull(app(UpworkSchemaCheck::class)->storedLockReason('discovery'));
    }

    // --- Discovery details -----------------------------------------------------

    public function test_jobs_already_applied_to_are_skipped_without_a_details_call(): void
    {
        $this->connectUpwork();
        $this->keywords('seo writer');
        $this->fakeSearch([$this->searchNode('1', ['applied' => true]), $this->searchNode('2')]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(['~012'], UpworkJob::query()->pluck('upwork_job_id')->all());
        $this->assertSame(1, $run->search_matches['applied_skipped']);
        $this->assertSame(['search' => 1, 'details' => 1], $this->budget()->usage()['by_kind']);
    }

    public function test_a_search_result_without_an_id_is_dropped(): void
    {
        $this->assertNull(UpworkJobData::fromNode(['title' => 'No id']));
        $this->assertNull(UpworkJobData::fromNode(['id' => '', 'ciphertext' => null, 'title' => 'Blank id']));

        $this->connectUpwork();
        $this->keywords('seo writer');
        $broken = $this->searchNode('9');
        unset($broken['id'], $broken['ciphertext']);
        $this->fakeSearch([$broken, $this->searchNode('2')]);

        $run = app(UpworkJobDiscoveryService::class)->run('test')['run'];

        $this->assertSame(UpworkRunStatus::Completed, $run->status);
        $this->assertSame(1, UpworkJob::query()->count());
    }

    public function test_the_job_type_comes_from_the_contract_type_in_job_details(): void
    {
        $this->connectUpwork();
        $this->keywords('seo writer');
        // Search shows an hourly range, but Upwork's contract type says FIXED.
        $this->fakeSearch([$this->searchNode('1')], ['contractTerms' => ['contractType' => 'FIXED']]);

        app(UpworkJobDiscoveryService::class)->run('test');

        $this->assertSame('fixed', UpworkJob::query()->sole()->job_type->value);
        Http::assertSent(fn (Request $request) => str_contains($request['query'], 'contractType'));
    }
}
