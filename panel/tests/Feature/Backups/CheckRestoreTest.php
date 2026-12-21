<?php

namespace Tests\Feature\Backups;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** zimam:check-restore decides whether a copy of the panel's database came from this panel (D8). */
final class CheckRestoreTest extends TestCase
{
    use BuildsRestoreCopy;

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
        $this->onCopy($path, 'UPDATE users SET app_authentication_secret = ?', [$this->sealedByAnotherKey('JBSWY3DPEHPK3PXP')]);

        $this->refused($path, 'foreign');
    }

    public function testRefusesWhenAnyEncryptedValueFails(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'UPDATE notification_channels SET settings = ?', [$this->sealedByAnotherKey('{"token":"x"}')]);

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

    public function testLiveDatabaseUntouched(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $before = $this->liveCounts();

        $this->artisan('zimam:check-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame($before, $this->liveCounts());
    }
}
