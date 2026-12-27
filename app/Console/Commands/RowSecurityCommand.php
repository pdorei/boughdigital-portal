<?php

namespace App\Console\Commands;

use App\Services\Security\RowLevelSecurity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Switches PostgreSQL row-level security on or off, or reports on it. Turning
 * it on or off needs the role that owns the tables; status uses the portal's
 * own role, because that is the one that must be limited.
 */
class RowSecurityCommand extends Command
{
    protected $signature = 'portal:rls {action=status : status, enable, disable or sql} {--database= : connection of the role that owns the tables} {--schema=public} {--force : do not ask}';

    protected $description = 'Show, enable or disable row-level security';

    public function handle(): int
    {
        $schema = (string) $this->option('schema');
        $role = (string) config('database.rls_role');

        return match ($this->argument('action')) {
            'status' => $this->status(),
            'sql' => $this->print(RowLevelSecurity::install($schema, $role)),
            'enable' => $this->apply('Enable', RowLevelSecurity::install($schema, $role)),
            'disable' => $this->apply('Disable', RowLevelSecurity::uninstall($schema)),
            default => $this->fail('Use status, enable, disable or sql.'),
        };
    }

    private function status(): int
    {
        $connection = DB::connection();
        $this->components->twoColumnDetail('Database', $connection->getDatabaseName());
        $this->components->twoColumnDetail('Portal signs in as', (string) $connection->scalar('select current_user'));
        $this->components->twoColumnDetail('DB_RLS', config('database.rls') ? 'on' : 'off');
        $problems = RowLevelSecurity::problems($connection);
        if (! config('database.rls')) {
            $problems[] = 'DB_RLS is off, so the portal does not say who is asking.';
        }
        foreach ($problems as $problem) {
            $this->components->error($problem);
        }
        if (! $problems) {
            $this->components->info('Row-level security is active and applies to the portal\'s role.');
        }

        return $problems ? self::FAILURE : self::SUCCESS;
    }

    /** @param list<string> $sql */
    private function apply(string $verb, array $sql): int
    {
        $connection = DB::connection($this->option('database') ?: (config('database.connections.pgsql_owner.username') ? 'pgsql_owner' : null));
        $owner = $connection->scalar('select current_user');
        if ($owner === config('database.rls_role')) {
            $this->components->error("The role $owner is the limited one. Use the role that owns the tables (DB_OWNER_USERNAME).");

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("$verb row-level security on database {$connection->getDatabaseName()} as $owner?")) {
            return self::FAILURE;
        }
        // All or nothing: a failure leaves the database as it was.
        $connection->transaction(fn () => array_map($connection->unprepared(...), $sql));
        $this->components->info("$verb: done. Now set DB_RLS and the portal's database role, then run portal:rls status.");

        return self::SUCCESS;
    }

    /** @param list<string> $sql */
    private function print(array $sql): int
    {
        $this->line("begin;\n".implode(";\n", $sql).";\ncommit;");

        return self::SUCCESS;
    }
}
