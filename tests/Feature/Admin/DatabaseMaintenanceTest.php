<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Database\DatabaseMaintenanceService;
use App\Services\Database\MigrationFileInspector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Admin\Concerns\InteractsWithDatabaseMaintenance;
use Tests\TestCase;

/**
 * Admin › Database: access, status, running migrations, FTP upload checks,
 * the advisory lock, seeders, environments, logging and the dashboard banner.
 * Runs on PostgreSQL 17 (boughdigital_testing).
 */
class DatabaseMaintenanceTest extends TestCase
{
    /** Migrations always run as the role that owns the tables. */
    protected static function restricted(): bool
    {
        return false;
    }

    use InteractsWithDatabaseMaintenance;
    use RefreshDatabase;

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
     * Migrations shipped in database/migrations; fixture migrations sort after them.
     */
    private function shippedMigrationCount(): int
    {
        return count(glob(database_path('migrations').'/*.php'));
    }

    public function test_runs_on_postgresql_17_testing_database(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertStringEndsWith('_testing', DB::connection()->getDatabaseName());
        $this->assertGreaterThanOrEqual(170000, (int) DB::selectOne('select current_setting(\'server_version_num\') as v')->v);
    }

    // Access -----------------------------------------------------------------

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/admin/database')->assertRedirect('/login');
        $this->getJson('/admin/api/database')->assertUnauthorized();
        $this->postJson('/admin/api/database/migrate')->assertUnauthorized();
    }

    public function test_workspace_roles_get_403_on_the_page_and_every_endpoint(): void
    {
        foreach ([UserRole::Admin, UserRole::TeamLeader, UserRole::Employee, UserRole::Writer, UserRole::Va] as $role) {
            $this->actingAs($this->workspaceUser($role));

            $this->get('/admin/database')->assertForbidden();
            $this->getJson('/admin/api/database')->assertForbidden();
            $this->migrate(['pending' => []])->assertForbidden();
            $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])->assertForbidden();
            $this->postJson('/admin/api/database/rollback-migration', ['migration' => '2026_09_28_001300_create_content_tables', 'confirmation' => '2026_09_28_001300_create_content_tables'])->assertForbidden();
            $this->postJson('/admin/api/database/seed', ['seeder' => 'DevelopmentUserSeeder'])->assertForbidden();
        }

        $this->assertSame(0, ActivityLog::query()->where('action', 'like', 'database.%')->count());
    }

    public function test_super_admin_can_open_the_page_and_status(): void
    {
        $this->actingAs($this->superAdmin());

        $this->get('/admin/database')->assertOk();
        $this->getJson('/admin/api/database')
            ->assertOk()
            ->assertJsonPath('data.connection.name', 'pgsql')
            ->assertJsonPath('data.connection.driver', 'pgsql')
            ->assertJsonPath('data.connection.database', DB::connection()->getDatabaseName())
            ->assertJsonPath('data.totals.pending', 0)
            ->assertJsonPath('data.totals.ran', $this->shippedMigrationCount())
            ->assertJsonPath('data.capabilities.rollback', true)
            ->assertJsonPath('data.migrations.0.name', '0001_01_01_000000_create_users_table')
            ->assertJsonPath('data.migrations.0.protected', true)
            ->assertJsonPath('data.migrations.0.can_roll_back', false)
            ->assertJsonPath('data.seeders.0.class', 'DatabaseSeeder');
    }

    public function test_deactivated_super_admin_is_signed_out(): void
    {
        $admin = $this->superAdmin();
        $admin->update(['is_active' => false]);

        $this->actingAs($admin)->getJson('/admin/api/database')->assertUnauthorized();
    }

    public function test_the_service_refuses_non_super_admins_directly(): void
    {
        $this->expectException(AuthorizationException::class);

        app(DatabaseMaintenanceService::class)->runPending($this->workspaceUser(UserRole::Admin), [], true, str_repeat('0', 64));
    }

    // Detecting and running migrations ----------------------------------------

    public function test_a_newly_deployed_migration_shows_as_pending(): void
    {
        $this->useFixture('probe');
        $this->actingAs($this->superAdmin());

        $this->getJson('/admin/api/database')
            ->assertJsonPath('data.totals.pending', 1)
            ->assertJsonPath("data.migrations.{$this->shippedMigrationCount()}.name", '2099_01_01_000000_create_maintenance_probes_table')
            ->assertJsonPath("data.migrations.{$this->shippedMigrationCount()}.ran", false)
            ->assertJsonPath("data.migrations.{$this->shippedMigrationCount()}.problems", []);

        $this->assertSame(1, app(DatabaseMaintenanceService::class)->pendingCount());
    }

    public function test_running_a_real_pending_migration_on_postgresql(): void
    {
        $this->useFixture('probe');
        $this->actingAs($this->superAdmin());

        $this->migrate()
            ->assertOk()
            ->assertJsonPath('data.succeeded', true)
            ->assertJsonPath('data.status', 'Ran pending migrations')
            ->assertJsonPath('data.console.command', 'php artisan migrate --force')
            ->assertJsonPath('data.affected', ['2099_01_01_000000_create_maintenance_probes_table'])
            ->assertJsonPath('data.state.totals.pending', 0);

        $this->assertTrue(Schema::hasTable('maintenance_probes'));
        $this->assertSame(2, (int) DB::table('migrations')->where('migration', '2099_01_01_000000_create_maintenance_probes_table')->value('batch'));
        $this->assertTrue(ActivityLog::query()->where('action', 'database.migrated')->exists());
    }

    public function test_the_lock_and_the_migrator_use_the_same_postgresql_session(): void
    {
        $this->useFixture('probe');
        $this->actingAs($this->superAdmin());

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);

        // Set by the probe migration while it ran.
        $this->assertSame((string) DB::selectOne('select pg_backend_pid() as pid')->pid, DB::selectOne("select current_setting('maintenance.probe_pid', true) as v")->v);
        $this->assertSame('true', DB::selectOne("select current_setting('maintenance.probe_locked', true) as v")->v);
        $this->assertTrue($this->lockIsFree());
    }

    public function test_a_failed_migration_leaves_schema_and_migration_records_consistent(): void
    {
        $this->useFixture('failing');
        $this->actingAs($this->superAdmin());

        $this->migrate()
            ->assertOk()
            ->assertJsonPath('data.succeeded', false)
            ->assertJsonPath('data.status', 'Ran pending migrations failed')
            ->assertJsonPath('data.console.output', fn (string $output) => str_contains($output, 'Deliberate failure'))
            ->assertJsonPath('data.state.totals.pending', 1);

        $this->assertFalse(Schema::hasTable('maintenance_failing_probes'));
        $this->assertFalse($this->migrationRecorded('2099_01_01_000100_create_failing_maintenance_probe'));
        $this->assertTrue(ActivityLog::query()->where('action', 'database.migration_failed')->exists());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_an_account_that_does_not_own_the_tables_is_refused_before_anything_runs(): void
    {
        $this->useFixture('probe');
        $admin = $this->superAdmin();
        $body = ['confirm' => true, 'deployment_confirmed' => true, 'pending' => $this->pendingNames(), 'revision' => $this->pendingRevision()];
        $owner = DB::scalar('select current_user');
        $schema = DB::scalar('select current_schema()');
        $role = config('database.rls_role');
        DB::unprepared("grant usage on schema \"$schema\" to $role; grant all on all tables in schema \"$schema\" to $role; grant all on all sequences in schema \"$schema\" to $role; set role $role");

        try {
            $response = $this->actingAs($admin)->postJson('/admin/api/database/migrate', $body);
        } finally {
            DB::unprepared('reset role');
        }

        $response->assertUnprocessable()->assertJsonPath('state.connection.account', $role);
        $this->assertStringContainsString('Nothing was run', $response->json('message'));
        $this->assertStringContainsString("belong to \"$owner\"", $response->json('message'));
        $this->assertSame($body['pending'], $this->pendingNames());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_nothing_to_migrate(): void
    {
        $this->actingAs($this->superAdmin());

        $this->migrate()
            ->assertOk()
            ->assertJsonPath('data.succeeded', true)
            ->assertJsonPath('data.console.output', fn (string $output) => str_contains($output, 'Nothing to migrate'));
    }

    public function test_migrate_requires_both_confirmations(): void
    {
        $this->actingAs($this->superAdmin());

        $this->migrate(['confirm' => false, 'deployment_confirmed' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm', 'deployment_confirmed']);
    }

    // FTP deployment checks ---------------------------------------------------

    public function test_migrate_refuses_when_the_pending_list_changed_since_review(): void
    {
        $this->useFixture('probe');
        $this->actingAs($this->superAdmin());

        $this->migrate(['pending' => []])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'pending_changed');

        $this->assertFalse(Schema::hasTable('maintenance_probes'));
    }

    public function test_a_truncated_upload_is_refused_and_nothing_runs(): void
    {
        $dir = $this->scratchMigrations();
        $this->writeMigration($dir, '2099_02_01_000000_create_truncated_probe', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('truncated_probes', function (");
        $this->actingAs($this->superAdmin());

        $this->getJson('/admin/api/database')
            ->assertJsonPath("data.migrations.{$this->shippedMigrationCount()}.problems.0", fn (string $problem) => str_contains($problem, 'not valid PHP'));

        $this->migrate()
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'files_not_ready')
            ->assertJsonPath('details.0', fn (string $detail) => str_contains($detail, 'not valid PHP'));

        $this->assertFalse(Schema::hasTable('truncated_probes'));
        $this->assertFalse($this->migrationRecorded('2099_02_01_000000_create_truncated_probe'));
        $this->assertTrue(ActivityLog::query()->where('action', 'database.operation_refused')->exists());
    }

    public function test_suspicious_migration_files_are_refused(): void
    {
        $dir = $this->scratchMigrations();
        $this->writeMigration($dir, '2099_02_02_000000_not_a_migration', "<?php\n\nreturn 42;\n");
        $this->writeMigration($dir, '2099_02_02_000100_empty_upload', '');
        $this->actingAs($this->superAdmin());

        $response = $this->migrate()->assertUnprocessable()->assertJsonPath('reason', 'files_not_ready');
        $details = implode("\n", $response->json('details'));

        $this->assertStringContainsString('does not return an anonymous Migration class', $details);
        $this->assertStringContainsString('empty', $details);
    }

    public function test_a_recently_uploaded_file_must_settle_first(): void
    {
        $this->app->instance(MigrationFileInspector::class, new class(60) extends MigrationFileInspector
        {
            public function lastDeployedChange(): ?int
            {
                return time() - 3600;
            }
        });

        $dir = $this->scratchMigrations();
        $this->writeMigration($dir, '2099_02_03_000000_create_fresh_probe', $this->validMigration('fresh_probes'), time());
        $this->actingAs($this->superAdmin());

        $this->migrate()
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'files_not_ready')
            ->assertJsonPath('details.0', fn (string $detail) => str_contains($detail, 'seconds ago'));

        $this->assertFalse(Schema::hasTable('fresh_probes'));
    }

    public function test_migrations_wait_until_the_whole_deployment_has_settled(): void
    {
        $this->app->instance(MigrationFileInspector::class, new class(60) extends MigrationFileInspector
        {
            public function lastDeployedChange(): ?int
            {
                return time(); // another deployed file is still being written
            }
        });

        $dir = $this->scratchMigrations();
        $this->writeMigration($dir, '2099_02_04_000000_create_settled_probe', $this->validMigration('settled_probes'));
        $this->actingAs($this->superAdmin());

        $this->getJson('/admin/api/database')->assertJsonPath('data.deployment.settled', false);

        $this->migrate()
            ->assertUnprocessable()
            ->assertJsonPath('details', fn (array $details) => str_contains(implode(' ', $details), 'FTP deployment'));

        $this->assertFalse(Schema::hasTable('settled_probes'));
    }

    public function test_a_valid_uploaded_migration_runs_once_settled(): void
    {
        $dir = $this->scratchMigrations();
        $this->writeMigration($dir, '2099_02_05_000000_create_uploaded_probe', $this->validMigration('uploaded_probes'));
        $this->actingAs($this->superAdmin());

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);

        $this->assertTrue(Schema::hasTable('uploaded_probes'));
    }

    // Lock --------------------------------------------------------------------

    public function test_a_second_session_holding_the_lock_blocks_every_operation(): void
    {
        $this->useFixture('probe');
        $this->actingAs($this->superAdmin());

        $other = $this->otherSession();
        $other->select('select pg_advisory_lock(?)', [DatabaseMaintenanceService::LOCK_KEY]);

        try {
            $this->getJson('/admin/api/database')->assertJsonPath('data.running', true);

            $this->migrate()->assertStatus(409)->assertJsonPath('reason', 'locked');
            $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])->assertStatus(409);
            $this->postJson('/admin/api/database/seed', ['seeder' => 'DevelopmentUserSeeder'])->assertStatus(409);

            $this->assertFalse(Schema::hasTable('maintenance_probes'));
            $this->assertSame(3, ActivityLog::query()->where('action', 'database.operation_refused')->count());
        } finally {
            $other->select('select pg_advisory_unlock(?)', [DatabaseMaintenanceService::LOCK_KEY]);
        }

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
        $this->assertTrue($this->lockIsFree());
    }

    public function test_the_lock_is_released_after_success_failure_and_refusal(): void
    {
        $this->actingAs($this->superAdmin());

        $this->migrate()->assertOk();
        $this->assertTrue($this->lockIsFree(), 'after success');

        $this->useFixture('failing');
        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', false);
        $this->assertTrue($this->lockIsFree(), 'after failure');

        $this->migrate(['pending' => []])->assertStatus(409);
        $this->assertTrue($this->lockIsFree(), 'after refusal');
    }

    // Seeders -------------------------------------------------------------------

    public function test_running_a_seeder_in_testing(): void
    {
        $this->actingAs($this->superAdmin());

        $this->postJson('/admin/api/database/seed', ['seeder' => 'DevelopmentUserSeeder'])
            ->assertOk()
            ->assertJsonPath('data.succeeded', true)
            ->assertJsonPath('data.status', 'Ran seeder DevelopmentUserSeeder')
            ->assertJsonPath('data.console.command', 'php artisan db:seed --class=Database\\Seeders\\DevelopmentUserSeeder --force');

        $this->assertTrue(User::query()->where('email', 'superadmin@example.com')->exists());
        $this->assertTrue(ActivityLog::query()->where('action', 'database.seeded')->exists());
    }

    public function test_only_real_seeders_can_be_run(): void
    {
        $this->actingAs($this->superAdmin());

        foreach (['Illuminate\\Foundation\\Something', '../../etc/passwd', 'Database\\Seeders\\DatabaseSeeder', 'NotASeeder'] as $seeder) {
            $this->postJson('/admin/api/database/seed', ['seeder' => $seeder])->assertJsonValidationErrors('seeder');
        }

        $this->assertSame(0, ActivityLog::query()->where('action', 'like', 'database.%')->count());
    }

    // Environments --------------------------------------------------------------

    public function test_production_allows_migrations_but_not_rollbacks_or_seeders(): void
    {
        $this->useFixture('probe');
        // CSRF is only skipped in the testing environment; it isn't what this test is about.
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->app['env'] = 'production';
        $this->actingAs($this->superAdmin());

        $this->getJson('/admin/api/database')
            ->assertJsonPath('data.is_production', true)
            ->assertJsonPath('data.capabilities', ['migrate' => true, 'rollback' => false, 'seed' => false])
            ->assertJsonPath('data.migrations.15.can_roll_back', false);

        $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])->assertForbidden()->assertJsonPath('reason', 'environment');
        $this->postJson('/admin/api/database/rollback-migration', ['migration' => '2026_09_28_001300_create_content_tables', 'confirmation' => '2026_09_28_001300_create_content_tables'])->assertForbidden();
        $this->postJson('/admin/api/database/seed', ['seeder' => 'DevelopmentUserSeeder'])->assertForbidden();

        $this->assertTrue(Schema::hasTable('articles'));

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
        $this->assertTrue(Schema::hasTable('maintenance_probes'));
    }

    public function test_unlisted_environment_names_are_treated_like_production(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        foreach (['staging', 'live', 'prod'] as $environment) {
            $this->app['env'] = $environment;
            $this->actingAs($this->superAdmin());

            $this->postJson('/admin/api/database/seed', ['seeder' => 'DevelopmentUserSeeder'])->assertForbidden();
            $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])->assertForbidden();
        }
    }

    // Activity log --------------------------------------------------------------

    public function test_activity_log_keeps_500_characters_of_output_and_no_credentials(): void
    {
        $this->useFixture('failing');
        $admin = $this->superAdmin();
        $this->actingAs($admin);

        $this->migrate()->assertOk();

        $log = ActivityLog::query()->where('action', 'database.migration_failed')->sole();

        $this->assertNull($log->workspace_id);
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('php artisan migrate --force', $log->details['command']);
        $this->assertFalse($log->details['succeeded']);
        $this->assertSame('testing', $log->details['environment']);
        $this->assertLessThanOrEqual(503, mb_strlen($log->details['output']));
        $this->assertStringNotContainsString((string) config('database.connections.pgsql.password'), json_encode($log->details) ?: '');
    }

    public function test_a_failing_activity_log_never_breaks_the_operation(): void
    {
        $this->useFixture('probe');
        $this->app->instance(ActivityLogger::class, new class extends ActivityLogger
        {
            public function log(...$arguments): void
            {
                throw new RuntimeException('activity log unavailable');
            }
        });
        $this->actingAs($this->superAdmin());

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
        $this->assertTrue(Schema::hasTable('maintenance_probes'));
    }

    // Dashboard and navigation --------------------------------------------------

    public function test_pending_migrations_send_super_admins_to_the_database_page(): void
    {
        $this->useFixture('probe');

        // The dashboard no longer loads with a banner: pending migrations redirect here first.
        $this->actingAs($this->superAdmin())
            ->get('/admin/dashboard')
            ->assertRedirect('/admin/database')
            ->assertSessionHas('status', '1 pending migration — run them to finish the update.');

        $this->actingAs($this->workspaceUser(UserRole::Admin))->get('/admin/dashboard')->assertForbidden();
    }

    private function validMigration(string $table): string
    {
        return <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('{$table}', function (Blueprint \$table) {
                    \$table->id();
                });
            }

            public function down(): void
            {
                Schema::dropIfExists('{$table}');
            }
        };
        PHP;
    }
}
