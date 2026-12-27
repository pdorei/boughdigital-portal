<?php

namespace App\Services\Database;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Migration and seeder management for Admin › Database, using Laravel's own
 * migrator and Artisan commands (no separate migration engine).
 *
 * Every operation is Super Admin only, holds a PostgreSQL advisory lock on the
 * same session the migrator uses, and is written to the activity log.
 * Rollbacks and seeders only run in local/testing; running pending migrations
 * is allowed everywhere, after the uploaded files pass MigrationFileInspector.
 */
class DatabaseMaintenanceService
{
    /** Environments where rollbacks and seeders may run (allow-list). */
    public const DESTRUCTIVE_ENVIRONMENTS = ['local', 'testing'];

    /**
     * The foundation schema (users, workspaces, sessions, cache, jobs, tokens and
     * the core business tables). Never rolled back from the browser.
     */
    public const PROTECTED_MIGRATIONS = [
        '0001_01_01_000000_create_users_table',
        '0001_01_01_000001_create_cache_table',
        '0001_01_01_000002_create_jobs_table',
        '2026_08_18_000100_create_personal_access_tokens_table',
        '2026_08_18_000200_create_core_workspace_tables',
    ];

    /** pg advisory lock key for all database maintenance (fits in classid 0 / objid). */
    public const LOCK_KEY = 2026112501;

    private const OUTPUT_LOG_LIMIT = 500;

    private const LOCK_TIMEOUT = '15s';

    public function __construct(
        private Migrator $migrator,
        private ActivityLogger $activity,
        private MigrationFileInspector $inspector,
        private RollbackImpactAnalyzer $impact,
    ) {}

    /**
     * Everything the Database page shows.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $connection = $this->connection();
        $migrations = $this->migrations();
        $destructive = $this->destructiveAllowed();
        $lastDeploy = $this->inspector->lastDeployedChange();

        return [
            'connection' => [
                'name' => $connection->getName(),
                'driver' => $connection->getDriverName(),
                'database' => $connection->getDatabaseName(),
                'account' => $connection->getDriverName() === 'pgsql' ? $connection->scalar('select current_user') : null,
            ],
            'environment' => app()->environment(),
            'is_production' => app()->isProduction(),
            'totals' => [
                'files' => $migrations->count(),
                'ran' => $migrations->where('ran', true)->count(),
                'pending' => $migrations->where('ran', false)->count(),
                'last_batch' => $migrations->max('batch'),
            ],
            'migrations' => $migrations->map(fn (array $migration) => [
                'name' => $migration['name'],
                'ran' => $migration['ran'],
                'batch' => $migration['batch'],
                'modified_at' => $migration['ran'] ? null : $this->isoTime(@filemtime($migration['path'])),
                'problems' => $migration['ran'] ? [] : $this->inspector->problems($migration['name'], $migration['path']),
                'protected' => in_array($migration['name'], self::PROTECTED_MIGRATIONS, true),
                'can_roll_back' => $destructive && $migration['ran'] && ! in_array($migration['name'], self::PROTECTED_MIGRATIONS, true),
            ])->values()->all(),
            'seeders' => $this->seeders()->map(fn (string $label, string $class) => ['class' => $class, 'label' => $label])->values()->all(),
            'deployment' => [
                'last_change_at' => $this->isoTime($lastDeploy),
                'settled' => $this->inspector->deploymentSettled(),
                'settle_seconds' => $this->inspector->settleSeconds,
            ],
            'capabilities' => [
                'migrate' => true,
                'rollback' => $destructive,
                'seed' => $destructive,
            ],
            'running' => $this->lockIsHeld(),
            // Binds a run to the exact file contents reviewed (see revision()).
            'revision' => $this->revision($migrations->where('ran', false)),
        ];
    }

    /**
     * Cheap count for the dashboard banner.
     */
    public function pendingCount(): int
    {
        return $this->migrations()->where('ran', false)->count();
    }

