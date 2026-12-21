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
            $schema = Schema::connection($db);
            if (! $schema->hasTable('users')) {
                return 'corrupt';
            }
            $admin = DB::connection($db)->table('users')->orderBy('id')->first();
            if ($admin === null) {
                return 'no_admin';
            }
            $secret = $schema->hasColumn('users', 'app_authentication_secret') ? ($admin->app_authentication_secret ?? '') : '';
            if ($secret === '') {
                return 'no_2fa';
            }

            return $this->opens($db) ? null : 'foreign';
        } catch (Throwable) {
            // Not SQLite, a damaged page, or a table the schema doesn't have.
            return 'corrupt';
        } finally {
            DB::purge($db);
        }
    }

    /** Whether every non-empty encrypted value of the copy opens with this panel's key. */
    private function opens(string $db): bool
    {
        $values = [];
        foreach (self::MODELS as $class) {
            /** @var Model $model */
            $model = new $class;
            $columns = array_keys(array_filter($model->getCasts(), fn (string $cast) => str_starts_with($cast, 'encrypted')));
            if ($columns === [] || ! Schema::connection($db)->hasTable($model->getTable())) {
                continue;
            }
            $columns = array_filter($columns, fn (string $c) => Schema::connection($db)->hasColumn($model->getTable(), $c));
            foreach (DB::connection($db)->table($model->getTable())->select($columns)->cursor() as $row) {
                array_push($values, ...array_values((array) $row));
            }
        }
        if (Schema::connection($db)->hasTable('settings')) {
            $smtp = DB::connection($db)->table('settings')->where('key', 'smtp')->value('value');
            $password = is_string($smtp) ? (json_decode($smtp, true)['password'] ?? '') : '';
            $values[] = $password;
        }
        try {
            foreach ($values as $value) {
                if (is_string($value) && $value !== '') {
                    Crypt::decryptString($value);
                }
            }
        } catch (DecryptException) {
            return false;
        }

        return true;
    }
}
