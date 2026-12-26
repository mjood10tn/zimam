<?php

namespace Tests\Feature\Ai;

use App\Agent\Commands\AgentVersion;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentUnavailable;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;

/** The tools that change something without the owner's approval: who may call them, and the pages' checks (D4, D9). */
final class WriteToolsTest extends AiTestCase
{
    /** A server with a site and everything each tool needs. */
    private function server(bool $connected = true): Site
    {
        $this->agent->installMysql()->siteOnServer('shop')->workers('shop', [['id' => 'default']]);
        $this->agent->backupDestination('offsite')->backupPlan('nightly');
        $site = $this->site(Site::LARAVEL);
        if ($connected) {
            $this->connected($site);
        }
        $site->workers()->create(['worker_id' => 'default', 'kind' => 'laravel-queue', 'processes' => 1, 'memory_mb' => 512, 'status' => 'active']);
        $site->cronJobs()->create(['job_id' => 'nightly', 'schedule' => '0 3 * * *', 'command' => 'php artisan x', 'enabled' => true, 'status' => 'active']);
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => 's3', 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        BackupPlan::create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => BackupPlan::ACTIVE]);

        return $site;
    }

    /** @param array<string, mixed> $arguments */
    private function answer(string $tool, array $arguments = []): array
    {
        $response = $this->callTool($tool, $arguments)->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return $response->json('result.structuredContent');
    }

    /** @param array<string, mixed> $arguments */
    private function refusal(string $tool, array $arguments = []): string
    {
        $response = $this->callTool($tool, $arguments);
        $this->assertTrue((bool) $response->json('result.isError'), $tool.' was not refused: '.$response->getContent());

        return $this->toolError($response);
    }

    private function assertNothingSubmitted(): void
    {
        $this->assertSame([], array_values(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit')));
    }

    private function job(string $command = 'site.deploy', string $status = AgentJob::RUNNING, ?Site $site = null): AgentJob
    {
        $site ??= Site::sole();

        $job = new AgentJob(['agent_job_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'command' => $command, 'params' => [], 'status' => $status]);
        $job->related()->associate($site);
        $job->save();

        return $job;
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, ?string, array<string, mixed>}> tool, its box, arguments, command (null: none), params that must be among those sent */
    public static function writeTools(): iterable
    {
        yield 'run_security_checks' => ['run_security_checks', 'checks', [], 'security.check', []];
        // Its job is the one arrange() makes.
        yield 'cancel_job' => ['cancel_job', 'jobs', [], 'job.cancel', []];
        yield 'set_deploy_settings' => ['set_deploy_settings', 'deploys', ['site' => 'shop', 'auto_deploy' => true], null, []];
        yield 'create_site' => ['create_site', 'sites', ['name' => 'blog', 'domain' => 'blog.example.com', 'type' => 'static'], 'site.provision', ['name' => 'blog', 'domain' => 'blog.example.com', 'type' => 'static']];
        yield 'retry_site_setup' => ['retry_site_setup', 'sites', ['site' => 'shop'], 'site.provision', ['name' => 'shop']];
        yield 'switch_php' => ['switch_php', 'sites', ['site' => 'shop', 'version' => '8.4'], 'site.php', ['name' => 'shop', 'php_version' => '8.4']];
        yield 'add_domain' => ['add_domain', 'domains', ['site' => 'shop', 'domain' => 'WWW.shop.example.com'], 'site.domains', ['name' => 'shop', 'aliases' => ['www.shop.example.com'], 'redirect' => true]];
        yield 'issue_certificate' => ['issue_certificate', 'domains', ['site' => 'shop'], 'cert.issue', ['name' => 'shop']];
        yield 'deploy' => ['deploy', 'deploys', ['site' => 'shop'], 'site.deploy', ['name' => 'shop', 'trigger' => 'manual']];
        yield 'create_database' => ['create_database', 'databases', ['site' => 'shop', 'suffix' => 'main'], 'db.create', ['site' => 'shop', 'database' => 's_shop_main']];
        yield 'restart_workers' => ['restart_workers', 'workers', ['site' => 'shop', 'worker' => 'default'], 'site.workers.restart', ['name' => 'shop', 'worker' => 'default']];
        yield 'set_scheduler' => ['set_scheduler', 'workers', ['site' => 'shop', 'enabled' => true], 'site.cron', ['name' => 'shop', 'scheduler' => true]];
        yield 'run_backup' => ['run_backup', 'backups', ['plan' => 'nightly'], 'backup.run', ['plan' => 'nightly']];
        yield 'create_backup_plan' => ['create_backup_plan', 'backups', ['name' => 'weekly', 'destination' => 'offsite', 'sites' => ['shop'], 'frequency' => 'daily', 'time' => '03:00', 'keep_last' => 3], 'backup.plan', ['destination' => 'offsite', 'sites' => ['shop']]];
    }

    /**
     * What the tool needs beyond server(), and the arguments that depend on it.
     *
     * @return array<string, mixed>
     */
    private function arrange(string $tool, Site $site): array
    {
        if ($tool === 'retry_site_setup') {
            $site->update(['status' => Site::FAILED]);
        }
        if ($tool === 'switch_php') {
            $this->agent->changeServer(function (array $status): array {
                $status['php']['installed'][] = ['version' => '8.4', 'full' => '8.4.1', 'fpm_active' => true, 'sites' => 0];

                return $status;
            });
        }

        if ($tool !== 'cancel_job') {
            return [];
        }
        // The fake never had this job, so it answers as told.
        $this->agent->respond('job.cancel', []);

        return ['job' => $this->job()->id];
    }

    /** @param array<string, mixed> $arguments @param array<string, mixed> $params */
    #[DataProvider('writeTools')]
    public function testWithItsBoxTheToolSubmits(string $tool, string $row, array $arguments, ?string $command, array $params): void
    {
        $arguments += $this->arrange($tool, $this->server());
        $connection = $this->connection([$row => 'write']);

        $response = $this->callTool($tool, $arguments, $connection)->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));
        $answer = $response->json('result.structuredContent');

        if ($command === null) {
            $this->assertTrue(SiteRepository::sole()->auto_deploy);

            return;
        }
        if ($command === 'job.cancel') {
            $this->assertContains($command, array_column($this->agent->calls(), 'command'));
            $this->assertSame($arguments['job'], $answer['job']);

            return;
        }
        $sent = $this->submitted($command);
        $this->assertNotEmpty($sent);
        $this->assertEquals($params, array_intersect_key($sent[0], $params));
        $job = AgentJob::findOrFail($answer['job']);
        $this->assertSame($connection->id, $job->ai_connection_id);
        $this->assertSame([$job->title(), $job->status], [$answer['title'], $answer['status']]);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('writeTools')]
    public function testWithoutItsBoxNothingIsSubmitted(string $tool, string $row, array $arguments, mixed ...$unused): void
    {
        $arguments += $this->arrange($tool, $this->server());
        $connection = $this->connection([$row => 'read']);

        $this->assertNotContains($tool, $this->toolNames($connection));
        $this->callTool($tool, $arguments, $connection)->assertJsonMissingPath('result.structuredContent');
        $this->assertNothingSubmitted();
        $this->assertNotContains('job.cancel', array_column($this->agent->calls(), 'command'));
        $this->assertFalse(SiteRepository::sole()->auto_deploy);
    }

    public function testWriteToolsAreNotMarkedReadOnly(): void
    {
        $tools = $this->rpc('tools/list', [], $this->token($this->everything()))->json('result.tools');
        foreach ($tools as $tool) {
            if ($tool['name'] === 'cancel_job' || $tool['name'] === 'set_deploy_settings') {
                $this->assertFalse($tool['annotations']['readOnlyHint']);
            }
        }
        $this->assertContains('cancel_job', array_column($tools, 'name'));
    }

    public function testErrorsNameTheField(): void
    {
        $this->server();

        $this->assertStringStartsWith('name: ', $this->refusal('create_site', ['name' => 'Shop!', 'domain' => 'a.example.com', 'type' => 'static']));
        $this->assertStringStartsWith('domain: ', $this->refusal('create_site', ['name' => 'blog', 'domain' => 'shop.example.com', 'type' => 'static']));
        $this->assertStringStartsWith('php_version: ', $this->refusal('create_site', ['name' => 'blog', 'domain' => 'a.example.com', 'type' => 'php', 'php_version' => '5.6']));
        $this->assertStringStartsWith('www: ', $this->refusal('create_site', ['name' => 'blog', 'domain' => 'a.example.com', 'type' => 'static', 'www' => 'false']));
        $this->assertNothingSubmitted();
    }

    public function testCreateSiteUsesTheFormsPhpVersion(): void
    {
        $this->server();

        $this->answer('create_site', ['name' => 'blog', 'domain' => 'blog.example.com', 'type' => 'php']);

        $this->assertSame('8.5', $this->submitted('site.provision')[0]['php_version']);
    }

    public function testMissingMysqlIsSaid(): void
    {
        $this->site();

        $this->assertSame('suffix: '.__('zimam.ai.needs_mysql'), $this->refusal('create_database', ['site' => 'shop', 'suffix' => 'main']));
        $this->assertNothingSubmitted();
    }

    public function testDatabaseNamesAreChecked(): void
    {
        $this->server();
        $this->agent->database('shop', 's_shop_main');
        Database::create(['site_id' => Site::sole()->id, 'name' => 's_shop_main', 'size_bytes' => 0, 'status' => Database::ACTIVE]);

        foreach (['_x', 'A', 'a-b', 'main', str_repeat('a', 70)] as $suffix) {
            $this->assertStringStartsWith('suffix: ', $this->refusal('create_database', ['site' => 'shop', 'suffix' => $suffix]), $suffix);
        }
        Site::sole()->update(['status' => Site::PROVISIONING]);
        $this->assertStringStartsWith('site: ', $this->refusal('create_database', ['site' => 'shop', 'suffix' => 'two']));
        $this->assertNothingSubmitted();
    }

    public function testADatabaseRemovedOutsideThePanelFreesItsName(): void
    {
        $this->server();
        Database::create(['site_id' => Site::sole()->id, 'name' => 's_shop_main', 'size_bytes' => 0, 'status' => Database::ACTIVE]);

        $this->answer('create_database', ['site' => 'shop', 'suffix' => 'main']);

        $this->assertSame('s_shop_main', $this->submitted('db.create')[0]['database']);
    }

    public function testAStaleRowStaysWhileAJobWorksOnTheDatabases(): void
    {
        $this->server();
        foreach (['s_shop_main' => Database::ACTIVE, 's_shop_two' => Database::CREATING] as $name => $status) {
            Database::create(['site_id' => Site::sole()->id, 'name' => $name, 'size_bytes' => 0, 'status' => $status]);
        }

        $this->assertStringStartsWith('suffix: ', $this->refusal('create_database', ['site' => 'shop', 'suffix' => 'main']));
        $this->assertNothingSubmitted();
        $this->assertNotContains('db.list', array_column($this->agent->calls(), 'command'));
    }

    public function testANewNameAsksForNoList(): void
    {
        $this->server();

        $this->answer('create_database', ['site' => 'shop', 'suffix' => 'main']);

        $this->assertNotContains('db.list', array_column($this->agent->calls(), 'command'));
    }

    public function testSetDeploySettingsNeverTakesAScript(): void
    {
        $this->server();
        $script = SiteRepository::sole()->deploy_script;

        $this->assertStringStartsWith('deploy_script: ', $this->refusal('set_deploy_settings', ['site' => 'shop', 'auto_deploy' => true, 'deploy_script' => 'env']));

        $this->assertSame([$script, false], [SiteRepository::sole()->deploy_script, SiteRepository::sole()->auto_deploy]);
    }

    public function testSetDeploySettingsKeepsWhatIsntSent(): void
    {
        $this->server();
        SiteRepository::sole()->update(['run_composer' => false, 'keep_releases' => 7]);
        $script = SiteRepository::sole()->deploy_script;

        $this->assertSame(['auto_deploy' => true, 'run_composer' => false, 'keep_releases' => 7], $this->answer('set_deploy_settings', ['site' => 'shop', 'auto_deploy' => true]));
        $this->assertSame($script, SiteRepository::sole()->deploy_script);
    }

    public function testSetDeploySettingsChecksWhatIsSent(): void
    {
        $this->server();

        foreach ([0, 21] as $keep) {
            $this->assertStringStartsWith('keep_releases: ', $this->refusal('set_deploy_settings', ['site' => 'shop', 'keep_releases' => $keep]));
        }
        $this->assertStringStartsWith('auto_deploy: ', $this->refusal('set_deploy_settings', ['site' => 'shop', 'auto_deploy' => 'false']));
        $this->assertSame('settings: '.__('zimam.ai.no_setting'), $this->refusal('set_deploy_settings', ['site' => 'shop']));
        SiteRepository::sole()->delete();
        $this->assertSame('site: '.__('zimam.ai.needs_repository'), $this->refusal('set_deploy_settings', ['site' => 'shop', 'auto_deploy' => true]));
    }

    public function testDeploysShareTheHooksLimit(): void
    {
        $this->freezeSecond();
        $this->server();
        $token = SiteRepository::sole()->regenerateDeployToken();
        for ($i = 0; $i < 3; $i++) {
            $this->post("/hooks/deploy/shop/{$token}")->assertStatus(202);
            $this->finishJobs();
            $this->answer('deploy', ['site' => 'shop']);
            $this->finishJobs();
        }

        $this->assertStringStartsWith('site: ', $this->refusal('deploy', ['site' => 'shop']));
        $this->post("/hooks/deploy/shop/{$token}")->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertCount(6, $this->submitted('site.deploy'));
    }

    /** Ends every job, on the fake's server and in the panel. */
    private function finishJobs(): void
    {
        foreach (AgentJob::query()->whereNotIn('status', AgentJob::FINISHED)->get() as $job) {
            $this->trackToTheEnd($job);
        }
    }

    public function testDeployNeedsARepository(): void
    {
        $site = $this->server(connected: false);

        $this->assertSame('site: '.__('zimam.ai.needs_repository'), $this->refusal('deploy', ['site' => 'shop']));
        SiteRepository::createFor($site, 'octo/shop', 'main');
        $this->assertSame('site: '.__('zimam.ai.needs_repository'), $this->refusal('deploy', ['site' => 'shop']));
        $this->assertNothingSubmitted();
    }

    public function testDeployAddsTheDeployment(): void
    {
        $this->server();

        $answer = $this->answer('deploy', ['site' => 'shop']);

        $deployment = Deployment::sole();
        $this->assertSame([$deployment->id, $deployment->agent_job_id], [$answer['deployment'], $answer['job']]);
    }

    public function testABusySiteIsSaid(): void
    {
        $this->server();
        $job = $this->job();

        foreach ([
            ['deploy', []], ['add_domain', ['domain' => 'a.example.com']], ['issue_certificate', []], ['switch_php', ['version' => '8.4']],
            ['restart_workers', []], ['set_scheduler', ['enabled' => true]],
        ] as [$tool, $arguments]) {
            $this->assertStringContainsString(__('zimam.sites.busy'), $this->refusal($tool, ['site' => 'shop'] + $arguments), $tool);
        }
        $this->assertNothingSubmitted();

        // Busy only at the agent: the job waits, and says so.
        $job->delete();
        $this->agent->respond('db.create', new AgentBusy('Two jobs are already running'));
        $answer = $this->answer('create_database', ['site' => 'shop', 'suffix' => 'main']);
        $this->assertSame([AgentJob::WAITING, __('zimam.ai.waiting')], [$answer['status'], $answer['note']]);
    }

    public function testAgentAwayIsSaid(): void
    {
        $this->server();
        $this->agent->respond((new AgentVersion)->name(), new AgentUnavailable('gone'));
        $this->agent->respond('backup.runs', new AgentUnavailable('gone'));
        $this->agent->respond('system.status', new AgentUnavailable('gone'));

        foreach (self::writeTools() as [$tool, , $arguments]) {
            // An active site refuses the retry first; the other two ask the agent nothing here.
            if (in_array($tool, ['retry_site_setup', 'cancel_job', 'set_deploy_settings'], true)) {
                continue;
            }
            $this->assertSame(__('zimam.agent.unavailable.body'), $this->refusal($tool, $arguments), $tool);
            RateLimiter::clear('ai:writes:'.$this->everything()->id);
        }
        $this->assertNothingSubmitted();
        $this->assertSame(0, AgentJob::count());
    }

    /** The agent has gone while it still counts as reachable: its socket path is no business of the AI's. */
    public function testALostAgentIsNotToldInTransportWords(): void
    {
        $this->server();
        $job = $this->job();
        $down = new AgentUnavailable('Cannot reach the agent at /run/zimam/agent.sock: refused');
        $this->agent->respond('job.cancel', $down);
        $this->agent->respond('backup.runs', $down);

        // The cancel may have arrived, so this one doesn't say that nothing was changed.
        $this->assertSame('job: '.__('zimam.ai.cancel_unknown'), $this->refusal('cancel_job', ['job' => $job->id]));
        $this->assertSame(__('zimam.agent.unavailable.body'), $this->refusal('run_backup', ['plan' => 'nightly']));
    }

    public function testCreateSiteMarksItsSetup(): void
    {
        $this->server();

        $this->answer('create_site', ['name' => 'blog', 'domain' => 'blog.example.com', 'type' => 'static', 'www' => true]);

        $this->assertSame($this->everything()->id, Site::where('name', 'blog')->sole()->ai_setup_connection_id);
        $this->assertNull(Site::where('name', 'shop')->sole()->ai_setup_connection_id);
        $this->assertCount(2, Site::where('name', 'blog')->sole()->domains);

        $this->agent->respond('site.provision', new AgentBusy('x'), new AgentConflict('No.'));
        $this->answer('create_site', ['name' => 'two', 'domain' => 'two.example.com', 'type' => 'static']);
        $this->assertSame('No.', $this->refusal('create_site', ['name' => 'three', 'domain' => 'three.example.com', 'type' => 'static']));
        $this->assertNull(Site::where('name', 'three')->first());
    }

    public function testTenWritesAMinute(): void
    {
        $this->freezeSecond();
        $this->server();
        for ($i = 0; $i < 10; $i++) {
            $this->refusal('cancel_job', ['job' => 999]);
        }

        $this->assertSame(__('zimam.ai.limits.later'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $this->assertNothingSubmitted();
        $this->answer('list_sites');
    }

    public function testOneCheckRunAtATime(): void
    {
        $this->server();
        $this->answer('run_security_checks');
        $count = AgentJob::count();

        $running = AgentJob::latest('id')->value('id');
        $this->assertSame('job: '.__('zimam.ai.checks_running', ['job' => $running]), $this->refusal('run_security_checks'));
        $this->assertSame($count, AgentJob::count());

        $this->finishJobs();
        $this->answer('run_security_checks');
    }

    /** Without the Jobs box a tool follows only the jobs it started. */
    public function testARunningCheckIsNamedOnlyToAToolThatCanReadIt(): void
    {
        $this->server();
        $this->answer('run_security_checks');
        $refused = fn (array $boxes): string => $this->toolError($this->callTool('run_security_checks', [], $this->connection($boxes)));

        $this->assertSame('job: '.__('zimam.ai.checks_running_wait'), $refused(['checks' => 'write']));
        $this->assertSame('job: '.__('zimam.ai.checks_running', ['job' => AgentJob::latest('id')->value('id')]), $refused(['checks' => 'write', 'jobs' => 'read']));
    }

    public function testAPartlySentCheckRunIsFollowedNotRepeated(): void
    {
        $this->server();
        $this->agent->respond('security.check', fn ($command) => $command->site === null ? null : new AgentConflict('No.'));

        $this->assertSame('No.', $this->refusal('run_security_checks'));
        $this->assertSame('job: '.__('zimam.ai.checks_running', ['job' => AgentJob::sole()->id]), $this->refusal('run_security_checks'));
    }

    public function testCancelJob(): void
    {
        $this->server();
        $waiting = $this->job(status: AgentJob::WAITING);
        $waiting->update(['agent_job_id' => null]);
        $done = $this->job(status: AgentJob::SUCCEEDED);

        $this->assertSame('cancelled', $this->answer('cancel_job', ['job' => $waiting->id])['status']);
        $this->assertSame('job: '.__('zimam.ai.job_ended'), $this->refusal('cancel_job', ['job' => $done->id]));
        $this->assertSame('job: '.__('zimam.ai.unknown_job'), $this->refusal('cancel_job', ['job' => 999]));

        $this->agent->scriptJob('security.check', ['running']);
        $running = AgentJob::findOrFail($this->answer('run_security_checks')['job']);
        $answer = $this->answer('cancel_job', ['job' => $running->id]);
        $this->assertSame(__('zimam.ai.cancel_sent'), $answer['note']);
        $this->assertContains('job.cancel', array_column($this->agent->calls(), 'command'));
    }

    /** A second retry would wait behind the first, and giving up on it would mark a live site failed. */
    public function testNoRetryWhileTheSiteHasAJob(): void
    {
        $this->server()->update(['status' => Site::FAILED]);
        $this->job('site.provision', AgentJob::QUEUED);

        $this->assertStringStartsWith('site: '.__('zimam.sites.busy'), $this->refusal('retry_site_setup', ['site' => 'shop']));
        $this->assertNothingSubmitted();
    }

    public function testRetryOnlyAfterAFailedSetup(): void
    {
        $site = $this->server();

        $this->assertSame('site: '.__('zimam.ai.nothing_to_retry'), $this->refusal('retry_site_setup', ['site' => 'shop']));
        $site->update(['status' => Site::FAILED]);
        $this->job('site.destroy', AgentJob::FAILED);
        $this->assertSame('site: '.__('zimam.ai.delete_failed'), $this->refusal('retry_site_setup', ['site' => 'shop']));
        $this->assertNothingSubmitted();
    }

    public function testSwitchPhpOnlyToAnotherInstalledVersion(): void
    {
        $this->server();

        $this->assertStringStartsWith('version: ', $this->refusal('switch_php', ['site' => 'shop', 'version' => '8.5']));
        $this->assertStringStartsWith('version: ', $this->refusal('switch_php', ['site' => 'shop', 'version' => '8.4']));
        $this->site(Site::STATIC, 'docs');
        $this->assertSame('site: '.__('zimam.ai.no_php'), $this->refusal('switch_php', ['site' => 'docs', 'version' => '8.5']));
        $this->assertNothingSubmitted();
    }

    public function testSwitchPhpSaysWhyAVersionWontDo(): void
    {
        $this->server();
        $none = __('zimam.ai.php_no_other');

        $this->assertSame('version: '.__('zimam.ai.php_not_installed', ['version' => '8.4']).' '.$none, $this->refusal('switch_php', ['site' => 'shop', 'version' => '8.4']));

        $this->agent->changeServer(function (array $status): array {
            $status['php']['installed'][] = ['version' => '8.1', 'full' => '8.1.1', 'fpm_active' => true, 'sites' => 0];
            $status['php']['available'][] = ['version' => '8.1', 'security_end' => '2025-12-31', 'supported' => false];
            $status['php']['installed'][] = ['version' => '8.4', 'full' => '8.4.1', 'fpm_active' => true, 'sites' => 0];

            return $status;
        });
        $this->travel(11)->seconds();

        $this->assertSame('version: '.__('zimam.ai.php_unsupported', ['version' => '8.1']).' '.__('zimam.ai.php_options', ['versions' => '8.4']), $this->refusal('switch_php', ['site' => 'shop', 'version' => '8.1']));
    }

    public function testAddDomainChecksTheName(): void
    {
        $site = $this->server();

        foreach (['nonsense', 'shop.example.com'] as $domain) {
            $this->assertStringStartsWith('domain: ', $this->refusal('add_domain', ['site' => 'shop', 'domain' => $domain]), $domain);
        }
        foreach (range(1, Site::MAX_ALIASES) as $i) {
            $site->domains()->create(['hostname' => "a{$i}.example.com", 'is_primary' => false]);
        }
        $this->assertStringStartsWith('domain: ', $this->refusal('add_domain', ['site' => 'shop', 'domain' => 'one.example.com']));
        $this->assertNothingSubmitted();
    }

    public function testACertificateOnlyWhereTheButtonIs(): void
    {
        $site = $this->server();
        $certificate = $site->certificate()->create(['status' => 'issued']);

        foreach (['issued', 'issuing'] as $status) {
            $certificate->update(['status' => $status]);
            $this->assertSame('site: '.__('zimam.ai.has_certificate'), $this->refusal('issue_certificate', ['site' => 'shop']));
        }
        $this->assertNothingSubmitted();
        $certificate->update(['status' => 'failed']);
        $this->answer('issue_certificate', ['site' => 'shop']);
    }

    public function testRestartOnlyWorkersTheSiteHas(): void
    {
        $this->server();

        $this->assertStringStartsWith('worker: ', $this->refusal('restart_workers', ['site' => 'shop', 'worker' => 'nope']));
        $this->site(Site::STATIC, 'docs');
        $this->assertStringStartsWith('site: ', $this->refusal('restart_workers', ['site' => 'docs']));
        $this->site(Site::PHP, 'blank');
        $this->assertSame('site: '.__('zimam.ai.no_workers'), $this->refusal('restart_workers', ['site' => 'blank']));
        $this->assertNothingSubmitted();
        $this->answer('restart_workers', ['site' => 'shop']);
        $this->assertSame([['name' => 'shop']], $this->submitted('site.workers.restart'));
    }

    public function testTheSchedulerSendsTodaysList(): void
    {
        $this->server();

        $this->assertStringStartsWith('enabled: ', $this->refusal('set_scheduler', ['site' => 'shop', 'enabled' => false]));
        $this->site(Site::STATIC, 'docs');
        $this->assertSame('site: '.__('zimam.ai.no_php'), $this->refusal('set_scheduler', ['site' => 'docs', 'enabled' => true]));
        $this->assertNothingSubmitted();
        $this->answer('set_scheduler', ['site' => 'shop', 'enabled' => true]);
        $this->assertSame(['nightly'], array_column($this->submitted('site.cron')[0]['jobs'], 'id'));
    }

    /** Two calls at the same moment: the second finds the first holding the site or plan. */
    public function testOneAtATime(): void
    {
        $site = $this->server();
        $plan = BackupPlan::sole();
        foreach (["site:{$site->id}", "backup:{$plan->id}", 'checks', 'plans'] as $key) {
            Cache::lock("ai:{$key}", 60)->get();
        }

        $calls = array_filter(iterator_to_array(self::writeTools()), fn (array $case): bool => ! in_array($case[0], ['create_site', 'cancel_job', 'set_deploy_settings'], true));
        foreach ($calls as [$tool, , $arguments]) {
            // More calls than a minute allows.
            RateLimiter::clear('ai:writes:'.$this->everything()->id);
            $this->assertSame('call: '.__('zimam.ai.same_time'), $this->refusal($tool, $arguments), $tool);
        }
        $this->assertNothingSubmitted();
    }

    public function testOneBackupAnHour(): void
    {
        $this->freezeSecond();
        $this->server();
        $plan = BackupPlan::sole();
        $run = BackupRun::create(['backup_plan_id' => $plan->id, 'backup_id' => now('UTC')->subMinutes(59)->format(BackupRun::ID_FORMAT), 'trigger' => 'timer', 'status' => BackupRun::SUCCEEDED, 'parts' => [['part' => 'panel', 'bytes' => 1, 'sha256' => 'x']], 'started_at' => now()->subMinutes(59)]);

        $this->assertSame('plan: '.__('zimam.ai.backup_recent'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $run->update(['status' => BackupRun::FAILED]);
        $this->assertSame('plan: '.__('zimam.ai.backup_recent'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $this->assertNothingSubmitted();

        $run->update(['parts' => []]);
        $this->answer('run_backup', ['plan' => 'nightly']);
    }

    public function testARunOlderThanAnHourDoesNotHoldBack(): void
    {
        $this->server();
        BackupRun::create(['backup_plan_id' => BackupPlan::sole()->id, 'backup_id' => now('UTC')->subMinutes(61)->format(BackupRun::ID_FORMAT), 'trigger' => 'timer', 'status' => BackupRun::SUCCEEDED, 'parts' => [], 'started_at' => now()->subMinutes(61)]);

        $this->answer('run_backup', ['plan' => 'nightly']);
    }

    public function testARunTheTimerJustStartedCounts(): void
    {
        $this->server();
        // The minute's sync hasn't read it yet.
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => now('UTC')->subSeconds(20)->format(BackupRun::ID_FORMAT)]);

        $this->assertSame('plan: '.__('zimam.ai.backup_recent'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $this->assertNothingSubmitted();
    }

    public function testARunWithoutARowYetCounts(): void
    {
        $this->server();
        $job = AgentJob::findOrFail($this->answer('run_backup', ['plan' => 'nightly'])['job']);

        $this->assertStringStartsWith('plan: ', $this->refusal('run_backup', ['plan' => 'nightly']));
        // It ended, and no record of it can be read yet.
        $job->update(['status' => AgentJob::SUCCEEDED]);
        $this->assertSame('plan: '.__('zimam.ai.backup_recent'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $this->assertCount(1, $this->submitted('backup.run'));
    }

    public function testABackupIsNeverQueuedBehindARunningOne(): void
    {
        $this->server();
        $this->agent->respond('backup.run', new AgentBusy('busy'));

        // Busy also means two other jobs, or a panel restore: not said of this plan.
        $this->assertSame('plan: '.__('zimam.ai.server_busy'), $this->refusal('run_backup', ['plan' => 'nightly']));
        $this->assertSame(0, AgentJob::count());
        $this->assertStringStartsWith('plan: ', $this->refusal('run_backup', ['plan' => 'nope']));
        BackupPlan::sole()->update(['status' => BackupPlan::SAVING]);
        $this->assertStringStartsWith('plan: ', $this->refusal('run_backup', ['plan' => 'nightly']));
    }

    public function testABackupPlanNeverGetsAnOldKey(): void
    {
        $this->server();
        $arguments = ['name' => 'nightly', 'destination' => 'offsite', 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => 3];

        $first = $this->answer('create_backup_plan', $arguments)['plan'];
        $second = $this->answer('create_backup_plan', $arguments)['plan'];

        foreach ([$first, $second] as $key) {
            $this->assertMatchesRegularExpression('/^nightly-[a-z0-9]{4}\z/', $key);
        }
        $this->assertNotSame($first, $second);
        $this->assertStringStartsWith('name: ', $this->refusal('create_backup_plan', ['name' => str_repeat('a', 20)] + $arguments));
        $this->assertStringStartsWith('name: ', $this->refusal('create_backup_plan', ['name' => 'Not ok'] + $arguments));
        $this->assertSame([0, 0, 0], array_values(array_intersect_key(BackupPlan::where('key', $first)->sole()->retention, ['keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0])));
    }

    public function testAToolAddsNoTwentyFirstPlan(): void
    {
        $this->server();
        $destination = BackupDestination::sole()->id;
        foreach (range(2, 20) as $i) {
            BackupPlan::create(['key' => "plan-{$i}", 'backup_destination_id' => $destination, 'schedule' => 'hourly', 'retention' => ['keep_last' => 1], 'include_panel' => true, 'status' => BackupPlan::FAILED]);
        }

        $this->assertSame('plans: '.__('zimam.ai.too_many_plans', ['max' => 20]), $this->refusal('create_backup_plan', ['name' => 'two', 'destination' => 'offsite', 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => 3]));
        $this->assertNothingSubmitted();
    }

    public function testTrueIsNoNumber(): void
    {
        $this->server();
        $job = $this->job();

        foreach ([
            ['set_deploy_settings', 'keep_releases', ['site' => 'shop', 'keep_releases' => true]],
            ['cancel_job', 'job', ['job' => true]],
            ['get_job', 'job', ['job' => true]],
            ['list_jobs', 'limit', ['limit' => true]],
            ['get_metrics', 'hours', ['hours' => true]],
            ['create_backup_plan', 'keep_last', ['name' => 'two', 'destination' => 'offsite', 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => true]],
        ] as [$tool, $field, $arguments]) {
            $this->assertStringStartsWith("{$field}: ", $this->refusal($tool, $arguments), $tool);
        }
        $this->assertSame(1, $job->id);
        $this->assertSame(5, SiteRepository::sole()->keep_releases);
        $this->assertNotContains('job.cancel', array_column($this->agent->calls(), 'command'));
    }

    public function testAnInputWithoutEffectIsRefused(): void
    {
        $this->server();
        $plan = ['name' => 'two', 'destination' => 'offsite', 'include_panel' => true, 'keep_last' => 3];
        $this->site(Site::STATIC, 'docs');

        foreach ([
            'day' => ['create_backup_plan', ['frequency' => 'daily', 'time' => '03:00', 'day' => 'mon'] + $plan],
            'time' => ['create_backup_plan', ['frequency' => 'hourly', 'time' => '03:00'] + $plan],
            'php_version' => ['create_site', ['name' => 'blog', 'domain' => 'blog.example.com', 'type' => 'static', 'php_version' => '8.5']],
            'run_composer' => ['set_deploy_settings', ['site' => 'docs', 'run_composer' => true]],
        ] as $field => [$tool, $arguments]) {
            if ($tool === 'set_deploy_settings') {
                $this->connected(Site::where('name', 'docs')->sole());
            }
            $this->assertStringStartsWith("{$field}: ", $this->refusal($tool, $arguments), $field);
        }
        $this->assertNothingSubmitted();
    }

    public function testABackupPlanFollowsTheForm(): void
    {
        $this->server();
        $this->site(Site::PHP, 'broken')->update(['status' => Site::FAILED]);
        $arguments = ['name' => 'two', 'destination' => 'offsite', 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => 3];

        foreach ([
            'destination' => ['destination' => 'nope'],
            'sites' => ['sites' => ['broken']],
            'databases' => ['databases' => ['s_shop_nope']],
            'keep_last' => ['keep_last' => 366],
            'include_panel' => ['include_panel' => 'false'],
            'time' => ['frequency' => 'daily'],
        ] as $field => $change) {
            $this->assertStringStartsWith("{$field}: ", $this->refusal('create_backup_plan', $change + $arguments), $field);
        }
        $this->assertStringStartsWith('sites: ', $this->refusal('create_backup_plan', ['include_panel' => false] + $arguments));
        $this->assertStringContainsString('broken', $this->refusal('create_backup_plan', ['sites' => ['broken']] + $arguments));
        $this->assertStringStartsWith('sites.0.0: ', $this->refusal('create_backup_plan', ['sites' => [['']]] + $arguments));
        $this->assertNothingSubmitted();
    }
}
