<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\Workspace;
use App\Services\Database\RollbackImpactAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Admin\Concerns\InteractsWithDatabaseMaintenance;
use Tests\TestCase;

/**
 * Rollbacks on PostgreSQL 17: typed confirmation, protected foundation
 * migrations, data-loss refusal, transactions, and the impact analyzer.
 */
class DatabaseRollbackSafetyTest extends TestCase
{
    /** Migrations always run as the role that owns the tables. */
    protected static function restricted(): bool
    {
        return false;
    }

    use InteractsWithDatabaseMaintenance;
    use RefreshDatabase;

    private const PROBE = '2099_01_01_000000_create_maintenance_probes_table';

    private const STANDALONE = '2026_09_27_001000_create_client_ai_configs_table';

    private const CONTENT = '2026_09_28_001300_create_content_tables';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMaintenance();
        $this->actingAs($this->superAdmin());
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMaintenance();
        parent::tearDown();
    }

    private function runProbe(): void
    {
        $this->useFixture('probe');
        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
    }

    private function rollbackMigration(string $name, ?string $confirmation = null)
    {
        return $this->postJson('/admin/api/database/rollback-migration', ['migration' => $name, 'confirmation' => $confirmation ?? $name]);
    }

    // Single rollback -------------------------------------------------------------

    public function test_rolling_back_a_single_empty_migration(): void
    {
        $this->runProbe();

        $this->rollbackMigration(self::PROBE)
            ->assertOk()
            ->assertJsonPath('data.succeeded', true)
            ->assertJsonPath('data.status', 'Rolled back migration '.self::PROBE)
            ->assertJsonPath('data.console.output', fn (string $output) => str_contains($output, 'DONE'));

        $this->assertFalse(Schema::hasTable('maintenance_probes'));
        $this->assertFalse($this->migrationRecorded(self::PROBE));
        $this->assertTrue(Schema::hasTable('articles'), 'other migrations are untouched');
        $this->assertTrue(ActivityLog::query()->where('action', 'database.migration_rolled_back')->exists());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_rolling_back_a_real_portal_migration_and_running_it_again(): void
    {
        // Its table is empty in the testing database and nothing refers to it, so this is allowed.
        $this->rollbackMigration(self::STANDALONE)->assertOk()->assertJsonPath('data.succeeded', true);
        $this->assertFalse(Schema::hasTable('client_ai_configs'));

        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true)->assertJsonPath('data.affected', [self::STANDALONE]);
        $this->assertTrue(Schema::hasTable('client_ai_configs'));

        // Delivery tables now refer to articles, so rolling back the content tables fails and changes nothing.
        $this->rollbackMigration(self::CONTENT)->assertJsonPath('data.succeeded', false);
        foreach (['content_pillars', 'articles', 'content_calendar_entries', 'article_scores'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} kept");
        }
    }

    public function test_a_failed_down_changes_nothing(): void
    {
        $this->useFixture('broken-down');
        $this->migrate()->assertOk()->assertJsonPath('data.succeeded', true);
        $name = '2099_01_01_000200_create_broken_down_maintenance_probe';

        $this->rollbackMigration($name)
            ->assertOk()
            ->assertJsonPath('data.succeeded', false)
            ->assertJsonPath('data.console.output', fn (string $output) => str_contains($output, 'FAILED'));

        // down() dropped the column before failing; the transaction put it back.
        $this->assertTrue(Schema::hasColumn('maintenance_broken_probes', 'note'));
        $this->assertTrue($this->migrationRecorded($name));
        $this->assertTrue(ActivityLog::query()->where('action', 'database.rollback_failed')->exists());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_rollback_that_would_drop_data_is_refused(): void
    {
        $this->runProbe();
        DB::table('maintenance_probes')->insert(['note' => 'keep me']);

        $this->rollbackMigration(self::PROBE)
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'data_loss')
            ->assertJsonPath('details.0', fn (string $detail) => str_contains($detail, 'drops table "maintenance_probes", which contains data'));

        $this->assertSame(1, DB::table('maintenance_probes')->count());
        $this->assertTrue($this->migrationRecorded(self::PROBE));
    }

    public function test_real_content_rollback_is_refused_once_it_holds_data(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Data', 'slug' => 'data-check']);
        $client = DB::table('clients')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Client', 'slug' => 'client', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('content_pillars')->insert(['workspace_id' => $workspace->id, 'client_id' => $client, 'name' => 'Pillar', 'created_at' => now(), 'updated_at' => now()]);

        $this->rollbackMigration(self::CONTENT)->assertUnprocessable()->assertJsonPath('reason', 'data_loss');

        $this->assertTrue(Schema::hasTable('content_pillars'));
        $this->assertSame(1, DB::table('content_pillars')->count());
    }

    public function test_foundation_migrations_can_never_be_rolled_back(): void
    {
        foreach (['0001_01_01_000000_create_users_table', '2026_08_18_000200_create_core_workspace_tables'] as $name) {
            $this->rollbackMigration($name)->assertUnprocessable()->assertJsonPath('reason', 'protected_migration');
        }

        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('clients'));
    }

    public function test_single_rollback_needs_the_exact_name_typed(): void
    {
        $this->runProbe();

        $this->rollbackMigration(self::PROBE, 'yes')->assertUnprocessable()->assertJsonPath('reason', 'confirmation');
        $this->assertTrue(Schema::hasTable('maintenance_probes'));
    }

    public function test_only_migrations_that_ran_can_be_rolled_back(): void
    {
        $this->useFixture('probe');

        foreach (['../../config/app', '2099_12_31_000000_not_real', self::PROBE] as $name) {
            $this->rollbackMigration($name)->assertJsonValidationErrors('migration');
        }

        $this->assertSame(0, ActivityLog::query()->where('action', 'like', 'database.%')->count());
    }

    // Batch rollback --------------------------------------------------------------

    public function test_rolling_back_the_last_batch(): void
    {
        $this->runProbe();

        $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 2'])
            ->assertOk()
            ->assertJsonPath('data.succeeded', true)
            ->assertJsonPath('data.console.command', 'php artisan migrate:rollback --force')
            ->assertJsonPath('data.affected', [self::PROBE]);

        $this->assertFalse(Schema::hasTable('maintenance_probes'));
        $this->assertTrue(ActivityLog::query()->where('action', 'database.batch_rolled_back')->exists());
    }

    public function test_batch_rollback_needs_the_batch_typed(): void
    {
        $this->runProbe();

        $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'confirmation');

        $this->assertTrue(Schema::hasTable('maintenance_probes'));
    }

    public function test_batch_rollback_with_data_is_refused(): void
    {
        $this->runProbe();
        DB::table('maintenance_probes')->insert(['note' => 'keep me']);

        $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 2'])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'data_loss');

        $this->assertSame(1, DB::table('maintenance_probes')->count());
    }

    public function test_batch_containing_foundation_migrations_is_refused(): void
    {
        // RefreshDatabase migrates everything as batch 1.
        $this->postJson('/admin/api/database/rollback', ['confirmation' => 'rollback batch 1'])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'protected_migration');

        $this->assertTrue(Schema::hasTable('users'));
    }

    // Impact analyzer -------------------------------------------------------------

    public function test_analyzer_allows_only_recognised_statements_without_data(): void
    {
        $analyzer = app(RollbackImpactAnalyzer::class);
        $connection = DB::connection();
        $this->superAdmin(); // users now has a row

        $this->assertSame([], $analyzer->assess([
            'drop index if exists "client_integrations_client_provider_unique"',
            'create unique index "x" on "clients" ("id")',
            'alter table "users" rename column "name" to "full_name"',
            'alter table "users" drop constraint "users_email_unique", add column "nickname" varchar(255) null',
            'alter table "users" alter column "name" set not null',
            'drop table if exists "table_that_does_not_exist"',
            'alter table "articles" drop column "meta_title"',
        ], $connection));

        $this->assertNotSame([], $analyzer->assess(['drop table "users"'], $connection));
        $this->assertNotSame([], $analyzer->assess(['alter table "users" drop column "email"'], $connection));
        $this->assertNotSame([], $analyzer->assess(['alter table "users" alter column "email" type text'], $connection));
        $this->assertNotSame([], $analyzer->assess(['truncate "users"'], $connection));
        $this->assertNotSame([], $analyzer->assess(['delete from "users"'], $connection));
        $this->assertNotSame([], $analyzer->assess(['drop schema public cascade'], $connection));
        $this->assertNotSame([], $analyzer->assess(['alter table "users" drop column "email"; drop table "users"'], $connection));
    }
}
