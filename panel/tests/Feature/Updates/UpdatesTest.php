<?php

namespace Tests\Feature\Updates;

use App\Actions\SyncAutoPatch;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\ServerStatus;
use App\Filament\Pages\Updates;
use App\Filament\Widgets\Warnings;
use App\Livewire\UpgradeProgress;
use App\Models\AgentJob;
use App\Models\NotificationChannel;
use App\Models\ZimamUpgrade;
use App\Notifications\PanelEvent;
use App\Settings\PanelSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Deployments\DeploymentsTestCase;

/** Settings → Updates, the upgrade's progress and the dashboard's update card (R07-D6..D10). */
final class UpdatesTest extends DeploymentsTestCase
{
    public function testPageListsInstalledAndAvailable(): void
    {
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1', '0.8.0']);

        Livewire::test(Updates::class)
            ->assertSee('0.7.0')
            ->assertSee('0.7.1')
            ->assertSee('0.8.0')
            ->assertSee('https://github.com/mjood10tn/zimam/releases/tag/v0.8.0');
    }

    /** What is installed and what is out come first; going back and the channel follow, each under its own heading. */
    public function testPageOrder(): void
    {
        $this->agent->zimamRelease('0.7.1', ['0.7.2'], previous: '0.7.0', rollbackOffered: true);
        ZimamUpgrade::create(['from_version' => '0.7.0', 'to_version' => '0.7.1', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => now()]);
        ZimamUpgrade::create(['from_version' => '0.7.1', 'to_version' => '0.7.2', 'trigger' => ZimamUpgrade::AUTO, 'status' => ZimamUpgrade::FAILED, 'error_message' => 'health check failed', 'started_at' => now()]);

        Livewire::test(Updates::class)
            ->assertSeeInOrder(['Zimam 0.7.1 is installed.', 'Available releases', '0.7.2', 'Check now', 'Previous release', 'Roll back to 0.7.0', 'Release channel', 'Change channel', 'Automatic patch updates', 'History'])
            ->assertSeeInOrder(['0.7.1 to 0.7.2', 'zimam-word-critical', 'Failed', 'health check failed', '0.7.0 to 0.7.1', 'Done'], false);
    }

    public function testUpgradeNeedsPasswordConfirmation(): void
    {
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1']);

        Livewire::test(Updates::class)
            ->callAction('upgrade', ['version' => '0.7.1', 'current_password' => 'wrong'])
            ->assertHasActionErrors(['current_password']);
        $this->assertSame([], $this->submitted('zimam.upgrade'));

        Livewire::test(Updates::class)
            ->callAction('upgrade', ['version' => '0.7.1', 'current_password' => self::PASSWORD])
            ->assertHasNoActionErrors();
        $this->assertSame([['version' => '0.7.1']], $this->submitted('zimam.upgrade'));
        $upgrade = ZimamUpgrade::sole();
        $this->assertSame(['0.7.0', '0.7.1', ZimamUpgrade::PANEL, ZimamUpgrade::RUNNING], [$upgrade->from_version, $upgrade->to_version, $upgrade->trigger, $upgrade->status]);
        $this->assertSame('zimam.upgrade', $upgrade->agentJob->command);
    }

    public function testOnlyNewerVersionsOffered(): void
    {
        $this->agent->zimamRelease('0.7.1', available: ['0.7.2', '0.8.0']);

        $options = Livewire::test(Updates::class)->instance()->versionOptions();
        $this->assertSame(['0.7.2', '0.8.0'], array_keys($options));

        Livewire::test(Updates::class)
            ->callAction('upgrade', ['version' => '0.7.0', 'current_password' => self::PASSWORD])
            ->assertHasActionErrors(['version']);
        $this->assertSame([], $this->submitted('zimam.upgrade'));
    }

    public function testUpgradeHiddenWhenNothingNewer(): void
    {
        $this->agent->zimamRelease('0.7.1');

        // A hidden action rendered with {{ }} would still show, disabled.
        Livewire::test(Updates::class)
            ->assertActionHidden('upgrade')
            ->assertDontSee(__('zimam.upgrades.upgrade.label'))
            ->assertSee(__('zimam.upgrades.up_to_date'));
    }

