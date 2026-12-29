<?php

namespace Tests\Contract;

use App\Agent\AgentClient;
use App\Agent\AgentJobStatus;
use App\Agent\Commands\AgentVersion;
use App\Agent\Commands\BackupPlans;
use App\Agent\Commands\E2eSleep;
use App\Agent\Commands\JobCancel;
use App\Agent\Commands\SiteCron;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Commands\SiteDomains;
use App\Agent\Commands\SiteEnvWrite;
use App\Agent\Commands\SiteList;
use App\Agent\Commands\SiteProvision;
use App\Agent\Commands\SiteRepo;
use App\Agent\Commands\SiteRollback;
use App\Agent\Commands\SiteWorkers;
use App\Agent\Commands\SiteWorkersRestart;
use App\Agent\Commands\SshStatus;
use App\Agent\Commands\SystemStatus;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentValidationFailed;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The contract scenarios (design §6), run against every client: the fake on
 * every CI run, the socket client against a real agent in the end-to-end
 * runs. The job scenarios provision sites; cancelling uses the test-only
 * e2e.sleep (D22), since a site provisions in about a second and cancelling
 * one would race its end. Each scenario uses its own subject and ends what
 * it started, since the real agent allows two unfinished jobs at a time.
 */
abstract class AgentClientContract extends TestCase
{
    protected AgentClient $client;

