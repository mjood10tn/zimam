<?php

namespace Tests\Feature\Backups;

use App\Agent\Exceptions\AgentBusy;
use App\Filament\Pages\Backups;
use App\Filament\Pages\Backups\DestinationsTable;
use App\Filament\Pages\Backups\PlansTable;
use App\Filament\Pages\Backups\RunsTable;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use Illuminate\Support\Facades\Crypt;
use Livewire\Livewire;

/** Backup destinations: add with the keys shown once (R05-D3), edit, test, show the keys again, delete. */
final class DestinationsTest extends BackupsTestCase
{
    private const ACCESS_KEY = 'AKIAEXAMPLEKEY01';

    private const SECRET_KEY = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLE';

    /**
     * The keys the open add dialog holds, sealed with the app key in the
     * component's state; only tests open the seal.
     *
     * @return array{password: string, salt: string}
     */
    private function keysOf(mixed $component): array
    {
        return json_decode(Crypt::decryptString($component->get('sealedKeys')), true);
    }

    /** @return array<string, mixed> the add form for an S3 destination */
    private function s3Form(string $check): array
    {
        return [
            'key' => 'offsite',
            'type' => BackupDestination::S3,
            'endpoint' => self::S3['endpoint'],
            'region' => self::S3['region'],
            'bucket' => self::S3['bucket'],
            'prefix' => self::S3['prefix'],
            'access_key_id' => self::ACCESS_KEY,
            'secret_access_key' => self::SECRET_KEY,
            'check' => $check,
            'current_password' => self::PASSWORD,
        ];
    }

    public function testPageShowsTheSections(): void
    {
        Livewire::test(Backups::class)
            ->assertSeeLivewire(DestinationsTable::class)
            ->assertSeeLivewire(PlansTable::class)
            ->assertSeeLivewire(RunsTable::class);
        Livewire::test(DestinationsTable::class)->assertSee(__('zimam.backups.destinations.heading'));
    }

    public function testAddDestinationShowsKeysOnceAndStoresNone(): void
    {
        $component = Livewire::test(DestinationsTable::class)->mountAction('add');
        $keys = $this->keysOf($component);
        $this->assertMatchesRegularExpression(BackupDestination::SECRET_PATTERN, $keys['password']);
        $this->assertMatchesRegularExpression(BackupDestination::SECRET_PATTERN, $keys['salt']);
        $this->assertNotSame($keys['password'], $keys['salt']);
        // The state holds them sealed only.
        $this->assertStringNotContainsString($keys['password'], json_encode($component->instance()->all()));
        $modal = $component->getMountedActionModalHtml();
        $this->assertStringContainsString($keys['password'], $modal);
        $this->assertStringContainsString($keys['salt'], $modal);
        $component->fillForm($this->s3Form(substr($keys['password'], -BackupDestination::CHECK_LENGTH)))
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified(__('zimam.backups.destinations.add.submitted', ['key' => 'offsite']))
            ->assertDontSee($keys['password'])
            ->assertSet('sealedKeys', null);

        $this->assertSame([[
            'id' => 'offsite',
            'type' => 's3',
            's3' => self::S3 + ['access_key_id' => self::ACCESS_KEY, 'secret_access_key' => self::SECRET_KEY],
            'encryption_password' => $keys['password'],
            'encryption_salt' => $keys['salt'],
        ]], $this->submitted('backup.destination'));
        $destination = BackupDestination::sole();
        $this->assertSame(BackupDestination::SAVING, $destination->status);
        $this->assertSame(self::S3, $destination->settings);
        $this->assertNoTableHolds($keys['password'], $keys['salt'], self::ACCESS_KEY, self::SECRET_KEY);

        $this->trackToTheEnd(AgentJob::sole());
        $this->assertSame(BackupDestination::ACTIVE, $destination->refresh()->status);
        $this->assertNoTableHolds($keys['password'], $keys['salt'], self::ACCESS_KEY, self::SECRET_KEY);
    }