    /**
     * Run pending migrations with `php artisan migrate --force`.
     *
     * @param  list<string>  $reviewed  the pending migrations the Super Admin reviewed
     * @param  string  $revision  the status() revision of those files' contents
     */
    public function runPending(User $actor, array $reviewed, bool $deploymentConfirmed, string $revision): MaintenanceResult
    {
        return $this->operate($actor, 'Running migrations', ActivityEvent::DatabaseMigrated, ActivityEvent::DatabaseMigrationFailed, function () use ($reviewed, $deploymentConfirmed, $revision) {
            if (! $deploymentConfirmed) {
                throw new DatabaseOperationRefused('Confirm that the deployment has finished uploading before running migrations.', DatabaseOperationRefused::CONFIRMATION);
            }

            // Re-read the folder now that the lock is held: this is what will actually run.
            $pending = $this->migrations()->where('ran', false);
            $names = $pending->pluck('name')->sort()->values()->all();

            if ($names !== collect($reviewed)->sort()->values()->all()) {
                throw new DatabaseOperationRefused('The pending migrations changed since you reviewed them. Review the list again before running.', DatabaseOperationRefused::PENDING_CHANGED, 409);
            }

            // Same names but different contents (a file re-uploaded after the review).
            if (! hash_equals($this->revision($pending), $revision)) {
                throw new DatabaseOperationRefused('The pending migration files changed since you reviewed them. Review the updated list before running them.', DatabaseOperationRefused::PENDING_CHANGED, 409);
            }

            $problems = $pending->flatMap(fn (array $migration) => collect($this->inspector->problems($migration['name'], $migration['path']))
                ->map(fn (string $problem) => "{$migration['name']}: {$problem}"))->values()->all();

            if ($pending->isNotEmpty() && ! $this->inspector->deploymentSettled()) {
                $problems[] = "Deployed files changed less than {$this->inspector->settleSeconds} seconds ago. Wait until the FTP deployment has finished.";
            }

            if ($problems !== []) {
                throw new DatabaseOperationRefused('Some migration files are not ready to run.', DatabaseOperationRefused::FILES_NOT_READY, 422, $problems);
            }

            // Make sure PHP runs what is on disk now, not an older cached copy.
            $pending->each(fn (array $migration) => function_exists('opcache_invalidate') && @opcache_invalidate($migration['path'], true));

            return $this->artisan('migrate', ['--force' => true], 'Ran pending migrations', $names);
        });
    }

    public function rollbackLastBatch(User $actor, string $confirmation): MaintenanceResult
    {
        return $this->operate($actor, 'Rolling back a batch', ActivityEvent::DatabaseBatchRolledBack, ActivityEvent::DatabaseRollbackFailed, function () use ($confirmation) {
            $this->ensureDestructiveAllowed('Rolling back migrations');

            $batch = $this->migrations()->max('batch');

            if ($batch === null) {
                throw new DatabaseOperationRefused('There is no migration batch to roll back.', DatabaseOperationRefused::NOT_ALLOWED);
            }

            if (trim($confirmation) !== "rollback batch {$batch}") {
                throw new DatabaseOperationRefused("Type \"rollback batch {$batch}\" to confirm.", DatabaseOperationRefused::CONFIRMATION);
            }

            $migrations = $this->migrations()->where('batch', $batch);
            $this->ensureNotProtected($migrations->pluck('name')->all());
            $this->ensureNoDataLoss($migrations);

            return $this->artisan('migrate:rollback', ['--force' => true], "Rolled back batch {$batch}", $migrations->pluck('name')->values()->all());
        });
    }

