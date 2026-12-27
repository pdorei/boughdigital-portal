<?php

namespace Tests\Feature\Runtime;

use App\Jobs\People\PullUpdates;
use App\Services\Messaging\OutboundMail;
use App\Services\Upwork\UpworkDriver;
use App\Support\StagingSafety;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** What a server is told in .env, and what a staging copy may never do. */
class ServerSettingsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const LIVE = ['portal.outbound_mail' => 'mail', 'portal.live_services' => true, 'portal.slack.webhook' => 'https://hooks.slack.example/x', 'upwork.driver' => 'graphql', 'mail.default' => 'smtp', 'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.host' => 'smtp.example.com'];

    private function complete(string $environment, array $more = []): void
    {
        $this->app['env'] = $environment;
        Redis::shouldReceive('connection->command')->andReturn('PONG');
        config([
            'app.debug' => false, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.url' => 'https://portal.qa.example', 'session.secure' => true, 'logging.channels.single.level' => 'info', 'portal.require_two_factor' => true,
            'database.connections.pgsql.password' => 'one-secret', 'database.connections.pgsql_owner' => [...config('database.connections.pgsql'), 'username' => 'the_owner', 'password' => 'another-secret'],
            'queue.default' => 'redis', 'cache.default' => 'redis', 'database.redis.default.password' => 'redis-secret',
            'broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.app_id' => 'a', 'broadcasting.connections.reverb.key' => 'b', 'broadcasting.connections.reverb.secret' => str_repeat('r', 24),
            'broadcasting.connections.reverb.public' => ['host' => 'portal.qa.example', 'port' => 443, 'scheme' => 'https'],
            'portal.collaboration' => ['url' => 'wss://portal.qa.example/collaborate', 'secret' => str_repeat('c', 32)],
            'upwork.driver' => 'graphql', 'mail.default' => 'smtp', ...$more,
        ]);
    }

    private function check(array $options = []): array
    {
        // The test login is the owner of its tables, so problems of the login itself are left out here.
        $code = Artisan::call('portal:check-config', $options);
        $text = preg_replace('/\s+/', ' ', Artisan::output());

        return [$code, $text];
    }

    public function test_staging_reaches_nobody_whatever_the_settings_say(): void
    {
        config(self::LIVE);
        $this->app['env'] = 'staging';
        StagingSafety::apply($this->app);

        $this->assertSame(['dry_run', false, null, 'log'], [config('portal.outbound_mail'), config('portal.live_services'), config('portal.slack.webhook'), config('mail.default')]);
        $this->assertTrue(UpworkDriver::usesFixtures());
        Mail::fake();
        $this->assertSame('simulated', app(OutboundMail::class)->send('kim@acorn.example', 'Hello', 'Text'));
        Mail::assertNothingOutgoing();
    }

    public function test_staging_may_use_a_mail_catcher_on_its_own_server_only(): void
    {
        $this->app['env'] = 'staging';
        foreach ([['127.0.0.1', null, 'smtp'], ['mailpit', null, 'smtp'], ['127.0.0.1', 'smtp://real.example', 'log'], ['127.0.0.1.evil.example', null, 'log']] as [$host, $url, $expected]) {
            config([...self::LIVE, 'mail.mailers.smtp.host' => $host, 'mail.mailers.smtp.url' => $url]);
            StagingSafety::apply($this->app);
            $this->assertSame($expected, config('mail.default'), "$host $url");
        }
        foreach (['ses', 'failover', 'sendmail'] as $mailer) {
            config([...self::LIVE, 'mail.default' => $mailer]);
            StagingSafety::apply($this->app);
            $this->assertSame('log', config('mail.default'));
        }
    }

    public function test_production_settings_are_left_alone(): void
    {
        config(self::LIVE);
        $this->app['env'] = 'production';
        StagingSafety::apply($this->app);
        $this->assertSame(self::LIVE, array_combine(array_keys(self::LIVE), array_map(config(...), array_keys(self::LIVE))));
    }

    public function test_complete_settings_only_leave_what_belongs_to_the_test_database(): void
    {
        $this->complete('production');
        [, $text] = $this->check(['--before-migration' => true]);
        foreach (['APP_', 'SESSION', 'REVERB', 'COLLABORATION', 'Redis', 'QUEUE', 'CACHE', 'FILESYSTEM', 'UPWORK', 'MAIL'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
        foreach (['mail', 'gmail'] as $way) {
            config(['portal.outbound_mail' => $way, 'portal.sender.address' => null]);
            $this->assertStringContainsString('PORTAL_SENDER_ADDRESS is empty', $this->check(['--before-migration' => true])[1], $way);
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function mistakes(): array
    {
        return [
            'debug' => [['app.debug' => true], 'APP_DEBUG is on'],
            'key' => [['app.key' => 'base64:c2hvcnQ='], 'APP_KEY is missing or damaged'],
            'http' => [['app.url' => 'http://portal.qa.example'], 'APP_URL has to start with https'],
            'example address' => [['app.url' => 'https://portal.example.com'], 'still an example address'],
            'cookie' => [['session.secure' => null], 'SESSION_SECURE_COOKIE'],
            'two-factor' => [['portal.require_two_factor' => false], 'PORTAL_REQUIRE_TWO_FACTOR'],
            'rls' => [['database.rls' => false], 'DB_RLS is off'],
            'one login' => [['database.connections.pgsql_owner.username' => null], 'DB_OWNER_USERNAME is missing'],
            'one password' => [['database.connections.pgsql_owner.password' => 'one-secret'], 'same password'],
            'sync queue' => [['queue.default' => 'sync'], 'QUEUE_CONNECTION'],
            'short retry' => [['queue.connections.redis.retry_after' => 90], 'runs twice'],
            'reverb secret' => [['broadcasting.connections.reverb.secret' => 'short'], 'REVERB_APP_SECRET'],
            'open socket' => [['portal.collaboration.url' => 'ws://portal.qa.example'], 'COLLABORATION_URL'],
            'collaboration secret' => [['portal.collaboration.secret' => 'short-secret'], 'COLLABORATION_SECRET'],
            'public files' => [['filesystems.default' => 'public'], 'FILESYSTEM_DISK is public'],
            'upwork' => [['upwork.driver' => null], 'UPWORK_DRIVER'],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_a_wrong_setting_stops_the_release_and_shows_no_secret(array $change, string $expected): void
    {
        $this->complete('production', $change);
        [$code, $text] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString($expected, $text);
        foreach (['one-secret', 'another-secret', 'redis-secret', 'short-secret', str_repeat('r', 24), str_repeat('c', 32), config('app.key')] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_staging_may_share_nothing_with_production(): void
    {
        $this->complete('staging', ['portal.production_names' => ['host' => 'portal.qa.example', 'database' => config('database.connections.pgsql.database'), 'redis_prefix' => config('database.redis.options.prefix'), 'bucket' => null]]);
        StagingSafety::apply($this->app);
        [$code, $text] = $this->check();
        $this->assertSame(1, $code);
        foreach (['same host as production', 'same database as production', 'same redis_prefix as production'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('Staging protection', $text);
        config(['portal.outbound_mail' => 'mail']);
        $this->assertStringContainsString('Staging protection is not active for portal.outbound_mail', $this->check()[1]);
    }

    public function test_every_planned_job_can_be_queued(): void
    {
        $this->setUpPortal();
        config(['portal.semrush.key' => 'x', 'queue.default' => 'database']);
        Queue::fake();
        foreach (app(Schedule::class)->events() as $event) {
            if ($event instanceof CallbackEvent && str_starts_with((string) $event->description, 'portal:')) {
                $event->run($this->app);
                $this->assertSame(0, $event->exitCode, $event->description);
            }
        }
        Queue::assertPushed(PullUpdates::class);
    }
}