    /** Before the first check nobody knows whether a newer release is out. */
    public function testNothingClaimedBeforeTheFirstCheck(): void
    {
        Livewire::test(Updates::class)
            ->assertSee(__('zimam.upgrades.never_checked'))
            ->assertDontSee(__('zimam.upgrades.up_to_date'));
    }

    public function testRollbackHiddenWhenNotOffered(): void
    {
        $this->agent->zimamRelease('0.7.1');
        Livewire::test(Updates::class)
            ->assertActionHidden('rollback')
            ->assertDontSee(trim(__('zimam.upgrades.rollback.label', ['version' => ''])));

        $this->agent->zimamRelease('0.7.1', previous: '0.7.0', rollbackOffered: true);
        $page = Livewire::test(Updates::class);
        $this->assertSame(__('zimam.upgrades.rollback.submit'), $page->instance()->getAction('rollback')->getModalSubmitActionLabel());
        $page->assertActionVisible('rollback')
            ->assertSee(__('zimam.upgrades.rollback.label', ['version' => '0.7.0']))
            ->callAction('rollback', ['current_password' => self::PASSWORD]);
        $this->assertCount(1, $this->submitted('zimam.rollback'));
        $this->assertSame(['0.7.1', '0.7.0'], [ZimamUpgrade::sole()->from_version, ZimamUpgrade::sole()->to_version]);

        // Across a minor the agent offers none (R07-D9): the page says why.
        $this->agent->zimamRelease('0.8.0', previous: '0.7.3', rollbackOffered: false);
        Livewire::test(Updates::class)
            ->assertActionHidden('rollback')
            ->assertSee(__('zimam.upgrades.rollback.across_minor', ['version' => '0.7.3']));
    }

    public function testAutoPatchSettingsSubmit(): void
    {
        $this->agent->zimamRelease('0.7.0');

        Livewire::test(Updates::class)
            ->assertFormSet(['enabled' => false, 'window_start' => '03:00', 'window_hours' => 2])
            ->fillForm(['enabled' => true, 'window_start' => '04:30', 'window_hours' => 3])
            ->call('saveAutoPatch')
            ->assertNotified(__('zimam.upgrades.auto.submitted'));
        $this->assertSame([['enabled' => true, 'window_start' => '04:30', 'window_hours' => 3]], $this->submitted('zimam.auto_patch'));

        Livewire::test(Updates::class)
            ->fillForm(['enabled' => true, 'window_start' => '25:00', 'window_hours' => 13])
            ->call('saveAutoPatch')
            ->assertHasErrors(['data.window_start', 'data.window_hours']);
        $this->assertCount(1, $this->submitted('zimam.auto_patch'));
    }

