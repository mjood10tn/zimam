<?php

namespace Tests\Feature\Actions;

use App\Actions\ChangeDomains;
use App\Actions\ConnectRepository;
use App\Actions\CreateSite;
use App\Actions\DeleteSite;
use App\Actions\IssueCertificate;
use App\Actions\RetrySiteSetup;
use App\Actions\RollbackSite;
use App\Actions\SaveCronJobs;
use App\Actions\SaveDeploySettings;
use App\Actions\SaveSiteSecurity;
use App\Actions\SaveWorkers;
use App\Actions\SwitchSitePhp;
use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Site;
use App\Models\SiteBasicAuthUser;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Throwable;

/** The site pages' submits as actions: what they undo, what a busy site gets, and the form rules a tool shares. */
final class SiteActionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(array $attributes = []): Site
    {
        $site = Site::create($attributes + ['name' => 'shop', 'type' => Site::PHP, 'php_version' => '8.5', 'status' => Site::ACTIVE]);
        $site->domains()->create(['hostname' => "{$site->name}.example.com", 'is_primary' => true]);
        $site->securitySettings()->create();

        return $site->fresh();
    }

    private function refuse(string $command): void
    {
        $this->agent->respond($command, new AgentConflict('No.'));
    }

    /** @param class-string<Throwable> $expected */
    private function assertRethrows(string $expected, Closure $run): void
    {
        try {
            $run();
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e);

            return;
        }
        $this->fail("Nothing thrown, {$expected} expected");
    }

    /** @return list<array<string, mixed>> */
    private function submitted(string $command): array
    {
        return array_values(array_column(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit' && $c['command'] === $command), 'params'));
    }

    /** @return array<string, array<int, array<string, mixed>>> every row the actions touch */
    private function rows(): array
    {
        $rows = [];
        foreach ([Site::class, Domain::class, Certificate::class, SiteRepository::class, SiteWorker::class, SiteCronJob::class, SiteBasicAuthUser::class] as $model) {
            $rows[$model] = $model::query()->orderBy('id')->get()->map(fn ($row): array => collect($row->getAttributes())->except('updated_at')->all())->all();
        }

        return $rows;
    }

    public function testARefusedCreateLeavesNoSite(): void
    {
        $data = ['name' => 'shop', 'type' => Site::PHP, 'domain' => 'shop.com', 'php_version' => '8.5', 'www' => true];
        $this->refuse('site.provision');
        $this->assertRethrows(AgentConflict::class, fn () => app(CreateSite::class)->run($data));
        $this->assertSame(0, Site::count());
        $this->assertSame(0, Domain::count());

        $this->agent->respond('site.provision', new AgentUnavailable('down'));
        $this->assertRethrows(Halt::class, fn () => app(CreateSite::class)->run($data));
        $this->assertSame(0, Site::count());
    }

    public function testCreateNormalisesTheDomainAndAddsWww(): void
    {
        $site = app(CreateSite::class)->run(['name' => 'shop', 'type' => Site::STATIC, 'domain' => 'Shop.COM', 'www' => true, 'status' => Site::ACTIVE]);

        $this->assertSame(Site::PROVISIONING, $site->status);
        $this->assertSame('shop.com', $site->primaryDomain->hostname);
        $this->assertSame(['www.shop.com'], $site->aliasNames());
        $this->assertCount(1, $this->submitted('site.provision'));
    }

    /** A refused retry leaves the site failed, with the refusal as its reason, as Retry does. */
    public function testARefusedRetryLeavesTheSiteFailed(): void
    {
        $site = $this->site(['status' => Site::FAILED, 'last_error' => 'old']);
        $this->agent->respond('site.provision', new AgentUnavailable('down'));
        $this->assertRethrows(Halt::class, fn () => app(RetrySiteSetup::class)->run($site));
        $this->assertSame([Site::FAILED, 'old'], [$site->fresh()->status, $site->fresh()->last_error]);

        $this->refuse('site.provision');
        $this->assertRethrows(AgentConflict::class, fn () => app(RetrySiteSetup::class)->run($site));
        $this->assertSame([Site::FAILED, 'No.'], [$site->fresh()->status, $site->fresh()->last_error]);
    }

    public function testAnUnreachableAgentUndoesADelete(): void
    {
        $site = $this->site();
        $before = $this->rows();
        $this->agent->respond('site.destroy', new AgentUnavailable('down'));

        $this->assertRethrows(Halt::class, fn () => app(DeleteSite::class)->run($site));
        $this->assertEquals($before, $this->rows());
    }

    public function testAnUnreachableAgentUndoesACertificate(): void
    {
        $site = $this->site();
        $before = $this->rows();
        $this->agent->respond('cert.issue', new AgentUnavailable('down'));

        $this->assertRethrows(Halt::class, fn () => app(IssueCertificate::class)->run($site));
        $this->assertEquals($before, $this->rows());
    }

    public function testAnUnreachableAgentUndoesAConnect(): void
    {
        $site = $this->site();
        $before = $this->rows();
        $this->agent->respond('site.repo', new AgentUnavailable('down'));

        $this->assertRethrows(Halt::class, fn () => app(ConnectRepository::class)->run($site, 'octo/shop', 'main'));
        $this->assertEquals($before, $this->rows());
    }

    /** The page retries failed sites only; another caller's site goes back to what it was. */
    public function testARefusedRetryKeepsTheSitesStatus(): void
    {
        $site = $this->site(['last_error' => 'old']);
        $this->agent->respond('site.provision', new AgentUnavailable('down'));
        $this->assertRethrows(Halt::class, fn () => app(RetrySiteSetup::class)->run($site));
        $this->assertSame([Site::ACTIVE, 'old'], [$site->fresh()->status, $site->fresh()->last_error]);

        $this->refuse('site.provision');
        $this->assertRethrows(AgentConflict::class, fn () => app(RetrySiteSetup::class)->run($site));
        $this->assertSame([Site::ACTIVE, 'No.'], [$site->fresh()->status, $site->fresh()->last_error]);
    }

    public function testDomainChangeNormalisesTheAliases(): void
    {
        app(ChangeDomains::class)->run($this->site(), [' New.Example.com ', 'new.example.com', '', '  ']);

        $this->assertSame(['new.example.com'], $this->submitted('site.domains')[0]['aliases']);
    }

    public function testARefusedPhpSwitchKeepsTheSite(): void
    {
        $site = $this->site(['last_error' => 'old']);
        $before = $this->rows();
        $this->refuse('site.php');

        $this->assertRethrows(AgentConflict::class, fn () => app(SwitchSitePhp::class)->run($site, '8.4'));
        $this->assertEquals($before, $this->rows());
    }

    public function testARefusedDeleteKeepsTheSite(): void
    {
        $site = $this->site();
        $before = $this->rows();
        $this->refuse('site.destroy');

        $this->assertRethrows(AgentConflict::class, fn () => app(DeleteSite::class)->run($site));
        $this->assertEquals($before, $this->rows());
    }

    public function testDeletingASiteTheServerNoLongerHasRemovesItsRows(): void
    {
        $site = $this->site();
        $this->agent->respond('site.destroy', new AgentNotFound('gone'));

        $this->assertNull(app(DeleteSite::class)->run($site));
        $this->assertSame(0, Site::count());
    }

    public function testARefusedCertificateLeavesTheRowsAsBefore(): void
    {
        $site = $this->site();
        $this->refuse('cert.issue');
        $this->assertRethrows(AgentConflict::class, fn () => app(IssueCertificate::class)->run($site));
        $this->assertSame(0, Certificate::count());

        $site->certificate()->create(['status' => Certificate::FAILED, 'last_error' => 'old']);
        $before = $this->rows();
        $this->assertRethrows(AgentConflict::class, fn () => app(IssueCertificate::class)->run($site->fresh()));
        $this->assertEquals($before, $this->rows());
    }

    public function testARefusedDomainChangeKeepsTheRows(): void
    {
        $site = $this->site(['last_error' => 'old']);
        $before = $this->rows();
        $this->refuse('site.domains');

        $this->assertRethrows(AgentConflict::class, fn () => app(ChangeDomains::class)->run($site, ['a.example.com']));
        $this->assertEquals($before, $this->rows());
    }

    public function testARefusedSecuritySaveKeepsTheRows(): void
    {
        $site = $this->site(['last_error' => 'old']);
        $before = $this->rows();
        $this->refuse('site.security');

        $this->assertRethrows(AgentConflict::class, fn () => app(SaveSiteSecurity::class)->run($site, ['password_protection' => true], [['username' => 'a', 'password_hash' => 'h']]));
        $this->assertEquals($before, $this->rows());
    }

    public function testSecurityWithoutUsersKeepsTodaysUsers(): void
    {
        $site = $this->site();
        $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => SiteBasicAuthUser::BCRYPT_COST]);
        $user = $site->basicAuthUsers()->create(['username' => 'ann', 'password_hash' => $hash]);

        $job = app(SaveSiteSecurity::class)->run($site, ['password_protection' => true]);

        $this->assertSame([['username' => 'ann', 'password_hash' => $hash]], $this->submitted('site.security')[0]['password_protection']['users']);
        $this->assertNull(Cache::get('site-security-users:'.$job->id));
        $this->assertTrue($user->exists());
    }

    public function testARefusedConnectLeavesNoRepository(): void
    {
        $site = $this->site();
        $this->refuse('site.repo');

        $this->assertRethrows(AgentConflict::class, fn () => app(ConnectRepository::class)->run($site, 'octo/shop', 'main'));
        $this->assertSame(0, SiteRepository::count());
        $this->assertNull($site->repository);
    }

    public function testConnectingAnswersTheRepositoryAndItsJob(): void
    {
        $result = app(ConnectRepository::class)->run($this->site(), 'octo/shop', 'main', rotateKey: true);

        $this->assertTrue($result['new']);
        $this->assertNotNull($result['repository']->revealedDeployToken);
        $this->assertInstanceOf(AgentJob::class, $result['job']);
        $this->assertArrayNotHasKey('rotate_key', $this->submitted('site.repo')[0]);
    }

    public function testSavingOneSettingKeepsTheRest(): void
    {
        $repository = SiteRepository::createFor($this->site(), 'octo/shop', 'main');
        $repository->update(['deploy_script' => 'echo hi', 'run_composer' => true, 'keep_releases' => 7]);

        app(SaveDeploySettings::class)->run($repository->fresh(), ['auto_deploy' => true, 'repository' => 'evil/other']);

        $repository->refresh();
        $this->assertSame([true, 'echo hi', true, 7, 'octo/shop'], [$repository->auto_deploy, $repository->deploy_script, $repository->run_composer, $repository->keep_releases, $repository->repository]);
    }

    public function testARefusedRollbackKeepsTheSite(): void
    {
        $site = $this->site(['last_error' => 'old']);
        SiteRepository::createFor($site, 'octo/shop', 'main')->update(['deploy_key_fingerprint' => 'SHA256:x']);
        $this->agent->connectRepository('shop');
        $this->agent->release('shop', '20260101000000', str_repeat('a', 40));
        $this->agent->release('shop', '20260102000000', str_repeat('b', 40), active: true);
        $site = $site->fresh();
        $before = $this->rows();

        $this->assertRethrows(AgentNotFound::class, fn () => app(RollbackSite::class)->run($site, '20260102000000'));
        $this->refuse('site.rollback');
        $this->assertRethrows(AgentConflict::class, fn () => app(RollbackSite::class)->run($site, '20260101000000'));
        $this->assertEquals($before, $this->rows());
        $this->assertCount(1, $this->submitted('site.rollback'));
    }

    public function testARefusedWorkerListKeepsTheRows(): void
    {
        $site = $this->site();
        $site->workers()->create(['worker_id' => 'q', 'kind' => SiteWorker::CUSTOM, 'command' => 'run', 'processes' => 1, 'memory_mb' => 128, 'status' => SiteWorker::ACTIVE]);
        $before = $this->rows();
        $this->refuse('site.workers');

        $this->assertRethrows(AgentConflict::class, fn () => app(SaveWorkers::class)->run($site, collect()));
        $this->assertEquals($before, $this->rows());
    }

    public function testARefusedCronListKeepsTheRows(): void
    {
        $site = $this->site();
        $site->cronJobs()->create(['job_id' => 'a', 'schedule' => '@daily', 'command' => 'run', 'enabled' => true, 'status' => SiteCronJob::ACTIVE]);
        $before = $this->rows();
        $this->refuse('site.cron');

        $this->assertRethrows(AgentConflict::class, fn () => app(SaveCronJobs::class)->run($site, collect(), true));
        $this->assertEquals($before, $this->rows());
    }

    public function testABusySiteRefusesTheActionsItsPageRefuses(): void
    {
        $site = $this->site();
        SiteRepository::createFor($site, 'octo/shop', 'main');
        AgentJob::query()->forceCreate(['command' => 'site.php', 'status' => AgentJob::RUNNING, 'related_type' => $site->getMorphClass(), 'related_id' => $site->id, 'params' => []]);
        $site = $site->fresh();
        $before = $this->rows();

        foreach ([
            fn () => app(ChangeDomains::class)->run($site, ['a.example.com']),
            fn () => app(SaveSiteSecurity::class)->run($site, []),
            fn () => app(ConnectRepository::class)->run($site, 'octo/other', 'main'),
            fn () => app(RollbackSite::class)->run($site, '20260101000000'),
            fn () => app(SaveWorkers::class)->run($site, collect()),
            fn () => app(SaveCronJobs::class)->run($site, collect()),
        ] as $i => $run) {
            // A rollback asks for the releases first, and its site has none.
            $this->assertRethrows($i === 3 ? AgentNotFound::class : AgentConflict::class, $run);
        }
        $this->assertEquals($before, $this->rows());
        $this->assertSame([], array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit'));
    }

    public function testABusySiteRefusesARollbackToAKeptRelease(): void
    {
        $site = $this->site();
        SiteRepository::createFor($site, 'octo/shop', 'main')->update(['deploy_key_fingerprint' => 'SHA256:x']);
        $this->agent->connectRepository('shop');
        $this->agent->release('shop', '20260101000000', str_repeat('a', 40));
        AgentJob::query()->forceCreate(['command' => 'site.php', 'status' => AgentJob::RUNNING, 'related_type' => $site->getMorphClass(), 'related_id' => $site->id, 'params' => []]);

        $this->assertRethrows(AgentConflict::class, fn () => app(RollbackSite::class)->run($site->fresh(), '20260101000000'));
        $this->assertSame([], $this->submitted('site.rollback'));
    }

    public function testSiteErrors(): void
    {
        $this->site();
        $good = ['name' => 'blog', 'domain' => 'blog.com', 'type' => Site::STATIC, 'www' => true];
        $this->assertSame([], Site::errors($good));
        $this->assertSame(['name', 'domain', 'type'], array_keys(Site::errors([])));
        $this->assertSame(['name', 'domain', 'type', 'www'], array_keys(Site::errors(['name' => null, 'domain' => ['x'], 'type' => ['x'], 'www' => ['x']])));
        $this->assertSame(['name', 'domain'], array_keys(Site::errors(['name' => str_repeat('a', 25), 'domain' => str_repeat('a.', 3000).'com'] + $good)));
        $this->assertSame(__('zimam.sites.validation.name_taken'), Site::errors(['name' => 'shop'] + $good)['name']);
        $this->assertSame(__('zimam.sites.validation.reserved'), Site::errors(['name' => 'zimam'] + $good)['name']);
        $this->assertSame(__('zimam.sites.validation.name'), Site::errors(['name' => 'Shop!'] + $good)['name']);
        $this->assertSame(__('zimam.sites.validation.domain_taken'), Site::errors(['domain' => 'Shop.Example.com'] + $good)['domain']);
        $this->assertSame(__('zimam.sites.validation.domain'), Site::errors(['domain' => '   .  '] + $good)['domain']);
        Domain::query()->update(['hostname' => 'www.blog.com']);
        $this->assertSame(__('zimam.sites.validation.www_taken', ['domain' => 'blog.com']), Site::errors($good)['www']);
        $this->assertSame(['php_version'], array_keys(Site::errors(['type' => Site::PHP, 'www' => false] + $good)));
        $this->assertSame(['php_version'], array_keys(Site::errors(['type' => Site::PHP, 'php_version' => '5.6', 'www' => false] + $good)));
        $this->assertSame([], Site::errors(['type' => Site::PHP, 'php_version' => '8.5', 'www' => false] + $good));
    }

    public function testBlankTextIsNotAYesOrNo(): void
    {
        $site = $this->site();
        $new = ['name' => 'blog', 'domain' => 'blog.com', 'type' => Site::STATIC];
        $job = ['job_id' => 'a', 'schedule' => '@daily', 'command' => 'run'];
        foreach (['', '  ', "\0"] as $blank) {
            $this->assertSame(['www'], array_keys(Site::errors(['www' => $blank] + $new)));
            $this->assertSame(['enabled'], array_keys(SiteCronJob::errors(['enabled' => $blank] + $job, $site, null)));
        }
    }

    public function testDomainNewNameError(): void
    {
        $site = $this->site();
        $this->assertNull(Domain::newNameError(' New.Example.com ', $site));
        $this->assertNull(Domain::newNameError('new.example.com', null));
        $this->assertSame(__('zimam.domains.validation.main'), Domain::newNameError('shop.example.com', $site));
        $this->assertSame(__('zimam.domains.validation.taken'), Domain::newNameError('shop.example.com', null));
        foreach (['', '   ', 'not a domain', str_repeat('a', 300).'.com', str_repeat('a.', 3000).'com'] as $bad) {
            $this->assertSame(__('zimam.domains.validation.invalid'), Domain::newNameError($bad, $site));
        }
    }

    public function testWorkerErrors(): void
    {
        $site = $this->site();
        $good = ['worker_id' => 'q', 'kind' => SiteWorker::LARAVEL_QUEUE, 'processes' => '2', 'memory_mb' => 128, 'connection' => '', 'queues' => 'a,b', 'tries' => null, 'max_time' => 0];
        $this->assertSame([], SiteWorker::errors($good, $site, null));
        $this->assertSame(['worker_id', 'kind', 'processes', 'memory_mb'], array_keys(SiteWorker::errors([], $site, null)));
        $array = array_fill_keys(['worker_id', 'processes', 'memory_mb', 'connection', 'queues', 'tries', 'timeout', 'sleep', 'max_time', 'backoff'], ['x']);
        $this->assertSame(array_keys($array), array_keys(SiteWorker::errors(array_merge($good, $array), $site, null)));
        $this->assertSame(['kind'], array_keys(SiteWorker::errors(['kind' => ['x']] + $good, $site, null)));
        $this->assertSame(['command'], array_keys(SiteWorker::errors(['kind' => SiteWorker::CUSTOM] + $good, $site, null)));
        foreach ([null, ['x'], str_repeat('a', SiteWorker::COMMAND_MAX_BYTES + 1), "a\nb"] as $command) {
            $this->assertSame(['command'], array_keys(SiteWorker::errors(['kind' => SiteWorker::CUSTOM, 'command' => $command] + $good, $site, null)));
        }
        $this->assertSame(['worker_id', 'queues', 'max_time'], array_keys(SiteWorker::errors(['worker_id' => str_repeat('a', 17), 'queues' => 'a b', 'max_time' => 5] + $good, $site, null)));
        $worker = $site->workers()->create(['worker_id' => 'q', 'kind' => SiteWorker::CUSTOM, 'command' => 'run', 'processes' => 1, 'memory_mb' => 128, 'status' => SiteWorker::ACTIVE]);
        $this->assertSame(__('zimam.workers.validation.worker_id_taken'), SiteWorker::errors($good, $site, null)['worker_id']);
        $this->assertSame([], SiteWorker::errors($good, $site, $worker));
    }

    public function testCronJobErrors(): void
    {
        $site = $this->site();
        $good = ['job_id' => 'a', 'schedule' => '@daily', 'command' => 'run', 'enabled' => true];
        $this->assertSame([], SiteCronJob::errors($good, $site, null));
        $this->assertSame(['job_id', 'schedule', 'command'], array_keys(SiteCronJob::errors([], $site, null)));
        foreach ([null, ['x'], str_repeat('a', 5000)] as $bad) {
            $this->assertSame(['job_id', 'schedule', 'command', 'enabled'], array_keys(SiteCronJob::errors(array_fill_keys(array_keys($good), $bad), $site, null)));
        }
        $this->assertSame(__('zimam.schedule.validation.job_id_reserved'), SiteCronJob::errors(['job_id' => SiteCronJob::RESERVED_ID] + $good, $site, null)['job_id']);
        $job = $site->cronJobs()->create($good + ['status' => SiteCronJob::ACTIVE]);
        $this->assertSame(__('zimam.schedule.validation.job_id_taken'), SiteCronJob::errors($good, $site, null)['job_id']);
        $this->assertSame([], SiteCronJob::errors($good, $site, $job));
    }
}
