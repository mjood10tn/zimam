<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The second SQLite connection the panel restore uses (spec D8, D9): it
 * points at a downloaded copy of the panel's database, so the copy can be
 * checked and cleaned without a query reaching the live database.
 */
final class RestoreConnection
{
    public const NAME = 'restore';

    /** Registers the connection at $path, drops any earlier one of that name, and returns the name. */
    public static function open(string $path): string
    {
        DB::purge(self::NAME);
        config(['database.connections.'.self::NAME => [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        // A copy is untrusted: its views and triggers must not run functions.
        DB::connection(self::NAME)->statement('PRAGMA trusted_schema = OFF');

        return self::NAME;
    }
}
