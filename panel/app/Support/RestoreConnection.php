<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The second SQLite connection the panel restore uses (spec D8, D9): it
 * points at a downloaded copy of the panel's database, so the copy can be
 * checked and cleaned without a query reaching the live database, or at
 * the database kept from just before the restore, which is only read.
 *
 * The copy is untrusted: whoever can write to the backup destination can
 * forge its schema. Only plain tables and indexes are let through, nothing
 * in the schema may run functions, and foreign key actions don't fire, so
 * no SQL of the copy's own runs while the panel writes to it.
 */
final class RestoreConnection
{
    public const NAME = 'restore';

    /**
     * Registers the connection at $path, drops any earlier one of that name,
     * and returns the name. It doesn't connect: the first query does, so a
     * file that can't be opened fails there. Read-only, SQLite refuses every
     * write to the file.
     */
    public static function open(string $path, bool $readOnly = false): string
    {
        DB::purge(self::NAME);
        config(['database.connections.'.self::NAME => [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => false,
            'pragmas' => ['trusted_schema' => 'OFF', 'query_only' => $readOnly ? 'ON' : 'OFF'],
        ]]);

        return self::NAME;
    }

    /**
     * Whether the copy's schema holds only plain tables and indexes, which is
     * all the panel's migrations make. An allowlist: a trigger or view stored
     * under any type name, or a virtual table, is refused.
     */
    public static function onlyTablesAndIndexes(string $db): bool
    {
        foreach (DB::connection($db)->select('SELECT type, name, sql FROM sqlite_master') as $row) {
            $shape = match ($row->type) {
                'table' => '/\ACREATE TABLE /i',
                'index' => '/\ACREATE (UNIQUE )?INDEX /i',
                default => null,
            };
            if ($shape === null) {
                return false;
            }
            // SQLite's own indexes for UNIQUE and PRIMARY KEY have no SQL.
            if ($row->sql === null && $row->type === 'index' && str_starts_with((string) $row->name, 'sqlite_autoindex_')) {
                continue;
            }
            if (! is_string($row->sql) || preg_match($shape, $row->sql) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every foreign key and generated column of the copy is one the
     * live database has too. Run after the copy is migrated, when both should
     * have the same schema: a forged ON DELETE SET NULL, say, could otherwise
     * empty the admin's authenticator secret the first time the panel
     * deletes a session.
     */
    public static function schemaWithinLive(string $db): bool
    {
        $live = self::features(DB::getDefaultConnection());

        return array_diff(self::features($db), $live) === [];
    }

    /** @return list<string> one line per foreign key and generated column */
    private static function features(string $connection): array
    {
        $tables = "SELECT name FROM sqlite_master WHERE type = 'table'";
        $keys = DB::connection($connection)->select(
            "SELECT t.name, f.\"table\" AS parent, f.\"from\", f.\"to\", f.on_update, f.on_delete, f.\"match\"
             FROM ({$tables}) t JOIN pragma_foreign_key_list(t.name) f"
        );
        $generated = DB::connection($connection)->select(
            "SELECT t.name, c.name AS col FROM ({$tables}) t JOIN pragma_table_xinfo(t.name) c WHERE c.hidden IN (2, 3)"
        );

        return [
            ...array_map(fn ($k) => json_encode(['fk', $k->name, $k->parent, $k->from, $k->to, $k->on_update, $k->on_delete, $k->match]), $keys),
            ...array_map(fn ($g) => json_encode(['generated', $g->name, $g->col]), $generated),
        ];
    }
}
