<?php

namespace Tests;

use App\Services\Installer\InstallerService;
use App\Services\Security\RowLevelSecurity;
use App\Services\Web\PublicPage;
use App\Support\OfflineMode;
use Closure;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Under row-level security a record someone may not see does not exist for them, so 403 can become 404.
        TestResponse::macro('assertNoAccess', function () {
            /** @var TestResponse $this */
            Assert::assertContains($this->status(), config('database.rls') ? [403, 404] : [403], 'Expected no access.');

            return $this;
        });

        // No test may reach an outside service. A call without a prepared answer fails the test.
        Http::preventStrayRequests();
        // File storage at Amazon does not use Laravel's HTTP client, so it gets its own stop.
        config(['filesystems.disks.s3.http_handler' => OfflineMode::refuseStorage(...)]);
        // Reading from Upwork and Semrush is off until expired data is removed. Tests of the readers start from that point.
        config(['retention.default_mode' => 'delete']);

        // Websites are never looked up for real. A test that reads one binds its own names.
        $this->app->instance(PublicPage::class, new PublicPage(fn (string $host): array => []));

        // Tests run as an installed portal whether or not this checkout has a .env.
        // InstallerTest swaps the real check back in.
        $this->app->instance(InstallerService::class, new class extends InstallerService
        {
            public function installed(): bool
            {
                return true;
            }
        });
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.rls', static::restricted());
        $this->signInAsOwner($app);
        // The schema is built once per process, by whichever test comes first, so the policies cannot depend on that test.
        if (env('PORTAL_TEST_RLS', false) && ! static::restricted()) {
            $app['events']->listen(MigrationsEnded::class, fn () => $this->installPolicies());
        }

        $this->refuseNonTestingDatabase($app);

        return $app;
    }

    /**
     * With row-level security on, .env names the restricted role for the portal and the owner beside it.
     * Tests build and empty their own schema, so they sign in as the owner and keep a single connection.
     */
    private function signInAsOwner(Application $app): void
    {
        $config = $app['config'];
        if ($owner = $config->get('database.connections.pgsql_owner.username')) {
            $config->set('database.connections.pgsql.username', $owner);
            $config->set('database.connections.pgsql.password', $config->get('database.connections.pgsql_owner.password'));
        }
        $config->set('database.connections.pgsql_owner.username', null);
    }

    /** PORTAL_TEST_RLS=1 (composer test:rls) runs every request as the restricted database role, with the policies on. */
    protected static function restricted(): bool
    {
        return (bool) env('PORTAL_TEST_RLS', false);
    }

    protected function installPolicies(): void
    {
        $schema = DB::scalar('select current_schema()');
        array_map(DB::unprepared(...), RowLevelSecurity::install($schema, config('database.rls_role')));
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        return $this->asPortalRole(fn () => parent::call($method, $uri, $parameters, $cookies, $files, $server, $content));
    }

    /** Fixtures are written as the owner. The application's own work runs as the role it has in production. */
    protected function asPortalRole(Closure $work): mixed
    {
        if (! config('database.rls')) {
            return $work();
        }
        $pdo = DB::connection()->getPdo();
        $pdo->exec('set role '.config('database.rls_role'));
        try {
            return $work();
        } finally {
            rescue(fn () => $pdo->exec('reset role'), report: false);
        }
    }

    /**
     * Feature tests refresh the schema, so booting against the development
     * database (for example through a cached config) would wipe real data.
     */
    private function refuseNonTestingDatabase(Application $app): void
    {
        $connection = $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests against database [{$database}]. Tests must use a *_testing database (see phpunit.xml)."
            );
        }
    }
}
