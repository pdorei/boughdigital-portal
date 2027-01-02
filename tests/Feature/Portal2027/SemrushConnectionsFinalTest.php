<?php

namespace Tests\Feature\Portal2027;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\ReadMailbox;
use App\Jobs\Connectors\ReadSearchFigures;
use App\Jobs\Connectors\ReadXeroLedger;
use App\Jobs\Connectors\TakeDomainSnapshots;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Models\ClientIntegration;
use App\Models\ClientSync;
use App\Models\DomainSnapshot;
use App\Models\KeywordPosition;
use App\Models\PlatformIntegration;
use App\Models\TrackedKeyword;
use App\Models\XeroRecord;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Connectors\GoogleApi;
use App\Services\Connectors\ServiceConnections;
use App\Services\Notifications\NotificationCopies;
use App\Services\Retention\ProviderDataSweep;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushException;
use App\Services\Web\PublicPage;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Semrush, tests of connections and their history, with prepared answers in the documented form. No test reaches a real service. */
class SemrushConnectionsFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    /** @var array<string, mixed> start of an address => answer */
    private array $answers = [];

    /** @var array<string, string> Semrush report => answer */
    private array $reports = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            foreach ($this->answers as $start => $answer) {
                if (str_starts_with($request->url(), $start)) {
                    $answer = $answer instanceof \Closure ? $answer($request) : $answer;

                    return is_array($answer) ? Http::response($answer) : $answer;
                }
            }
            if (str_starts_with($request->url(), 'https://api.semrush.com/')) {
                return Http::response($this->reports[$request['type'] ?? ''] ?? 'ERROR 50 :: NOTHING FOUND');
            }

            return Http::response(['error' => ['status' => 'NOT_PREPARED']], 404);
        });
        $this->app->instance(PublicPage::class, new PublicPage(fn (): array => ['93.184.216.34']));
        $this->account->update(['website_url' => 'https://www.acorn.example/home', 'country' => 'Australia']);
    }

    private function semrush(int $units = 100000): void
    {
        config(['portal.semrush.key' => 'server-key', 'portal.semrush.monthly_units' => $units]);
    }

    private function link(IntegrationProvider $provider, string $reference, array $more = []): ClientIntegration
    {
        return $this->account->integrations()->create(['provider' => $provider, 'auth_type' => 'reference', 'status' => 'connected', 'credentials' => ['reference' => $reference, ...$more], 'connected_at' => now()]);
    }

    private function google(): PlatformIntegration
    {
        return $this->connect(Provider::Google, ['scope' => implode(' ', array_map(fn ($scope) => "https://www.googleapis.com/auth/$scope", array_keys(ServiceConnections::GOOGLE_FEATURES)))]);
    }

    private function connect(Provider $provider, array $settings = [], array $credentials = []): PlatformIntegration
    {
        return PlatformIntegration::query()->updateOrCreate(['provider' => $provider], ['status' => 'connected', 'connected_at' => now(), 'credentials' => ['client_secret' => 'app-secret', 'access_token' => 'token-1', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addHour()->getTimestamp(), ...$credentials],
            'settings' => ['client_id' => 'app-id', 'workspace_id' => $this->space->id, 'account_name' => 'marketing@agency.example', 'tenant_id' => 'tenant-1', ...$settings]]);
    }

    private function campaign(string $id = '77_1', string $url = 'acorn.example', int $keywords = 2): array
    {
        return ['id' => $id, 'url' => $url, 'type' => 'rootdomain', 'engine' => 'google', 'device' => 'desktop', 'language' => 'English', 'keywords_count' => $keywords];
    }

    // Position Tracking.

    public function test_a_campaign_fills_the_daily_positions_with_its_own_source(): void
    {
        $this->travelTo('2026-03-10 03:00:00');
        $this->semrush();
        $followed = $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => 'will lawyer', 'intent' => 'navigational']);
        KeywordPosition::query()->create(['workspace_id' => $this->space->id, 'tracked_keyword_id' => $followed->id, 'date' => '2026-03-08', 'position' => 50, 'source' => 'import']);
        $link = $this->link(IntegrationProvider::Semrush, '77');
        $this->answers = [
            'https://api.semrush.com/management/v1/projects/77/tracking/campaigns' => ['project_id' => '77', 'campaigns' => [$this->campaign(), $this->campaign('77_2', 'other.example')]],
            'https://api.semrush.com/reports/v1/projects/77_1/tracking/' => ['total' => 2, 'state' => '0', 'limit' => 2, 'offset' => 0, 'data' => [
                '0' => ['Pi' => '8', 'Ph' => 'Will Lawyer', 'In' => ['0' => 'c', '1' => 't'], 'Cp' => '4.50', 'Nq' => '900', 'Dt' => ['20260308' => ['*.acorn.example/*' => 9], '20260309' => ['*.acorn.example/*' => 7]], 'Lu' => ['20260309' => ['*.acorn.example/*' => 'https://acorn.example/wills']]],
                '1' => ['Pi' => '9', 'Ph' => 'probate', 'In' => ['0' => 'i'], 'Cp' => '1.00', 'Nq' => '100', 'Dt' => ['20260309' => ['*.acorn.example/*' => '-'], '20260310' => ['*.acorn.example/*' => 'soon']], 'Lu' => []],
            ]],
        ];
        $path = $this->url("clients/{$this->account->id}/integrations/$link->id/sync");
        foreach (['writer', 'va', 'client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->postJson($path)->status(), [403, 404]);
        }
        $this->as('admin')->postJson($path)->assertAccepted();
        $this->assertSame('connected', $link->refresh()->status->value, (string) $link->last_error);
        $this->assertNotNull($link->last_used_at);

        $rows = KeywordPosition::query()->with('keyword')->orderBy('date')->get()->map(fn ($row) => [TrackedKeyword::query()->find($row->tracked_keyword_id)->keyword, $row->date->toDateString(), $row->position, $row->source])->all();
        $this->assertEqualsCanonicalizing([['will lawyer', '2026-03-08', 50, 'import'], ['will lawyer', '2026-03-09', 7, 'semrush_tracking'], ['probate', '2026-03-09', null, 'semrush_tracking']], $rows);
        $this->assertSame([900, 'navigational', 'https://acorn.example/wills'], [$followed->refresh()->volume, $followed->intent, $followed->url]);
        $this->assertTrue(TrackedKeyword::query()->where('keyword', 'probate')->sole()->is_tracked);
        // One request for the campaigns and two keywords.
        $this->assertSame(100000 - 300, app(SemrushClient::class)->remaining());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/77_1/') && $request['type'] === 'tracking_position_organic' && $request['date_begin'] === '20260208' && $request['date_end'] === '20260310' && $request['display_limit'] == 2);

        // The general database does not overrule a fresh campaign, and a second run in the same week costs nothing.
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 2000, 'margin_percent' => 35]);
        $this->reports = ['domain_organic' => "Keyword;Position;Search Volume;CPC;Keyword Difficulty Index;Url;Traffic (%);Intents\nwill lawyer;30;900;4.50;31;https://acorn.example/wills;62.50;0\n"];
        CheckKeywordPositions::dispatchSync($this->space->id);
        $this->assertSame(0, KeywordPosition::query()->where('source', 'semrush')->count());
        Http::assertSentCount(2 + 3);
    }

    public function test_the_portal_does_not_guess_between_campaigns(): void
    {
        $this->semrush();
        $link = $this->link(IntegrationProvider::Semrush, '77');
        $path = $this->url("clients/{$this->account->id}/integrations/$link->id/sync");
        $this->answers = ['https://api.semrush.com/management/' => ['campaigns' => [$this->campaign(), $this->campaign('77_2')]]];
        $this->as('admin')->postJson($path)->assertAccepted();
        $this->assertStringContainsString('77_1 (google desktop), 77_2', $link->refresh()->last_error);
        $this->answers = ['https://api.semrush.com/management/' => ['campaigns' => []]];
        $this->as('admin')->postJson($path)->assertAccepted();
        $this->assertStringContainsString('no Position Tracking campaign for the website', $link->refresh()->last_error);
        $this->assertSame(0, KeywordPosition::query()->count());
    }

    #[DataProvider('refusals')]
    public function test_each_refusal_of_semrush_has_its_own_message_and_never_the_key(mixed $body, int $status, string $reason, string $text, int $calls): void
    {
        $this->semrush();
        $this->answers = ['https://api.semrush.com/' => fn () => Http::response($body, $status)];
        try {
            app(SemrushClient::class)->campaigns('77');
            $this->fail('Semrush refused.');
        } catch (SemrushException $exception) {
            $this->assertSame($reason, $exception->reason);
            $this->assertStringContainsString($text, $exception->getMessage());
            $this->assertStringNotContainsString('server-key', $exception->getMessage());
        }
        Http::assertSentCount($calls);
    }

    public static function refusals(): array
    {
        return [
            'wrong key' => [['code' => 120, 'message' => 'WRONG KEY server-key'], 400, 'key', 'does not accept the API key', 1],
            'plan' => [['code' => 130, 'message' => 'API DISABLED'], 400, 'plan', 'subscription does not allow', 1],
            'units' => [['code' => 132, 'message' => 'API UNITS BALANCE IS ZERO'], 400, 'units', 'no API units left', 1],
            'too fast' => ['', 429, 'busy', 'too many requests', 3],
            'blocked' => ['', 446, 'busy', 'too many requests', 1],
            'down' => ['', 503, 'temporary', 'has a problem at the moment', 3],
            'unknown project' => [['code' => 512], 400, 'refused', 'does not know this project', 1],
            'a web page' => ['<html>Maintenance</html>', 200, 'invalid', 'cannot read', 1],
        ];
    }

    public function test_no_key_no_units_and_a_web_page_are_told_apart_in_the_reports_too(): void
    {
        $client = app(SemrushClient::class);
        $reason = function (callable $call): string {
            try {
                $call();
            } catch (SemrushException $exception) {
                return $exception->reason;
            }

            return 'none';
        };
        $this->assertSame('missing', $reason(fn () => $client->overview('acorn.example', 'au')));
        $this->semrush(5);
        $this->assertSame('own_limit', $reason(fn () => $client->overview('acorn.example', 'au')));
        Http::assertNothingSent();
        $this->semrush();
        $this->assertSame(['traffic' => null, 'keywords' => null], $client->overview('acorn.example', 'au'));
        $this->reports = ['domain_ranks' => '<!doctype html><p>Sorry; not now</p>'];
        $this->assertSame('invalid', $reason(fn () => $client->overview('acorn.example', 'au')));
    }

    // Monthly comparison.

    public function test_a_month_is_read_once_for_client_and_competitors_and_big_steps_are_marked(): void
    {
        $this->semrush();
        $this->account->competitors()->create(['competitor_name' => 'Rival', 'competitor_domain' => 'rival.example']);
        $links = "ascore;total;domains_num\n";
        $figures = function (int $traffic, int $authority) use ($links): void {
            $this->reports = ['domain_ranks' => "Domain;Organic Keywords;Organic Traffic\nx;25;$traffic\n", 'domain_organic' => "Keyword;Traffic (%)\nacorn legal;20.50\nacorn;10.00\n"];
            $this->answers = ['https://api.semrush.com/analytics/v1/' => Http::response("$links$authority;1000;40\n")];
        };
        $this->travelTo('2026-02-03 03:00:00');
        $figures(1000, 30);
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertSame(2, DomainSnapshot::query()->count(), (string) ClientSync::query()->value('error'));
        $sent = count(Http::recorded());
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertCount($sent, Http::recorded());
        // Two domains of 50 units and two branded keywords of 10.
        $this->assertSame(100000 - 120, app(SemrushClient::class)->remaining());

        $this->travelTo('2026-03-03 03:00:00');
        $figures(700, 31);
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertSame(4, DomainSnapshot::query()->count());
        $page = $this->url("reporting/clients/{$this->account->id}/performance");
        $data = $this->as('team_leader')->getJson($page)->assertOk()->json('data.domains');
        $own = $data['domains'][0];
        $this->assertSame(['acorn.example', true, 700, 31, 1000, 40, 30.5], [$own['domain'], $own['is_client'], $own['traffic'], $own['authority'], $own['backlinks'], $own['referring_domains'], (float) $own['branded_share']]);
        $this->assertEquals(['percent' => -30, 'marked' => true], $own['changes']['traffic']);
        $this->assertFalse($own['changes']['authority']['marked']);
        $this->assertNull($data['domains'][1]['branded_share']);

        $this->assertStringNotContainsString('rival.example', $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->getContent());
        foreach (['client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->getJson($page)->status(), [403, 404]);
        }
    }

    public function test_the_monthly_comparison_stops_at_the_unit_limit_and_says_so(): void
    {
        // Nothing is asked for at the end of a month, so there is no limit to reach then.
        $this->travelTo('2026-03-10 03:00:00');
        $this->semrush(5);
        TakeDomainSnapshots::dispatchSync($this->space->id);
        Http::assertNothingSent();
        $this->assertSame(0, DomainSnapshot::query()->count());
        $this->as('team_leader')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->assertJsonPath('data.domains.problem', 'The monthly Semrush limit is used up.');
    }

    /** @return array<string, array{0: string, 1: bool}> a moment in Sydney, and whether figures are asked for */
    public static function daysOfTheMonth(): array
    {
        return [
            'the 28th' => ['2026-12-28 23:30', true], 'the 29th' => ['2026-12-29 00:30', false], 'the 30th' => ['2026-12-30 12:00', false], 'the 31st' => ['2026-12-31 23:30', false],
            'new year' => ['2027-01-01 00:30', true], 'end of a 30 day month' => ['2026-04-30 12:00', false], 'end of February' => ['2026-02-28 23:30', true], 'the day after February' => ['2026-03-01 00:30', true],
            'leap year, the 28th' => ['2028-02-28 12:00', true], 'leap day' => ['2028-02-29 12:00', false], 'after leap day' => ['2028-03-01 00:30', true],
        ];
    }

    #[DataProvider('daysOfTheMonth')]
    public function test_no_monthly_figures_are_bought_after_the_28th(string $moment, bool $asks): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, 'Australia/Sydney'));
        $this->semrush(5);
        TakeDomainSnapshots::dispatchSync($this->space->id);
        // With this limit nothing can be bought. The message shows whether the portal tried.
        $this->as('team_leader')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->assertJsonPath('data.domains.problem', $asks ? 'The monthly Semrush limit is used up.' : null);
        Http::assertNothingSent();
    }

    public function test_figures_that_expire_at_the_end_of_a_month_are_not_bought_twice(): void
    {
        $this->semrush();
        $this->reports = ['domain_ranks' => "Domain;Organic Keywords;Organic Traffic\nx;25;1000\n", 'domain_organic' => "Keyword;Traffic (%)\nacorn legal;20.50\n"];
        $this->answers = ['https://api.semrush.com/analytics/v1/' => fn () => Http::response("ascore;total;domains_num\n30;1000;40\n")];
        $months = fn () => DatabaseContext::forWorkspace($this->space, fn () => DomainSnapshot::query()->orderBy('id')->pluck('month')->map(fn ($month) => CarbonImmutable::parse($month)->toDateString())->all());
        $spent = fn () => 100000 - app(SemrushClient::class)->remaining();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00', 'Australia/Sydney'));
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertSame(['2026-12-01'], $months());
        $units = $spent();
        $this->assertGreaterThan(0, $units);

        // A month old, so the terms of Semrush want it gone. December is not bought again for its last hours.
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00', 'Australia/Sydney'));
        app(ProviderDataSweep::class)->due();
        $this->assertSame([], $months());
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertSame([[], $units], [$months(), $spent()]);

        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00', 'Australia/Sydney'));
        app(ProviderDataSweep::class)->due();
        TakeDomainSnapshots::dispatchSync($this->space->id);
        $this->assertSame(['2027-01-01'], $months());
    }

    // Connections.

    public function test_semrush_and_slack_are_saved_encrypted_and_the_server_setting_is_the_fallback(): void
    {
        config(['portal.semrush.key' => null, 'portal.slack.webhook' => null]);
        $semrush = app(SemrushClient::class);
        $this->assertFalse($semrush->isConfigured());
        foreach (['admin', 'team_leader', 'client'] as $role) {
            $this->as($role)->patchJson('/admin/api/connections/semrush', ['api_key' => 'new-key-1234'])->assertForbidden();
            $this->as($role)->postJson('/admin/api/connections/semrush/test')->assertForbidden();
            $this->as($role)->postJson('/admin/api/connections/semrush/sync')->assertForbidden();
            $this->as($role)->getJson('/admin/api/connections/semrush/history')->assertForbidden();
        }
        $this->as('owner')->patchJson('/admin/api/connections/slack', ['webhook' => 'https://evil.example/hook'])->assertJsonValidationErrors('webhook');
        $this->as('owner')->patchJson('/admin/api/connections/semrush', ['monthly_units' => 'many'])->assertJsonValidationErrors('monthly_units');
        $saved = $this->as('owner')->patchJson('/admin/api/connections/semrush', ['api_key' => 'new-key-1234', 'monthly_units' => '700'])->assertOk()->assertJsonPath('data.semrush.connected', true)->assertJsonPath('data.semrush.last_success_at', null);
        $this->assertStringNotContainsString('new-key-1234', $saved->getContent().DB::table('platform_integrations')->value('credentials').DB::table('activity_log')->get()->toJson());
        $this->assertSame([true, 700], [$semrush->isConfigured(), $semrush->remaining()]);
        $this->as('owner')->patchJson('/admin/api/connections/slack', ['webhook' => 'https://hooks.slack.com/services/T/B/x'])->assertOk();
        $this->assertTrue(NotificationCopies::slackAvailable());
        $this->as('owner')->getJson('/admin/profile/notifications')->assertOk()->assertExactJson(['data' => ['slack_available' => true]]);
        config(['portal.live_services' => false]);
        $this->assertFalse(NotificationCopies::slackAvailable(), 'A staging copy never writes to Slack, also not with a saved address.');

        config(['portal.semrush.key' => 'server-key']);
        $this->as('owner')->postJson('/admin/api/connections/semrush/disconnect')->assertOk()->assertJsonPath('data.semrush.server_setting', true);
        $this->answers = ['https://www.semrush.com/users/countapiunits.html' => Http::response('12,345')];
        $this->as('owner')->postJson('/admin/api/connections/semrush/test')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('message', 'Semrush accepts the key. 12,345 API units are left on the account.');
        Http::assertSent(fn (Request $request) => $request['key'] === 'server-key');
    }

    public function test_a_slack_refusal_is_shown_on_the_connection_without_the_address(): void
    {
        config(['portal.slack.webhook' => 'https://hooks.slack.com/services/T/B/hidden']);
        $this->people['admin']->forceFill(['notification_copies' => ['slack' => true]])->save();
        $this->answers = ['https://hooks.slack.com/' => fn () => Http::response('no_service', 404)];
        app(NotificationCopies::class)->send($this->space->id, [$this->people['admin']->id], 'Hello', null);
        $page = $this->as('owner')->getJson('/admin/api/connections')->assertOk();
        $this->assertStringContainsString('no longer accepts this webhook', $page->json('data.slack.last_error'));
        $this->assertStringNotContainsString('hidden', $page->getContent());
        $this->answers = ['https://hooks.slack.com/' => fn () => Http::response('ok')];
        app(NotificationCopies::class)->send($this->space->id, [$this->people['admin']->id], 'Hello', null);
        $this->as('owner')->getJson('/admin/api/connections')->assertJsonPath('data.slack.last_error', null);
        $this->assertSame(['Works again', 'Stopped working'], array_column($this->getJson('/admin/api/connections/slack/history')->assertOk()->json('data'), 'what'));
    }

    #[DataProvider('services')]
    public function test_a_test_asks_one_harmless_question_and_keeps_the_result(Provider $provider, array $settings, array $credentials, array $good, string $needle, array $bad): void
    {
        $this->connect($provider, $settings, $credentials);
        $test = "/admin/api/connections/$provider->value/test";
        $this->answers = $good;
        $answer = $this->as('owner')->postJson($test)->assertOk();
        $this->assertTrue($answer->json('ok'), (string) $answer->json('message'));
        $this->assertStringContainsString($needle, $answer->json('message'));
        $this->assertNotNull($answer->json("data.$provider->value.last_tested_at"));
        $this->assertNull($answer->json("data.$provider->value.last_success_at"), 'A test is not a sync.');
        $this->assertSame([], Http::recorded(fn (Request $request) => ! in_array($request->method(), $provider === Provider::GooglePlaces ? ['POST'] : ['GET'], true))->all());

        $this->answers = [...array_fill_keys(array_keys($good), Http::response(['error' => 'internal detail'], $bad[0])), 'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400), 'https://identity.xero.com/' => Http::response(['error' => 'invalid_grant'], 400)];
        $answer = $this->postJson($test)->assertOk()->assertJsonPath('ok', false);
        $this->assertStringContainsString($bad[1], $answer->json("data.$provider->value.last_error"));
        $this->assertStringNotContainsString('internal detail', $answer->getContent());
        $history = $this->getJson("/admin/api/connections/$provider->value/history")->assertOk()->json('data');
        $this->assertSame([false, true], array_column(array_values(array_filter($history, fn ($row) => $row['what'] === 'Tested')), 'ok'));
    }

    public static function services(): array
    {
        return [
            'Claude' => [Provider::Anthropic, [], ['api_key' => 'sk-1'], ['https://api.anthropic.com/v1/models' => ['data' => []]], 'accepts the key', [403, 'may not do this']],
            'Google' => [Provider::Google, ['scope' => 'https://www.googleapis.com/auth/gmail.readonly'], [], ['https://openidconnect.googleapis.com/v1/userinfo' => ['email' => 'marketing@agency.example'], 'https://gmail.googleapis.com/gmail/v1/users/me/profile' => ['emailAddress' => 'x']], 'marketing@agency.example', [403, 'could not be read']],
            'Xero' => [Provider::Xero, [], [], ['https://api.xero.com/connections' => [['tenantType' => 'ORGANISATION', 'tenantId' => 'tenant-1', 'tenantName' => 'Agency']]], 'Agency', [403, 'could not be read']],
            'WhatsApp' => [Provider::WhatsApp, ['phone_number_id' => '555'], [], ['https://graph.facebook.com/' => ['display_phone_number' => '+61 2 5550 1234']], '+61 2 5550 1234', [401, 'does not accept the access token']],
            'Places' => [Provider::GooglePlaces, [], ['api_key' => 'p'], ['https://places.googleapis.com/' => ['places' => [['id' => 'a']]]], 'accepts the key', [403, 'refused the key']],
        ];
    }

    public function test_try_again_starts_the_sync_of_a_connected_service_only(): void
    {
        Queue::fake();
        $this->as('owner')->postJson('/admin/api/connections/google/sync')->assertUnprocessable();
        $this->google();
        $this->postJson('/admin/api/connections/google/sync')->assertAccepted();
        Queue::assertPushed(ReadMailbox::class, fn ($job) => $job->workspaceId === $this->space->id);
        Queue::assertPushed(ReadSearchFigures::class, 1);
        $this->postJson('/admin/api/connections/whatsapp/sync')->assertNotFound();
    }

    public function test_a_token_refused_before_its_time_is_refreshed_once_and_a_busy_read_is_repeated(): void
    {
        $this->google();
        $this->answers = ['https://oauth2.googleapis.com/token' => ['access_token' => 'token-2', 'expires_in' => 3600], 'https://www.googleapis.com/' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer token-2') ? Http::response(['ok' => 1]) : Http::response([], 401)];
        $call = fn (bool $writes = false) => app(GoogleApi::class)->call($this->space->id, 'drive.file', $writes ? 'POST' : 'GET', 'https://www.googleapis.com/drive/v3/about', writes: $writes);
        $this->assertSame(['ok' => 1], $call());
        $before = count(Http::recorded());
        $this->answers = ['https://www.googleapis.com/' => fn () => Http::response([], 503)];
        rescue($call, report: false);
        $this->assertCount($before + 3, Http::recorded());
        rescue(fn () => $call(true), report: false);
        $this->assertCount($before + 4, Http::recorded(), 'Something that creates is never repeated after an unclear answer.');
        $this->answers = ['https://oauth2.googleapis.com/token' => ['access_token' => 'token-3', 'expires_in' => 3600], 'https://www.googleapis.com/' => fn () => Http::response([], 401)];
        rescue($call, report: false);
        $this->assertSame('error', PlatformIntegration::for(Provider::Google)->status->value);
    }

    public function test_a_busy_claude_is_asked_again_and_a_problem_with_the_account_is_named(): void
    {
        $this->connect(Provider::Anthropic, credentials: ['api_key' => 'sk-1']);
        $turn = 0;
        $good = ['model' => 'claude', 'content' => [['type' => 'text', 'text' => 'Hello']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'stop_reason' => 'end_turn'];
        $this->answers = ['https://api.anthropic.com/v1/messages' => function () use (&$turn, $good) {
            return ++$turn === 1 ? Http::response(['error' => ['type' => 'overloaded_error']], 529) : Http::response($good);
        }];
        $ask = fn () => app(ClaudeClient::class)->message('claude', 'Be brief.', 'Hi');
        $this->assertSame('Hello', $ask()->text);
        $this->assertSame(2, $turn);
        $this->answers = ['https://api.anthropic.com/v1/messages' => fn () => Http::response(['error' => ['type' => 'billing_error', 'message' => 'internal detail']], 402)];
        rescue($ask, report: false);
        Http::assertSentCount(3);
        $connection = PlatformIntegration::for(Provider::Anthropic);
        $this->assertSame([true, true], [$connection->isConnected(), str_contains($connection->last_error, 'billing')]);
    }

    // Client connections.

    public function test_a_client_connection_is_tested_by_who_manages_it_and_keeps_its_history(): void
    {
        $link = $this->link(IntegrationProvider::WordPress, 'https://acorn.example/wp-admin/', ['username' => 'bough', 'app_password' => 'ab cd']);
        $path = $this->url("clients/{$this->account->id}/integrations/$link->id");
        foreach (['writer', 'va', 'client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->postJson("$path/test")->status(), [403, 404]);
            $this->assertContains($this->as($role)->getJson("$path/history")->status(), [403, 404]);
        }
        $this->as('admin')->postJson($this->url("clients/{$this->foreign->id}/integrations/$link->id/test"))->assertNotFound();
        $this->answers = ['https://acorn.example/wp-json/wp/v2/users/me' => ['id' => 4, 'capabilities' => ['edit_posts' => true]]];
        $this->as('admin')->postJson("$path/test")->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Basic '.base64_encode('bough:abcd')));
        $this->answers = ['https://acorn.example/' => Http::response(['message' => 'internal detail'], 401)];
        $answer = $this->postJson("$path/test")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('data.status', 'error');
        $this->assertStringContainsString('did not accept the user name', $answer->json('message'));
        $this->assertStringNotContainsString('internal detail', $answer->getContent());
        $history = $this->getJson("$path/history")->assertOk();
        $this->assertSame([[false, true], ['QA Admin', 'QA Admin']], [array_column($history->json('data'), 'ok'), array_column($history->json('data'), 'who')]);
        $this->assertStringNotContainsString('ab cd', $history->getContent());
    }

    public function test_the_daily_reading_reaches_every_client_connection_of_the_workspace(): void
    {
        $this->google();
        $link = $this->link(IntegrationProvider::GoogleBusiness, 'accounts/1/locations/2');
        $this->answers = ['https://mybusiness.googleapis.com/' => ['reviews' => [['reviewId' => 'r1', 'starRating' => 'FIVE', 'createTime' => '2026-03-01T00:00:00Z']]]];
        ReadSearchFigures::dispatchSync($this->space->id);
        $this->assertNotNull($link->refresh()->last_used_at, (string) $link->last_error);
        $this->assertSame(1, $this->account->reviews()->count());
    }

    // Xero.

    public function test_credit_notes_lower_income_and_costs(): void
    {
        $this->travelTo('2026-03-10 03:00:00');
        $this->connect(Provider::Xero);
        $row = fn (string $what, string $id, string $type, float $sum, array $more = []) => ["{$what}ID" => $id, "{$what}Number" => $id, 'Type' => $type, 'Status' => 'AUTHORISED', 'Contact' => ['Name' => 'Someone'], 'Date' => '/Date(1772496000000+0000)/', 'CurrencyCode' => 'AUD', 'CurrencyRate' => 1, 'SubTotal' => $sum, ...$more];
        $this->answers = [
            'https://api.xero.com/api.xro/2.0/Invoices' => ['Invoices' => [$row('Invoice', 'I1', 'ACCREC', 1000), $row('Invoice', 'B1', 'ACCPAY', 300)]],
            'https://api.xero.com/api.xro/2.0/CreditNotes' => ['CreditNotes' => [$row('CreditNote', 'C1', 'ACCRECCREDIT', 200), $row('CreditNote', 'C2', 'ACCPAYCREDIT', 50, ['CurrencyCode' => 'USD', 'CurrencyRate' => 0.5]), $row('CreditNote', 'C3', 'ACCRECCREDIT', 999, ['Status' => 'DRAFT'])]],
        ];
        ReadXeroLedger::dispatchSync($this->space->id);
        $this->assertNull(PlatformIntegration::for(Provider::Xero)->last_error);
        $this->assertNotNull(PlatformIntegration::for(Provider::Xero)->last_success_at);
        $sum = fn (string $kind) => (float) XeroRecord::query()->where('kind', $kind)->sum('amount_aud');
        $this->assertSame([800.0, 200.0, 4], [$sum('income'), $sum('cost'), XeroRecord::query()->count()]);
    }
}
