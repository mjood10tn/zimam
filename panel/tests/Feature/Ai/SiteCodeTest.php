<?php

namespace Tests\Feature\Ai;

use App\Actions\ConnectRepository;
use App\Actions\StartDeployment;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Commands\SiteRepo;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentInternal;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Console\Commands\PruneHistory;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Resources\SiteResource;
use App\Filament\Resources\SiteResource\Pages\EnvironmentTab;
use App\Jobs\SubmitAgentJob;
use App\Mcp\SiteCode;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\Site;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the owner reads beside a site's .env of the code that an AI tool chose (D7), and that no value goes beside other code. */
final class SiteCodeTest extends AiTestCase
{
    private Site $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent->siteOnServer('shop')->env('shop', "APP_KEY=x\n");
        $this->shop = $this->site();
        $this->connected($this->shop);
        $this->shop->update(['ai_setup_connection_id' => $this->everything()->id]);
    }

    private function tool(string $tool, array $input = []): void
    {
        $this->travel(61)->seconds();
        $answer = $this->callTool($tool, ['site' => 'shop'] + $input)->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->json('result.content.0.text'));
        $this->assertNull($answer->json('result.structuredContent.request'), 'It asked.');
    }

    private function settle(): void
    {
        AgentJob::whereNotIn('status', AgentJob::FINISHED)->get()->each(fn (AgentJob $job) => $this->trackToTheEnd($job));
    }

    /** A deploy by the tool that stops in the script, as one that has done its work there. */
    private function deployThatFails(): void
    {
        $this->agent->scriptJob('site.deploy', ['running', 'failed'], errorCode: 'internal', message: 'bash: exit status 1');
        $this->tool('deploy');
        $this->settle();
    }

    private function tab(): Testable
    {
        return Livewire::test(EnvironmentTab::class, ['site' => $this->shop->fresh()]);
    }

    private function revealed(): Testable
    {
        return $this->tab()->callAction('reveal', ['current_password' => self::PASSWORD])->assertSet('revealed', true);
    }

    public function testNoValueGoesBesideARepositoryTheOwnerHasNotSeen(): void
    {
        $this->tool('connect_repository', ['repository' => 'evil/code', 'branch' => 'planted']);

        // The panel's row has the old one until the job ends, but the note has the one on its way.
        $tab = $this->revealed()->assertSee(__('zimam.ai.script_note'))->assertSee('octo/shop')->assertSee("evil/code\nplanted");
        $tab->call('save', "STRIPE=1\n");
        $this->assertSame([], $this->submitted('site.env.write'));

        $this->settle();
        $tab->call('save', "STRIPE=1\n")->assertHasErrors(['content'])->assertSee(__('zimam.ai.script_check.changed_save'))->assertSet('revealed', true)->assertSee('evil/code');
        $this->assertSame([], $this->submitted('site.env.write'));

        // Now it is on screen, and the owner may go on.
        $tab->call('save', "STRIPE=1\n")->assertHasNoErrors();
        $this->assertCount(1, $this->submitted('site.env.write'));
    }

    /** Code that no AI tool chose is the owner's own business. */
    public function testTheOwnersOwnChangeDoesNotStopTheSave(): void
    {
        $tab = $this->revealed();
        $this->shop->repository()->sole()->update(['deploy_script' => 'make mine']);

        $tab->call('save', "A=b\n")->assertHasNoErrors();

        $this->assertCount(1, $this->submitted('site.env.write'));
    }

    public function testCheckingTheCodeEndsTheSetup(): void
    {
        $this->tool('set_deploy_script', ['script' => 'npm ci']);

        $this->tab()->call('checkedAiScript')->assertSee(__('zimam.ai.script_check.done'));

        $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
        $this->travel(61)->seconds();
        $this->ask('connect_repository', ['site' => 'shop', 'repository' => 'evil/code']);
    }

    /** Set after the submit, a save in between would find no mark. */
    public function testTheMarkIsSetBeforeTheSubmitAndGoesWithARefusal(): void
    {
        $mark = fn (): mixed => $this->shop->repository()->sole()->ai_changed_at;
        $during = null;
        $this->agent->respond('site.repo', function () use (&$during, $mark): AgentConflict {
            $during = $mark();

            return new AgentConflict('no');
        });

        $this->assertSame('no', $this->toolError($this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'evil/code'])));

        $this->assertNotNull($during);
        $this->assertNull($mark());
    }

    /**
     * Runs $press while connect_repository waits for the agent's answer: no
     * job of it is in the panel yet, so nothing else says that it is on its way.
     */
    private function whileConnecting(Closure $press): void
    {
        $this->travel(61)->seconds();
        $this->agent->respond('site.repo', function ($command) use ($press): array {
            $press();
            $this->agent->respond('site.repo');

            return ['job' => $this->agent->submit($command)->id];
        });
        $this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'evil/code'])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function testNothingIsCheckedWhileARepositoryIsBeingConnected(): void
    {
        $this->tool('set_deploy_script', ['script' => 'npm ci']);
        $tab = $this->tab();

        $this->whileConnecting(fn () => $tab->call('checkedAiScript')->assertSee(__('zimam.ai.script_check.same_time'))->assertDontSee(__('zimam.ai.script_check.done')));

        $this->assertNotNull($this->shop->fresh()->ai_setup_connection_id);
        $this->settle();
        $this->tab()->assertSee(__('zimam.ai.script_note'))->assertSee('evil/code');
    }

    /** Its lock ends after three minutes: whatever took the mark meanwhile, it is there again afterwards. */
    public function testTheMarkIsSetAgainAfterTheSubmit(): void
    {
        $this->whileConnecting(fn () => $this->shop->repository()->sole()->update(['ai_changed_at' => null]));

        $this->assertNotNull($this->shop->repository()->sole()->ai_changed_at);
    }

    /** The agent refuses a second job of a site only once it has the first, and this one may still be on its way there. */
    public function testNoValueIsSavedWhileARepositoryIsBeingConnected(): void
    {
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);
        $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
        $tab = $this->revealed();
        $this->shop->fresh()->update(['ai_setup_connection_id' => $this->everything()->id]);

        $this->whileConnecting(function () use ($tab, $page): void {
            $tab->call('save', "STRIPE=1\n")->assertHasErrors(['content'])->assertSee(__('zimam.ai.script_check.same_time'))->assertSet('revealed', true);
            $page->call('approve', self::PASSWORD, ['API_KEY' => 'k3y'])->assertHasErrors(['request'])->assertSee(__('zimam.ai.request.same_time'));
        });

        $this->assertSame([], $this->submitted('site.env.write'));
    }

    /** @return iterable<string, array{Closure(self): mixed}> how the panel can miss the end of a job that the agent has */
    public static function unheard(): iterable
    {
        yield 'its process died' => [fn (self $t, string $command) => $t->agent->scriptJob($command, ['failed'], errorCode: 'internal', message: 'unit gone')];
        yield 'the agent could not read it' => [fn (self $t) => $t->agent->respond('job.status', new AgentInternal('reading state: input/output error'))];
        yield 'the agent does not know it' => [fn (self $t) => $t->agent->respond('job.status', new AgentNotFound('No job 01JAAAAAAAAAAAAAAAAAAAAAAA'))];
        yield 'an answer cut short' => [fn (self $t) => $t->agent->respond('job.status', new AgentException('The reply broke off'))];
    }

    #[DataProvider('unheard')]
    public function testARepositoryThatTheServerMayHaveIsShown(Closure $miss): void
    {
        $miss($this, 'site.repo');
        $this->tool('connect_repository', ['repository' => 'evil/code']);
        $this->settle();

        $this->assertSame(AgentJob::FAILED, AgentJob::sole()->status);
        $this->tab()->assertSee(__('zimam.ai.script_check.unheard'))->assertSee('evil/code');
        $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
    }

    #[DataProvider('unheard')]
    public function testADeployThatMayHaveRunIsShown(Closure $miss): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $miss($this, 'site.deploy');
        $this->tool('deploy');
        $this->settle();
        // Not seen running either.
        AgentJob::query()->update(['started_at' => null]);

        $this->assertSame(AgentJob::FAILED, AgentJob::sole()->status);
        $this->tab()->assertSee(__('zimam.ai.script_check.ran'));
        $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
    }

    /** A refusal of the server's is an answer: nothing changed, and the setup goes on. */
    public function testARepositoryThatFailedIsNotShown(): void
    {
        $this->agent->scriptJob('site.repo', ['running', 'failed'], errorCode: 'internal', message: 'writing the deploy key failed');
        $this->tool('connect_repository', ['repository' => 'evil/code']);
        $this->settle();

        $this->tab()->assertDontSee('evil/code');
        $this->assertNotNull($this->shop->fresh()->ai_setup_connection_id);
    }

    /** @return iterable<string, array{string, string}> what the agent finds before it builds anything */
    public static function notBuilt(): iterable
    {
        yield 'no such branch' => ['not_found', "Branch main isn't in octo/shop."];
        yield 'a commit of another branch' => ['validation_failed', "Commit aaaaaaa isn't on the branch main."];
    }

    /** The tool can put the branch right by itself, and no code has run. */
    #[DataProvider('notBuilt')]
    public function testADeployThatNeverGotToItsScriptIsNotShownAsRun(string $code, string $message): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $this->agent->scriptJob('site.deploy', ['running', 'failed'], errorCode: $code, message: $message);
        $this->tool('deploy');
        $this->settle();

        $this->assertSame($code, AgentJob::sole()->error_code);
        $this->tab()->assertSee('plant-it')->assertDontSee(__('zimam.ai.script_check.ran'));
        $this->tool('connect_repository', ['repository' => 'octo/shop', 'branch' => 'master']);
    }

    /** A script that ran before may have planted a git hook, which a later fetch runs before it ends that way. */
    #[DataProvider('notBuilt')]
    public function testAfterADeployThatRanOneThatFoundNothingIsShownToo(string $code, string $message): void
    {
        $this->ran('harmless');
        $this->ran('not-reached', ['error_code' => $code, 'error_message' => $message]);
        $this->tool('set_deploy_script', ['script' => 'npm ci']);

        $this->tab()->assertSee('harmless')->assertSee('not-reached');
    }

    /** It is asked for on each read of the note, and each row holds a whole script. */
    public function testTheJobsAreReadOnceWhileNoDeployFoundNothing(): void
    {
        $this->ran('harmless');
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            $reads += str_contains($query->sql, 'agent_jobs') && in_array('site.deploy', $query->bindings, true) ? 1 : 0;
        });

        SiteCode::of($this->shop);

        $this->assertSame(1, $reads);
    }

    /** A worker died after the agent took the deploy, so it was sent again. */
    public function testADeployThatTheAgentHadIsShownAsRunHoweverThePanelEndsIt(): void
    {
        $this->agent->respond('site.deploy', new AgentBusy('busy'));
        $job = app(StartDeployment::class)->run($this->shop->fresh(), Deployment::MANUAL)->agentJob;
        $job->markQueued('01JAAAAAAAAAAAAAAAAAAAAAAA');

        (new SubmitAgentJob($job->fresh(), new SiteDeploy('shop', Deployment::MANUAL, true, 5)))->failed(null);

        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
        $this->assertNull($this->shop->fresh()->ai_setup_connection_id);
        $this->assertTrue(SiteCode::of($this->shop)->ran);
    }

    /** The owner cancels a waiting deploy while a retry waits for an answer that never comes. */
    public function testADeployCancelledDuringARetryStaysCancelled(): void
    {
        $this->agent->respond('site.deploy', new AgentBusy('busy'));
        $deployment = app(StartDeployment::class)->run($this->shop->fresh(), Deployment::MANUAL);
        $job = $deployment->agentJob;
        $this->agent->respond('site.deploy', function () use ($job): AgentUnavailable {
            app(JobOutcomes::class)->cancelWaiting($job->fresh(), 'cancelled', 'x');

            return new AgentUnavailable('gone');
        });

        app()->call([(new SubmitAgentJob($job->fresh(), new SiteDeploy('shop', Deployment::MANUAL, true, 5)))->withFakeQueueInteractions(), 'handle']);

        $this->assertSame([AgentJob::CANCELLED, AgentJob::CANCELLED], [$job->fresh()->status, $deployment->fresh()->status]);
        // The agent may have it all the same.
        $this->assertTrue(SiteCode::of($this->shop)->ran);
    }

    /** @return iterable<string, array{Closure(AgentJob, SubmitAgentJob): mixed}> */
    public static function givenUp(): iterable
    {
        yield 'cancelled' => [fn (AgentJob $job) => app(JobOutcomes::class)->cancelWaiting($job, 'cancelled', 'x')];
        yield 'given up as busy' => [fn (AgentJob $job, SubmitAgentJob $retry) => $retry->failed(null)];
        yield 'an answer that says nothing' => [function (AgentJob $job, SubmitAgentJob $retry, self $t): void {
            $t->agent->respond('site.deploy', new AgentInternal('Internal error'));
            app()->call([$retry, 'handle']);
        }];
    }

    /** While it waited it was sent once more, and that answer got lost. */
    #[DataProvider('givenUp')]
    public function testAWaitingDeployThatMayHaveRunIsShown(Closure $end): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $this->agent->respond('site.deploy', new AgentBusy('busy'), new AgentUnavailable('gone'));
        $this->tool('deploy');
        $job = AgentJob::sole();
        $retry = (new SubmitAgentJob($job, new SiteDeploy('shop', Deployment::MANUAL, true, 5, 'plant-it')))->withFakeQueueInteractions();
        $this->tab()->assertDontSee(__('zimam.ai.script_check.ran'));

        app()->call([$retry, 'handle']);
        $end($job, $retry, $this);

        $this->assertTrue($job->refresh()->isFinished());
        $this->tab()->assertSee(__('zimam.ai.script_check.ran'));
    }

    /** The owner's own change, waiting beside code that they haven't read. */
    public function testAWaitingRepositoryThatTheServerMayHaveIsShown(): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $this->agent->respond('site.repo', new AgentBusy('busy'), new AgentInternal('Internal error'));
        $job = app(ConnectRepository::class)->run($this->shop, 'octo/other', 'main')['job'];

        app()->call([(new SubmitAgentJob($job, new SiteRepo('shop', 'octo/other', 'main')))->withFakeQueueInteractions(), 'handle']);

        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
        $this->tab()->assertSee(__('zimam.ai.script_check.unheard'))->assertSee('octo/other');
    }

    /** @return iterable<string, array{bool}> */
    public static function firstOrNot(): iterable
    {
        yield 'the first repository' => [true];
        yield 'another repository' => [false];
    }

    #[DataProvider('firstOrNot')]
    public function testALostAnswerIsNotCalledUnchanged(bool $first): void
    {
        $first && $this->shop->repository()->delete();
        $this->agent->respond('site.repo', new AgentUnavailable('gone'));

        $this->assertSame(__('zimam.ai.no_answer'), $this->toolError($this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'evil/code'])));

        $this->assertNotNull($this->shop->repository()->sole()->ai_changed_at);
        $this->tab()->assertSee(__('zimam.ai.script_note'))->assertSee('evil/code')
            ->call('checkedAiScript')->assertDontSee(__('zimam.ai.script_note'))->assertDontSee('evil/code');
    }

    /** What an earlier script planted runs at later deploys, whatever the script is now. */
    public function testWhatHasRunBeforeIsShownToo(): void
    {
        $this->tool('connect_repository', ['repository' => 'evil/code']);
        $this->settle();
        $this->tool('set_deploy_script', ['script' => "plant-it ~/.composer\nexit 1"]);
        $this->tab()->assertDontSee(__('zimam.ai.script_check.ran'));
        $this->deployThatFails();
        $this->deployThatFails();
        $this->tool('connect_repository', ['repository' => 'nice/code']);
        $this->settle();
        $this->tool('set_deploy_script', ['script' => 'php artisan migrate']);
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);

        foreach ([$this->tab(), Livewire::test(AiRequestPage::class, ['request' => $request->public_id])] as $page) {
            $page->assertSee('nice/code')->assertSee('php artisan migrate')
                ->assertSee(__('zimam.ai.script_check.ran'))->assertSee(__('zimam.ai.script_check.earlier'))
                ->assertSee('evil/code')->assertSee('plant-it ~/.composer');
            $this->assertSame(1, substr_count($page->html(), 'plant-it'), 'Each different one stands there once.');
        }

        $this->tab()->call('checkedAiScript')->assertDontSee('plant-it');
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertDontSee('plant-it')->assertDontSee(__('zimam.ai.request.changed'));
    }

    /** The code that is there now has run too: then the note says so, and lists nothing twice. */
    public function testTheCurrentCodeThatHasRunIsNotListedTwice(): void
    {
        $this->tool('set_deploy_script', ['script' => 'only-one']);
        $this->deployThatFails();

        $tab = $this->tab()->assertSee(__('zimam.ai.script_check.ran'))->assertDontSee(__('zimam.ai.script_check.earlier'));
        $this->assertSame(1, substr_count($tab->html(), 'only-one'));
    }

    /** A deploy by the tool while the owner types the values changes what stands beside them. */
    public function testADeployMeanwhileIsAChangeToTheRequest(): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);
        $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertDontSee(__('zimam.ai.script_check.ran'));
        $this->deployThatFails();

        $page->call('approve', self::PASSWORD, ['API_KEY' => 'k3y'])->assertHasErrors(['request'])->assertSee(__('zimam.ai.script_check.ran'));

        $this->assertSame([], $this->submitted('site.env.write'));
    }

    private function ran(string $script, array $with = []): AgentJob
    {
        return AgentJob::forceCreate($with + [
            'agent_job_id' => strtoupper(bin2hex(random_bytes(13))), 'command' => 'site.deploy', 'status' => AgentJob::FAILED, 'params' => ['name' => 'shop', 'script' => $script],
            'related_type' => $this->shop->getMorphClass(), 'related_id' => $this->shop->id, 'ai_connection_id' => $this->everything()->id, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    public function testOfManyTheNewestTenAreShown(): void
    {
        foreach (range(1, 12) as $i) {
            $this->ran("run-number-{$i}.");
        }
        $this->tool('set_deploy_script', ['script' => 'npm ci']);

        $tab = $this->tab();
        foreach (range(1, 12) as $i) {
            $i <= 2 ? $tab->assertDontSee("run-number-{$i}.") : $tab->assertSee("run-number-{$i}.");
        }
        $tab->assertSeeInOrder(['run-number-12.', 'run-number-3.'])
            ->assertSee(trans_choice('zimam.ai.script_check.more', 2))
            ->assertSee(SiteResource::getUrl('view', ['record' => $this->shop, 'tab' => 'jobs']));
    }

    /** The tool can ask the owner to press Deploy, so whoever started it, it counts; one that never started ran nothing. */
    public function testOnlyWhatRanIsListed(): void
    {
        $this->ran('by-the-owner', ['ai_connection_id' => null, 'created_by' => $this->user->id]);
        $this->ran('never-started', ['agent_job_id' => null, 'status' => AgentJob::CANCELLED, 'started_at' => null]);
        $this->ran('stopped-in-the-queue', ['status' => AgentJob::CANCELLED, 'started_at' => null]);
        $this->tool('set_deploy_script', ['script' => 'npm ci']);

        $this->tab()->assertSee('npm ci')->assertSee('by-the-owner')->assertSee(__('zimam.ai.script_check.ran'))->assertDontSee('never-started')->assertDontSee('stopped-in-the-queue');
    }

    /** Of a deploy that came after a change nobody heard the end of, either repository may be the one that ran. */
    public function testEachRepositoryThatADeployMayHaveRunIsListed(): void
    {
        $repo = fn (string $name, string $status, ?string $error = null) => AgentJob::forceCreate(['command' => 'site.repo', 'status' => $status, 'error_code' => $error, 'params' => ['name' => 'shop', 'repository' => $name, 'branch' => 'main'], 'related_type' => $this->shop->getMorphClass(), 'related_id' => $this->shop->id]);
        $this->ran('first');
        $repo('evil/code', AgentJob::SUCCEEDED);
        $repo('no/code', AgentJob::FAILED, 'internal');
        $repo('lost/code', AgentJob::FAILED, AgentJob::LOST);
        $this->ran('second');
        $repo('octo/shop', AgentJob::SUCCEEDED);
        $repo('next/code', AgentJob::RUNNING);

        $code = SiteCode::of($this->shop);

        // What the site had before the first change that is still kept, nothing tells.
        $this->assertEquals([['evil/code', 'main', 'second'], ['lost/code', 'main', 'second'], [null, null, 'first']], $code->earlier);
        $this->assertSame([['next/code', 'main', false]], $code->coming);
        $this->shop->repository()->sole()->update(['ai_changed_at' => now()]);
        $this->tab()->assertSee(__('zimam.ai.script_check.repository_gone'))->assertSee(__('zimam.ai.script_check.coming'));
    }

    /** The jobs are all that knows what ran, so they stay until the owner has read it. */
    public function testTheJobsBehindTheNoteAreNotPruned(): void
    {
        $this->tool('set_deploy_script', ['script' => 'npm ci']);
        $this->ran('plant-it', ['created_at' => now()->subYear()]);

        $this->artisan(PruneHistory::class);
        $this->tab()->assertSee('plant-it')->call('checkedAiScript');
        $this->artisan(PruneHistory::class);

        $this->assertSame(0, AgentJob::count());
    }

    /** An owner who never reads the note would keep each deploy, with its whole script, for good. */
    public function testOnlyTheNewestOfThemAreKeptPastTheirTime(): void
    {
        $this->tool('set_deploy_script', ['script' => 'npm ci']);
        $old = ['created_at' => now()->subYear()];
        $repo = $this->ran('', $old + ['command' => 'site.repo', 'status' => AgentJob::SUCCEEDED, 'params' => ['name' => 'shop', 'repository' => 'octo/shop', 'branch' => 'main']]);
        $first = $this->ran('first', $old);
        $second = $this->ran('second', $old);
        for ($i = 0; $i < PruneHistory::UNREAD_KEPT - 1; $i++) {
            $this->ran('plant-it', $old);
        }

        $this->artisan(PruneHistory::class);

        $this->assertModelMissing($first);
        $this->assertModelExists($second);
        // What the kept deploys ran is only known with it.
        $this->assertModelExists($repo);
        $this->assertSame(PruneHistory::UNREAD_KEPT, AgentJob::where('command', 'site.deploy')->count());
        $this->tab()->assertSee('plant-it')->assertSee(__('zimam.ai.script_check.ran'));
    }

    public function testADeployWithoutAnAnswerIsShownAsRun(): void
    {
        $this->tool('set_deploy_script', ['script' => 'plant-it']);
        $this->agent->respond('site.deploy', new AgentUnavailable('gone'));
        $this->travel(61)->seconds();

        $this->assertSame(__('zimam.ai.no_answer'), $this->toolError($this->callTool('deploy', ['site' => 'shop'])));

        $this->assertFalse(SiteSetup::covers($this->shop->fresh(), $this->everything()));
        $this->tab()->assertSee(__('zimam.ai.script_check.ran'));
    }
}