    abstract protected function makeClient(): AgentClient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient();
    }

    public function testVersionHandshake(): void
    {
        $this->assertContains(1, $this->client->call(new AgentVersion)->data['protocols']);
    }

    /** What the SSH form starts from: every field, whatever sshd's own configuration is. */
    public function testSshStatusShape(): void
    {
        $ssh = $this->client->call(new SshStatus)->data;
        $this->assertIsBool($ssh['password_auth']);
        $this->assertIsString($ssh['root_login']);
        $this->assertNotSame([], $ssh['ports']);
        $this->assertContainsOnlyInt($ssh['ports']);
        $this->assertIsInt($ssh['max_auth_tries']);
        $this->assertIsInt($ssh['login_grace_seconds']);
        $this->assertIsList($ssh['match_files']);
        $this->assertIsList($ssh['socket_files']);
    }

    /** What the reconcile after a panel restore reads (v0.9.0, D10): every site, sorted by name, lists never null. */
    public function testSiteListShape(): void
    {
        $sites = $this->client->call(new SiteList)->data['sites'];
        $this->assertIsList($sites);
        $names = array_column($sites, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        foreach ($sites as $site) {
            foreach (['aliases', 'databases', 'workers'] as $list) {
                $this->assertIsList($site[$list]);
            }
            $this->assertIsBool($site['https']);
            $this->assertIsArray($site['security']);
        }
    }

    /** What the reconcile after a panel restore reads of the backups (v0.9.0, D10): lists never null, no secret. */
    public function testBackupPlansShape(): void
    {
        $data = $this->client->call(new BackupPlans)->data;
        $this->assertIsList($data['destinations']);
        $this->assertIsList($data['plans']);
        foreach ($data['destinations'] as $destination) {
            $this->assertIsString($destination['id']);
            $this->assertArrayNotHasKey('access_key_id', $destination['s3'] ?? []);
            $this->assertArrayNotHasKey('encryption_password', $destination);
        }
    }

    public function testValidationErrorShape(): void
    {
        try {
            $this->client->submit(new SiteProvision('Bad_Name', 'contract.example.com', 'static'));
            $this->fail('site.provision accepted the site name "Bad_Name"');
        } catch (AgentValidationFailed $e) {
            $this->assertArrayHasKey('name', $e->fields());
            $this->assertArrayNotHasKey('domain', $e->fields());
        }
    }

    /** The extra names' validation (v0.9.0): an unsorted list is refused on `aliases` alone, by both commands. */
    public function testAliasesValidationShape(): void
    {
        $unsorted = ['b.example.com', 'a.example.com'];
        foreach ([new SiteDomains('contract-dom', $unsorted, true), new SiteProvision('contract-dom', 'contract.example.com', 'static', null, $unsorted)] as $command) {
            try {
                $this->client->submit($command);
                $this->fail("{$command->name()} accepted an unsorted list");
            } catch (AgentValidationFailed $e) {
                $this->assertSame(['aliases'], array_keys($e->fields()), $command->name());
            }
        }
    }

    /**
     * The deploy commands' validation, answered before anything runs, so a
     * real agent changes nothing: each refusal names the bad field and only
     * that one.
     */
    public function testDeployCommandsValidationShape(): void
    {
        $cases = [
            'repository' => new SiteRepo('contract-repo', 'octo/app.GIT', 'main'),
            'branch' => new SiteRepo('contract-repo', 'octo/app', 'a..b'),
            'commit' => new SiteDeploy('contract-repo', 'manual', false, 5, commit: 'ABC'),
            'keep_releases' => new SiteDeploy('contract-repo', 'manual', false, 21),
            'release' => new SiteRollback('contract-repo', '../initial'),
            // 30000 characters, 90000 bytes: the agent counts bytes.
            'content' => new SiteEnvWrite('contract-repo', str_repeat('€', 30000)),
        ];
        foreach ($cases as $field => $command) {
            try {
                $this->client->submit($command);
                $this->fail("{$command->name()} accepted a bad {$field}");
            } catch (AgentValidationFailed $e) {
                $this->assertSame([$field], array_keys($e->fields()), "{$command->name()} {$field}");
            }
        }
    }

    /**
     * site.cron's validation, answered before anything runs: a schedule the
     * agent refuses, a command over two lines, the id the scheduler's script
     * takes.
     */
    public function testCronValidationShape(): void
    {
        $job = ['id' => 'report', 'schedule' => '@daily', 'command' => 'php artisan report', 'enabled' => true];
        foreach ([[...$job, 'schedule' => '@reboot'], [...$job, 'command' => "a\nb"], [...$job, 'id' => 'scheduler']] as $bad) {
            try {
                $this->client->submit(new SiteCron('contract-cron', false, [$bad]));
                $this->fail('site.cron accepted a bad job');
            } catch (AgentValidationFailed $e) {
                $this->assertSame(['jobs'], array_keys($e->fields()));
            }
        }
    }

    /**
     * The worker commands' validation, answered before anything runs: a
     * custom command over two lines, an id with a capital, a max_time under
     * a minute (ruling R5), the worker to restart.
     */
    public function testWorkerCommandsValidationShape(): void
    {
        $cases = [
            'workers' => [
                new SiteWorkers('contract-workers', [['id' => 'horizon', 'kind' => 'custom', 'processes' => 1, 'command' => "php artisan horizon\nid"]]),
                new SiteWorkers('contract-workers', [['id' => 'Queue', 'kind' => 'laravel-queue', 'processes' => 1]]),
                new SiteWorkers('contract-workers', [['id' => 'queue', 'kind' => 'laravel-queue', 'processes' => 1, 'max_time' => 30]]),
            ],
            'worker' => [new SiteWorkersRestart('contract-workers', 'Queue')],
        ];
        foreach ($cases as $field => $commands) {
            foreach ($commands as $command) {
                try {
                    $this->client->submit($command);
                    $this->fail("{$command->name()} accepted a bad {$field}");
                } catch (AgentValidationFailed $e) {
                    $this->assertSame([$field], array_keys($e->fields()), "{$command->name()} {$field}");
                }
            }
        }
    }

    public function testNotFoundForUnknownJob(): void
    {
        $this->expectException(AgentNotFound::class);
        $this->client->status(strtoupper((string) Str::ulid()));
    }

    /**
     * Provision → status → follow → result, for a PHP site on the server's
     * default version, so a real agent writes a pool and reloads PHP-FPM as
     * well as Nginx.
     */
    public function testJobLifecycle(): void
    {
        $php = $this->client->call(new SystemStatus)->data['php']['default'];
        $job = $this->client->submit(new SiteProvision('contract-life', 'contract-life.example.com', 'php', $php));

        $this->assertContains($this->client->status($job->id)->status, ['queued', 'running', 'succeeded']);
        $lines = 0;
        $final = $this->client->follow($job->id, 0, function () use (&$lines): void {
            $lines++;
        });

        $this->assertSame('succeeded', $final->status, $final->message);
        $this->assertGreaterThan(0, $lines);
        $this->assertSame($job->id, $final->job);
        $this->assertSame('contract-life', $final->result['name']);
        $this->assertGreaterThanOrEqual(1, $final->result['template_version']);
    }

    /**
     * A second job for the same site is busy. The first is followed to its
     * end rather than cancelled, so no half-made site is left behind.
     */
    public function testBusyForSameSubject(): void
    {
        $command = new SiteProvision('contract-busy', 'contract-busy.example.com', 'static');
        $first = $this->client->submit($command);
        try {
            $this->expectException(AgentBusy::class);
            $this->client->submit($command);
        } finally {
            $this->assertSame('succeeded', $this->client->follow($first->id, 0, function (): void {})->status);
        }
    }

    public function testCancelRunningJob(): void
    {
        $job = $this->client->submit(new E2eSleep(30, 'contract-cancel'));
        try {
            $this->waitUntilRunning($job->id);

            $this->assertSame('cancelled', $this->client->call(new JobCancel($job->id))->data['status']);
            $this->assertSame('cancelled', $this->client->status($job->id)->status);
        } finally {
            $this->cancelQuietly($job->id);
        }
    }

    private function waitUntilRunning(string $jobId): AgentJobStatus
    {
        $deadline = microtime(true) + 15;
        do {
            $status = $this->client->status($jobId);
            if ($status->status === 'running') {
                return $status;
            }
            $this->assertSame('queued', $status->status, 'the job ended before it ran');
            usleep(100_000);
        } while (microtime(true) < $deadline);
        $this->fail("job {$jobId} wasn't running within 15 seconds");
    }

    private function cancelQuietly(string $jobId): void
    {
        try {
            $this->client->call(new JobCancel($jobId));
        } catch (AgentException) {
            // already finished (conflict), or gone with the agent
        }
    }
}
