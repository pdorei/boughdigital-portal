<?php

namespace App\Database;

use App\Support\Tenancy\DatabaseContext;
use Closure;
use Illuminate\Database\PostgresConnection;
use PDO;
use Throwable;

/**
 * Tells PostgreSQL who is asking, for one transaction at a time. The settings
 * are transaction-local, so they end with the transaction and a reused or
 * pooled connection can never carry them to someone else. A statement outside
 * a transaction gets a short one of its own. Without a context every
 * row-level policy matches nothing.
 */
class ContextualPostgresConnection extends PostgresConnection
{
    /** What the open transaction was last told. */
    private ?string $applied = null;

    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        return parent::runQueryCallback($query, $bindings, function ($query, $bindings) use ($callback) {
            if ($this->pretending()) {
                return $callback($query, $bindings);
            }
            $pdo = $this->getPdo();
            if ($this->transactions > 0) {
                $this->apply($pdo);

                return $callback($query, $bindings);
            }

            // One round trip for both. libpq tracks the transaction, so PDO stays in step.
            $pdo->exec('begin; '.$this->settings());
            try {
                $result = $callback($query, $bindings);
                $pdo->exec('commit');

                return $result;
            } catch (Throwable $exception) {
                rescue(fn () => $pdo->exec('rollback'), report: false);
                throw $exception;
            }
        });
    }

    protected function createTransaction()
    {
        if ($this->transactions === 0) {
            $this->applied = null;
        }
        parent::createTransaction();
    }

    protected function performRollBack($toLevel)
    {
        parent::performRollBack($toLevel);
        // Rolling back to a savepoint also restores the settings from before it.
        $this->applied = null;
    }

    private function apply(PDO $pdo): void
    {
        $settings = $this->settings();
        if ($settings !== $this->applied) {
            $pdo->exec($settings);
            $this->applied = $settings;
        }
    }

    /** Built from a fixed word and two integers only. */
    private function settings(): string
    {
        [$mode, $user, $workspace] = app(DatabaseContext::class)->current();

        return sprintf(
            "select set_config('app.mode', '%s', true), set_config('app.user_id', '%s', true), set_config('app.workspace_id', '%s', true)",
            in_array($mode, ['user', 'workspace', 'platform'], true) ? $mode : '', $user === null ? '' : (int) $user, $workspace === null ? '' : (int) $workspace,
        );
    }
}
