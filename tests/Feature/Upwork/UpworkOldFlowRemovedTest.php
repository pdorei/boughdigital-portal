<?php

namespace Tests\Feature\Upwork;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The direct Upwork API flow (GraphQL client, our own OAuth app, fixtures) is
 * gone: Laravel no longer talks to Upwork at all.
 */
class UpworkOldFlowRemovedTest extends TestCase
{
    public function test_old_classes_are_gone(): void
    {
        foreach ([
            'App\Services\Upwork\Client\GraphqlUpworkClient',
            'App\Services\Upwork\Client\FakeUpworkClient',
            'App\Services\Upwork\Client\UpworkClient',
            'App\Services\Upwork\UpworkOAuthService',
            'App\Services\Upwork\UpworkJobDiscoveryService',
            'App\Services\Upwork\UpworkConnectionTester',
            'App\Http\Controllers\Admin\UpworkOAuthController',
            'App\Jobs\Upwork\DiscoverUpworkJobs',
        ] as $class) {
            $this->assertFalse(class_exists($class) || interface_exists($class), "{$class} should be removed.");
        }

        $this->assertFileDoesNotExist(database_path('fixtures/upwork/jobs.json'));
    }

    public function test_old_routes_and_config_are_gone(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();

        foreach ($uris as $uri) {
            $this->assertStringNotContainsString('oauth', $uri);
        }
        $this->assertNotContains('admin/api/connections/upwork/test', $uris);
        $this->assertFalse(Route::has('admin.upwork.oauth.connect'));
        $this->assertFalse(Route::has('admin.upwork.oauth.callback'));

        foreach (['driver', 'client_id', 'client_secret', 'redirect_uri', 'authorize_url', 'token_url', 'graphql_url', 'fixtures_path', 'max_api_calls_per_run'] as $key) {
            $this->assertNull(config("upwork.{$key}"), "config upwork.{$key} should be removed.");
        }
    }

    public function test_no_code_or_env_example_refers_to_the_old_flow(): void
    {
        $patterns = [
            'GraphqlUpworkClient', 'FakeUpworkClient', 'UpworkOAuth', 'UPWORK_DRIVER', 'UPWORK_CLIENT_ID',
            'UPWORK_CLIENT_SECRET', 'UPWORK_REDIRECT_URI', 'api.upwork.com', 'graphql', 'oauth2/token',
        ];

        $files = collect([app_path(), config_path(), base_path('routes'), resource_path('js')])
            ->flatMap(fn (string $dir) => File::allFiles($dir))
            ->map(fn ($file) => $file->getPathname())
            ->push(base_path('.env.example'));

        foreach ($files as $path) {
            $contents = file_get_contents($path);

            foreach ($patterns as $pattern) {
                $this->assertStringNotContainsStringIgnoringCase($pattern, $contents, "{$path} still mentions {$pattern}.");
            }
        }
    }

    public function test_laravel_has_no_http_call_to_upwork(): void
    {
        foreach (File::allFiles(app_path()) as $file) {
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/Http::|->(get|post|put|patch|delete)\(/', $line)) {
                    $this->assertDoesNotMatchRegularExpression('/upwork\.com/i', $line, "{$file->getPathname()}:".($number + 1).' calls Upwork.');
                }
            }
        }
    }
}
