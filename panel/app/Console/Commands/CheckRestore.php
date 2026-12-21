<?php

namespace App\Console\Commands;

use App\Models\NotificationChannel;
use App\Models\SiteRepository;
use App\Models\User;
use App\Support\RestoreConnection;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Says whether a downloaded copy of the panel's database was made by this
 * panel (spec D8). The agent's panel.restore job runs it as the panel's user
 * and maps the one line it prints, a copy key, to the owner's message.
 *
 * Why the admin's authenticator secret is the gate: it can't be made without
 * this install's APP_KEY. Every other encrypted value is opened too, so a
 * copy that mixes keys is refused as well. The live database is never read.
 */
final class CheckRestore extends Command
{
    protected $signature = 'zimam:check-restore {path : absolute path of the copy}';

    protected $description = 'Check that a copy of the panel database was made by this panel';

    /** The models whose casts hold encrypted columns. */
    private const MODELS = [User::class, NotificationChannel::class, SiteRepository::class];

    public function handle(): int
    {
        $key = $this->verdict((string) $this->argument('path'));
        if ($key === null) {
            $this->line('Accepted.');

            return self::SUCCESS;
        }
        $this->line("zimam.panel_restore.{$key}");

        return self::FAILURE;
    }

    /** The reason to refuse (a key under zimam.panel_restore), or null to accept. */
    private function verdict(string $path): ?string
    {
        if (! is_file($path)) {
            return 'corrupt';
        }
        $db = RestoreConnection::open($path);
        try {
            if (DB::connection($db)->selectOne('PRAGMA integrity_check')?->integrity_check !== 'ok') {
                return 'corrupt';
            }
            if (self::hasTriggerOrView($db)) {
                return 'foreign';
            }
            $schema = Schema::connection($db);
            if (! $schema->hasTable('users')) {
                return 'corrupt';
            }
            // The panel has one admin; any other account would be one the forger made.
            $admins = DB::connection($db)->table('users')->limit(2)->get();
            if ($admins->isEmpty()) {
                return 'no_admin';
            }
            if ($admins->count() > 1) {
                return 'foreign';
            }
            $admin = $admins->first();
            $secret = $schema->hasColumn('users', 'app_authentication_secret') ? ($admin->app_authentication_secret ?? null) : null;
            if ($secret === null || $secret === '') {
                return 'no_2fa';
            }

            return $this->opens($db, $secret) ? null : 'foreign';
        } catch (Throwable) {
            // Not SQLite, a damaged page, or a table the schema doesn't have.
            return 'corrupt';
        } finally {
            DB::purge($db);
        }
    }

    /** Whether the copy holds a trigger or a view, which no panel migration creates and which could change the copy. */
    public static function hasTriggerOrView(string $db): bool
    {
        return DB::connection($db)->table('sqlite_master')->whereIn('type', ['trigger', 'view'])->exists();
    }

    /** What Filament's generateSecretKey(16) makes: 16 base32 characters. */
    private const SECRET_SHAPE = '/\A[A-Z2-7]{16}\z/';

    /** Whether the admin's secret is a real one and every non-empty encrypted value of the copy opens with this panel's key. */
    private function opens(string $db, mixed $adminSecret): bool
    {
        // Non-empty values by column; a value that isn't a string can't be one the panel stored.
        $values = [];
        foreach (self::MODELS as $class) {
            /** @var Model $model */
            $model = new $class;
            $table = $model->getTable();
            $columns = array_keys(array_filter($model->getCasts(), fn (string $cast) => str_starts_with($cast, 'encrypted')));
            if (! Schema::connection($db)->hasTable($table)) {
                continue;
            }
            foreach (array_filter($columns, fn (string $c) => Schema::connection($db)->hasColumn($table, $c)) as $column) {
                foreach (DB::connection($db)->table($table)->whereNotNull($column)->pluck($column) as $value) {
                    $values[] = [$column, $value];
                }
            }
        }
        if (Schema::connection($db)->hasTable('settings')) {
            $smtp = DB::connection($db)->table('settings')->where('key', 'smtp')->value('value');
            $password = is_string($smtp) ? (json_decode($smtp, true)['password'] ?? null) : null;
            if ($password !== null) {
                $values[] = ['smtp', $password];
            }
        }
        try {
            $secret = is_string($adminSecret) ? Crypt::decryptString($adminSecret) : '';
            if (preg_match(self::SECRET_SHAPE, $secret) !== 1) {
                return false;
            }
            foreach ($values as [$column, $value]) {
                if ($value === '') {
                    continue;
                }
                if (! is_string($value)) {
                    return false;
                }
                $plain = Crypt::decryptString($value);
                if ($column === 'app_authentication_recovery_codes' && ! $this->isListOfStrings($plain)) {
                    return false;
                }
            }
        } catch (DecryptException) {
            return false;
        }

        return true;
    }

    private function isListOfStrings(string $json): bool
    {
        $list = json_decode($json, true);

        return is_array($list) && array_is_list($list) && array_filter($list, fn ($v) => ! is_string($v)) === [];
    }
}
