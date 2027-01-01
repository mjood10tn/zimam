<?php

namespace Tests\Feature\Hooks;

use App\Jobs\SubmitAgentJob;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GithubSites;

/** The deploy URL and a site's own webhook on a site that uses the GitHub connection: their caller never waits for GitHub. */
final class GithubSiteHooksTest extends HooksTestCase
{
    use GithubSites;

    private Site $shop;

    private SiteRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->site();
        $this->githubConnection();
        $this->repository = $this->onGithub($this->shop, ['auto_deploy' => true]);
        $this->tokens();
    }

    /** Runs the queued send, as the worker does right after. */
    private function send(): void
    {
        Queue::pushed(SubmitAgentJob::class)->each(function (SubmitAgentJob $queued): void {
            $this->assertNull($queued->delay);
            app()->call([$queued->withFakeQueueInteractions(), 'handle']);
        });
    }

    public function testTheDeployUrlLeavesTheTokenToTheQueue(): void
    {
        $token = $this->repository->regenerateDeployToken();

        $this->postRaw("/hooks/deploy/shop/{$token}", '')->assertStatus(202)->assertExactJson(['message' => __('zimam.hooks.queued')]);

        Http::assertNothingSent();
        $this->assertSame([], $this->submitted('site.deploy'));
        $deployment = Deployment::sole();
        $this->assertSame([Deployment::URL, Deployment::WAITING, null], [$deployment->trigger, $deployment->status, $deployment->agentJob->waitingForGithub()]);

        $this->send();
        $this->assertSame($this->tokens[0], $this->submitted('site.deploy')[0]['access']['token']);
        $this->assertSame(Deployment::QUEUED, $deployment->refresh()->status);
        $this->trackToTheEnd(AgentJob::sole());
        $this->assertSame(Deployment::SUCCEEDED, $deployment->refresh()->status);
    }

    public function testAPushIsQueuedAndASecondOneJoinsIt(): void
    {
        $secret = $this->repository->webhook_secret;

        $this->deliver('shop', $secret, 'push', $this->push())->assertStatus(202)->assertExactJson(['message' => __('zimam.hooks.queued')]);
        $this->deliver('shop', $secret, 'push', $this->push(commit: str_repeat('b', 40)))->assertStatus(202);

        Http::assertNothingSent();
        // The second one finds the first waiting: it deploys the branch's head, which has both, in its place.
        $this->assertSame([AgentJob::SUPERSEDED, null], Deployment::orderBy('id')->get()->map(fn (Deployment $d) => $d->agentJob->error_code)->all());
        $this->send();
        $this->assertCount(1, $this->submitted('site.deploy'));
        $this->assertArrayNotHasKey('commit', $this->submitted('site.deploy')[0]);
    }
}
