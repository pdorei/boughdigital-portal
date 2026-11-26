<?php

namespace App\Services\Database;

use FilesystemIterator;
use ParseError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Checks that FTP-uploaded migration files are complete before Laravel runs
 * them. Nothing here executes the files: they are only read and tokenised.
 *
 * A file is ready when its name is a migration name, it is a regular file
 * inside its migrations folder, it parses as PHP, it returns an anonymous
 * Migration class, it isn't changing while being read, and it (and the rest
 * of the deployed code) hasn't been modified for $settleSeconds.
 */
class MigrationFileInspector
{
    public const NAME_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/';

    private const MAX_BYTES = 1_048_576;

    /**
     * Folders an FTP deploy writes code into. bootstrap/cache and storage are
     * written by the running app, so they are left out.
     */
    private const DEPLOY_PATHS = ['app', 'bootstrap/app.php', 'bootstrap/providers.php', 'config', 'database', 'routes', 'resources/views', 'public_html/build'];

    public function __construct(public readonly int $settleSeconds = 60) {}

    /**
     * Problems with one pending migration file; empty when it is ready to run.
     *
     * @return list<string>
     */
    public function problems(string $name, string $path): array
    {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            return ['The file name is not a standard migration name.'];
        }

        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path)) {
            return ['The migration is not a regular file.'];
        }

        if (! is_readable($path)) {
            return ['The migration file cannot be read by the web server.'];
        }

        $before = [filesize($path), filemtime($path)];

        if ($before[0] === 0) {
            return ['The migration file is empty. The upload may not have finished.'];
        }

        if ($before[0] > self::MAX_BYTES) {
            return ['The migration file is larger than 1 MB.'];
        }

        $problems = [];
        $age = time() - $before[1];

        if ($age < $this->settleSeconds) {
            $problems[] = "The file changed {$age} seconds ago. Wait until it has been unchanged for {$this->settleSeconds} seconds.";
        }

        $source = (string) file_get_contents($path);

        try {
            $tokens = token_get_all($source, TOKEN_PARSE);
        } catch (ParseError $e) {
            return [...$problems, "The file is not valid PHP (line {$e->getLine()}: {$e->getMessage()}). The upload may be incomplete."];
        }

        if (! $this->returnsAnonymousMigration($tokens)) {
            $problems[] = 'The file does not return an anonymous Migration class.';
        }

        clearstatcache(true, $path);

        if ([filesize($path), filemtime($path)] !== $before) {
            $problems[] = 'The file changed while it was being checked. The upload may still be in progress.';
        }

        return $problems;
    }

    /**
     * The most recent modification time across the deployed code, so the page
     * can tell when an FTP upload is still writing files.
     */
    public function lastDeployedChange(): ?int
    {
        $latest = null;

        foreach (self::DEPLOY_PATHS as $relative) {
            $path = base_path($relative);

            if (is_file($path)) {
                $latest = max($latest ?? 0, (int) filemtime($path));

                continue;
            }

            if (! is_dir($path)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $latest = max($latest ?? 0, $file->getMTime());
                }
            }
        }

        return $latest;
    }

    public function deploymentSettled(): bool
    {
        $latest = $this->lastDeployedChange();

        return $latest === null || time() - $latest >= $this->settleSeconds;
    }

    /**
     * @param  array<int, mixed>  $tokens
     */
    private function returnsAnonymousMigration(array $tokens): bool
    {
        $significant = array_values(array_filter(
            $tokens,
            fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        foreach ($significant as $index => $token) {
            if (! is_array($token) || $token[0] !== T_RETURN) {
                continue;
            }

            $new = $significant[$index + 1] ?? null;
            $class = $significant[$index + 2] ?? null;

            if (! is_array($new) || $new[0] !== T_NEW || ! is_array($class) || $class[0] !== T_CLASS) {
                continue;
            }

            // Expect "extends Migration" (or a qualified name ending in Migration) before the class body.
            for ($i = $index + 3; isset($significant[$i]) && $significant[$i] !== '{'; $i++) {
                if (is_array($significant[$i]) && $significant[$i][0] === T_EXTENDS) {
                    $parent = $significant[$i + 1] ?? null;

                    return is_array($parent) && str_ends_with($parent[1], 'Migration');
                }
            }
        }

        return false;
    }
}
