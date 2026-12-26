<?php

namespace Tests\Feature\Ai;

use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentUnavailable;
use App\Console\Commands\PruneHistory;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Resources\SiteResource;
use App\Filament\Resources\SiteResource\Pages\EnvironmentTab;
use App\Mcp\SiteCode;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Site;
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

    /** Another's deploy ran code the owner knows of, and one that never started ran none. */
    public function testOnlyWhatAnAiToolRanIsListed(): void
    {
        $this->ran('by-the-owner', ['ai_connection_id' => null]);
        $this->ran('never-started', ['agent_job_id' => null, 'status' => AgentJob::CANCELLED, 'started_at' => null]);
        $this->ran('stopped-in-the-queue', ['status' => AgentJob::CANCELLED, 'started_at' => null]);
        $this->tool('set_deploy_script', ['script' => 'npm ci']);

        $this->tab()->assertSee('npm ci')->assertDontSee('by-the-owner')->assertDontSee('never-started')->assertDontSee('stopped-in-the-queue')->assertDontSee(__('zimam.ai.script_check.ran'));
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