    /** Pre-releases are the owner's choice (R10-D9); a server is on stable until then. */
    public function testChannelChoiceSubmits(): void
    {
        $this->agent->zimamRelease('0.9.2');

        $page = Livewire::test(Updates::class)
            ->assertSee(__('zimam.upgrades.channel.follows.stable'))
            ->mountAction('channel')
            ->assertActionDataSet(['channel' => 'stable']);
        $page->setActionData(['channel' => 'beta'])
            ->callMountedAction()
            ->assertHasActionErrors(['channel']);
        $this->assertSame([], $this->submitted('zimam.channel'));

        $page->setActionData(['channel' => 'pre-release'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(__('zimam.upgrades.channel.submitted'));
        $this->assertSame([['channel' => 'pre-release']], $this->submitted('zimam.channel'));

        $this->trackToTheEnd(AgentJob::where('command', 'zimam.channel')->sole());
        Livewire::test(Updates::class)->assertSee(__('zimam.upgrades.channel.follows.pre-release'));
    }

    public function testRefreshSubmits(): void
    {
        $this->agent->zimamRelease('0.7.0');

        Livewire::test(Updates::class)->callAction('refresh');
        $this->assertCount(1, $this->submitted('zimam.refresh_updates'));
    }

    public function testUpgradeOutcomeRecorded(): void
    {
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1']);
        Livewire::test(Updates::class)->callAction('upgrade', ['version' => '0.7.1', 'current_password' => self::PASSWORD]);

        $this->trackToTheEnd(ZimamUpgrade::sole()->agentJob);

        $upgrade = ZimamUpgrade::sole();
        $this->assertSame(ZimamUpgrade::SUCCEEDED, $upgrade->status);
        $this->assertNotNull($upgrade->finished_at);
    }

    /** The agent and the panel restart mid-upgrade (Task 1's spike): tracking waits, it doesn't fail. */
    public function testProgressResumesAfterRestart(): void
    {
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1']);
        Livewire::test(Updates::class)->callAction('upgrade', ['version' => '0.7.1', 'current_password' => self::PASSWORD]);
        $job = ZimamUpgrade::sole()->agentJob;

        // For 20 s the agent is gone: its socket refuses, then it answers.
        $gone = now()->addSeconds(20);
        $this->agent->respond('job.status', function () use ($gone) {
            if (now()->lt($gone)) {
                throw new AgentUnavailable('Cannot reach the agent');
            }

            return null;
        });
        $this->track($job);
        $this->assertFalse($job->refresh()->isFinished());
        Livewire::test(UpgradeProgress::class, ['upgrade' => ZimamUpgrade::sole()])
            ->assertSee(__('zimam.upgrades.progress.running', ['version' => '0.7.1']));

        $this->travel(25)->seconds();
        $this->trackToTheEnd($job);
        $this->assertSame(AgentJob::SUCCEEDED, $job->refresh()->status);
        Livewire::test(UpgradeProgress::class, ['upgrade' => ZimamUpgrade::sole()])
            ->assertSee(__('zimam.upgrades.progress.succeeded', ['version' => '0.7.1']));
    }

    /** A patch maintenance applied by itself shows up in the history and is tracked (R07-D10). */
    public function testAutoPatchSyncedIntoHistory(): void
    {
        $this->agent->zimamRelease('0.7.0', lastAutoPatch: ['from' => '0.7.0', 'to' => '0.7.1']);

        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();

        $upgrade = ZimamUpgrade::sole();
        $this->assertSame([ZimamUpgrade::AUTO, '0.7.0', '0.7.1'], [$upgrade->trigger, $upgrade->from_version, $upgrade->to_version]);
        $this->trackToTheEnd($upgrade->agentJob);
        $this->assertSame(ZimamUpgrade::SUCCEEDED, $upgrade->refresh()->status);
    }

    /** After a panel restore, the server can still name a patch whose job it has deleted. */
    public function testOldAutoPatchIsListedWithoutItsJob(): void
    {
        Notification::fake();
        $this->channel(['upgrade', 'job_failed']);
        $this->agent->zimamRelease('0.7.1', previous: '0.7.0', lastAutoPatch: [
            'from' => '0.7.0', 'to' => '0.7.1', 'job' => '01JZZZZZZZZZZZZZZZZZZZZZZZ',
            'status' => 'succeeded', 'started_at' => now()->subDays(20)->toIso8601ZuluString(),
        ]);

        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();

        $upgrade = ZimamUpgrade::sole();
        $this->assertSame([ZimamUpgrade::AUTO, ZimamUpgrade::SUCCEEDED, null], [$upgrade->trigger, $upgrade->status, $upgrade->agent_job_id]);
        $this->assertSame(0, AgentJob::count());
        Notification::assertNothingSent();
    }

    /** `zimam-agent upgrade` and an installer re-run submit no job the panel knows of. */
    public function testUpgradeOverSshJoinsTheHistory(): void
    {
        $this->agent->zimamRelease('1.1.1', previous: '1.1.0');

        app(SyncAutoPatch::class)->run();
        $this->travel(29)->minutes();
        app(SyncAutoPatch::class)->run();
        // Its health check may still be running.
        $this->assertSame(0, ZimamUpgrade::count());
        $this->travel(1)->minutes();
        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();

        $upgrade = ZimamUpgrade::sole();
        $this->assertSame(
            [ZimamUpgrade::OUTSIDE, '1.1.0', '1.1.1', ZimamUpgrade::SUCCEEDED, null],
            [$upgrade->trigger, $upgrade->from_version, $upgrade->to_version, $upgrade->status, $upgrade->agent_job_id],
        );
        $this->assertNotNull($upgrade->finished_at);
        Livewire::test(Updates::class)->assertSee('outside the panel');
    }

    /** The new release records itself before its health check, which can still swap back. */
    public function testUpgradeThatIsSwappedBackAddsNoRow(): void
    {
        ZimamUpgrade::create(['from_version' => '1.0.0', 'to_version' => '1.1.0', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => now()]);
        $this->agent->zimamRelease('1.1.1', previous: '1.1.0');
        app(SyncAutoPatch::class)->run();

        $this->agent->zimamRelease('1.1.0', previous: '1.0.0');
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();
        $this->assertSame(1, ZimamUpgrade::count());

        // A second try waits as long as the first.
        $this->agent->zimamRelease('1.1.1', previous: '1.1.0');
        app(SyncAutoPatch::class)->run();
        $this->assertSame(1, ZimamUpgrade::count());
    }

    /** The agent names each run over SSH itself, also one that failed and a rollback. */
    public function testRunsOverSshJoinTheHistoryOnce(): void
    {
        $this->travelTo('2026-12-30 13:00:00');
        $this->agent->zimamRelease('1.1.2', cliRuns: [
            $this->cliRun('1.1.2', '1.1.3', '12:00:05', 'upgrade step download: 404 Not Found'),
            $this->cliRun('1.1.2', '1.1.3', '12:00:40'),
            $this->cliRun('1.1.3', '1.1.2', '12:10:00'),
        ]);

        // The database and the agent speak UTC, whatever zone the panel shows.
        app(PanelSettings::class)->setDisplayTimezone('Asia/Riyadh');
        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();

        $this->assertSame([
            [ZimamUpgrade::OUTSIDE, '1.1.2', '1.1.3', ZimamUpgrade::FAILED, 'upgrade step download: 404 Not Found', '2026-12-30 12:00:05', '2026-12-30 12:01:05'],
            [ZimamUpgrade::OUTSIDE, '1.1.2', '1.1.3', ZimamUpgrade::SUCCEEDED, null, '2026-12-30 12:00:40', '2026-12-30 12:01:40'],
            [ZimamUpgrade::OUTSIDE, '1.1.3', '1.1.2', ZimamUpgrade::SUCCEEDED, null, '2026-12-30 12:10:00', '2026-12-30 12:11:00'],
        ], $this->history());
        Livewire::test(Updates::class)->assertSeeInOrder(['1.1.3 to 1.1.2', '30 Dec 15:10', '1.1.2 to 1.1.3', 'Done', '1.1.2 to 1.1.3', 'outside the panel', 'Failed', '30 Dec 15:00', 'upgrade step download: 404 Not Found']);
    }

    /** What the agent named isn't inferred again from the installed release. */
    public function testListedUpgradeOverSshIsNotInferred(): void
    {
        $this->travelTo('2026-12-30 12:00:30');
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2');
        app(SyncAutoPatch::class)->run(); // its health check runs
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2', cliRuns: [$this->cliRun('1.1.2', '1.1.3', '12:00:00')]);
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();
        $this->assertSame(1, ZimamUpgrade::count());

        // One that failed afterwards leaves the release that was listed.
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2', cliRuns: [
            $this->cliRun('1.1.2', '1.1.3', '12:00:00'),
            $this->cliRun('1.1.3', '1.1.4', '13:00:00', 'health'),
        ]);
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();
        $this->assertSame(['1.1.3', '1.1.4'], ZimamUpgrade::pluck('to_version')->all());
    }

