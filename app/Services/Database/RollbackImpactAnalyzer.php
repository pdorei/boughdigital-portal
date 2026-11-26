<?php

namespace App\Services\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Throwable;

/**
 * Decides whether rolling back migrations would lose data, without running them.
 *
 * Laravel's pretend mode collects the SQL each down() would send to PostgreSQL.
 * Every statement must be recognised: dropping a table, dropping a column,
 * changing a column type, or deleting/updating/truncating rows is only allowed
 * when the affected table or column holds no data. Anything unrecognised is
 * treated as unsafe, so the rollback is refused rather than guessed at.
 */
class RollbackImpactAnalyzer
{
    private const IDENTIFIER = '"?(?:[a-z0-9_]+"?\."?)?([a-z0-9_]+)"?';

    /**
     * @param  array<string, Migration>  $migrations  name => resolved migration instance
     * @return list<string> reasons the rollback is unsafe; empty when it is safe
     */
    public function problems(Connection $connection, array $migrations): array
    {
        $problems = [];

        foreach ($migrations as $name => $migration) {
            try {
                $queries = $connection->pretend(fn () => $migration->down());
            } catch (Throwable $e) {
                $problems[] = "{$name}: its down() could not be previewed ({$e->getMessage()}).";

                continue;
            }

            foreach ($this->assess(array_column($queries, 'query'), $connection) as $problem) {
                $problems[] = "{$name}: {$problem}";
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $statements
     * @return list<string>
     */
    public function assess(array $statements, Connection $connection): array
    {
        $problems = [];

        foreach ($statements as $statement) {
            $sql = strtolower(trim(preg_replace('/\s+/', ' ', $statement)));
            $problem = $this->assessStatement($sql, $connection);

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return array_values(array_unique($problems));
    }

    private function assessStatement(string $sql, Connection $connection): ?string
    {
        $id = self::IDENTIFIER;

        // Statements that never remove or rewrite data.
        foreach ([
            '/^create (unique )?index /',
            '/^drop index (if exists )?/',
            '/^create table /',
            '/^comment on /',
            '/^insert into /',
            '/^alter table '.$id.' rename to /',
        ] as $pattern) {
            if (preg_match($pattern, $sql)) {
                return null;
            }
        }

        if (preg_match('/^drop table (?:if exists )?(.+?)(?: cascade| restrict)?$/', $sql, $match)) {
            foreach (explode(',', $match[1]) as $table) {
                if (! preg_match('/^\s*'.$id.'\s*$/', $table, $name)) {
                    return "could not read a table name in \"{$sql}\".";
                }

                if ($this->tableHasRows($connection, $name[1])) {
                    return "it drops table \"{$name[1]}\", which contains data.";
                }
            }

            return null;
        }

        if (preg_match('/^(?:delete from|truncate(?: table)?|update) '.$id.'/', $sql, $match)) {
            return $this->tableHasRows($connection, $match[1])
                ? "it deletes or rewrites rows in \"{$match[1]}\", which contains data."
                : null;
        }

        if (preg_match('/^alter table '.$id.' (.+)$/', $sql, $match)) {
            return $this->assessAlter($connection, $match[1], $match[2]);
        }

        return "it runs a statement that can't be checked automatically: \"{$sql}\".";
    }

    private function assessAlter(Connection $connection, string $table, string $actions): ?string
    {
        $id = self::IDENTIFIER;

        // PostgreSQL grammar joins several actions with ", " before each keyword.
        foreach (preg_split('/,\s*(?=(?:add|drop|alter|rename)\b)/', $actions) as $action) {
            $action = trim($action);

            if (preg_match('/^drop column (?:if exists )?'.$id.'/', $action, $column)) {
                if ($this->columnHasValues($connection, $table, $column[1])) {
                    return "it drops column \"{$table}.{$column[1]}\", which contains data.";
                }

                continue;
            }

            if (preg_match('/^alter column '.$id.' (?:set data )?type /', $action, $column)) {
                if ($this->columnHasValues($connection, $table, $column[1])) {
                    return "it changes the type of \"{$table}.{$column[1]}\", which contains data.";
                }

                continue;
            }

            if (preg_match('/^(add (column|constraint|primary key)|drop constraint|alter column '.$id.' (set|drop) (not null|default)|rename column)/', $action)) {
                continue;
            }

            return "it runs an ALTER TABLE action that can't be checked automatically on \"{$table}\": \"{$action}\".";
        }

        return null;
    }

    private function tableHasRows(Connection $connection, string $table): bool
    {
        if (! $this->tableExists($connection, $table)) {
            return false;
        }

        return (bool) $connection->selectOne("select exists(select 1 from \"{$table}\") as present")->present;
    }

    private function columnHasValues(Connection $connection, string $table, string $column): bool
    {
        if (! $this->tableExists($connection, $table)) {
            return false;
        }

        $exists = $connection->selectOne(
            'select exists(select 1 from information_schema.columns where table_schema = current_schema() and table_name = ? and column_name = ?) as present',
            [$table, $column],
        )->present;

        if (! $exists) {
            return false;
        }

        return (bool) $connection->selectOne("select exists(select 1 from \"{$table}\" where \"{$column}\" is not null) as present")->present;
    }

    private function tableExists(Connection $connection, string $table): bool
    {
        return $connection->selectOne('select to_regclass(?) is not null as present', [$table])->present;
    }
}
