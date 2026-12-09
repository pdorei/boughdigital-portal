<?php

namespace Tests\Feature\Upwork;

use App\Enums\IntegrationStatus;
use App\Enums\UpworkRunStatus;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\Client\UpworkScopeException;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkOAuthService;
use App\Services\Upwork\UpworkOverviewService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * The real-API path with every HTTP call faked: token refresh, error
 * classification, run status and the "Test connection" action.
 */
class UpworkConnectionTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private const TOKEN_URL = 'www.upwork.com/api/v3/oauth2/token';

    private const GRAPHQL_URL = 'api.upwork.com/graphql';

    private const SCOPE_MESSAGE = "The client or authentication token doesn't have enough oauth2 permissions/scopes to access: [client.verificationStatus]";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'upwork.driver' => 'graphql',
            'upwork.client_id' => 'test-client-id',
            'upwork.client_secret' => 'test-client-SECRET',
        ]);
    }

    private function upwork(): PlatformIntegration
    {
        return PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
    }

    private function expireAccessToken(): void
    {
        $integration = $this->upwork();
        $integration->credentials = [...$integration->credentials, 'expires_at' => now()->subMinute()->getTimestamp()];
        $integration->save();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function fakeGraphql(array $body, int $status = 200, array $token = ['access_token' => 'new-SECRET-access', 'expires_in' => 86400]): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($token),
            self::GRAPHQL_URL => Http::response($body, $status),
        ]);
    }

    private function client(): GraphqlUpworkClient
    {
        return $this->app->make(GraphqlUpworkClient::class);
    }

    // --- Token refresh -------------------------------------------------------

    public function test_an_expiring_token_is_refreshed_and_the_refresh_token_is_kept_when_not_rotated(): void
    {
        $this->connectUpwork();
        $this->expireAccessToken();
        $this->fakeGraphql(['data' => ['user' => ['id' => 'u1', 'name' => 'Robert']]]);

        $this->client()->currentUser();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth2/token')
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === self::UPWORK_REFRESH);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'graphql')
            && $request->hasHeader('Authorization', 'Bearer new-SECRET-access'));

        $integration = $this->upwork();
        $this->assertSame(IntegrationStatus::Connected, $integration->status);
        $this->assertSame('new-SECRET-access', $integration->credentials['access_token']);
        $this->assertSame(self::UPWORK_REFRESH, $integration->credentials['refresh_token']);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $integration->credentials['expires_at'], 5);
        $this->assertEqualsWithDelta(now()->addDays(14)->getTimestamp(), strtotime($integration->setting('refresh_token_expires_at')), 5);
    }

    public function test_a_rotated_refresh_token_replaces_the_old_one_and_a_missing_expiry_defaults_to_24_hours(): void
    {
        $this->connectUpwork();
        $this->expireAccessToken();
        $this->fakeGraphql(['data' => ['user' => ['id' => 'u1', 'name' => 'Robert']]], token: ['access_token' => 'new-SECRET-access', 'refresh_token' => 'rotated-SECRET-refresh']);

        $this->client()->currentUser();

        $credentials = $this->upwork()->credentials;
        $this->assertSame('rotated-SECRET-refresh', $credentials['refresh_token']);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $credentials['expires_at'], 5);
    }

    public function test_a_refused_refresh_marks_the_connection_as_needing_reconnection(): void
    {
        $this->connectUpwork();
        $this->expireAccessToken();
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token expired'], 400)]);

        try {
            $this->client()->currentUser();
            $this->fail('Expected an authentication exception.');
        } catch (UpworkAuthenticationException $exception) {
            $this->assertStringContainsString('invalid_grant', $exception->getMessage());
        }

        $integration = $this->upwork();
        $this->assertSame(IntegrationStatus::Error, $integration->status);
        $this->assertFalse($integration->isConnected());
        $this->assertStringContainsString('Reconnect Upwork', $integration->last_error);
        $this->assertStringNotContainsString(self::UPWORK_REFRESH, $integration->last_error);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graphql'));
    }

    public function test_an_unreachable_token_endpoint_keeps_the_connection(): void
    {
        $this->connectUpwork();
        $this->expireAccessToken();
        Http::fake([self::TOKEN_URL => Http::response('Service unavailable', 503)]);

        try {
            $this->client()->currentUser();
            $this->fail('Expected an API exception.');
        } catch (UpworkAuthenticationException) {
            $this->fail('A temporary token endpoint failure must not be treated as an auth failure.');
        } catch (UpworkApiException $exception) {
            $this->assertStringContainsString('503', $exception->getMessage());
        }

        $this->assertTrue($this->upwork()->isConnected());
    }

    public function test_the_daily_keepalive_refreshes_only_an_idle_token(): void
    {
        $integration = $this->connectUpwork();
        $integration->forceFill(['last_refreshed_at' => now()->subDays(2)])->save();
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'kept-alive-SECRET', 'expires_in' => 86400])]);

        $this->assertFalse(app(UpworkOAuthService::class)->refreshIfIdle());
        Http::assertNothingSent();

        $integration->forceFill(['last_refreshed_at' => now()->subDays(8)])->save();

        $this->assertTrue(app(UpworkOAuthService::class)->refreshIfIdle());
        Http::assertSentCount(1);
        $this->assertSame('kept-alive-SECRET', $this->upwork()->credentials['access_token']);
        $this->assertSame(self::UPWORK_REFRESH, $this->upwork()->credentials['refresh_token']);
    }

    // --- Error classification ------------------------------------------------

    public function test_http_401_is_an_authentication_failure(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['message' => 'Unauthorized'], 401);

        $this->expectException(UpworkAuthenticationException::class);
        $this->client()->currentUser();
    }

    public function test_a_message_mentioning_token_is_not_treated_as_an_auth_failure(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['data' => null, 'errors' => [['message' => 'Syntax Error: Unexpected token <EOF>.']]]);

        try {
            $this->client()->currentUser();
            $this->fail('Expected an API exception.');
        } catch (UpworkAuthenticationException|UpworkScopeException) {
            $this->fail('A syntax error must not be classified as an auth or scope failure.');
        } catch (UpworkApiException $exception) {
            $this->assertStringContainsString('Unexpected token', $exception->getMessage());
        }
    }

    public function test_an_authentication_error_code_is_an_auth_failure(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['data' => null, 'errors' => [['message' => 'Not signed in', 'extensions' => ['code' => 'UNAUTHENTICATED']]]]);

        $this->expectException(UpworkAuthenticationException::class);
        $this->client()->currentUser();
    }

    public function test_rate_limits_are_recognised_by_status_and_code(): void
    {
        $this->connectUpwork();

        $this->fakeGraphql([], 429);
        try {
            $this->client()->currentUser();
            $this->fail('Expected a rate limit.');
        } catch (UpworkRateLimitedException) {
        }

        $this->fakeGraphql(['data' => null, 'errors' => [['message' => 'Slow down', 'extensions' => ['code' => 'RATE_LIMITED']]]]);
        $this->expectException(UpworkRateLimitedException::class);
        $this->client()->currentUser();
    }

    public function test_a_missing_scope_names_the_field_and_does_not_disconnect(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['data' => null, 'errors' => [['message' => self::SCOPE_MESSAGE]]], 403);

        try {
            $this->client()->currentUser();
            $this->fail('Expected a scope exception.');
        } catch (UpworkScopeException $exception) {
            $this->assertContains('client.verificationStatus', $exception->fields);
            $this->assertStringContainsString('client.verificationStatus', $exception->getMessage());
        }

        $this->assertTrue($this->upwork()->isConnected());
    }

    public function test_partial_data_is_kept_and_its_errors_are_logged_and_reported(): void
    {
        $this->connectUpwork();
        Log::spy();
        $this->fakeGraphql([
            'data' => ['user' => ['id' => 'u1', 'name' => null]],
            'errors' => [['message' => "The client or authentication token doesn't have enough oauth2 permissions/scopes to access: [user.name]", 'path' => ['user', 'name']]],
        ]);

        $client = $this->client();
        $user = $client->currentUser();
        $warnings = $client->pullWarnings();

        $this->assertSame('u1', $user['id']);
        $this->assertCount(1, $warnings);
        $this->assertSame('missing_scope', $warnings[0]['type']);
        $this->assertContains('user.name', $warnings[0]['fields']);
        $this->assertSame([], $client->pullWarnings());
        Log::shouldHaveReceived('warning')->with('upwork.graphql_error', Mockery::on(fn (array $context) => $context['type'] === 'scope' && $context['path'] === 'user.name'));
    }

    // --- Run status ------------------------------------------------------------

    /**
     * Two keywords, so one can fail while the other works.
     */
    private function useKeywords(string ...$keywords): void
    {
        app(UpworkSettingsService::class)->update(['tracks' => ['content' => ['keywords' => $keywords], 'wordpress' => ['keywords' => []]]], $this->superAdmin());
    }

    /**
     * @return array<string, mixed>
     */
    private function searchNode(string $id): array
    {
        $node = $this->node($id);
        unset($node['details'], $node['posted_minutes_ago']);
        $node['publishedDateTime'] = now()->subMinutes(10)->toIso8601String();

        return $node;
    }

    /**
     * Fakes the GraphQL endpoint per request: $search maps a keyword to a
     * response; job-details calls return a verified client.
     *
     * @param  array<string, \Closure(): mixed>  $search
     */
    private function fakeApi(array $search): void
    {
        Http::fake([self::GRAPHQL_URL => function (Request $request) use ($search) {
            if (str_contains($request['query'], 'jobDetails')) {
                return Http::response(['data' => ['marketplaceJobPosting' => ['id' => $request['variables']['id'], 'clientCompanyPublic' => ['paymentVerification' => ['paymentVerified' => true]]]]]);
            }

            return ($search[$request['variables']['marketPlaceJobFilter']['searchExpression_eq']])();
        }]);
    }

    private function results(string ...$ids): \Closure
    {
        return fn () => Http::response(['data' => ['marketplaceJobPostingsSearch' => ['edges' => array_map(fn ($id) => ['node' => $this->searchNode($id)], $ids)]]]);
    }

    private function errorsToday(): int
    {
        return app(UpworkOverviewService::class)->summary()['stats']['errors_today'];
    }

    public function test_a_run_where_every_search_fails_is_failed_and_counted(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer', 'blog writer');
        $this->fakeApi(['seo writer' => fn () => Http::response('Bad gateway', 502), 'blog writer' => fn () => Http::response('Bad gateway', 502)]);

        $run = app(UpworkJobDiscoveryService::class)->run('manual')['run'];

        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertCount(2, $run->errors);
        $this->assertSame(1, $this->errorsToday());
        $this->assertTrue($this->upwork()->isConnected());
    }

    public function test_a_run_where_some_searches_fail_is_partial_and_counted(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer', 'blog writer');
        $this->fakeApi(['seo writer' => $this->results('1'), 'blog writer' => fn () => Http::response('Bad gateway', 502)]);

        $result = app(UpworkJobDiscoveryService::class)->run('manual');

        $this->assertSame(UpworkRunStatus::Partial, $result['run']->status);
        $this->assertCount(1, $result['new_job_ids']);
        $this->assertSame('api_error', $result['run']->errors[0]['type']);
        $this->assertSame(1, $this->errorsToday());
    }

    public function test_partial_search_data_is_stored_and_the_run_is_partial(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer');
        $this->fakeApi(['seo writer' => fn () => Http::response([
            'data' => ['marketplaceJobPostingsSearch' => ['edges' => [['node' => $this->searchNode('1')]]]],
            'errors' => [['message' => self::SCOPE_MESSAGE, 'path' => ['marketplaceJobPostingsSearch', 'edges', 0, 'node', 'client', 'verificationStatus']]],
        ])]);

        $run = app(UpworkJobDiscoveryService::class)->run('manual')['run'];

        $this->assertSame(UpworkRunStatus::Partial, $run->status);
        $this->assertSame(1, UpworkJob::query()->count());
        $this->assertSame('missing_scope', $run->errors[0]['type']);
        $this->assertContains('client.verificationStatus', $run->errors[0]['context']['fields']);
    }

    public function test_a_missing_scope_fails_the_run_but_keeps_the_connection(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer', 'blog writer');
        $this->fakeApi(['seo writer' => fn () => Http::response(['errors' => [['message' => self::SCOPE_MESSAGE]]], 403), 'blog writer' => $this->results('1')]);

        $run = app(UpworkJobDiscoveryService::class)->run('manual')['run'];

        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertSame(1, $run->search_calls);
        $this->assertSame('missing_scope', $run->errors[0]['type']);
        $this->assertTrue($this->upwork()->isConnected());
        $this->assertStringContainsString('client.verificationStatus', $this->upwork()->last_error);
    }

    public function test_an_authentication_failure_fails_the_run_and_marks_the_connection(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer');
        $this->fakeApi(['seo writer' => fn () => Http::response(['message' => 'Unauthorized'], 401)]);

        $run = app(UpworkJobDiscoveryService::class)->run('manual')['run'];

        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertSame(IntegrationStatus::Error, $this->upwork()->status);
    }

    public function test_an_unexpected_exception_fails_the_run_instead_of_leaving_it_running(): void
    {
        $this->connectUpwork();
        $this->useKeywords('seo writer');
        $this->mock(UpworkClient::class)->shouldReceive('searchJobs')->andThrow(new RuntimeException('boom'));

        try {
            app(UpworkJobDiscoveryService::class)->run('manual');
            $this->fail('The exception must still surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $run = UpworkRun::query()->sole();
        $this->assertSame(UpworkRunStatus::Failed, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame('unexpected', $run->errors[0]['type']);
    }

    // --- Test connection -------------------------------------------------------

    public function test_a_super_admin_can_test_the_connection(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['data' => ['user' => ['id' => 'u1', 'name' => 'Bough Digital']]]);

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/test');

        $response->assertOk()->assertJson(['ok' => true, 'data' => ['upwork' => ['account_name' => 'Bough Digital', 'needs_reconnect' => false]]]);
        $this->assertNotNull($response->json('data.upwork.last_tested_at'));
        foreach ([self::UPWORK_TOKEN, self::UPWORK_REFRESH, 'test-client-SECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        Http::assertSentCount(1);
    }

    public function test_a_failed_test_shows_the_exact_error_and_marks_a_rejected_token(): void
    {
        $this->connectUpwork();
        $this->fakeGraphql(['message' => 'Unauthorized'], 401);

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/test');

        $response->assertOk()->assertJson(['ok' => false, 'data' => ['upwork' => ['connected' => false, 'needs_reconnect' => true]]]);
        $this->assertStringContainsString('HTTP 401', $response->json('message'));
    }

    public function test_the_test_makes_no_call_in_fixture_mode(): void
    {
        config(['upwork.driver' => 'fake']);
        $this->connectUpwork();
        Http::fake();

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/test');

        $response->assertOk()->assertJson(['ok' => false]);
        $this->assertStringContainsString('Fixture mode', $response->json('message'));
        Http::assertNothingSent();
    }
}
