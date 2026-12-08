<?php

namespace App\Services\Database;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use ParseError;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class DatabaseMaintenanceService
{
    private const LOCK_KEY = 2026112501;

    public function __construct(
        private Migrator $migrator,
        private ActivityLogger $activity,
    ) {}

    public function status(): array
    {
        $migrations = $this->migrations();

        return [
            'migrations' => $migrations->map(fn (array $migration) => [
                'name' => $migration['name'],
                'batch' => $migration['batch'],
                'problem' => $migration['problem'],
            ])->values()->all(),
            'revision' => $this->revision($migrations->whereNull('batch')->all()),
            'is_production' => app()->isProduction(),
        ];
    }

    public function runPending(User $actor, string $revision): void
    {
        Gate::forUser($actor)->authorize('manage-database');

        $connection = DB::connection();
        abort_unless($connection->getDriverName() === 'pgsql', 422, 'Browser migrations require PostgreSQL.');

        // Hold the lock on the write connection used by the migrator.
        $lock = $connection->selectOne('select pg_try_advisory_lock(?) as acquired', [self::LOCK_KEY], false);
        abort_unless($lock->acquired, 409, 'Another migration run is in progress. Refresh the list when it finishes.');

        $ignoreUserAbort = ignore_user_abort(true);
        $lockTimeout = null;

        try {
            $pending = $this->migrations()->whereNull('batch');

            abort_unless(hash_equals($this->revision($pending->all()), $revision), 409, 'The pending migration files changed. Review the updated list before running them.');
            abort_if($pending->contains(fn (array $migration) => $migration['problem'] !== null), 422, 'Fix the migration files marked in the list before running them.');

            if ($pending->isEmpty()) {
                return;
            }

            $lockTimeout = $connection->selectOne('show lock_timeout', [], false)->lock_timeout;
            $connection->statement("set lock_timeout = '15s'");
            $names = $pending->pluck('name')->all();
            $paths = $pending->pluck('path')->all();
            foreach ($paths as $path) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($path, true);
                }
            }

            try {
                $succeeded = Artisan::call('migrate', [
                    '--database' => $connection->getName(),
                    '--path' => $paths,
                    '--realpath' => true,
                    '--force' => true,
                    '--no-interaction' => true,
                ]) === 0;
            } catch (Throwable $exception) {
                report($exception);
                $succeeded = false;
            }

            rescue(fn () => $this->activity->log(
                $succeeded ? ActivityEvent::DatabaseMigrated : ActivityEvent::DatabaseMigrationFailed,
                null,
                $actor,
                details: ['migrations' => $names],
            ));

            if (! $succeeded) {
                throw new HttpException(500, 'Migration failed. Check the application log and review which migrations are still pending.');
            }
        } finally {
            try {
                if ($lockTimeout !== null) {
                    $connection->selectOne("select set_config('lock_timeout', ?, false)", [$lockTimeout], false);
                }
            } finally {
                try {
                    $connection->selectOne('select pg_advisory_unlock(?)', [self::LOCK_KEY], false);
                } finally {
                    ignore_user_abort((bool) $ignoreUserAbort);
                }
            }
        }
    }

    private function migrations(): Collection
    {
        $batches = $this->migrator->repositoryExists()
            ? $this->migrator->getRepository()->getMigrationBatches()
            : [];
        $paths = [database_path('migrations'), ...$this->migrator->paths()];

        return collect($this->migrator->getMigrationFiles($paths))
            ->map(function (string $path, string $name) use ($batches) {
                $batch = $batches[$name] ?? null;
                $file = $batch === null ? $this->inspect($path) : ['hash' => null, 'problem' => null];

                return ['name' => $name, 'path' => $path, 'batch' => $batch, ...$file];
            });
    }

    /** @return array{hash: ?string, problem: ?string} */
    private function inspect(string $path): array
    {
        if (is_link($path) || ! is_file($path) || ($source = @file_get_contents($path)) === false) {
            return ['hash' => null, 'problem' => 'The migration file cannot be read.'];
        }

        $hash = hash('sha256', $source);

        try {
            $tokens = token_get_all($source, TOKEN_PARSE);
            $hasClass = collect($tokens)->contains(fn ($token) => is_array($token) && $token[0] === T_CLASS);
        } catch (ParseError) {
            $hasClass = false;
        }

        return ['hash' => $hash, 'problem' => $hasClass ? null : 'The file does not contain a valid PHP migration class. Check the upload.'];
    }

    private function revision(array $pending): string
    {
        return hash('sha256', json_encode(array_column($pending, 'hash', 'name'), JSON_THROW_ON_ERROR));
    }
}