    /**
     * Roll back one migration from any batch. Artisan only rolls back by batch or
     * step, so this runs the migration's down() itself, inside a transaction.
     */
    public function rollbackMigration(User $actor, string $name, string $confirmation): MaintenanceResult
    {
        return $this->operate($actor, 'Rolling back a migration', ActivityEvent::DatabaseMigrationRolledBack, ActivityEvent::DatabaseRollbackFailed, function () use ($name, $confirmation) {
            $this->ensureDestructiveAllowed('Rolling back migrations');

            $migration = $this->migrations()->firstWhere('name', $name);

            if (! $migration || ! $migration['ran']) {
                throw new DatabaseOperationRefused('Only migrations that have run can be rolled back.', DatabaseOperationRefused::NOT_ALLOWED);
            }

            if (trim($confirmation) !== $name) {
                throw new DatabaseOperationRefused('Type the migration name exactly to confirm.', DatabaseOperationRefused::CONFIRMATION);
            }

            $this->ensureNotProtected([$name]);
            $this->ensureNoDataLoss(collect([$migration]));

            $started = microtime(true);

            try {
                $instance = $this->resolve($migration['path']);
                $connection = DB::connection($instance->getConnection());

                $down = function () use ($instance, $name) {
                    $instance->down();
                    $this->migrator->getRepository()->delete((object) ['migration' => $name]);
                };

                // PostgreSQL can undo schema changes, so a down() that fails halfway leaves nothing behind.
                $instance->withinTransaction && $connection->getSchemaGrammar()->supportsSchemaTransactions()
                    ? $connection->transaction($down)
                    : $down();

                return new MaintenanceResult(true, "Rolled back migration {$name}", "down() in {$this->relativePath($migration['path'])}", sprintf('%s ... DONE (%d ms)', $name, (microtime(true) - $started) * 1000), [$name], $this->elapsed($started));
            } catch (Throwable $e) {
                report($e);

                return new MaintenanceResult(false, "Rolling back migration {$name} failed", "down() in {$this->relativePath($migration['path'])}", "{$name} ... FAILED\n\n{$e->getMessage()}", [$name], $this->elapsed($started));
            }
        });
    }

    public function runSeeder(User $actor, string $class): MaintenanceResult
    {
        return $this->operate($actor, 'Running a seeder', ActivityEvent::DatabaseSeeded, ActivityEvent::DatabaseSeedFailed, function () use ($class) {
            $this->ensureDestructiveAllowed('Running seeders');

            if (! $this->seeders()->has($class)) {
                throw new DatabaseOperationRefused('Only seeders in database/seeders can be run.', DatabaseOperationRefused::NOT_ALLOWED);
            }

            return $this->artisan('db:seed', ['--class' => "Database\\Seeders\\{$class}", '--force' => true], "Ran seeder {$class}", [$class]);
        });
    }

    /**
     * Every migration file with whether it has run and in which batch.
     *
     * @return Collection<int, array{name: string, path: string, ran: bool, batch: ?int}>
     */
    public function migrations(): Collection
    {
        $batches = $this->migrator->repositoryExists()
            ? $this->migrator->getRepository()->getMigrationBatches()
            : [];

        return collect($this->migrator->getMigrationFiles([database_path('migrations'), ...$this->migrator->paths()]))
            ->map(fn (string $path, string $name) => [
                'name' => $name,
                'path' => $path,
                'ran' => isset($batches[$name]),
                'batch' => $batches[$name] ?? null,
            ])
            ->values();
    }

    /**
     * Seeder classes in database/seeders, keyed by class name.
     *
     * @return Collection<string, string>
     */
    public function seeders(): Collection
    {
        return collect(glob(database_path('seeders/*.php')) ?: [])
            ->map(fn (string $path) => pathinfo($path, PATHINFO_FILENAME))
            ->filter(fn (string $class) => preg_match('/^[A-Z][A-Za-z0-9]*$/', $class)
                && class_exists("Database\\Seeders\\{$class}")
                && is_subclass_of("Database\\Seeders\\{$class}", Seeder::class))
            ->mapWithKeys(fn (string $class) => [$class => Str::headline(Str::beforeLast($class, 'Seeder')) ?: $class])
            ->sortKeys();
    }

    /**
     * SHA-256 over the pending files' names and contents. An unreadable file
     * hashes as null, so it still changes the revision when it becomes readable.
     *
     * @param  Collection<int, array{name: string, path: string, ran: bool, batch: ?int}>  $pending
     */
    public function revision(Collection $pending): string
    {
        $hashes = $pending
            ->mapWithKeys(fn (array $migration) => [$migration['name'] => is_file($migration['path']) && ! is_link($migration['path'])
                ? (hash_file('sha256', $migration['path']) ?: null)
                : null])
            ->sortKeys()
            ->all();

        return hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
    }

