<?php

namespace App\Services\Database;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How many migration files have not run yet, checked with Laravel's Migrator
 * (files on disk vs the migrations table). Used on every admin request, so the
 * count is cached under a hash of the migration file names: a deploy that adds
 * a file changes the key, and the MigrationsEnded listener clears it after any
 * migrate or rollback. The short TTL covers changes made outside the app.
 *
 * Bound as a scoped singleton, so a request checks at most once.
 */
class PendingMigrations
{
    private const TTL_MINUTES = 10;

    private bool $resolved = false;

    private ?int $count = null;

    public function __construct(private Migrator $migrator) {}

    /**
     * Null when the migrations table cannot be read (database unreachable);
     * the caller must then not block anything on this check.
     */
    public function count(): ?int
    {
        if ($this->resolved) {
            return $this->count;
        }

        $this->resolved = true;
        $key = $this->cacheKey();

        $cached = rescue(fn () => Cache::get($key), null, report: false);

        if (is_int($cached)) {
            return $this->count = $cached;
        }

        try {
            $files = array_keys($this->files());
            $ran = $this->migrator->repositoryExists() ? $this->migrator->getRepository()->getRan() : [];
            $this->count = count(array_diff($files, $ran));
        } catch (Throwable $exception) {
            report($exception);

            // Not cached: the next request tries again.
            return $this->count = null;
        }

        rescue(fn () => Cache::put($key, $this->count, now()->addMinutes(self::TTL_MINUTES)), null, report: false);

        return $this->count;
    }

    public function forget(): void
    {
        $this->resolved = false;
        $this->count = null;

        rescue(fn () => Cache::forget($this->cacheKey()), null, report: false);
    }

    /**
     * @return array<string, string> migration name => path
     */
    private function files(): array
    {
        return $this->migrator->getMigrationFiles([database_path('migrations'), ...$this->migrator->paths()]);
    }

    private function cacheKey(): string
    {
        $connection = config('database.default');

        return 'portal:pending-migrations:'.$connection.':'.sha1(implode("\n", array_keys($this->files())));
    }
}