    /** The installer names no run: a failed one over SSH meanwhile doesn't hide its upgrade. */
    public function testFailedRunOverSshDoesNotHideAnInstallerUpgrade(): void
    {
        $this->travelTo('2026-12-30 11:55:00');
        ZimamUpgrade::create(['from_version' => '1.1.1', 'to_version' => '1.1.2', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => now()->subDay()]);
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2');
        app(SyncAutoPatch::class)->run();
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2', cliRuns: [$this->cliRun('1.1.3', '1.1.4', '12:00:00', 'health')]);
        $this->travel(10)->minutes();
        app(SyncAutoPatch::class)->run();
        $this->assertSame(['1.1.2', '1.1.4'], ZimamUpgrade::pluck('to_version')->all());

        $this->travel(20)->minutes();
        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();

        $this->assertSame(['1.1.2', '1.1.4', '1.1.3'], ZimamUpgrade::pluck('to_version')->all());
    }

    /** A run over SSH waits for the panel's upgrade, and then stands before it. */
    public function testRunOverSshListedAfterANewerPanelUpgrade(): void
    {
        $this->travelTo('2026-12-30 12:05:00');
        $upgrade = ZimamUpgrade::create(['from_version' => '1.1.2', 'to_version' => '1.1.3', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::RUNNING, 'started_at' => now()]);
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2', cliRuns: [$this->cliRun('1.1.3', '1.1.2', '12:00:00')]);
        app(SyncAutoPatch::class)->run();
        $this->assertSame(1, ZimamUpgrade::count());

        $upgrade->update(['status' => ZimamUpgrade::SUCCEEDED]);
        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();

        $this->assertSame(['1.1.3', '1.1.2'], ZimamUpgrade::pluck('to_version')->all());
        Livewire::test(Updates::class)->assertSeeInOrder(['1.1.2 to 1.1.3', '1.1.3 to 1.1.2']);
    }