    /** A files backup holds a site's .env, so a new destination (S3 or SFTP) is added only with the password. */
    public function testAddDestinationNeedsThePassword(): void
    {
        $component = Livewire::test(DestinationsTable::class)->mountAction('add');
        $keys = $this->keysOf($component);
        $check = substr($keys['password'], -BackupDestination::CHECK_LENGTH);
        $sftp = ['key' => 'box', 'type' => BackupDestination::SFTP, 'host' => 'backup.example.com', 'port' => 23, 'user' => 'u123', 'path' => 'zimam', 'check' => $check];

        foreach (['not the password', ''] as $wrong) {
            foreach ([$this->s3Form($check), $sftp] as $form) {
                $component->fillForm([...$form, 'current_password' => $wrong])->callMountedAction()->assertHasFormErrors(['current_password']);
            }
        }
        $this->assertSame([], $this->submitted('backup.destination'));
        $this->assertSame(0, BackupDestination::count());
        $this->assertSame(0, AgentJob::count());

        $component->fillForm($sftp + ['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(1, BackupDestination::count());
        $this->assertNoTableHolds(self::PASSWORD);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode([$this->submitted('backup.destination'), AgentJob::sole()->getAttributes()]));
    }

    public function testAddDestinationNeedsKeySaveCheck(): void
    {
        $component = Livewire::test(DestinationsTable::class)->mountAction('add');
        $keys = $this->keysOf($component);
        $component->fillForm($this->s3Form('xxxxxx'))
            ->callMountedAction()
            ->assertHasFormErrors(['check']);

        $this->assertSame([], $this->submitted('backup.destination'));
        $this->assertSame(0, BackupDestination::count());
        // The dialog stays open with the same keys.
        $this->assertSame($keys, $this->keysOf($component));
    }

    public function testAddDestinationRefusesAPlainHttpEndpointAndADottedPrefix(): void
    {
        $component = Livewire::test(DestinationsTable::class)->mountAction('add');
        $keys = $this->keysOf($component);
        $form = ['endpoint' => 'http://s3.example.com', 'prefix' => 'a/../b'] + $this->s3Form(substr($keys['password'], -6));
        $component->fillForm($form)->callMountedAction()->assertHasFormErrors(['endpoint', 'prefix']);

        $this->assertSame([], $this->submitted('backup.destination'));
    }

    public function testNewSftpDestinationShowsItsPublicKey(): void
    {
        $component = Livewire::test(DestinationsTable::class)->mountAction('add');
        $keys = $this->keysOf($component);
        $component->fillForm([
            'key' => 'box', 'type' => BackupDestination::SFTP, 'host' => 'backup.example.com', 'port' => 23, 'user' => 'u123', 'path' => 'zimam',
            'check' => substr($keys['password'], -6), 'current_password' => self::PASSWORD,
        ])->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(['host' => 'backup.example.com', 'port' => 23, 'user' => 'u123', 'path' => 'zimam'], $this->submitted('backup.destination')[0]['sftp']);
        $this->trackToTheEnd(AgentJob::sole());
        $destination = BackupDestination::sole();
        $this->assertStringStartsWith('ssh-ed25519 ', $destination->public_key);
        Livewire::test(DestinationsTable::class)->assertSee($destination->public_key);
    }

    public function testTestDestinationShowsFingerprint(): void
    {
        $destination = $this->destination('box', BackupDestination::SFTP);

        Livewire::test(DestinationsTable::class)
            ->callTableAction('test', $destination)
            ->assertNotified(__('zimam.backups.destinations.test.submitted', ['key' => 'box']));

        $this->assertSame([['id' => 'box']], $this->submitted('backup.destination.test'));
        $this->trackToTheEnd(AgentJob::sole());
        $destination->refresh();
        $this->assertMatchesRegularExpression(BackupDestination::FINGERPRINT_PATTERN, $destination->host_key_fingerprint);
        $this->assertNotNull($destination->last_tested_at);
        Livewire::test(DestinationsTable::class)->assertSee($destination->host_key_fingerprint);
    }

    public function testFailedTestKeepsTheReason(): void
    {
        $destination = $this->destination();
        $this->agent->scriptJob('backup.destination.test', ['running', 'failed'], errorCode: 'job_failed', message: 'rclone: 403 Forbidden');

        Livewire::test(DestinationsTable::class)->callTableAction('test', $destination);
        $this->trackToTheEnd(AgentJob::sole());

        $this->assertSame('rclone: 403 Forbidden', $destination->refresh()->last_error);
        $this->assertNull($destination->last_tested_at);
        Livewire::test(DestinationsTable::class)->assertSee('rclone: 403 Forbidden');
    }

    public function testShowKeysAgainNeedsPasswordAndStoresNone(): void
    {
        $destination = $this->destination();
        $password = str_repeat('p', 43);

        Livewire::test(DestinationsTable::class)
            ->callTableAction('keys', $destination, ['current_password' => 'not the password'])
            ->assertHasTableActionErrors(['current_password']);
        $this->assertSame([], $this->submitted('backup.destination.keys'));

        $component = Livewire::test(DestinationsTable::class)
            ->callTableAction('keys', $destination, ['current_password' => self::PASSWORD])
            ->assertSee($password)
            ->assertSee(str_repeat('s', 43));
        $this->assertStringNotContainsString($password, json_encode($component->instance()->all()));
        $component->call('closeKeys')->assertDontSee($password);

        $this->assertSame([['id' => 'offsite']], $this->submitted('backup.destination.keys'));
        // The read is in agent_actions, as the agent audits it, without the keys.
        $this->assertDatabaseHas('agent_actions', ['command' => 'backup.destination.keys', 'outcome' => 'ok']);
        $this->assertNoTableHolds($password, str_repeat('s', 43));
    }

    private const FINGERPRINT = 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const NEW_FINGERPRINT = 'SHA256:BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    /** What the edit form needs typed for an S3 destination. */
    private const S3_EDIT = ['access_key_id' => self::ACCESS_KEY, 'secret_access_key' => self::SECRET_KEY, 'current_password' => self::PASSWORD];

    public function testEditFillsTheFormWithoutSecretsAndFixesNameAndType(): void
    {
        $destination = $this->destination();

        $component = Livewire::test(DestinationsTable::class)->mountTableAction('edit', $destination)
            ->assertSchemaStateSet(self::S3)
            ->assertFormFieldDoesNotExist('key')
            ->assertFormFieldDoesNotExist('type')
            ->assertFormFieldDoesNotExist('check')
            ->assertSet('sealedKeys', null);
        $state = $component->get('mountedActions.0.data');
        $this->assertEmpty($state['access_key_id']);
        $this->assertEmpty($state['secret_access_key']);
        // The warning that old backups stay behind shows in the browser, when the place changes.
        $this->assertStringContainsString('fi-sc-visibility-fieldset', $component->getMountedActionModalHtml());
        $this->assertStringContainsString(e(__('zimam.backups.destinations.edit.moved')), $component->getMountedActionModalHtml());
    }

    public function testEditS3SendsNoEncryptionKeysAndChangesTheRowOnSuccess(): void
    {
        $destination = $this->destination();
        $destination->update(['last_tested_at' => now(), 'last_error' => 'rclone: 403 Forbidden']);

        $component = Livewire::test(DestinationsTable::class)
            ->callTableAction('edit', $destination, ['bucket' => 'new-bucket', 'prefix' => ''] + self::S3_EDIT)
            ->assertHasNoFormErrors()
            ->assertNotified(__('zimam.backups.destinations.edit.submitted', ['key' => 'offsite']))
            ->assertSet('sealedKeys', null)
            ->assertSet('revealKey', null);
        $new = ['endpoint' => self::S3['endpoint'], 'region' => self::S3['region'], 'bucket' => 'new-bucket'];
        $this->assertSame([[
            'id' => 'offsite',
            'type' => 's3',
            's3' => $new + ['access_key_id' => self::ACCESS_KEY, 'secret_access_key' => self::SECRET_KEY],
        ]], $this->submitted('backup.destination'));
        $this->assertStringNotContainsString(self::SECRET_KEY, json_encode($component->instance()->all()).$component->html());

        // Until the job succeeds the row keeps its old settings and stays usable.
        $this->assertSame(BackupDestination::ACTIVE, $destination->refresh()->status);
        $this->assertSame(self::S3, $destination->settings);
        $this->assertNoTableHolds(self::ACCESS_KEY, self::SECRET_KEY, self::PASSWORD);

        $this->trackToTheEnd(AgentJob::sole());
        $destination->refresh();
        $this->assertSame(BackupDestination::ACTIVE, $destination->status);
        $this->assertSame($new, $destination->settings);
        $this->assertNull($destination->last_error);
        $this->assertNull($destination->last_tested_at);
        $this->assertNoTableHolds(self::ACCESS_KEY, self::SECRET_KEY);
        // The keys are the old ones, and nothing shows them.
        Livewire::test(DestinationsTable::class)->assertDontSee(str_repeat('p', 43))->assertDontSee(str_repeat('s', 43));
    }

    public function testEditS3NeedsBothCredentialsAndThePassword(): void
    {
        $destination = $this->destination();

        foreach (['access_key_id', 'secret_access_key', 'current_password'] as $field) {
            Livewire::test(DestinationsTable::class)
                ->callTableAction('edit', $destination, [$field => ''] + self::S3_EDIT)
                ->assertHasFormErrors([$field => 'required']);
        }
        Livewire::test(DestinationsTable::class)
            ->callTableAction('edit', $destination, ['current_password' => 'not the password'] + self::S3_EDIT)
            ->assertHasFormErrors(['current_password']);

        $this->assertSame([], $this->submitted('backup.destination'));
        $this->assertSame(0, AgentJob::count());
    }

    public function testFailedEditKeepsTheOldSettingsAndTheReason(): void
    {
        $destination = $this->destination();
        $this->agent->scriptJob('backup.destination', ['running', 'failed'], errorCode: 'job_failed', message: 'rclone refused the config');

        Livewire::test(DestinationsTable::class)->callTableAction('edit', $destination, ['bucket' => 'new-bucket'] + self::S3_EDIT);
        $this->trackToTheEnd(AgentJob::sole());

        $destination->refresh();
        $this->assertSame(BackupDestination::ACTIVE, $destination->status);
        $this->assertSame(self::S3, $destination->settings);
        $this->assertSame('rclone refused the config', $destination->last_error);
        Livewire::test(DestinationsTable::class)->assertTableActionEnabled('edit', $destination);
    }

    /** The job's answer never comes: the row stays usable and says the result is unknown. */
    public function testEditWhoseResultIsUnknownKeepsTheRowUsable(): void
    {
        $destination = $this->destination();
        Livewire::test(DestinationsTable::class)->callTableAction('edit', $destination, ['bucket' => 'new-bucket'] + self::S3_EDIT);

        (new TrackAgentJob(AgentJob::sole()))->failed(null);

        $destination->refresh();
        $this->assertSame([BackupDestination::ACTIVE, self::S3], [$destination->status, $destination->settings]);
        $this->assertSame(__('zimam.jobs.untracked'), $destination->last_error);
    }

    /** A busy agent refuses the edit: its credentials must not wait in the queue. */
    public function testEditIsNeverQueued(): void
    {
        $destination = $this->destination();
        $this->agent->respond('backup.destination', new AgentBusy('server already has a job running'));

        Livewire::test(DestinationsTable::class)
            ->callTableAction('edit', $destination, self::S3_EDIT)
            ->assertNotified(__('zimam.backups.busy'));

        $this->assertSame(0, AgentJob::count());
        $this->assertModelExists($destination);
        $this->assertSame(BackupDestination::ACTIVE, $destination->refresh()->status);
    }

    public function testEditIsBlockedWhileAnotherChangeRunsOrTheDestinationWasNeverSaved(): void
    {
        $destination = $this->destination();
        Livewire::test(DestinationsTable::class)->callTableAction('edit', $destination, self::S3_EDIT);
        Livewire::test(DestinationsTable::class)->assertTableActionDisabled('edit', $destination);

        $failed = $this->destination('broken');
        $failed->update(['status' => BackupDestination::FAILED]);
        Livewire::test(DestinationsTable::class)->assertTableActionDisabled('edit', $failed);
    }

    /** A run reads the settings at every step, so an edit would split one backup over two places. */
    public function testEditIsRefusedWhileABackupRuns(): void
    {
        $destination = $this->destination();
        $plan = $this->plan($destination);
        $component = Livewire::test(DestinationsTable::class)->mountTableAction('edit', $destination)->fillForm(self::S3_EDIT);

        // The timer starts a run after the dialog opened, and the panel hasn't synced it yet.
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => now('UTC')->format(BackupRun::ID_FORMAT), 'status' => 'running']);
        $component->callMountedAction()->assertNotified(__('zimam.backups.destinations.edit.running'));
        $this->assertSame([], $this->submitted('backup.destination'));
        Livewire::test(DestinationsTable::class)->assertTableActionDisabled('edit', $destination);

