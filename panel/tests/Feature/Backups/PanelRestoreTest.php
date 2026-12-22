<?php

namespace Tests\Feature\Backups;

use App\Filament\Pages\Backups\RunsTable;
use App\Filament\Pages\PanelRestoring;
use App\Livewire\PanelRestoreBanner;
use App\Models\AgentJob;
use App\Models\BackupRun;
use App\Models\User;
use App\Settings\PanelSettings;
use Filament\Actions\Action;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** The panel's own restore and its undo from the UI (v0.9.0, D7, D9). */
final class PanelRestoreTest extends BackupsTestCase
{
    private function backupRun(array $parts, string $backup = '20261123T020000Z'): BackupRun
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);

        return $plan->runs()->create([
            'backup_id' => $backup, 'trigger' => BackupRun::TIMER, 'status' => BackupRun::SUCCEEDED, 'size_bytes' => 100,
            'parts' => $parts, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    public function testActionOnlyOnRunsWithPanelPart(): void
    {
        $with = $this->backupRun([['part' => 'panel', 'bytes' => 1, 'sha256' => 'aa']]);
        $without = $with->plan->runs()->create(['backup_id' => '20261122T020000Z', 'trigger' => 'timer', 'status' => 'succeeded', 'parts' => [['part' => 'files-shop', 'bytes' => 1, 'sha256' => 'bb']], 'started_at' => now()]);

        $this->assertTrue($with->hasPanelPart());
        $this->assertFalse($without->hasPanelPart());
        Livewire::test(RunsTable::class)
            ->assertTableActionVisible('restorePanel', $with)
            ->assertTableActionHidden('restorePanel', $without);
    }

    public function testRequiresPasswordAndSubmitsPanelRestore(): void
    {
        $run = $this->backupRun([['part' => 'panel', 'bytes' => 1, 'sha256' => 'aa']]);

        Livewire::test(RunsTable::class)
            ->callTableAction('restorePanel', $run, ['current_password' => 'not the password'])
            ->assertHasTableActionErrors(['current_password']);
        $this->assertSame([], $this->submitted('panel.restore'));

        Livewire::test(RunsTable::class)
            ->callTableAction('restorePanel', $run, ['current_password' => self::PASSWORD])
            ->assertHasNoTableActionErrors()
            ->assertRedirect(PanelRestoring::getUrl(['job' => AgentJob::sole()->id]));

        $this->assertSame([['plan' => 'nightly', 'backup' => '20261123T020000Z']], $this->submitted('panel.restore'));
    }

    public function testShowsSpecDialogText(): void
    {
        $run = $this->backupRun([['part' => 'panel', 'bytes' => 1, 'sha256' => 'aa']]);

        Livewire::test(RunsTable::class)->assertTableActionExists('restorePanel', function (Action $action): bool {
            return $action->getModalDescription() === 'The panel goes back to how it was then: settings, notification channels, deploy history, your password and 2FA. Sites, databases and services stay as they are on the server now, and the panel takes them from the server. The panel is offline for about a minute. The current database is kept on the server, so this can be undone.'
                && $action->getModalSubmitActionLabel() === 'Restore the panel'
                && __('zimam.backups.panel_restore.heading', ['backup' => '20261123T020000Z']) === 'Restore the panel’s database from 20261123T020000Z?';
        }, $run);
    }

    public function testRestartingPagePollsUpAndReloads(): void
    {
        $job = AgentJob::create(['agent_job_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::RUNNING, 'params' => []]);

        Livewire::test(PanelRestoring::class, ['job' => $job->id])->assertSee('The panel is restarting…');
        // @script bodies don't reach a Livewire test's html.
        $view = file_get_contents(resource_path('views/filament/panel-restarting.blade.php'));
        $this->assertStringContainsString('Livewire.interceptRequest(', $view);
        $this->assertStringNotContainsString('$wire.interceptRequest', $view);
        $this->assertStringContainsString('[401, 404, 419, 503]', $view);
        $this->assertStringContainsString("fetch('/up'", $view);
        $this->assertStringContainsString('window.location.reload()', $view);
        $this->assertStringNotContainsString("'/admin'", $view);
    }

    public function testPollAfterTheJobRowIsGoneStillRenders(): void
    {
        $job = AgentJob::create(['agent_job_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::RUNNING, 'params' => []]);

        $page = Livewire::test(PanelRestoring::class, ['job' => $job->id]);
        $job->delete();

        $page->call('$refresh')->assertOk()->assertSee('The panel is restarting…');
    }

    public function testRefusedRestoreShowsItsReason(): void
    {
        $job = AgentJob::create(['agent_job_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::FAILED, 'error_message' => 'Wait for site.deploy on shop to finish', 'params' => []]);

        Livewire::test(PanelRestoring::class, ['job' => $job->id])
            ->assertSee('The restore stopped and the panel stays as it was: Wait for site.deploy on shop to finish')
            ->assertSee('Back to Backups');
    }

    public function testBannerListsChangesAndUndoSubmitsUndo(): void
    {
        Livewire::test(PanelRestoreBanner::class)->assertDontSee('Undo restore');

        app(PanelSettings::class)->setPanelRestore([
            'job' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'backup' => '20261123T020000Z', 'undo' => false,
            'date' => '2026-12-22T10:00:00+00:00', 'changes' => ['Site blog added from the server', 'PHP 8.5 installed on the server'], 'kept' => 'before-20261222T100000Z.sqlite',
        ]);

        Livewire::test(PanelRestoreBanner::class)
            ->assertSee('The panel’s database was restored from 20261123T020000Z')
            ->assertSee('2 changes were taken from the server:')
            ->assertSee(['Site blog added from the server', 'PHP 8.5 installed on the server', 'Undo restore']);

        Livewire::test(PanelRestoreBanner::class)->callAction('undo', ['current_password' => 'not the password'])->assertHasActionErrors(['current_password']);
        $this->assertSame([], $this->submitted('panel.restore'));

        Livewire::test(PanelRestoreBanner::class)->callAction('undo', ['current_password' => self::PASSWORD])->assertRedirect(PanelRestoring::getUrl(['job' => AgentJob::sole()->id]));

        $this->assertSame([['undo' => true]], $this->submitted('panel.restore'));
    }

    public function testRestartingPageAfterAnUndoSaysWhichLogin(): void
    {
        $job = AgentJob::create(['agent_job_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::RUNNING, 'params' => ['undo' => true]]);

        Livewire::test(PanelRestoring::class, ['job' => $job->id])->assertSee('just before the last restore or undo');
    }

    public function testBannerAfterAnUndoSaysSo(): void
    {
        app(PanelSettings::class)->setPanelRestore([
            'job' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'backup' => null, 'undo' => true,
            'date' => '2026-12-22T10:00:00+00:00', 'changes' => [], 'kept' => 'before-20261222T100000Z.sqlite',
        ]);

        Livewire::test(PanelRestoreBanner::class)->assertSee('put back to how it was before the last restore')->assertSee('Undo restore');
    }

    public function testBannerShowsOnPanelPages(): void
    {
        app(PanelSettings::class)->setPanelRestore([
            'job' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'backup' => '20261123T020000Z', 'undo' => false,
            'date' => '2026-12-22T10:00:00+00:00', 'changes' => [], 'kept' => 'before-20261222T100000Z.sqlite',
        ]);

        $this->actingAs(tap(User::factory()->create(), fn (User $user) => $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save()));

        $this->get('/admin/backups')->assertOk()->assertSee('Undo restore');
    }

    /** The restore replaces the sessions table: the tab still open sends a session id the new one never saw. */
    public function testStaleSessionRedirectsToLogin(): void
    {
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        auth()->logout();
        DB::table('sessions')->delete();
        $name = config('session.cookie');
        $encrypter = app('encrypter');
        $cookie = $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).str_repeat('a', 40), false);

        $this->withCookie($name, $cookie)->get('/admin')->assertRedirect('/admin/login');
        $this->withCookie($name, $cookie)->get('/admin/backups')->assertRedirect('/admin/login');
    }
}
