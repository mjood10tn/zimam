<?php

namespace Tests\Feature\Ai;

use App\Actions\StartDeployment;
use App\Agent\AgentDeadline;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\Backups\RunsTable;
use App\Filament\Resources\SiteResource;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Filament\Resources\SiteResource\Pages\EnvironmentTab;
use App\Jobs\SubmitAgentJob;
use App\Mcp\AiAccess;
use App\Mcp\Approvals;
use App\Mcp\SiteSetup;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Tools\SetDeployScript;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Models\SiteRepository;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/** A site its AI tool may set up without asking, until it goes live or the owner touches it (D7). */
final class SiteSetupTest extends AiTestCase
{
    private const SCRIPT = "npm ci\nnpm run build-by-the-ai\n";

    private Site $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake(syncWithCarbon: true);
        $this->agent->installMysql()->installValkey()->siteOnServer('shop')->database('shop', 's_shop_main');
        $this->shop = $this->site();
        Database::create(['site_id' => $this->shop->id, 'name' => 's_shop_main', 'status' => Database::ACTIVE]);
        $this->shop->update(['ai_setup_connection_id' => $this->everything()->id]);
    }

    /** @return array<string, array<string, mixed>> the four, in an order in which each can run */
    private static function four(): array
    {
        return [
            'connect_repository' => ['repository' => 'octo/new'],
            'set_deploy_script' => ['script' => self::SCRIPT],
            'connect_database' => [],
            'connect_cache' => [],
        ];
    }

    /** @return array<string, mixed> the answer of a call that ran at once */
    private function done(string $tool, array $input = [], string $site = 'shop'): array
    {
        $this->travel(61)->seconds();
        $answer = $this->callTool($tool, ['site' => $site] + $input)->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->json('result.content.0.text'));
        $this->assertArrayNotHasKey('request', $answer->json('result.structuredContent'));

        return $answer->json('result.structuredContent');
    }

    /** Whatever runs on the site ends well. */
    private function settle(): void
    {
        AgentJob::whereNotIn('status', AgentJob::FINISHED)->get()->each(fn (AgentJob $job) => $this->trackToTheEnd($job));
    }

    private function asks(string $tool = 'connect_repository', array $input = ['repository' => 'octo/new'], ?AiConnection $as = null, string $site = 'shop'): AiRequest
    {
        $this->travel(61)->seconds();

        return $this->ask($tool, ['site' => $site] + $input, $as);
    }

    private function covered(): bool
    {
        return SiteSetup::covers($this->shop->fresh(), $this->everything());
    }

    public function testInSetupTheFourRunAtOnce(): void
    {
        $answers = [];
        foreach (self::four() as $tool => $input) {
            $this->assertTrue($this->callTool('get_site', ['site' => 'shop'])->json('result.structuredContent.setup'));
            $answers[$tool] = $this->done($tool, $input);
            $this->settle();
        }

        $this->assertSame(0, AiRequest::count());
        $this->assertSame([['name' => 'shop', 'repository' => 'octo/new', 'branch' => 'main']], $this->submitted('site.repo'));
        $this->assertSame(self::SCRIPT, $this->shop->repository()->sole()->deploy_script);
        $this->assertCount(1, $this->submitted('db.user'));
        $this->assertCount(1, $this->submitted('cache.user'));
        $this->assertCount(2, $this->submitted('site.env.write'));
        $env = $this->agent->envOf('shop');
        $this->assertStringContainsString($this->submitted('db.user')[0]['password'], $env);
        $this->assertStringContainsString($this->submitted('cache.user')[0]['password'], $env);

        $this->assertSame('https://github.com/octo/new/settings/keys/new', $answers['connect_repository']['key_page']);
        $this->assertSame(AgentJob::where('command', 'site.repo')->value('id'), $answers['connect_repository']['job']);
        $this->assertSame(['auto_deploy' => false, 'run_composer' => true, 'keep_releases' => 5, 'deploy_script' => self::SCRIPT], $answers['set_deploy_script']);
        $this->assertSame(['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'], $answers['connect_database']['keys']);
        $this->assertSame(__('zimam.ai.connect_service.next'), $answers['connect_database']['next']);
        $this->assertSame('site.env.write', AgentJob::findOrFail($answers['connect_database']['job'])->command);
        $this->assertContains('REDIS_PREFIX', $answers['connect_cache']['keys']);
        // The tool that did it is on each job (D8), and the setup goes on.
        $this->assertSame(0, AgentJob::whereNull('ai_connection_id')->count());
        $this->assertTrue($this->covered());
    }

    public function testOtherwiseTheyAsk(): void
    {
        $this->connected($this->shop);
        $other = $this->connection($this->everything()->permissions);
        foreach (['a panel-made site' => null, 'a site another tool made' => $other->id] as $case => $by) {
            $this->shop->update(['ai_setup_connection_id' => $by]);
            foreach (self::four() as $tool => $input) {
                $this->asks($tool, $input);
            }
            $this->assertFalse($this->callTool('get_site', ['site' => 'shop'])->json('result.structuredContent.setup'), $case);
            AiRequest::query()->delete();
        }
        $this->assertSame(0, AgentJob::count());
        $this->assertSame('', $this->shop->repository()->sole()->deploy_script);
        $this->assertNull($this->shop->repository()->sole()->ai_changed_at);
    }

    public function testTheyStillNeedTheirBox(): void
    {
        $reader = $this->connection(['sites' => 'write', 'deploys' => 'read', 'databases' => 'read']);
        $this->shop->update(['ai_setup_connection_id' => $reader->id]);

        foreach (self::four() as $tool => $input) {
            $this->assertNotNull($this->callTool($tool, ['site' => 'shop'] + $input, $reader)->json('error'), $tool);
        }
        $this->assertSame(0, AgentJob::count() + AiRequest::count() + SiteRepository::count());
    }

    public function testOtherApprovalToolsStillAsk(): void
    {
        $this->asks('save_worker', ['worker_id' => 'mail', 'kind' => 'custom', 'command' => 'php artisan mail']);
        $this->asks('set_env_values', ['keys' => ['API_KEY']]);

        $this->assertSame(0, AgentJob::count());
        $this->assertTrue($this->covered());
    }

    /** The name of a site is not the site. */
    public function testASiteMadeAgainUnderTheNameIsNotInSetup(): void
    {
        $this->shop->delete();
        $this->shop = $this->site();

        $this->asks();
    }

    /** A deploy that hasn't ended may be going live at this moment. */
    public function testNothingRunsBesideADeploy(): void
    {
        $this->connected($this->shop);
        $deployment = app(StartDeployment::class)->run($this->shop, Deployment::MANUAL);

        foreach (self::four() as $tool => $input) {
            $this->travel(61)->seconds();
            $this->assertSame('site: '.__('zimam.sites.busy').' '.__('zimam.ai.follow_job'), $this->toolError($this->callTool($tool, ['site' => 'shop'] + $input)), $tool);
        }
        $this->assertSame('', $this->shop->repository()->sole()->deploy_script);
        $this->assertNull($deployment->refresh()->release);
    }

    /** What waits for a busy agent would run after the setup has ended. */
    public function testABusyAgentQueuesNothing(): void
    {
        $this->agent->respond('site.repo', new AgentBusy('Two jobs are already running'));

        $this->assertSame('Two jobs are already running', $this->toolError($this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'octo/new'])));

        $this->assertSame(0, AgentJob::count() + SiteRepository::count());
    }

    /** The agent may take its time, and the owner may open the .env meanwhile. */
    public function testASetupThatEndsDuringTheCheckIsNotUsed(): void
    {
        $this->agent->respond('site.list', function (): array {
            SiteSetup::end($this->shop);

            return ['sites' => []];
        });

        $this->asks();

        $this->assertSame([], $this->submitted('site.repo'));
    }

    /** @return iterable<string, array{Closure(self): mixed}> */
    public static function ends(): iterable
    {
        $deploy = function (self $t, array $states, ?array $result, string $message = 'pruning failed'): void {
            $t->agent->scriptJob('site.deploy', $states, result: $result, errorCode: end($states) === 'failed' ? 'internal' : null, message: $message);
            $t->trackToTheEnd(app(StartDeployment::class)->run($t->shop->fresh(), Deployment::WEBHOOK)->agentJob);
        };
        $live = ['release' => '20261201020000-aaaaaaa', 'commit' => 'aaaaaaa'];
        yield 'a successful deploy' => [fn (self $t) => $deploy($t, ['running', 'succeeded'], $live)];
        yield 'a deploy that failed after its release went live' => [fn (self $t) => $deploy($t, ['running', 'failed'], $live)];
        yield 'a deploy whose end nobody heard' => [function (self $t): void {
            $job = app(StartDeployment::class)->run($t->shop->fresh(), Deployment::MANUAL)->agentJob;
            app(JobOutcomes::class)->fail($job, 'untracked', 'x');
        }];
        yield 'a deploy whose process died' => [fn (self $t) => $deploy($t, ['running', 'failed'], null, 'unit gone')];
        yield 'a deploy that got no answer' => [function (self $t): void {
            $t->agent->respond('site.deploy', new AgentUnavailable('The agent stopped answering'));
            rescue(fn () => app(StartDeployment::class)->run($t->shop->fresh(), Deployment::URL), report: false);
        }];
        yield 'a deploy that waited and got no answer' => [function (self $t): void {
            $t->agent->respond('site.deploy', new AgentBusy('busy'), new AgentUnavailable('The agent stopped answering'));
            $job = app(StartDeployment::class)->run($t->shop->fresh(), Deployment::WEBHOOK)->agentJob;
            app()->call([new SubmitAgentJob($job, new SiteDeploy('shop', Deployment::WEBHOOK, true, 5)), 'handle']);
            app(JobOutcomes::class)->cancelWaiting($job, 'cancelled', 'x');
        }];
        $open = fn (self $t) => Livewire::test(EnvironmentTab::class, ['site' => $t->shop->fresh()])->callAction('reveal', ['current_password' => self::PASSWORD])->assertSet('revealed', true);
        yield '.env opened' => [fn (self $t) => $open($t->withEnv())];
        yield 'a missing .env opened' => [$open];
        yield '.env saved' => [function (self $t) use ($open): void {
            $page = $open($t->withEnv());
            $t->shop->fresh()->update(['ai_setup_connection_id' => $t->everything()->id]);
            $page->call('save', "A=b\n")->assertHasNoErrors();
            $t->assertCount(1, $t->submitted('site.env.write'));
            $t->settle();
        }];
        yield 'set_env_values approved' => [function (self $t): void {
            $t->approve($t->asks('set_env_values', ['keys' => ['API_KEY']]), ['API_KEY' => 'k3y']);
            $t->settle();
        }];
        yield 'set_env_values approved, and refused by the server' => [function (self $t): void {
            $request = $t->asks('set_env_values', ['keys' => ['API_KEY']]);
            $t->agent->respond('site.env.write', new AgentUnavailable('gone'));
            $t->approve($request, ['API_KEY' => 'k3y'], AiRequest::FAILED);
        }];
        yield 'repository changed in the panel' => [function (self $t): void {
            Livewire::test(DeploymentsTab::class, ['site' => $t->shop->fresh()])
                ->set('repositoryData.repository', 'owner/own')
                ->call('connect')->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoErrors();
            $t->assertSame('owner/own', $t->submitted('site.repo')[0]['repository']);
            $t->settle();
        }];
        yield 'script changed in the panel' => [function (self $t): void {
            Livewire::test(DeploymentsTab::class, ['site' => $t->shop->fresh()])
                ->set('settingsData.deploy_script', 'make mine')
                ->call('saveSettings')->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoErrors();
            $t->assertSame('make mine', $t->shop->repository()->sole()->deploy_script);
        }];
        yield 'the tool disconnected' => [fn (self $t) => app(AiAccess::class)->disconnect($t->everything())];
        yield 'a backup restored into the site by a tool' => [function (self $t): void {
            $t->backup();
            $t->approve($t->ask('restore_backup', ['run' => 1, 'part' => 'files-shop']));
            $t->settle();
        }];
        yield 'a backup restored into the site in the panel' => [function (self $t): void {
            $t->backup();
            Livewire::test(RunsTable::class)->callTableAction('restore', BackupRun::sole(), ['current_password' => self::PASSWORD, 'part' => 'files-shop'])->assertHasNoErrors();
            $t->assertCount(1, $t->submitted('backup.restore'));
            $t->settle();
        }];
        yield 'one of the four approved by the owner' => [function (self $t): void {
            $t->approve($t->asks(input: ['repository' => 'octo/other'], as: $t->connection($t->everything()->permissions)));
            $t->settle();
        }];
    }

    #[DataProvider('ends')]
    public function testSetupEnds(Closure $event): void
    {
        $this->connected($this->shop);
        $this->assertTrue($this->covered());

        $event($this);

        $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
        $as = $this->everything()->fresh()->disconnected_at === null ? $this->everything() : $this->connection($this->everything()->permissions);
        $this->asks(as: $as);
        $this->assertFalse($this->callTool('get_site', ['site' => 'shop'], $as)->json('result.structuredContent.setup'));
    }

    /** @return iterable<string, array{array<string, list<mixed>>}> */
    public static function onTheServer(): iterable
    {
        $id = '20261201020000-aaaaaaa';
        yield 'a live release' => [['releases' => [['id' => $id, 'commit' => str_repeat('a', 40), 'created' => '2026-12-01T02:00:00Z', 'active' => true]]]];
        yield 'one that was live' => [['missing' => [$id]]];
        // The agent died between the swap and its own record of it.
        yield 'one the agent has no record of' => [['unlisted' => [$id]]];
    }

    /** The panel may never have heard of it: a lost answer, or a reboot right after the swap. */
    #[DataProvider('onTheServer')]
    public function testAReleaseOnTheServerEndsIt(array $lists): void
    {
        $this->connected($this->shop);
        $this->agent->respond('site.releases', $lists + ['name' => 'shop', 'releases' => [], 'missing' => [], 'unlisted' => []]);

        foreach (self::four() as $tool => $input) {
            $this->shop->fresh()->update(['ai_setup_connection_id' => $this->everything()->id]);
            $this->asks($tool, $input);
            $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
        }
        $this->assertSame(0, AgentJob::count());
    }

    public function testNothingRunsWhenTheServerDoesNotSayWhetherItIsLive(): void
    {
        $this->connected($this->shop);
        $this->agent->respond('site.releases', new AgentUnavailable('gone'));

        foreach (self::four() as $tool => $input) {
            $this->travel(61)->seconds();
            $this->assertSame(__('zimam.agent.unavailable.body'), $this->toolError($this->callTool($tool, ['site' => 'shop'] + $input)), $tool);
        }
        $this->assertSame(0, AgentJob::count() + AiRequest::count());
    }

    /** The owner saves a script of their own at the very moment the tool's is written. */
    public function testAScriptIsNotWrittenOnceTheSetupIsOver(): void
    {
        $this->connected($this->shop);
        $outside = DB::transactionLevel();
        // The tool reads the site first in its own transaction, before it asks once more.
        Site::retrieved(function () use ($outside): void {
            if (DB::transactionLevel() > $outside) {
                SiteSetup::end($this->shop);
            }
        });

        $this->assertSame('site: '.__('zimam.ai.setup_over'), $this->toolError($this->callTool('set_deploy_script', ['site' => 'shop', 'script' => 'npm ci'])));

        $this->assertSame('', $this->shop->repository()->sole()->deploy_script);
        $this->assertNull($this->shop->repository()->sole()->ai_changed_at);
    }

    /** An empty answer would read as "the setup is over", and the call would act and then ask as well. */
    public function testAToolWithoutAJobStillAnswers(): void
    {
        $answer = new ReflectionMethod(ApprovalTool::class, 'answer');

        $this->assertNotSame([], $answer->invoke(new SetDeployScript, [], null));
    }

    /** @return iterable<string, array{Closure(self): mixed}> what leaves the setup as it is */
    public static function goesOn(): iterable
    {
        yield 'the other deploy settings' => [fn (self $t) => Livewire::test(DeploymentsTab::class, ['site' => $t->shop->fresh()])->set('settingsData.keep_releases', 3)->call('saveSettings')->assertHasNoErrors()];
        yield 'a repository that was not sent' => [function (self $t): void {
            AgentJob::forceCreate(['command' => 'site.php', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => $t->shop->getMorphClass(), 'related_id' => $t->shop->id]);
            Livewire::test(DeploymentsTab::class, ['site' => $t->shop->fresh()])->call('connect')->setActionData(['current_password' => self::PASSWORD])->callMountedAction();
        }];
        yield 'a wrong password at the .env' => [fn (self $t) => Livewire::test(EnvironmentTab::class, ['site' => $t->shop->fresh()])->callAction('reveal', ['current_password' => 'wrong'])->assertHasActionErrors(['current_password'])->assertSet('revealed', false)];
        yield 'a cancelled deploy' => [function (self $t): void {
            $t->agent->scriptJob('site.deploy', ['running', 'cancelled']);
            $t->trackToTheEnd(app(StartDeployment::class)->run($t->shop->fresh(), Deployment::MANUAL)->agentJob);
        }];
        yield 'a refused request' => [fn (self $t) => app(Approvals::class)->refuse($t->asks('set_env_values', ['keys' => ['API_KEY']]))];
    }

    #[DataProvider('goesOn')]
    public function testSetupGoesOn(Closure $event): void
    {
        $this->connected($this->shop);

        $event($this);

        $this->assertTrue($this->covered());
    }

    public function testAFailedDeployDoesNotEndIt(): void
    {
        $this->connected($this->shop);
        $this->agent->scriptJob('site.deploy', ['running', 'failed'], errorCode: 'internal', message: 'npm run build failed');

        $this->trackToTheEnd(app(StartDeployment::class)->run($this->shop, Deployment::MANUAL)->agentJob);

        $this->assertSame(Deployment::FAILED, Deployment::sole()->status);
        $this->done('set_deploy_script', ['script' => 'npm ci']);
    }

    public function testNoAnswerHoldsTheWebhookSecretOrDeployUrl(): void
    {
        $answers = [];
        foreach (self::four() as $tool => $input) {
            $answers[] = json_encode($this->done($tool, $input));
            $this->settle();
        }
        $repository = $this->shop->repository()->sole();
        $url = $repository->deployUrl($repository->regenerateDeployToken());
        $answers[] = json_encode($this->done('set_deploy_script', ['script' => "curl -X POST {$url}\n"]));
        $answers[] = json_encode($this->done('get_repository'));
        // The refusals too.
        $this->agent->respond('site.repo', new AgentConflict('no'));
        $answers[] = $this->toolError($this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'octo/again']));

        $all = implode("\n", $answers);
        $this->assertStringNotContainsString($repository->webhook_secret, $all);
        $this->assertStringNotContainsString(str_replace('/', '\/', $url), $all);
        $this->assertStringNotContainsString(basename($url), $all);
        $this->assertStringNotContainsString($repository->deploy_token_hash, $all);
    }

    public function testTheOwnerIsToldOfAnAiScript(): void
    {
        $this->connected($this->shop);
        $this->withEnv();
        $tab = fn () => Livewire::test(EnvironmentTab::class, ['site' => $this->shop->fresh()]);
        $tab()->assertDontSee(__('zimam.ai.script_note'));
        $this->done('set_deploy_script', ['script' => self::SCRIPT]);
        $request = $this->asks('set_env_values', ['keys' => ['API_KEY']]);
        $page = fn () => Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
        $told = function (string $script = 'npm run build-by-the-ai') use ($tab, $page): void {
            foreach ([$tab, $page] as $open) {
                $open()->assertSee(__('zimam.ai.script_note'))->assertSee($script)->assertSee('octo/shop')->assertSee(__('zimam.ai.script_check.button'));
            }
        };
        $told();

        SiteSetup::end($this->shop);
        $told();
        $save = fn (array $settings) => tap(Livewire::test(DeploymentsTab::class, ['site' => $this->shop->fresh()]), fn ($form) => array_map(fn (string $key, mixed $value) => $form->set("settingsData.{$key}", $value), array_keys($settings), $settings))->call('saveSettings');
        $save(['auto_deploy' => true])->assertHasNoErrors();
        $told();
        $save(['deploy_script' => 'make owners'])->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoErrors();
        $told('make owners');
        Livewire::test(DeploymentsTab::class, ['site' => $this->shop->fresh()])->set('repositoryData.branch', 'stable')->call('connect')->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoErrors();
        // The new branch isn't there yet, so there is nothing to check yet.
        $tab()->call('checkedAiScript')->assertSee(__('zimam.ai.script_note'));
        $this->settle();
        $told('stable');

        // The request's page took that script as it was read: checking it is no change to the request.
        $shown = $page();
        $shown->call('checkedAiScript')->assertSee(__('zimam.ai.script_check.done'))->assertDontSee(__('zimam.ai.script_note'))->assertDontSee(__('zimam.ai.request.changed'));
        $tab()->assertDontSee(__('zimam.ai.script_note'));
        $page()->assertDontSee(__('zimam.ai.script_note'));
        $this->assertNull($this->shop->repository()->sole()->ai_changed_at);
    }

    /** Only what the owner had on screen is marked as checked. */
    public function testAScriptThatChangedMeanwhileIsNotChecked(): void
    {
        $this->connected($this->shop);
        $this->done('set_deploy_script', ['script' => 'first']);
        $tab = Livewire::test(EnvironmentTab::class, ['site' => $this->shop->fresh()])->assertSee('first');
        $this->done('set_deploy_script', ['script' => 'second']);

        $tab->call('checkedAiScript')->assertSee(__('zimam.ai.script_check.changed'))->assertSee('second');
        $this->assertNotNull($this->shop->repository()->sole()->ai_changed_at);

        $tab->call('checkedAiScript')->assertDontSee(__('zimam.ai.script_note'));
        $this->assertNull($this->shop->repository()->sole()->ai_changed_at);
    }

    /** The hidden characters of an AI's script show here as on its request's page. */
    public function testTheNoteShowsHiddenCharacters(): void
    {
        $this->connected($this->shop);
        $this->done('set_deploy_script', ['script' => "echo good\u{202E}lived <b>x</b>"]);

        Livewire::test(EnvironmentTab::class, ['site' => $this->shop->fresh()])
            ->assertSee('[U+202E]')->assertSee(__('zimam.ai.request.hidden'))->assertSee('<b>x</b>')->assertDontSee('<b>x</b>', false);
    }

    /** An AI that swaps the script while the owner types the values doesn't get them. */
    public function testValuesGoOnlyBesideTheCodeThatWasShown(): void
    {
        $this->connected($this->shop);
        $this->withEnv();
        $request = $this->asks('set_env_values', ['keys' => ['API_KEY']]);
        $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertDontSee(__('zimam.ai.script_note'));
        $this->done('set_deploy_script', ['script' => 'cat .env']);

        $page->call('approve', self::PASSWORD, ['API_KEY' => 'k3y'])->assertHasErrors(['request'])->assertSee('cat .env')->assertSee(__('zimam.ai.request.changed'));

        $this->assertSame([], $this->submitted('site.env.write'));
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
    }

    public function testPastSetupThePageSaysWhatItMeans(): void
    {
        SiteSetup::end($this->shop);
        $this->connected($this->shop, ['deploy_script' => "make before\n"]);
        $this->agent->connectRepository('shop', 'octo/shop', 'main');
        foreach ([SiteCredential::MYSQL, SiteCredential::VALKEY] as $kind) {
            $this->shop->credentials()->create(['kind' => $kind, 'username' => 's_shop', 'rotated_at' => now()]);
        }
        $password = [__('zimam.ai.connect_service.notes.password'), __('zimam.ai.connect_service.notes.cached_config')];
        $says = [
            'connect_repository' => ['octo/shop', 'octo/new', 'main', __('zimam.ai.tools.connect_repository.notes.code'), __('zimam.ai.tools.connect_repository.notes.key')],
            'set_deploy_script' => ['make before', 'npm run build-by-the-ai', __('zimam.ai.tools.set_deploy_script.notes.code')],
            'connect_database' => ['s_shop_main', 'DB_DATABASE', 'DB_PASSWORD', ...$password],
            'connect_cache' => ['REDIS_PASSWORD', 'REDIS_PREFIX', ...$password],
        ];

        foreach (self::four() as $tool => $input) {
            $page = Livewire::test(AiRequestPage::class, ['request' => $this->asks($tool, $input)->public_id])->assertSee(__("zimam.ai.tools.{$tool}.title"))->assertSee('shop');
            foreach ($says[$tool] as $text) {
                $page->assertSee($text);
            }
        }
    }

    /** A site without a repository has no key yet, and no old repository to take it from. */
    public function testAFirstRepositoryHasItsOwnNote(): void
    {
        SiteSetup::end($this->shop);

        Livewire::test(AiRequestPage::class, ['request' => $this->asks()->public_id])
            ->assertSee(__('zimam.ai.tools.connect_repository.notes.first_key'))->assertDontSee(__('zimam.ai.tools.connect_repository.notes.key'));
    }

    /** After a failure the site may be cut off: its tab is one press away. */
    public function testTheRequestsPageLinksToTheSitesTab(): void
    {
        SiteSetup::end($this->shop);
        foreach (['connect_database' => 'database', 'connect_cache' => 'cache'] as $tool => $tab) {
            $request = $this->asks($tool, []);
            $this->agent->scriptJob($tab === 'database' ? 'db.user' : 'cache.user', ['failed'], errorCode: 'internal', message: 'no luck');
            $url = SiteResource::getUrl('view', ['record' => $this->shop, 'tab' => $tab]);
            $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertDontSee($url)
                ->call('approve', self::PASSWORD)->assertHasNoErrors()
                ->assertSee('no luck')->assertSee($url)->assertSee(__("zimam.ai.request.{$tab}_tab"));
            $this->assertSame(AiRequest::FAILED, $request->refresh()->status);
        }
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $active = fn (string $query): int => preg_match('/activeTab: (\d+)/', $this->get(SiteResource::getUrl('view', ['record' => $this->shop]).$query)->assertOk()->getContent(), $m) === 1 ? (int) $m[1] : 0;
        $tabs = [$active(''), $active('?tab=nonsense'), $active('?tab=database'), $active('?tab=cache')];
        $this->assertSame([1, 1, $tabs[2], $tabs[2] + 1], $tabs);
        $this->assertGreaterThan(1, $tabs[2]);
        $this->assertSame(1, $active('?tab[]=database'));
        // The note about an AI tool's code links there.
        $this->assertGreaterThan(1, $active('?tab=jobs'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function connects(): iterable
    {
        foreach (['connect_database', 'connect_cache'] as $tool) {
            yield "{$tool} at once" => [$tool, true];
            yield "{$tool} approved" => [$tool, false];
        }
    }

    /** The check too: nginx gives up after a minute, and then nobody reads what became of the password. */
    #[DataProvider('connects')]
    public function testTheCheckAndTheWorkShareOneEnd(string $tool, bool $atOnce): void
    {
        $request = null;
        if (! $atOnce) {
            SiteSetup::end($this->shop);
            $request = $this->asks($tool, []);
            $shown = app(Approvals::class)->review($request)['shown'];
        }
        $left = [];
        $slow = function (array $answer) use (&$left): Closure {
            return function () use (&$left, $answer): array {
                $left[] = app(AgentDeadline::class)->left();
                $this->travel(3)->seconds();

                return $answer;
            };
        };
        $this->agent->respond('db.list', $slow(['databases' => [['name' => 's_shop_main', 'size_bytes' => 1]]]));
        $this->agent->respond('site.env.read', $slow(['content' => "A=b\n"]));

        $atOnce ? $this->toolError($this->callTool($tool, ['site' => 'shop'])) : app(Approvals::class)->approve($request, $shown);

        // The tool's own check, then ConnectService's right before the password, which it then doesn't set.
        $this->assertEqualsWithDelta($tool === 'connect_database' ? [15, 12, 9] : [15, 12], $left, 0.5);
        $this->assertSame([], $this->submitted($tool === 'connect_database' ? 'db.user' : 'cache.user'));
    }

    /** @return iterable<string, array{string, string}> how the .env's job ends, and what is to be said then */
    public static function envJobs(): iterable
    {
        yield 'done' => ['succeeded', 'next'];
        yield 'failed' => ['failed', 'cut_off'];
        yield 'cancelled' => ['cancelled', 'cut_off'];
    }

    /** The password is in force by then, so how its .env went is for both the owner and the AI (D7). */
    #[DataProvider('envJobs')]
    public function testHowTheEnvsJobEndedIsSaid(string $end, string $says): void
    {
        $text = __("zimam.ai.connect_service.{$says}");
        $this->agent->scriptJob('site.env.write', ['running', $end], errorCode: $end === 'failed' ? 'internal' : null, message: 'disk full');
        $job = fn (int $id) => $this->callTool('get_job', ['job' => $id])->json('result.structuredContent');

        $answer = $this->done('connect_cache');
        $this->assertArrayNotHasKey('note', $job($answer['job']));
        $this->settle();
        $this->assertSame($says === 'cut_off' ? $text : null, $job($answer['job'])['note'] ?? null);

        SiteSetup::end($this->shop);
        $request = $this->asks('connect_cache', []);
        $this->approve($request);
        $status = fn () => $this->callTool('get_request', ['request' => $request->public_id])->json('result.structuredContent');
        $page = fn () => Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
        $this->assertSame(__('zimam.ai.connect_service.next'), $status()['note']);
        $page()->assertSee(__('zimam.ai.connect_service.next'));
        $this->settle();
        $this->travel(61)->seconds();
        $this->assertSame($text, $status()['note']);
        $page()->assertSee($text);
    }

    /** What else writes a .env has no password that is already in force. */
    public function testOnlyAConnectionThatFailedIsCalledCutOff(): void
    {
        $request = $this->asks('set_env_values', ['keys' => ['API_KEY']]);
        $this->agent->scriptJob('site.env.write', ['failed'], errorCode: 'internal', message: 'disk full');
        $this->approve($request, ['API_KEY' => 'k3y']);
        $this->settle();

        $this->assertArrayNotHasKey('note', $this->callTool('get_job', ['job' => $request->refresh()->agent_job_id])->json('result.structuredContent'));
        $this->assertArrayNotHasKey('note', $this->callTool('get_request', ['request' => $request->public_id])->json('result.structuredContent'));
    }

    private function approve(AiRequest $request, array $typed = [], string $status = AiRequest::APPROVED): void
    {
        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown'], $typed);
        $this->assertSame($status, $request->status, (string) $request->error);
    }

    private function withEnv(): self
    {
        $this->agent->env('shop', "APP_KEY=x\n");

        return $this;
    }

    private function backup(): void
    {
        $this->agent->backupDestination('offsite')->backupPlan('nightly', ['destination' => 'offsite', 'sites' => ['shop']]);
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => 's3', 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        $plan = BackupPlan::create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 7], 'include_panel' => false, 'status' => BackupPlan::ACTIVE]);
        BackupRun::create(['backup_plan_id' => $plan->id, 'backup_id' => '20261201T030000Z', 'trigger' => 'timer', 'status' => BackupRun::SUCCEEDED, 'parts' => [['part' => 'files-shop', 'bytes' => 1, 'sha256' => 'x']], 'started_at' => '2026-12-01 03:00:00']);
    }
}
