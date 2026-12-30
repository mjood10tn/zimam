<?php

namespace Tests\Feature\ServerSecurity;

use App\Agent\Commands\ChangeRevert;
use App\Agent\Commands\FirewallRules;
use App\Agent\Commands\FirewallStatus;
use App\Agent\Commands\SshSettings;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\AgentUnknownCommand;
use App\Filament\Pages\ServerSecurity;
use App\Filament\Pages\ServerSecurity\FirewallTable;
use App\Filament\Pages\ServerSecurity\SshForm;
use App\Livewire\GuardedChangeModal;
use App\Models\AgentJob;
use App\Models\FirewallRule;
use App\Models\GuardedChange;
use App\Settings\PanelSettings;
use App\Support\DisplayTime;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Deployments\DeploymentsTestCase;

/** The Server security page's firewall and SSH sections and the guarded-change modal (R06-D1..D4). */
final class FirewallAndSshTest extends DeploymentsTestCase
{
    private const APP = ['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => ['203.0.113.0/24']];

    /** A pending change as a succeeded job leaves it. */
    private function pending(string $kind = GuardedChange::FIREWALL, int $seconds = 120): GuardedChange
    {
        // The firewall change adds app; before it the server has no rule of the owner's.
        $job = $this->agent->submit($kind === GuardedChange::SSH ? new SshSettings(false, 'no', [22], 6, 120) : new FirewallRules([self::APP]));
        $result = $this->agent->follow($job->id, 0, function (): void {})->result;

        return GuardedChange::create([
            'agent_change_id' => $result['change'], 'kind' => $kind, 'deadline' => now()->addSeconds($seconds),
            'status' => GuardedChange::PENDING, 'params' => $kind === GuardedChange::SSH ? ['password_auth' => false, 'root_login' => 'no', 'ports' => [22], 'max_auth_tries' => 6, 'login_grace_seconds' => 120] : ['rules' => [self::APP]],
            'created_by' => $this->user->id,
        ]);
    }

    public function testPageSyncsRulesFromTheAgent(): void
    {
        $this->agent->firewall([self::APP], [['action' => 'allow', 'proto' => 'udp', 'port' => '51820', 'from' => 'any', 'ipv6' => false]]);

        Livewire::test(ServerSecurity::class)->assertOk();
        Livewire::test(FirewallTable::class)
            ->assertSee('app')
            ->assertSee('203.0.113.0/24')
            ->assertSee(__('zimam.server_security.firewall.locked'))
            ->assertSee('51820');

        $this->assertSame(['app', 'http', 'https', 'ssh-22'], FirewallRule::orderBy('key')->pluck('key')->all());
    }

    public function testLockedRowsNotDeletable(): void
    {
        FirewallRule::syncFrom($this->agent->call(new FirewallStatus)->data);
        $this->agent->firewall([self::APP]);
        FirewallRule::syncFrom($this->agent->call(new FirewallStatus)->data);

        $table = Livewire::test(FirewallTable::class);
        foreach (FirewallRule::where('locked', true)->get() as $locked) {
            $table->assertActionHidden(TestAction::make('delete')->table($locked))
                ->assertActionHidden(TestAction::make('edit')->table($locked));
        }
        $table->assertActionVisible(TestAction::make('delete')->table(FirewallRule::where('key', 'app')->sole()));
    }

    public function testSaveRulesStartsGuardedChange(): void
    {
        Livewire::test(FirewallTable::class)
            ->callAction('add', [
                'key' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080,
                'from' => "203.0.113.0/24\n2001:db8::7", 'current_password' => self::PASSWORD,
            ])
            ->assertHasNoFormErrors()
            ->assertNotified(__('zimam.server_security.firewall.submitted'));

        $this->assertSame([['rules' => [['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => ['203.0.113.0/24', '2001:db8::7']]]]], $this->submitted('firewall.rules'));
        $this->trackToTheEnd(AgentJob::sole());

        $change = GuardedChange::sole();
        $this->assertSame(GuardedChange::PENDING, $change->status);
        $this->assertSame(GuardedChange::FIREWALL, $change->kind);
        $this->assertTrue($change->deadline->isFuture());
        // The panel's copy waits for Keep.
        $this->assertFalse(FirewallRule::where('key', 'app')->exists());
    }

    public function testLockedNameRefused(): void
    {
        Livewire::test(FirewallTable::class)
            ->callAction('add', ['key' => 'ssh-2222', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 2222, 'current_password' => self::PASSWORD])
            ->assertHasFormErrors(['key']);
        $this->assertSame([], $this->submitted('firewall.rules'));
    }

    public function testKeepConfirms(): void
    {
        $change = $this->pending();

        Livewire::test(GuardedChangeModal::class)
            ->assertActionMounted('review')
            ->assertSee(__('zimam.server_security.change.heading.firewall'))
            ->callMountedAction()
            ->assertNotified(__('zimam.server_security.change.kept'));

        $this->assertSame(GuardedChange::CONFIRMED, $change->refresh()->status);
        $this->assertSame(['app', 'http', 'https', 'ssh-22'], FirewallRule::orderBy('key')->pluck('key')->all());
    }

    public function testKeepStoresSshSettings(): void
    {
        $this->pending(GuardedChange::SSH, 300);

        Livewire::test(GuardedChangeModal::class)
            ->assertSee(__('zimam.server_security.change.body.ssh'))
            ->callMountedAction();

        $this->assertFalse(app(PanelSettings::class)->ssh()['password_auth']);
        $this->assertSame('no', app(PanelSettings::class)->ssh()['root_login']);
    }

    /** The agent kept the change but couldn't finish it: the owner is warned, and no later look says it was reverted. */
    public function testAKeptChangeTheAgentCouldNotFinishWarns(): void
    {
        $change = $this->pending(GuardedChange::SSH, 300);
        $message = 'The change is kept, but the firewall rules of the ports SSH left could not be removed.';
        $this->agent->respond('change.confirm', new AgentConflict($message), new AgentNotFound('This change was already reverted or kept.'));
        $this->agent->respond('change.revert', new AgentNotFound('This change was already reverted or kept.'));

        $modal = Livewire::test(GuardedChangeModal::class)
            ->callMountedAction()
            ->assertNotified(Notification::make()->title($message)->warning()->persistent())
            ->assertActionNotMounted('review')
            ->assertDispatched('guarded-change-ended', kind: GuardedChange::SSH);

        $this->assertSame(GuardedChange::CONFIRMED, $change->refresh()->status);
        $this->assertFalse(app(PanelSettings::class)->ssh()['password_auth']);

        $this->travel(301)->seconds();
        $modal->call('settle')->assertNotNotified();
        Livewire::test(GuardedChangeModal::class)->assertActionNotMounted('review')->assertNotNotified();
        $this->assertSame(GuardedChange::CONFIRMED, $change->refresh()->status);
    }

    /** Only Keep's conflict means the change is kept. */
    public function testAConflictOnRevertNowKeepsTheModalOpen(): void
    {
        $change = $this->pending();
        $this->agent->respond('change.revert', new AgentConflict('Fix the firewall first.'));

        Livewire::test(GuardedChangeModal::class)
            ->callMountedAction(['revert' => true])
            ->assertNotified('Fix the firewall first.')
            ->assertActionMounted('review');

        $this->assertSame(GuardedChange::PENDING, $change->refresh()->status);
    }

    public function testRevertNowReverts(): void
    {
        $change = $this->pending();

        Livewire::test(GuardedChangeModal::class)
            ->assertActionMounted('review')
            ->callMountedAction(['revert' => true])
            ->assertNotified(__('zimam.server_security.change.reverted'));

        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
        $this->assertSame(['change.revert'], array_values(array_map(fn (array $c): string => $c['command'], array_filter($this->agent->calls(), fn (array $c): bool => str_starts_with($c['command'], 'change.')))));
        $this->assertSame([], $this->agent->call(new FirewallStatus)->data['rules']);
    }

    public function testModalSurvivesReload(): void
    {
        $this->pending();

        Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');
        // A fresh page load mounts it again.
        Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');
    }

    public function testExpiredChangeShownReverted(): void
    {
        $change = $this->pending();
        $change->update(['deadline' => now()->subMinute()]);

        Livewire::test(GuardedChangeModal::class)
            ->assertActionNotMounted('review')
            ->assertNotified(__('zimam.server_security.change.expired', ['kind' => __('zimam.server_security.change.kinds.firewall'), 'time' => DisplayTime::format($change->created_at, 'H:i')]));

        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
    }

    public function testKeepAfterTheAgentRevertedSaysSo(): void
    {
        $change = $this->pending();
        $this->agent->call(new ChangeRevert($change->agent_change_id));

        Livewire::test(GuardedChangeModal::class)
            ->callMountedAction()
            ->assertNotified(__('zimam.server_security.change.gone'));

        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
    }

    public function testSaveDisabledWhileAChangeIsPending(): void
    {
        $this->pending();

        Livewire::test(FirewallTable::class)->assertActionDisabled('add');
        Livewire::test(SshForm::class)->assertActionDisabled('save');
    }

    public function testSshFormNeverOffersRootLoginYes(): void
    {
        $form = Livewire::test(SshForm::class);
        $options = array_keys($form->instance()->rootLoginOptions());

        $this->assertSame(['no', 'prohibit-password'], $options);
        $this->assertNotContains('yes', $options);
        $form->fillForm(['root_login' => 'yes'])->callAction('save', ['current_password' => self::PASSWORD])->assertHasErrors(['data.root_login']);
        $this->assertSame([], $this->submitted('ssh.settings'));
    }

    public function testSshSaveSubmits(): void
    {
        Livewire::test(SshForm::class)
            ->fillForm(['password_auth' => false, 'root_login' => 'no', 'ports' => '22', 'max_auth_tries' => 3, 'login_grace_seconds' => 30])
            ->callAction('save', ['current_password' => self::PASSWORD])
            ->assertNotified(__('zimam.server_security.ssh.submitted'));

        $this->assertSame([['password_auth' => false, 'root_login' => 'no', 'ports' => [22], 'max_auth_tries' => 3, 'login_grace_seconds' => 30]], $this->submitted('ssh.settings'));
    }

    public function testSshPortChangeWarns(): void
    {
        Livewire::test(SshForm::class)
            ->fillForm(['ports' => '22, 2222'])
            ->mountAction('save')
            ->assertMountedActionModalSee(__('zimam.server_security.ssh.save.ports'));

        Livewire::test(SshForm::class)
            ->mountAction('save')
            ->assertMountedActionModalDontSee(__('zimam.server_security.ssh.save.ports'));
    }

    /** Saving the untouched form must not move SSH to the panel's own idea of it. */
    public function testFormStartsFromTheServer(): void
    {
        $this->agent->ssh(['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 4, 'login_grace_seconds' => 60]);

        Livewire::test(SshForm::class)
            ->assertSchemaStateSet(['password_auth' => false, 'root_login' => 'no', 'ports' => '2222', 'max_auth_tries' => 4, 'login_grace_seconds' => 60])
            ->assertDontSee(__('zimam.server_security.ssh.unknown'))
            ->callAction('save', ['current_password' => self::PASSWORD])
            ->assertNotified(__('zimam.server_security.ssh.submitted'));

        $this->assertSame([['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 4, 'login_grace_seconds' => 60]], $this->submitted('ssh.settings'));
    }

    public function testNamesTheFilesWithSettingsItCannotShow(): void
    {
        $this->agent->ssh([
            'match_files' => ['/etc/ssh/sshd_config', '/etc/ssh/sshd_config.d/20-bob.conf'],
            'socket_files' => ['/etc/systemd/system/ssh.socket.d/port.conf'],
        ]);

        Livewire::test(SshForm::class)->assertSee("These files hold SSH settings that this form doesn't show. Check them before you save: /etc/ssh/sshd_config, /etc/ssh/sshd_config.d/20-bob.conf, /etc/systemd/system/ssh.socket.d/port.conf.");
    }

    /** An agent older than the panel sends no file lists. */
    public function testWorksWithAnAgentThatNamesNoFiles(): void
    {
        $status = ['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 4, 'login_grace_seconds' => 60];
        $this->agent->respond('ssh.status', $status);

        Livewire::test(SshForm::class)
            ->assertSchemaStateSet(['ports' => '2222'])
            ->assertDontSee(__('zimam.server_security.ssh.unknown'))
            ->assertDontSee('These files hold SSH settings')
            ->callAction('save', ['current_password' => self::PASSWORD])
            ->assertNotified(__('zimam.server_security.ssh.submitted'));

        $this->assertSame([$status], $this->submitted('ssh.settings'));
    }

    /** The port warning compares with sshd's ports, not with the panel's stored ones. */
    public function testPortWarningComparesWithTheServer(): void
    {
        $this->agent->ssh(['ports' => [2222]]);

        Livewire::test(SshForm::class)
            ->fillForm(['ports' => '22'])
            ->mountAction('save')
            ->assertMountedActionModalSee(__('zimam.server_security.ssh.save.ports'));
    }

    public function testRootLoginYesMustBeChosen(): void
    {
        $this->agent->ssh(['root_login' => 'yes']);

        $form = Livewire::test(SshForm::class)
            ->assertSchemaStateSet(['root_login' => null])
            ->assertSee(__('zimam.server_security.ssh.fields.root_login_unsupported', ['value' => 'yes']))
            // An empty option of its own, or the browser would show the first real one as chosen.
            ->assertFormFieldExists('root_login', fn (Select $field): bool => $field->canSelectPlaceholder())
            // Refused before the password dialog opens, which would cover the message.
            ->mountAction('save')
            ->assertActionNotMounted('save')
            ->assertHasErrors(['data.root_login' => 'required']);
        $this->assertSame([], $this->submitted('ssh.settings'));

        $form->fillForm(['root_login' => 'prohibit-password'])
            ->callAction('save', ['current_password' => self::PASSWORD])
            ->assertNotified(__('zimam.server_security.ssh.submitted'));
        $this->assertSame('prohibit-password', $this->submitted('ssh.settings')[0]['root_login']);
    }

    /** Values sshd uses but ssh.settings refuses are shown as they are, and stop the save. */
    public function testValuesTheFormCannotSaveAreShownAndRefused(): void
    {
        $this->agent->ssh(['ports' => [22, 2201, 2202, 2203, 2204], 'max_auth_tries' => 20, 'login_grace_seconds' => 0]);

        Livewire::test(SshForm::class)
            ->assertSchemaStateSet(['ports' => '22, 2201, 2202, 2203, 2204', 'max_auth_tries' => 20, 'login_grace_seconds' => 0])
            ->mountAction('save')
            ->assertHasErrors(['data.ports', 'data.max_auth_tries', 'data.login_grace_seconds']);
        $this->assertSame([], $this->submitted('ssh.settings'));
    }

    /** @return array<string, array{AgentException}> */
    public static function unreadable(): array
    {
        return [
            'agent down' => [new AgentUnavailable('connect: no such file')],
            // A v0.8.0 agent, during an upgrade.
            'unknown command' => [new AgentUnknownCommand('Unknown command "ssh.status"')],
        ];
    }

    #[DataProvider('unreadable')]
    public function testFallsBackWithAWarning(AgentException $e): void
    {
        $this->agent->respond('ssh.status', $e);
        app(PanelSettings::class)->setSsh(['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 3, 'login_grace_seconds' => 30]);

        $this->assertSame("Couldn't read the server's SSH settings. Check every field before saving.", __('zimam.server_security.ssh.unknown'));
        Livewire::test(SshForm::class)
            ->assertSchemaStateSet(['password_auth' => false, 'root_login' => 'no', 'ports' => '2222', 'max_auth_tries' => 3, 'login_grace_seconds' => 30])
            ->assertSee(__('zimam.server_security.ssh.unknown'))
            ->mountAction('save')
            ->assertMountedActionModalSee(__('zimam.server_security.ssh.unknown'));
    }

    /** The port list is a set: the order it's typed in moves nothing. */
    public function testReorderedPortsAreNoChange(): void
    {
        $this->agent->ssh(['ports' => [22, 2222]]);

        Livewire::test(SshForm::class)
            ->fillForm(['ports' => '2222, 22'])
            ->mountAction('save')
            ->assertMountedActionModalDontSee(__('zimam.server_security.ssh.save.ports'));
    }

    /** An SSH change from port 2200 to 22, waiting for Keep. */
    private function pendingSshPort(): GuardedChange
    {
        $this->agent->ssh(['ports' => [2200]]);

        return $this->pending(GuardedChange::SSH, 300);
    }

    /** Hands the form the modal's event, as the browser does. */
    private function deliver(Testable $modal, Testable $form): Testable
    {
        $modal->assertDispatched('guarded-change-ended', kind: GuardedChange::SSH);

        return $form->dispatch('guarded-change-ended', kind: GuardedChange::SSH);
    }

    /** Unkept values may be taken back, so the form doesn't show them as the server's. */
    public function testUnkeptSettingsAreNotShownAsTheServers(): void
    {
        $this->pendingSshPort();

        Livewire::test(SshForm::class)
            ->assertSet('status', null)
            ->assertSee(__('zimam.server_security.ssh.unknown'));
    }

    /** The panel sees the deadline pass before the agent's timer has put sshd back. */
    public function testFormWaitsForTheRevertOfAnExpiredChange(): void
    {
        $change = $this->pendingSshPort();
        $form = Livewire::test(SshForm::class);
        $modal = Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');

        $this->travel(301)->seconds();
        $modal->call('settle')->assertActionNotMounted('review');

        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
        $this->deliver($modal, $form)->assertSchemaStateSet(['ports' => '2200'])->assertDontSee(__('zimam.server_security.ssh.unknown'));
    }

    /** Keep pressed at the last moment: the agent refuses it while the change is still in force. */
    public function testFormWaitsForTheRevertAfterALateKeep(): void
    {
        $change = $this->pendingSshPort();
        $form = Livewire::test(SshForm::class);
        $modal = Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');
        $this->agent->respond('change.confirm', new AgentNotFound('This change was already reverted or kept.'));

        $modal->callMountedAction()->assertNotified(__('zimam.server_security.change.gone'));

        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
        $this->deliver($modal, $form)->assertSchemaStateSet(['ports' => '2200']);
    }

    /** The revert can't be confirmed: the settings are unknown, not the unkept ones. */
    public function testFormWarnsWhenTheRevertFails(): void
    {
        $this->pendingSshPort();
        $form = Livewire::test(SshForm::class);
        $modal = Livewire::test(GuardedChangeModal::class);
        $this->agent->respond('change.revert', new AgentException('The command did not finish in 30s'));

        $this->travel(301)->seconds();
        $modal->call('settle');

        $this->deliver($modal, $form)->assertSet('status', null)->assertSee(__('zimam.server_security.ssh.unknown'));
    }

    /** Kept in another tab while this one waited for the agent: it stays kept. */
    public function testAChangeKeptElsewhereIsNotMarkedReverted(): void
    {
        $change = $this->pendingSshPort();
        $modal = Livewire::test(GuardedChangeModal::class);
        $this->agent->respond('change.revert', function () use ($change): AgentNotFound {
            GuardedChange::whereKey($change->id)->update(['status' => GuardedChange::CONFIRMED]);

            return new AgentNotFound('This change was already reverted or kept.');
        });

        $this->travel(301)->seconds();
        $modal->call('settle')->assertDispatched('guarded-change-ended', kind: GuardedChange::SSH);

        $this->assertSame(GuardedChange::CONFIRMED, $change->refresh()->status);
    }

    /** Reverted in another tab: this tab's modal closes and its form follows. */
    public function testFormFollowsAChangeEndedInAnotherTab(): void
    {
        $change = $this->pendingSshPort();
        $form = Livewire::test(SshForm::class);
        $modal = Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');

        $this->agent->call(new ChangeRevert($change->agent_change_id));
        $change->update(['status' => GuardedChange::REVERTED]);
        $modal->call('settle')->assertActionNotMounted('review');

        $this->deliver($modal, $form)->assertSchemaStateSet(['ports' => '2200']);
    }

    /** The other tab also started a firewall change before this one polled: the modal stays open, the form still follows. */
    public function testFormFollowsAChangeReplacedInAnotherTab(): void
    {
        $change = $this->pendingSshPort();
        $form = Livewire::test(SshForm::class);
        $modal = Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');

        $this->agent->call(new ChangeRevert($change->agent_change_id));
        $change->update(['status' => GuardedChange::REVERTED]);
        $this->pending();
        $modal->call('settle')->assertActionMounted('review');

        $this->deliver($modal, $form)->assertSchemaStateSet(['ports' => '2200']);
        // Once only: a second event would discard what the owner types next.
        $modal->call('settle')->assertNotDispatched('guarded-change-ended');
    }

    /** Keep and Revert now answer for the change this tab shows, never for a newer one the owner hasn't seen here. */
    #[DataProvider('answers')]
    public function testAnAnswerIsForTheShownChangeOnly(array $arguments): void
    {
        $change = $this->pendingSshPort();
        $modal = Livewire::test(GuardedChangeModal::class)->assertActionMounted('review');

        $this->agent->call(new ChangeRevert($change->agent_change_id));
        $change->update(['status' => GuardedChange::REVERTED]);
        $newer = $this->pending();
        $modal->callMountedAction($arguments)->assertNotified(__('zimam.server_security.change.gone'));

        $this->assertSame(GuardedChange::PENDING, $newer->refresh()->status);
        $this->assertSame(GuardedChange::REVERTED, $change->refresh()->status);
    }

    /** @return array<string, array{array<string, bool>}> */
    public static function answers(): array
    {
        return ['Keep' => [[]], 'Revert now' => [['revert' => true]]];
    }

    /** Keeping a firewall rule leaves what the owner is typing in the SSH form. */
    public function testFirewallChangeKeepsUnsavedSshEdits(): void
    {
        $this->pending();
        $form = Livewire::test(SshForm::class)->fillForm(['ports' => '2222']);

        Livewire::test(GuardedChangeModal::class)->callMountedAction()->assertDispatched('guarded-change-ended', kind: GuardedChange::FIREWALL);

        $form->dispatch('guarded-change-ended', kind: GuardedChange::FIREWALL)->assertSchemaStateSet(['ports' => '2222']);
    }
}
