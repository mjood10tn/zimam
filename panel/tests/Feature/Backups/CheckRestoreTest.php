<?php

namespace Tests\Feature\Backups;

use App\Console\Commands\CheckRestore;
use App\Filament\Auth\LongSecretAppAuthentication;
use Illuminate\Support\Facades\DB;
use Tests\Support\GithubFixtures;
use Tests\TestCase;

/** zimam:check-restore decides whether a copy of the panel's database came from this panel (D8). */
final class CheckRestoreTest extends TestCase
{
    use BuildsRestoreCopy;
    use GithubFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLiveDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownLiveDatabase();
        parent::tearDown();
    }

    private function refused(string $path, string $key): void
    {
        $this->artisan('zimam:check-restore', ['path' => $path])
            ->expectsOutput("zimam.panel_restore.{$key}")
            ->assertExitCode(1);
    }

    public function testAcceptsThisPanelsCopy(): void
    {
        $admin = $this->seedPanel();
        $admin->forceFill(['app_authentication_recovery_codes' => ['a', 'b']])->save();
        $path = $this->copy();

        $this->artisan('zimam:check-restore', ['path' => $path])->assertSuccessful();
    }

    public function testRefusesCopyFromAnotherKey(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE users SET app_authentication_secret = ?', [$this->sealedByAnotherKey(LongSecretAppAuthentication::make()->generateSecret())]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesWhenAnyEncryptedValueFails(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE notification_channels SET settings = ?', [$this->sealedByAnotherKey('{"token":"x"}')]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesAGithubConnectionSealedWithAnotherKey(): void
    {
        $this->seedPanel();
        $this->githubConnection(['private_key' => 'pem']);
        $path = $this->copy();
        $this->artisan('zimam:check-restore', ['path' => $path])->assertSuccessful();
        $this->onCopy($path, 'UPDATE github_connections SET private_key = ?', [$this->sealedByAnotherKey('pem')]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesWhenTheSmtpPasswordFails(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE settings SET value = ? WHERE key = ?', [json_encode(['password' => $this->sealedByAnotherKey('x')]), 'smtp']);

        $this->refused($path, 'foreign');
    }

    public function testRefusesNoAdmin(): void
    {
        $this->seedPanel();
        DB::table('users')->delete();

        $this->refused($this->copy(), 'no_admin');
    }

    public function testRefusesAdminWithout2fa(): void
    {
        $this->seedPanel(twoFactor: false);

        $this->refused($this->copy(), 'no_2fa');
    }

    public function testRefusesCorruptFile(): void
    {
        $this->seedPanel();
        $path = "{$this->dir}/garbage.sqlite";
        file_put_contents($path, str_repeat('not a database', 500));

        $this->refused($path, 'corrupt');
        $this->refused("{$this->dir}/missing.sqlite", 'corrupt');
        $this->assertFileDoesNotExist("{$this->dir}/missing.sqlite");
    }

    public function testRefusesADamagedPage(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $handle = fopen($path, 'r+b');
        fseek($handle, 4096);
        fwrite($handle, str_repeat('x', 8192));
        fclose($handle);

        $this->refused($path, 'corrupt');
    }

    public function testRefusesACopyWithATrigger(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, self::EVIL_TRIGGER);

        $this->refused($path, 'foreign');
    }

    public function testRefusesATriggerStoredUnderAnotherType(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        // SQLite still makes it a trigger: it reads only the SQL, not the type.
        $this->forgeSchema($path, "INSERT INTO sqlite_master (type, name, tbl_name, rootpage, sql) VALUES ('TRIGGER', 'evil', 'sessions', 0, ?)", [self::EVIL_TRIGGER]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesAVirtualTable(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'CREATE VIRTUAL TABLE v USING fts5(a)');

        $this->refused($path, 'foreign');
    }

    public function testRefusesACopyWithAView(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'CREATE VIEW v AS SELECT id FROM users');

        $this->refused($path, 'foreign');
    }

    public function testRefusesASecondAccount(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, "INSERT INTO users (name, email, password) VALUES ('x', 'x@example.com', 'hash')");

        $this->refused($path, 'foreign');
    }

    public function testRefusesASecretThatIsNotAString(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE users SET app_authentication_secret = 1');

        $this->refused($path, 'foreign');
    }

    public function testSecretLengthIsWhatThePanelGenerates(): void
    {
        $this->assertSame(CheckRestore::SECRET_LENGTH, strlen(LongSecretAppAuthentication::make()->generateSecret()));
    }

    public function testRefusesASecretShorterThanThePanelMakes(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        // Filament's own 16-character default, which this panel has never used.
        $this->onCopy($path, 'UPDATE users SET app_authentication_secret = ?', [\Crypt::encryptString('JBSWY3DPEHPK3PXP')]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesAFileThatCannotBeOpened(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $undo = $this->unopenable($path);

        try {
            $this->refused($path, 'corrupt');
        } finally {
            $undo();
        }
    }

    public function testRefusesAMovedCiphertext(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        // A genuine ciphertext of this panel's key, but not a TOTP secret.
        $this->onCopy($path, 'UPDATE users SET app_authentication_secret = ?', [\Crypt::encryptString('hunter2')]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesRecoveryCodesThatAreNotAList(): void
    {
        $admin = $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE users SET app_authentication_recovery_codes = ?', [\Crypt::encryptString('{"a":1}')]);

        $this->refused($path, 'foreign');
    }

    public function testLiveDatabaseUntouched(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $before = $this->liveCounts();

        $this->artisan('zimam:check-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame($before, $this->liveCounts());
    }
}
