<?php

namespace Tests\Feature\Upwork;

use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkSchemaCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Setting up the Upwork connection: the permission list, a clear message for each way it can fail, and the history of
 * tests. Every HTTP call is faked; nothing may leave the test.
 */
class UpworkSetupTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private const TOKEN_URL = 'www.upwork.com/api/v3/oauth2/token';

    private const GRAPHQL_URL = 'api.upwork.com/graphql';

    private const CALLBACK = 'https://portal.example.test/admin/upwork/oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();
        config(['upwork.driver' => 'graphql', 'upwork.redirect_uri' => self::CALLBACK]);
        Http::preventStrayRequests();
    }

    private function upwork(): PlatformIntegration
    {
        return PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
    }

    private function connectWithSchema(): void
    {
        $integration = $this->connectUpwork();
        $check = $this->passedSchemaCheck();
        $check['groups']['connects'] = ['ok' => true, 'missing' => []];
        $integration->forceFill(['settings' => [...$integration->settings, 'schema_check' => $check]])->save();
    }

    /** @param array<string, mixed> $answers for "common", "search" and "connects": data, or a closure */
    private function answer(array $answers = []): void
    {
        $answers += ['common' => ['user' => ['id' => 'u1', 'name' => 'Test']], 'search' => ['marketplaceJobPostingsSearch' => ['totalCount' => 0]], 'connects' => ['connectsSummary' => ['connectsBalance' => 80]]];
        Http::fake([self::GRAPHQL_URL => function (Request $request) use ($answers) {
            $answer = $answers[match (true) {
                str_contains($request['query'], 'connectsSummary') => 'connects',
                str_contains($request['query'], 'marketplaceJobPostingsSearch') => 'search',
                default => 'common',
            }];

            return $answer instanceof \Closure ? $answer() : Http::response(['data' => $answer]);
        }]);
    }

    private function noScope(): \Closure
    {
        return fn () => Http::response(['data' => null, 'errors' => [['message' => "The client or authentication token doesn't have enough oauth2 permissions/scopes to access: [x]"]]], 403);
    }

    /** @return array<string, string> name => state */
    private function states($response): array
    {
        return array_column($response->json('data.upwork.permissions'), 'state', 'name');
    }

    public function test_the_page_shows_the_exact_callback_address_and_every_permission_before_anything_is_saved(): void
    {
        $response = $this->actingAs($this->superAdmin())->getJson('/admin/api/connections')->assertOk()
            ->assertJsonPath('data.upwork.redirect_uri', self::CALLBACK)
            ->assertJsonPath('data.upwork.redirect_elsewhere', 'portal.example.test')
            ->assertJsonPath('data.upwork.test_data', false);

        $this->assertSame(['common', 'search', 'connects', 'submit', 'messages', 'outcomes', 'contracts'], array_keys($this->states($response)));
        $this->assertSame(['unknown'], array_values(array_unique($this->states($response))));
        Http::assertNothingSent();
    }

    public function test_granted_permissions_are_shown_and_only_a_number_is_asked_about_jobs(): void
    {
        $this->connectWithSchema();
        $this->answer();

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/permissions')->assertOk()->assertJson(['ok' => true]);

        $states = $this->states($response);
        $this->assertSame(['granted', 'granted', 'granted', 'unknown'], [$states['common'], $states['search'], $states['connects'], $states['submit']]);
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request) => str_contains($request['query'], 'edges') || str_contains($request['query'], 'mutation'));
        $this->assertSame(3, app(UpworkApiBudget::class)->usage()['calls']);
        $this->assertSame(0, UpworkJob::query()->count());
        foreach ([self::UPWORK_TOKEN, self::UPWORK_REFRESH, self::UPWORK_CLIENT_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_a_missing_permission_is_named_and_the_connection_stays(): void
    {
        $this->connectWithSchema();
        $this->answer(['search' => $this->noScope(), 'connects' => $this->noScope()]);

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/permissions')->assertOk()->assertJson(['ok' => false]);

        $states = $this->states($response);
        $this->assertSame(['granted', 'missing', 'missing'], [$states['common'], $states['search'], $states['connects']]);
        $this->assertStringContainsString('Read marketplace Job Postings', $response->json('message'));
        $this->assertStringNotContainsString('Ad Credits', $response->json('message'));
        $this->assertTrue($this->upwork()->isConnected());
    }

    public function test_an_optional_permission_does_not_fail_the_check(): void
    {
        $this->connectWithSchema();
        $this->answer(['connects' => $this->noScope()]);

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/permissions')->assertJson(['ok' => true]);

        $this->assertStringContainsString('Optional and not granted: "Ad Credits', $response->json('message'));
    }

    public function test_a_lost_connection_keeps_the_earlier_answers_and_a_new_connection_drops_them(): void
    {
        $this->connectWithSchema();
        $admin = $this->superAdmin();
        $this->answer();
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/permissions')->assertJson(['ok' => true]);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->answer(['common' => fn () => throw new ConnectionException('down')]);
        $response = $this->actingAs($admin)->postJson('/admin/api/connections/upwork/permissions')->assertJson(['ok' => false]);
        $this->assertStringContainsString('Could not reach', $response->json('message'));
        $this->assertSame('granted', $this->states($response)['search']);
        $this->assertTrue($this->upwork()->isConnected());

        $this->upwork()->forceFill(['connected_at' => now()->addMinute()])->save();
        $this->assertSame('unknown', $this->states($this->actingAs($admin)->getJson('/admin/api/connections'))['search']);
    }

    public function test_test_data_and_no_connection_ask_nothing(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/permissions')->assertOk()->assertJson(['ok' => false, 'message' => 'Connect Upwork first.']);

        config(['upwork.driver' => 'fake']);
        $this->connectUpwork();
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/permissions')->assertOk()->assertJson(['ok' => false])->assertJsonPath('data.upwork.test_data', true);
        Http::assertNothingSent();
    }

    public function test_passed_and_failed_tests_are_in_the_history_with_the_person_and_without_a_key(): void
    {
        $this->connectWithSchema();
        $admin = $this->superAdmin();
        $answers = [fn () => Http::response(['data' => ['user' => ['id' => 'u1', 'name' => 'Test']]]), fn () => throw new ConnectionException('down')];
        $this->answer(['common' => function () use (&$answers) {
            return array_shift($answers)();
        }]);

        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/test')->assertJson(['ok' => true]);
        $passedAt = $this->upwork()->setting('last_tested_at');
        $this->travel(5)->minutes();
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/test')->assertJson(['ok' => false]);

        $history = $this->actingAs($admin)->getJson('/admin/api/connections/upwork/history')->assertOk();
        $this->assertSame([false, true], array_column($history->json('data'), 'ok'));
        $this->assertSame([$admin->name, $admin->name], array_column($history->json('data'), 'who'));
        $this->assertStringNotContainsString('SECRET', $history->getContent());
        // A test that failed is not the last successful one.
        $this->assertSame($passedAt, $this->upwork()->setting('last_tested_at'));
    }

    /** @return array<string, array{int, array<string, string>, string}> */
    public static function refusals(): array
    {
        return [
            'wrong key' => [401, ['error' => 'invalid_client'], 'The Upwork key is wrong'],
            'wrong key without a code' => [401, [], 'The Upwork key is wrong'],
            'wrong callback' => [400, ['error' => 'invalid_grant', 'error_description' => 'Redirect URI mismatch'], 'The callback address is wrong. The Upwork key must have exactly this address: '.self::CALLBACK],
            'old sign-in code' => [400, ['error' => 'invalid_grant'], 'The sign-in code has expired or was already used'],
            'refused permission' => [403, ['error' => 'access_denied'], 'Upwork refused permission'],
            'Upwork is down' => [503, [], 'Upwork has a problem at the moment'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_each_refused_sign_in_says_what_is_wrong(int $status, array $body, string $expected): void
    {
        $this->connectUpwork();
        Http::fake([self::TOKEN_URL => Http::response($body, $status)]);

        $response = $this->actingAs($this->superAdmin())->withSession(['upwork_oauth_state' => 'abc'])->get('/admin/upwork/oauth/callback?state=abc&code=one-time');

        $response->assertRedirect('/admin/connections');
        $this->assertStringContainsString($expected, session('status'));
        $this->assertStringStartsWith('Upwork connection failed', session('status'));
        $this->assertStringNotContainsString('SECRET', session('status'));
        $this->assertStringNotContainsString('one-time', session('status'));
    }

    public function test_the_callback_explains_known_errors_and_never_repeats_the_address(): void
    {
        $admin = $this->superAdmin();
        $open = function (string $query) use ($admin): string {
            $this->actingAs($admin)->withSession(['upwork_oauth_state' => 'abc'])->get('/admin/upwork/oauth/callback?'.$query)->assertRedirect('/admin/connections');

            return session('status');
        };

        $this->assertStringContainsString('permission was refused', $open('state=abc&error=access_denied'));
        $this->assertStringContainsString(self::CALLBACK, $open('state=abc&error=redirect_uri_mismatch'));
        $this->assertStringNotContainsString('Call this number', $open('state=abc&error=Call+this+number&error_description=Call+this+number'));
        $this->assertStringContainsString('could not be verified', $open('state=wrong&code=x'));
        Http::assertNothingSent();
    }

    public function test_an_expired_connection_says_so_and_asks_to_reconnect(): void
    {
        $this->connectUpwork();
        $integration = $this->upwork();
        $integration->forceFill(['credentials' => [...$integration->credentials, 'expires_at' => now()->subMinute()->getTimestamp()]])->save();
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

        $response = $this->actingAs($this->superAdmin())->postJson('/admin/api/connections/upwork/test')->assertJson(['ok' => false, 'data' => ['upwork' => ['needs_reconnect' => true]]]);

        $this->assertStringContainsString('The connection has expired, or access was withdrawn', $response->json('message'));
        $this->assertStringContainsString('Reconnect Upwork', $response->json('message'));
    }

    public function test_the_pages_say_when_it_is_test_data_or_not_connected(): void
    {
        $admin = $this->superAdmin();
        $mode = fn (): array => $this->actingAs($admin)->getJson('/admin/api/upwork/mode')->assertOk()->json('data');

        $this->assertSame('disconnected', $mode()['mode']);
        $integration = $this->connectUpwork();
        $this->assertSame(['mode' => 'live', 'text' => null], $mode());

        $integration->forceFill(['status' => 'error'])->save();
        $this->assertStringContainsString('connection was lost', $mode()['text']);

        // Connected in test mode, and the server was switched to the real API afterwards.
        config(['upwork.driver' => 'fake']);
        $this->assertSame('test', $mode()['mode']);
        $this->actingAs($admin)->get('/admin/upwork/oauth/connect')->assertRedirect('/admin/connections');
        $this->assertStringContainsString('not really connected', session('status'));
        config(['upwork.driver' => 'graphql']);
        $this->assertSame('disconnected', $mode()['mode']);

        config(['upwork.driver' => 'wrong']);
        $this->assertSame('problem', $mode()['mode']);
        Http::assertNothingSent();
    }

    public function test_the_connects_check_locks_only_itself(): void
    {
        $this->assertArrayHasKey('connects', UpworkSchemaCheck::groups());
        $this->connectUpwork();

        $this->assertNull(app(UpworkSchemaCheck::class)->storedLockReason('discovery'));
        $this->assertNotNull(app(UpworkSchemaCheck::class)->storedLockReason('connects'));
    }
}
