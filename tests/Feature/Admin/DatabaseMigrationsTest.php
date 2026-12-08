<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseMigrationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_review_and_apply_uploaded_migrations(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'is_active' => true]);
        $this->withoutVite()->actingAs($admin);
        $this->app->instance('env', 'production');
        $token = bin2hex(random_bytes(20));
        $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token);
        $this->get('/admin/database')->assertOk()->assertViewHas('boughPayload', fn ($payload) => $payload['page'] === 'database'
            && $payload['abilities']['database.manage']);

        $name = '2099_01_01_000000_create_database_migration_probes_table';
        $directory = sys_get_temp_dir().'/portal-migrations-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory.'/'.$name.'.php';

        try {
            app('migrator')->path($directory);
            $original = $this->getJson('/admin/api/database')->assertOk()->json('data.revision');

            file_put_contents($path, '<?php return new class extends');
            $broken = $this->getJson('/admin/api/database')->assertOk()->json('data');
            $this->assertNotNull(collect($broken['migrations'])->firstWhere('name', $name)['problem']);

            $this->postJson('/admin/api/database/migrate', [
                'deployment_confirmed' => true,
                'revision' => $broken['revision'],
            ])->assertUnprocessable();

            file_put_contents($path, <<<'PHP'
                <?php

                use Illuminate\Database\Migrations\Migration;
                use Illuminate\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('database_migration_probes', fn ($table) => $table->id());
                    }
                };
                PHP);

            $status = $this->getJson('/admin/api/database')->assertOk()
                ->assertJsonPath('data.is_production', true)->json('data');
            $this->assertNull(collect($status['migrations'])->firstWhere('name', $name)['batch']);

            $this->postJson('/admin/api/database/migrate', ['revision' => $status['revision']])
                ->assertUnprocessable()->assertJsonValidationErrors('deployment_confirmed');
            $this->postJson('/admin/api/database/migrate', ['deployment_confirmed' => true, 'revision' => $original])
                ->assertConflict();
            $this->postJson('/admin/api/database/migrate', ['deployment_confirmed' => true, 'revision' => $broken['revision']])
                ->assertConflict();
            $this->assertFalse(Schema::hasTable('database_migration_probes'));

            $this->postJson('/admin/api/database/migrate', [
                'deployment_confirmed' => true,
                'revision' => $status['revision'],
            ])->assertOk();

            $this->assertTrue(Schema::hasTable('database_migration_probes'));
            $this->assertDatabaseHas('migrations', ['migration' => $name]);
            $this->assertDatabaseHas('activity_log', ['action' => 'database.migrated', 'user_id' => $admin->id]);
            $applied = $this->getJson('/admin/api/database')->assertOk()->json('data.migrations');
            $this->assertNotNull(collect($applied)->firstWhere('name', $name)['batch']);
        } finally {
            unlink($path);
            rmdir($directory);
        }
    }

    public function test_workspace_admin_cannot_access_migration_page_or_api(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]));

        $this->get('/admin/database')->assertForbidden();
        $this->getJson('/admin/api/database')->assertForbidden();
        $this->postJson('/admin/api/database/migrate')->assertForbidden();
    }
}
