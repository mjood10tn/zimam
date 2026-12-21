<?php

namespace Tests\Feature\Backups;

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
            $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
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
