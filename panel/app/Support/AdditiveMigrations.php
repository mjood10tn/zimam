<?php

namespace App\Support;

/**
 * R07-D8: within a minor, panel migrations only add. A rollback (R07-D9)
 * runs the previous panel on the newer schema, so a patch release must not
 * drop or rename what the previous one reads. Only up() is read: down()
 * always drops.
 */
final class AdditiveMigrations
{
    private const REFUSED = '/->\s*(dropColumns?|renameColumn|dropIndex|dropUnique|dropForeign|dropPrimary)\s*\(|Schema::\s*(drop|dropIfExists|rename|dropColumns)\s*\(|->\s*(change)\s*\(/';

    /** @return list<string> the refused calls in a migration's up() */
    public static function violations(string $code): array
    {
        if (preg_match('/function\s+up\s*\(\)\s*:\s*void\s*\{(.*?)(?=public\s+function\s+down\s*\(|\z)/s', $code, $up) !== 1) {
            return [];
        }
        preg_match_all(self::REFUSED, $up[1], $found);

        return array_values(array_map('trim', $found[0]));
    }
}
