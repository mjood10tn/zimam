<?php

namespace Tests\Feature\Backups;

use App\Filament\Auth\LongSecretAppAuthentication;
use App\Models\NotificationChannel;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * A file database for the restore commands' tests: VACUUM INTO, which
 * zimam:snapshot-db uses, can't run inside the usual in-memory test
 * transaction. The file is migrated and seeded as a panel's is, and a copy
 * of it is made with the real snapshot command.
 */
trait BuildsRestoreCopy
{
    private string $dir;

    private string $live;

    private string $defaultConnection;

    protected function setUpLiveDatabase(): void
    {
        $this->dir = sys_get_temp_dir().'/zimam-restore-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->live = "{$this->dir}/panel.sqlite";
        touch($this->live);
        config(['database.connections.livefile' => ['driver' => 'sqlite', 'database' => $this->live, 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->defaultConnection = DB::getDefaultConnection();
        DB::setDefaultConnection('livefile');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function tearDownLiveDatabase(): void
    {
        DB::setDefaultConnection($this->defaultConnection);
        DB::purge('livefile');
        DB::purge('restore');
        array_map('unlink', glob("{$this->dir}/*"));
        rmdir($this->dir);
    }

    /** The admin with 2FA, one notification channel and an SMTP password, all sealed with this panel's key. */
    protected function seedPanel(bool $twoFactor = true): User
    {
        $admin = User::factory()->create();
        if ($twoFactor) {
            $admin->saveAppAuthenticationSecret(LongSecretAppAuthentication::make()->generateSecret());
        }
        NotificationChannel::create(['type' => NotificationChannel::TELEGRAM, 'name' => 'ops', 'settings' => ['token' => '123456:abc', 'chat' => '1'], 'events' => ['backup'], 'enabled' => true]);
        Setting::create(['key' => 'smtp', 'value' => ['host' => 'mail.example.com', 'password' => \Crypt::encryptString('hunter2')]]);

        return $admin;
    }

    /** A copy of the live file, made by the snapshot command. */
    protected function copy(): string
    {
        $path = "{$this->dir}/copy.sqlite";
        $this->artisan('zimam:snapshot-db', ['path' => $path])->assertSuccessful();

        return $path;
    }

    /** Runs SQL on the copy as a database tool would. */
    protected function onCopy(string $path, string $sql, array $bindings = []): void
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->prepare($sql)->execute($bindings);
    }

    /** Writes the copy's schema table itself, as a forger can with SQLite's writable_schema. */
    protected function forgeSchema(string $path, string $sql, array $bindings = []): void
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec('PRAGMA writable_schema = ON');
        $pdo->prepare($sql)->execute($bindings);
        $pdo->exec('PRAGMA writable_schema = OFF');
    }

    /** The trigger a forger would want to run while the copy is cleaned: it wipes the admin's password and 2FA. */
    protected const EVIL_TRIGGER = "CREATE TRIGGER evil AFTER DELETE ON sessions BEGIN UPDATE users SET password = 'x', app_authentication_secret = NULL; END";

    /**
     * Makes the copy impossible to open, and returns what undoes that. On
     * Windows a lock does it; elsewhere taking its permissions away does,
     * except for root, so the test is skipped there.
     */
    protected function unopenable(string $path): \Closure
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $handle = fopen($path, 'r+b');
            flock($handle, LOCK_EX);

            return fn () => fclose($handle);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root opens any file');
        }
        chmod($path, 0);

        return fn () => chmod($path, 0644);
    }

    /** What another install, with another APP_KEY, would have stored for a value. */
    protected function sealedByAnotherKey(string $value): string
    {
        return (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString($value);
    }

    /** @return array<string, int> */
    protected function liveCounts(): array
    {
        $counts = [];
        foreach (['users', 'agent_jobs', 'jobs', 'sessions', 'setup_tokens', 'notification_channels', 'migrations'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