    public function destructiveAllowed(): bool
    {
        return in_array(app()->environment(), self::DESTRUCTIVE_ENVIRONMENTS, true);
    }

    /**
     * Shared wrapper: authorise, lock, run, log, unlock.
     *
     * @param  Closure(): MaintenanceResult  $operation
     */
    private function operate(User $actor, string $label, ActivityEvent $succeeded, ActivityEvent $failed, Closure $operation): MaintenanceResult
    {
        if (! $actor->isSuperAdmin()) {
            throw new AuthorizationException('Only Super Admins can manage the database.');
        }

        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            $refused = new DatabaseOperationRefused('Database maintenance from the browser requires PostgreSQL.', DatabaseOperationRefused::NOT_ALLOWED, 422);
            $this->logRefusal($actor, $label, $refused);

            throw $refused;
        }

        if (! $connection->selectOne('select pg_try_advisory_lock(?) as locked', [self::LOCK_KEY])->locked) {
            $this->logRefusal($actor, $label, DatabaseOperationRefused::locked());

            throw DatabaseOperationRefused::locked();
        }

        $pid = $connection->selectOne('select pg_backend_pid() as pid')->pid;

        ignore_user_abort(true);
        set_time_limit(0);

        try {
            // Fail fast instead of queueing behind live traffic's table locks.
            $connection->statement("set lock_timeout = '".self::LOCK_TIMEOUT."'");

            $result = $operation();
        } catch (DatabaseOperationRefused $refused) {
            $this->logRefusal($actor, $label, $refused);

            throw $refused;
        } finally {
            $this->release($connection, $pid);
        }

        rescue(fn () => $this->activity->log($result->succeeded ? $succeeded : $failed, null, $actor, null, [
            'command' => $result->command,
            'affected' => $result->affected,
            'succeeded' => $result->succeeded,
            'duration_ms' => $result->durationMs,
            'environment' => app()->environment(),
            'output' => Str::limit($result->output, self::OUTPUT_LOG_LIMIT),
        ]));

