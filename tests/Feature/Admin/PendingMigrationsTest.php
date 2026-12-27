<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Database\PendingMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Admin\Concerns\InteractsWithDatabaseMaintenance;
use Tests\TestCase;

/**
 * The production failure after deploying the Upwork feature: the code was
 * uploaded, the Upwork tables did not exist yet, and every admin page
 * (including Admin > Database, where migrations are run) crashed.
 *
 * Runs on boughdigital_testing inside RefreshDatabase's transaction, so the
 * dropped tables and migration rows are restored after each test.
 */
class PendingMigrationsTest extends TestCase
{
    /** Migrations always run as the role that owns the tables. */
    protected static function restricted(): bool
    {
        return false;
    }

    use InteractsWithDatabaseMaintenance;
    use RefreshDatabase;

    private const UPWORK_MIGRATIONS = [
        '2026_11_26_001500_create_upwork_tables',
        '2026_11_26_001600_add_quality_flags_to_upwork_proposals',
        '2026_11_26_001700_add_call_breakdown_and_details_to_upwork',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMaintenance();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMaintenance();
        parent::tearDown();
    }

    /**
     * The state right after uploading the Upwork code: its migrations have
     * not run, so its tables do not exist.
     */
    private function deployUpworkWithoutMigrating(bool $leaveMigrationRows = false): void
    {
        foreach (['upwork_proposals', 'upwork_job_decisions', 'upwork_jobs', 'upwork_runs'] as $table) {
            Schema::drop($table);
        }

        if (! $leaveMigrationRows) {
            DB::table('migrations')->whereIn('migration', self::UPWORK_MIGRATIONS)->delete();
        }

        $this->freshRequestState();
    }

    /**
     * Each real request gets new scoped services; the test app reuses one container.
     */
    private function freshRequestState(): void
    {
        $this->app->forgetScopedInstances();
        app(PendingMigrations::class)->forget();
    }

    public function test_super_admin_is_sent_to_the_database_page_while_migrations_are_pending(): void
    {
        $this->deployUpworkWithoutMigrating();
        $this->actingAs($this->superAdmin());

        $this->get('/admin/dashboard')
            ->assertRedirect('/admin/database')
            ->assertSessionHas('status', '3 pending migrations — run them to finish the update.');

        foreach (['/admin/upwork/overview', '/admin/users', '/admin/settings', '/admin/connections'] as $path) {
            $this->get($path)->assertRedirect('/admin/database');
        }

        $this->getJson('/admin/api/upwork/jobs')
            ->assertStatus(409)
            ->assertJsonPath('pending_migrations', 3)
            ->assertJsonPath('message', '3 pending migrations — run them to finish the update.');
    }

    public function test_the_database_page_and_its_api_still_work_while_migrations_are_pending(): void
    {
        $this->deployUpworkWithoutMigrating();
        $this->actingAs($this->superAdmin());

        $this->get('/admin/database')
            ->assertOk()
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('upwork_jobs');

        $this->getJson('/admin/api/database')
            ->assertOk()
            ->assertJsonPath('data.totals.pending', 3);
    }

    public function test_a_workspace_users_dashboard_still_loads(): void
    {
        $this->deployUpworkWithoutMigrating();

        $user = $this->workspaceUser(UserRole::Admin);
        $this->actingAs($user);

        $this->get("/{$user->workspaces()->sole()->slug}/dashboard")->assertOk();
        $this->getJson("/{$user->workspaces()->sole()->slug}/api/clients")->assertOk();
    }

    public function test_running_the_migrations_from_the_database_page_ends_the_redirect(): void
    {
        $this->deployUpworkWithoutMigrating();
        $this->actingAs($this->superAdmin());

        $this->get('/admin/dashboard')->assertRedirect('/admin/database');

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
        $this->app->forgetScopedInstances();

        $this->assertTrue(Schema::hasTable('upwork_jobs'));
        $this->get('/admin/dashboard')->assertOk();
        $this->get('/admin/upwork/overview')->assertOk();
        $this->getJson('/admin/api/nav-badges')->assertOk();
    }