    /** A row from a clock that ran ahead stays the newest by time for hours. */
    public function testUpgradeIsInferredOnceAfterTheClockWasSetBack(): void
    {
        ZimamUpgrade::create(['from_version' => '1.1.1', 'to_version' => '1.1.2', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => now()->addDay()]);
        $this->agent->zimamRelease('1.1.3', previous: '1.1.2');
        for ($i = 0; $i < 5; $i++) {
            app(SyncAutoPatch::class)->run();
            $this->travel(1)->hours();
        }

        $this->assertSame(['1.1.2', '1.1.3'], ZimamUpgrade::pluck('to_version')->all());
    }

    /** @return array<string, string> a minute's run on 30 December, as zimam.updates answers it */
    private function cliRun(string $from, string $to, string $at, string $message = ''): array
    {
        return [
            'from' => $from, 'to' => $to, 'status' => $message === '' ? 'succeeded' : 'failed',
            'started_at' => "2026-12-30T{$at}Z",
            'finished_at' => CarbonImmutable::parse("2026-12-30T{$at}Z")->addMinute()->toIso8601ZuluString(),
        ] + ($message === '' ? [] : ['message' => $message]);
    }

    /** @return list<list<?string>> */
    private function history(): array
    {
        return DB::table('zimam_upgrades')->orderBy('id')
            ->get(['trigger', 'from_version', 'to_version', 'status', 'error_message', 'started_at', 'finished_at'])
            ->map(fn (object $row): array => array_values((array) $row))->all();
    }