        return $result;
    }

    /**
     * Release the lock on the session that took it. If the connection was
     * replaced mid-operation the lock went with the old session, which
     * PostgreSQL frees when that session closes.
     */
    private function release(Connection $connection, int $pid): void
    {
        rescue(function () use ($connection, $pid) {
            $connection->statement('reset lock_timeout');

            if ((int) $connection->selectOne('select pg_backend_pid() as pid')->pid === $pid) {
                $connection->selectOne('select pg_advisory_unlock(?) as unlocked', [self::LOCK_KEY]);
            }
        });
    }

    private function lockIsHeld(): bool
    {
        return (bool) rescue(fn () => $this->connection()->selectOne(
            "select exists(select 1 from pg_locks where locktype = 'advisory' and classid = 0 and objid = ? and objsubid = 1 and granted) as held",
            [self::LOCK_KEY],
        )->held, false, report: false);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $affected
     */
    private function artisan(string $command, array $parameters, string $description, array $affected): MaintenanceResult
    {
        if ($owner = $this->owner()) {
            $parameters = ['--database' => $owner, ...$parameters];
        } elseif (config('database.rls') && $this->connection()->scalar('select current_user') === config('database.rls_role')) {
            throw new DatabaseOperationRefused('The portal signs in to the database with a limited role. Set DB_OWNER_USERNAME, or run this from the server with the role that owns the tables.', DatabaseOperationRefused::NOT_ALLOWED);
        }
        $this->ensureOwnsTables();
        $started = microtime(true);

        try {
            $exitCode = Artisan::call($command, $parameters);
            $output = Artisan::output();
        } catch (Throwable $e) {
            report($e);
            $exitCode = 1;
            $output = $e->getMessage();
        }

        $output = trim((string) preg_replace('/\e\[[\d;]*m/', '', $output)) ?: 'Nothing to do.';
        $succeeded = $exitCode === 0;

        return new MaintenanceResult(
            $succeeded,
            $succeeded ? $description : "{$description} failed",
            "php artisan {$command}".$this->flags($parameters),
            $output,
            $affected,
            $this->elapsed($started),
        );
    }

    private function owner(): ?string
    {
        return config('database.rls') && filled(config('database.connections.pgsql_owner.username')) ? 'pgsql_owner' : null;
    }

    /** Only the account that owns the tables can change them. Checked first, so a run never stops halfway on it. */
    private function ensureOwnsTables(): void
    {
        $other = $this->connection()->selectOne(<<<'SQL'
            select current_user as account, string_agg(distinct pg_get_userbyid(c.relowner), ', ') as owners
            from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = current_schema() and c.relkind in ('r', 'p') and not pg_has_role(c.relowner, 'USAGE')
            SQL);

        if (filled($other->owners)) {
            $setting = config('database.rls') ? 'DB_OWNER_USERNAME' : 'DB_USERNAME';

            throw new DatabaseOperationRefused("Nothing was run. The database account \"{$other->account}\" may not change the tables, because they belong to \"{$other->owners}\". Set {$setting} on the server to the account that owns the tables.", DatabaseOperationRefused::NOT_ALLOWED);
        }
    }

    private function ensureDestructiveAllowed(string $operation): void
    {
        if (! $this->destructiveAllowed()) {
            throw DatabaseOperationRefused::environment($operation);
        }
    }

    /**
     * @param  list<string>  $names
     */
    private function ensureNotProtected(array $names): void
    {
        $protected = array_values(array_intersect($names, self::PROTECTED_MIGRATIONS));

        if ($protected !== []) {
            throw new DatabaseOperationRefused('Foundation migrations can never be rolled back from the browser.', DatabaseOperationRefused::PROTECTED_MIGRATION, 422, $protected);
        }
    }

    /**
     * @param  Collection<int, array{name: string, path: string, ran: bool, batch: ?int}>  $migrations
     */
    private function ensureNoDataLoss(Collection $migrations): void
    {
        try {
            $resolved = $migrations->mapWithKeys(fn (array $migration) => [$migration['name'] => $this->resolve($migration['path'])])->all();
            $problems = $this->impact->problems($this->connection(), $resolved);
        } catch (Throwable $e) {
            report($e);
            $problems = ["The rollback could not be checked: {$e->getMessage()}"];
        }

        if ($problems !== []) {
            throw new DatabaseOperationRefused('This rollback was refused because it could lose data or could not be checked.', DatabaseOperationRefused::DATA_LOSS, 422, $problems);
        }
    }

    private function logRefusal(User $actor, string $label, DatabaseOperationRefused $refused): void
    {
        rescue(fn () => $this->activity->log(ActivityEvent::DatabaseOperationRefused, null, $actor, null, [
            'operation' => $label,
            'reason' => $refused->reason,
            'message' => $refused->getMessage(),
            'problems' => array_slice($refused->details, 0, 10),
            'environment' => app()->environment(),
        ]));
    }

    /**
     * Our migrations are anonymous classes, so requiring the file returns the instance.
     */
    private function resolve(string $path): Migration
    {
        $migration = $this->migrator->getFilesystem()->getRequire($path);

        if (! $migration instanceof Migration) {
            throw new DatabaseOperationRefused('The migration file does not return a Migration.', DatabaseOperationRefused::NOT_ALLOWED);
        }

        return $migration;
    }

    /** The role that owns the tables, when the portal itself runs as a limited one. */
    private function connection(): Connection
    {
        return DB::connection($this->owner());
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function flags(array $parameters): string
    {
        return collect($parameters)
            ->map(fn ($value, $flag) => $value === true ? " {$flag}" : " {$flag}={$value}")
            ->implode('');
    }

    private function relativePath(string $path): string
    {
        return ltrim(Str::after($path, base_path()), '/');
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    private function isoTime(int|false|null $timestamp): ?string
    {
        return $timestamp ? date(DATE_ATOM, $timestamp) : null;
    }
}