    public function test_migrating_outside_the_database_page_also_ends_the_redirect(): void
    {
        $this->deployUpworkWithoutMigrating();
        $this->actingAs($this->superAdmin());
        $this->get('/admin/dashboard')->assertRedirect('/admin/database');

        // The MigrationsEnded listener clears the cached count.
        Artisan::call('migrate', ['--force' => true]);
        $this->app->forgetScopedInstances();

        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_the_pending_count_is_cached_until_the_migration_files_change_or_migrations_run(): void
    {
        $this->deployUpworkWithoutMigrating();
        $this->actingAs($this->superAdmin());
        $this->get('/admin/dashboard')->assertRedirect('/admin/database');

        // Rows written behind the app's back (no MigrationsEnded event): the cached count stands.
        foreach (self::UPWORK_MIGRATIONS as $migration) {
            DB::table('migrations')->insert(['migration' => $migration, 'batch' => 99]);
        }
        $this->app->forgetScopedInstances();
        $this->get('/admin/dashboard')->assertRedirect('/admin/database');

        // A deploy adds a file, so the key (a hash of the file names) changes and the count is recomputed.
        $this->useFixture('probe');
        $this->app->forgetScopedInstances();
        $this->get('/admin/dashboard')
            ->assertRedirect('/admin/database')
            ->assertSessionHas('status', '1 pending migration — run them to finish the update.');
    }

    public function test_the_database_page_loads_when_the_migrations_table_cannot_be_read(): void
    {
        Schema::drop('migrations');
        $this->freshRequestState();
        $this->actingAs($this->superAdmin());

        $this->get('/admin/database')->assertOk();
        $this->getJson('/admin/api/database')->assertOk();
    }

    public function test_admin_pages_load_without_feature_tables_when_nothing_is_pending(): void
    {
        // Tables missing but recorded as migrated: badges were the crash, and they are no longer in the page.
        $this->deployUpworkWithoutMigrating(leaveMigrationRows: true);
        $this->actingAs($this->superAdmin());

        $this->get('/admin/dashboard')->assertOk();
        $this->get('/admin/database')->assertOk();

        $this->getJson('/admin/api/nav-badges')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_a_missing_table_shows_a_friendly_503_not_a_stack_trace(): void
    {
        $user = $this->workspaceUser(UserRole::Admin);
        Schema::drop('time_entries');
        Schema::drop('tasks');
        $this->freshRequestState();
        $this->actingAs($user);

        $this->get("/{$user->workspaces()->sole()->slug}/dashboard")
            ->assertStatus(503)
            ->assertHeader('Retry-After', '120')
            ->assertSee('The portal is being updated, please try again in a few minutes.')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('QueryException')
            ->assertDontSee('tasks');
    }

    /**
     * Separate test: PostgreSQL aborts RefreshDatabase's wrapping transaction
     * after the first error, so one failing request per test. (Production has
     * no wrapping transaction.)
     */
    public function test_a_missing_table_returns_a_json_503_for_api_requests(): void
    {
        $user = $this->workspaceUser(UserRole::Admin);
        Schema::drop('time_entries');
        Schema::drop('tasks');
        $this->freshRequestState();

        $this->actingAs($user)->getJson("/{$user->workspaces()->sole()->slug}/api/tasks")
            ->assertStatus(503)
            ->assertHeader('Retry-After', '120')
            ->assertExactJson(['message' => 'The portal is being updated, please try again in a few minutes.']);
    }

    public function test_workspace_users_are_never_redirected_to_the_database_page(): void
    {
        $this->deployUpworkWithoutMigrating();
        $user = User::factory()->create(['workspace_id' => $this->workspaceUser(UserRole::Employee)->workspace_id, 'role' => UserRole::Employee]);

        $this->actingAs($user)->get("/{$user->workspaces()->sole()->slug}/dashboard")->assertOk();
        $this->actingAs($user)->get('/admin/dashboard')->assertForbidden();
    }
}
