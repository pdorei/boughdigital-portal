<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Admin\Concerns\InteractsWithDatabaseMaintenance;
use Tests\TestCase;

/**
 * The upload-review flow from main (content revision, broken uploads,
 * deployment confirmation, production) on the combined Database page API.
 */
class DatabaseMigrationsTest extends TestCase
{
    /** Migrations always run as the role that owns the tables. */
    protected static function restricted(): bool
    {
        return false;
    }

    use InteractsWithDatabaseMaintenance;
    use RefreshDatabase;

    private const PROBE = '2099_01_01_000000_create_database_migration_probes_table';

    private const VALID = <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::create('database_migration_probes', fn ($table) => $table->id());
            }
        };
        PHP;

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

    public function test_super_admin_can_review_and_apply_uploaded_migrations(): void
    {
        $admin = $this->superAdmin();
        $this->withoutVite()->actingAs($admin);
        $this->app->instance('env', 'production');
        // Outside "testing" Laravel enforces CSRF, as it would in production.
        $token = bin2hex(random_bytes(20));
        $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token);

        $this->get('/admin/database')->assertOk()->assertViewHas('boughPayload', fn ($payload) => $payload['page'] === 'database'
            && $payload['abilities']['database.manage']);

        $dir = $this->scratchMigrations();
        $original = $this->getJson('/admin/api/database')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('data.revision');

        // An incomplete upload is reported and refused.
        $this->writeMigration($dir, self::PROBE, '<?php return new class extends');
        $broken = $this->getJson('/admin/api/database')->assertOk()->json('data');
        $this->assertNotEmpty(collect($broken['migrations'])->firstWhere('name', self::PROBE)['problems']);

        $this->migrate(['revision' => $broken['revision']])->assertUnprocessable()->assertJsonPath('reason', 'files_not_ready');

        // Re-uploaded under the same name: the old revisions no longer match.
        $this->writeMigration($dir, self::PROBE, self::VALID);
        $status = $this->getJson('/admin/api/database')->assertOk()
            ->assertJsonPath('data.is_production', true)->json('data');
        $this->assertNull(collect($status['migrations'])->firstWhere('name', self::PROBE)['batch']);
        $this->assertNotSame($broken['revision'], $status['revision']);

        $this->migrate(['deployment_confirmed' => false, 'revision' => $status['revision']])
            ->assertUnprocessable()->assertJsonValidationErrors('deployment_confirmed');
        $this->migrate(['revision' => null])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->migrate(['revision' => $original])->assertConflict()->assertJsonPath('reason', 'pending_changed');
        $this->migrate(['revision' => $broken['revision']])->assertConflict()->assertJsonPath('reason', 'pending_changed');
        $this->assertFalse(Schema::hasTable('database_migration_probes'));

        $this->migrate(['revision' => $status['revision']])->assertOk()->assertJsonPath('data.succeeded', true);

        $this->assertTrue(Schema::hasTable('database_migration_probes'));
        $this->assertDatabaseHas('migrations', ['migration' => self::PROBE]);
        $this->assertDatabaseHas('activity_log', ['action' => 'database.migrated', 'user_id' => $admin->id]);
        $applied = $this->getJson('/admin/api/database')->assertOk()->json('data.migrations');
        $this->assertNotNull(collect($applied)->firstWhere('name', self::PROBE)['batch']);
    }

    public function test_workspace_admin_cannot_access_migration_page_or_api(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]));

        $this->get('/admin/database')->assertForbidden();
        $this->getJson('/admin/api/database')->assertForbidden();
        $this->postJson('/admin/api/database/migrate')->assertForbidden();
    }

    public function test_inactive_super_admin_cannot_manage_the_database(): void
    {
        $this->assertFalse(User::factory()->make(['workspace_id' => null, 'role' => UserRole::SuperAdmin, 'is_active' => false])->can('manage-database'));
    }
}
