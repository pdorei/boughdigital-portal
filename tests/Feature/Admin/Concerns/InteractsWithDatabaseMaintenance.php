<?php

namespace Tests\Feature\Admin\Concerns;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Database\DatabaseMaintenanceService;
use App\Services\Database\MigrationFileInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Shared setup for the Admin › Database tests. These run on PostgreSQL 17
 * (boughdigital_testing, enforced by phpunit.xml and TestCase) inside
 * RefreshDatabase's transaction, so every schema change is undone afterwards.
 */
trait InteractsWithDatabaseMaintenance
{
    /** @var list<string> */
    private array $scratchDirs = [];

    protected function setUpDatabaseMaintenance(): void
    {
        // Fixture files are old enough; individual tests opt in to the settle delay.
        $this->app->instance(MigrationFileInspector::class, new MigrationFileInspector(settleSeconds: 0));
    }

    protected function tearDownDatabaseMaintenance(): void
    {
        foreach ($this->scratchDirs as $dir) {
            File::deleteDirectory($dir);
        }

        DB::purge('pgsql_lock_probe');
    }

    protected function superAdmin(): User
    {
        return User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin]);
    }

    protected function workspaceUser(UserRole $role): User
    {
        $workspace = Workspace::query()->firstOrCreate(['slug' => 'maintenance-test'], ['name' => 'Maintenance Test']);

        return User::factory()->create(['workspace_id' => $workspace->id, 'role' => $role]);
    }

    /**
     * Register one of the test-only migration folders with Laravel's migrator.
     */
    protected function useFixture(string $name): void
    {
        $this->app['migrator']->path(base_path("tests/Fixtures/DatabaseMaintenance/{$name}"));
    }

    /**
     * A throwaway migrations folder for files the test writes itself.
     */
    protected function scratchMigrations(): string
    {
        $dir = storage_path('framework/testing/db-maintenance-'.uniqid());
        File::ensureDirectoryExists($dir);
        $this->scratchDirs[] = $dir;
        $this->app['migrator']->path($dir);

        return $dir;
    }

    protected function writeMigration(string $dir, string $name, string $source, ?int $modifiedAt = null): string
    {
        $path = "{$dir}/{$name}.php";
        File::put($path, $source);
        touch($path, $modifiedAt ?? time() - 3600);

        return $path;
    }

    /**
     * A second PostgreSQL session, separate from the one the app uses.
     */
    protected function otherSession()
    {
        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);

        return DB::connection('pgsql_lock_probe');
    }

    protected function lockIsFree(): bool
    {
        $session = $this->otherSession();
        $free = (bool) $session->selectOne('select pg_try_advisory_lock(?) as locked', [DatabaseMaintenanceService::LOCK_KEY])->locked;

        if ($free) {
            $session->select('select pg_advisory_unlock(?)', [DatabaseMaintenanceService::LOCK_KEY]);
        }

        return $free;
    }

    protected function migrationRecorded(string $name): bool
    {
        return DB::table('migrations')->where('migration', $name)->exists();
    }

    /**
     * @return list<string>
     */
    protected function pendingNames(): array
    {
        return app(DatabaseMaintenanceService::class)->migrations()->where('ran', false)->pluck('name')->values()->all();
    }

    protected function pendingRevision(): string
    {
        $service = app(DatabaseMaintenanceService::class);

        return $service->revision($service->migrations()->where('ran', false));
    }

    protected function migrate(array $overrides = [])
    {
        return $this->postJson('/admin/api/database/migrate', [
            'confirm' => true,
            'deployment_confirmed' => true,
            'pending' => $this->pendingNames(),
            'revision' => $this->pendingRevision(),
            ...$overrides,
        ]);
    }
}