        // A record a dead run left behind doesn't block for ever.
        $plan->runs()->sole()->update(['started_at' => now()->subHours(BackupRun::MAX_HOURS)->subMinute()]);
        Livewire::test(DestinationsTable::class)->assertTableActionEnabled('edit', $destination);
    }

    public function testEditSftpPinsANewFingerprintAndKeepsTheSshKey(): void
    {
        $destination = $this->destination('box', BackupDestination::SFTP);
        $destination->update(['host_key_fingerprint' => self::FINGERPRINT, 'public_key' => 'ssh-ed25519 AAAA zimam-backup-box', 'last_tested_at' => now()]);

        Livewire::test(DestinationsTable::class)
            ->callTableAction('edit', $destination, ['host_key_fingerprint' => self::NEW_FINGERPRINT, 'current_password' => self::PASSWORD])
            ->assertHasNoFormErrors();
        $this->assertSame([[
            'id' => 'box',
            'type' => 'sftp',
            'sftp' => ['host' => 'backup.example.com', 'port' => 22, 'user' => 'zimam', 'host_key_fingerprint' => self::NEW_FINGERPRINT],
        ]], $this->submitted('backup.destination'));
        $this->assertSame(self::FINGERPRINT, $destination->refresh()->host_key_fingerprint);

        $this->trackToTheEnd(AgentJob::sole());
        $destination->refresh();
        $this->assertSame(self::NEW_FINGERPRINT, $destination->host_key_fingerprint);
        $this->assertSame(['host' => 'backup.example.com', 'port' => 22, 'user' => 'zimam'], $destination->settings);
        $this->assertSame('ssh-ed25519 AAAA zimam-backup-box', $destination->public_key);
        $this->assertNull($destination->last_tested_at);
    }

    /** An emptied fingerprint never drops the host key that is trusted now; only a new server starts without one. */
    public function testEditSftpWithAnEmptyFingerprintKeepsTheKnownOneForTheSameServer(): void
    {
        $destination = $this->destination('box', BackupDestination::SFTP);
        $destination->update(['host_key_fingerprint' => self::FINGERPRINT]);
        $edit = fn (array $data) => Livewire::test(DestinationsTable::class)
            ->callTableAction('edit', $destination->refresh(), $data + ['host_key_fingerprint' => '', 'current_password' => self::PASSWORD])
            ->assertHasNoFormErrors();

        $edit(['user' => 'other']);
        $this->assertSame(self::FINGERPRINT, $this->submitted('backup.destination')[0]['sftp']['host_key_fingerprint']);
        $this->trackToTheEnd(AgentJob::sole());
        $this->assertSame(self::FINGERPRINT, $destination->refresh()->host_key_fingerprint);

        $edit(['host' => 'new.example.com']);
        $this->assertArrayNotHasKey('host_key_fingerprint', $this->submitted('backup.destination')[1]['sftp']);
        $this->trackToTheEnd(AgentJob::latest('id')->first());
        $this->assertNull($destination->refresh()->host_key_fingerprint);
        $this->assertSame('new.example.com', $destination->settings['host']);
    }

    public function testDeleteIsBlockedWhileAPlanUsesIt(): void
    {
        $destination = $this->destination();
        $this->plan($destination);

        Livewire::test(DestinationsTable::class)->assertTableActionDisabled('delete', $destination);
    }

    public function testDeleteNeedsPasswordAndRemovesTheRow(): void
    {
        $destination = $this->destination();

        Livewire::test(DestinationsTable::class)
            ->callTableAction('delete', $destination, ['current_password' => self::PASSWORD])
            ->assertHasNoTableActionErrors();
        $this->assertSame(BackupDestination::DELETING, $destination->refresh()->status);

        $this->trackToTheEnd(AgentJob::sole());
        $this->assertModelMissing($destination);
    }
}