    /**
     * @param  string  $installed  what the server answers while or after the row's job
     * @param  string|null  $previous  null after a rollback, which keeps nothing
     */
    #[TestWith(['1.1.0', '1.1.1', ZimamUpgrade::RUNNING, '1.1.1', '1.1.0'], 'an upgrade runs')]
    #[TestWith(['1.1.0', '1.1.1', ZimamUpgrade::FAILED, '1.1.0', '1.0.0'], 'an upgrade or a rollback failed')]
    #[TestWith(['1.1.0', '1.1.1', ZimamUpgrade::SUCCEEDED, '1.1.1', '1.1.0'], 'an upgrade just ended')]
    #[TestWith(['1.1.0', '1.1.1', ZimamUpgrade::SUCCEEDED, '1.1.0', null], 'a rollback')]
    public function testThePanelsOwnUpgradesAndRollbacksAddNoRow(string $from, string $to, string $status, string $installed, ?string $previous): void
    {
        ZimamUpgrade::create(['from_version' => $from, 'to_version' => $to, 'trigger' => ZimamUpgrade::PANEL, 'status' => $status, 'started_at' => now()]);
        $this->agent->zimamRelease($installed, previous: $previous);

        app(SyncAutoPatch::class)->run();
        $this->travel(1)->hours();
        app(SyncAutoPatch::class)->run();

        $this->assertSame(1, ZimamUpgrade::count());
    }

    public function testAutomaticPatchIsTold(): void
    {
        Notification::fake();
        $channel = $this->channel(['upgrade', 'job_failed']);
        $old = $this->channel(array_values(array_diff(NotificationChannel::EVENTS, ['upgrade'])));
        $this->agent->zimamRelease('0.7.1', previous: '0.7.0', lastAutoPatch: ['from' => '0.7.0', 'to' => '0.7.1']);

        app(SyncAutoPatch::class)->run();
        $this->trackToTheEnd(ZimamUpgrade::sole()->agentJob);
        app(SyncAutoPatch::class)->run();
        app(SyncAutoPatch::class)->run();

        $this->assertSame(1, ZimamUpgrade::count());
        Notification::assertSentToTimes($channel, PanelEvent::class, 1);
        Notification::assertSentTo($channel, PanelEvent::class, fn (PanelEvent $n): bool => $n->type === 'upgrade'
            && $n->title === 'Zimam was updated to 0.7.1'
            && $n->body === 'An automatic patch updated Zimam from 0.7.0 to 0.7.1.');
        Notification::assertNotSentTo($old, PanelEvent::class);

        // The history's clean-up deletes the job, while the server still names the patch.
        AgentJob::query()->delete();
        app(SyncAutoPatch::class)->run();
        $this->assertSame(1, ZimamUpgrade::count());
    }

    public function testPanelUpgradeAndFailedPatchSendNoPatchNotice(): void
    {
        Notification::fake();
        $channel = $this->channel(NotificationChannel::EVENTS);
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1']);
        Livewire::test(Updates::class)->callAction('upgrade', ['version' => '0.7.1', 'current_password' => self::PASSWORD]);
        $this->trackToTheEnd(ZimamUpgrade::sole()->agentJob);
        Notification::assertNothingSent();

        $this->agent->scriptJob('zimam.upgrade', ['failed'], errorCode: 'internal', message: 'health check failed');
        $this->agent->zimamRelease('0.7.1', lastAutoPatch: ['from' => '0.7.1', 'to' => '0.7.2']);
        app(SyncAutoPatch::class)->run();
        $this->trackToTheEnd(ZimamUpgrade::latest('id')->first()->agentJob);

        Notification::assertSentToTimes($channel, PanelEvent::class, 1);
        Notification::assertSentTo($channel, PanelEvent::class, fn (PanelEvent $n): bool => $n->type === 'job_failed');
    }

    /** @param list<string> $events */
    private function channel(array $events): NotificationChannel
    {
        return NotificationChannel::create(['type' => NotificationChannel::EMAIL, 'name' => 'Owner', 'settings' => ['to' => 'owner@example.com'], 'events' => $events, 'enabled' => true]);
    }

    public function testDashboardShowsAvailableUpdate(): void
    {
        $this->agent->zimamRelease('0.7.0', available: ['0.7.1']);
        ServerStatus::fresh();

        Livewire::test(Warnings::class)
            ->assertSee(__('zimam.dashboard.warnings.zimam_update.title', ['version' => '0.7.1']));
    }
}
