<?php

namespace Tests\Feature\Hooks;

use App\Http\Controllers\Hooks\HookGate;
use App\Jobs\SubmitAgentJob;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteRepository;
use App\Models\WebhookDelivery;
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

    /**
     * The site's own webhook is left over from its deploy key. The GitHub App
     * reports the same push, so this one starts nothing, whatever the push
     * says, and takes nothing from the site's deploys a minute.
     */
    public function testTheSitesOwnWebhookOnlySaysThatItIsNotUsed(): void
    {
        $secret = $this->repository->webhook_secret;

        for ($i = 0; $i <= HookGate::PER_SITE_PER_MINUTE; $i++) {
            $this->deliver('shop', $secret, 'push', $this->push(commit: str_repeat((string) $i, 40)))
                ->assertStatus(202)->assertExactJson(['message' => __('zimam.hooks.ignored_github')]);
        }
        $this->deliver('shop', $secret, 'ping', ['zen' => 'x'])->assertOk()->assertExactJson(['message' => __('zimam.hooks.pong')]);
        $refused = $this->deliver('shop', 'not the secret', 'push', $this->push())->assertNotFound();
        $this->assertSame($this->deliver('nosuch', 'not the secret', 'push', $this->push())->assertNotFound()->getContent(), $refused->getContent());

        $this->assertNoJob();
        $this->assertSame([0, 0], [Deployment::count(), WebhookDelivery::count()]);
        $this->assertNull(app(HookGate::class)->countDeploy($this->repository));
    }
}
