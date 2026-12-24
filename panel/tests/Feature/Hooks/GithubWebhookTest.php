<?php

namespace Tests\Feature\Hooks;

use App\Actions\StartDeployment;
use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Agent\JobOutcomes;
use App\Models\Deployment;
use App\Models\SiteRepository;
use App\Models\WebhookDelivery;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/** POST /hooks/github/{site}: GitHub's push deliveries deploy the branch (R02-D11, A10). */
final class GithubWebhookTest extends HooksTestCase
{
    public function testValidPushDeploysTheCommit(): void
    {
        $site = $this->site();
        $repository = $this->connected($site, ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])
            ->assertStatus(202);

        $deploys = $this->deploys();
        $this->assertCount(1, $deploys);
        $this->assertSame('shop', $deploys[0]['name']);
        $this->assertSame('webhook', $deploys[0]['trigger']);
        $this->assertSame(self::COMMIT, $deploys[0]['commit']);
        $deployment = Deployment::sole();
        $this->assertSame($site->id, $deployment->site_id);
        $this->assertSame('webhook', $deployment->trigger);
        $this->assertSame(self::COMMIT, $deployment->commit);
        $this->assertNull($deployment->created_by);
        $this->assertNull($deployment->agentJob->created_by);
        $this->assertSame(2, WebhookDelivery::where('site_id', $site->id)->count());
    }

    public function testPushToOtherBranchIgnored(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push('develop'))->assertStatus(202);
        // A tag named like the branch isn't the branch.
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(extra: ['ref' => 'refs/tags/main']))->assertStatus(202);

        $this->assertNoJob();
    }

    public function testDeletedBranchPushIgnored(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: str_repeat('0', 40), extra: ['deleted' => true, 'head_commit' => null]))
            ->assertStatus(202);

        $this->assertNoJob();
    }

    public function testAutoDeployOffIgnoresPush(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => false]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push())->assertStatus(202);

        $this->assertNoJob();
    }

    public function testBadSignatureRejectedAndNoJob(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $body = json_encode($this->push());

        $wrongKey = $this->deliver('shop', 'not the secret', 'push', $body);
        $tampered = $this->deliver('shop', $repository->webhook_secret, 'push', $body, signature: 'sha256='.hash_hmac('sha256', $body.' ', $repository->webhook_secret));
        $sha1 = $this->deliver('shop', $repository->webhook_secret, 'push', $body, signature: 'sha1='.hash_hmac('sha1', $body, $repository->webhook_secret));
        $upper = $this->deliver('shop', $repository->webhook_secret, 'push', $body, signature: 'SHA256='.hash_hmac('sha256', $body, $repository->webhook_secret));

        foreach ([$wrongKey, $tampered, $sha1, $upper] as $response) {
            $response->assertNotFound();
            $this->assertSame($this->unknownSiteBody(), $response->getContent());
        }
        $this->assertNoJob();
        $this->assertSame(0, WebhookDelivery::count());
    }

    public function testMissingSignatureRejected(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $body = json_encode($this->push());

        $response = $this->postRaw('/hooks/github/shop', $body, [
            'Content-Type' => 'application/json',
            'X-GitHub-Event' => 'push',
            'X-GitHub-Delivery' => 'd-1',
            // The legacy SHA-1 header alone isn't enough.
            'X-Hub-Signature' => 'sha1='.hash_hmac('sha1', $body, $repository->webhook_secret),
        ]);

        $response->assertNotFound();
        $this->assertSame($this->unknownSiteBody(), $response->getContent());
        $this->assertNoJob();
    }

    public function testUnknownSiteIs404(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $this->site(name: 'blog');

        $unknown = $this->deliver('nosuchsite', $repository->webhook_secret, 'push', $this->push());
        // A site without a repository looks the same as no site.
        $noRepository = $this->deliver('blog', $repository->webhook_secret, 'push', $this->push());

        $unknown->assertNotFound();
        $noRepository->assertNotFound();
        $this->assertSame($unknown->getContent(), $noRepository->getContent());
        $this->assertSame($this->unknownSiteBody(), $unknown->getContent());
        $this->assertNoJob();
    }

    public function testPingAnswered(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'ping', ['zen' => 'Keep it logically awesome.', 'hook_id' => 12345, 'hook' => ['type' => 'Repository']])
            ->assertOk();

        $this->assertNoJob();
    }

    public function testPingWithBadSignatureIs404(): void
    {
        $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', 'not the secret', 'ping', ['zen' => 'x'])->assertNotFound();
    }

    public function testOtherEventsIgnored(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'issues', ['action' => 'opened'])->assertStatus(202);

        $this->assertNoJob();
    }

    public function testDuplicateDeliveryIgnored(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);

        $this->assertCount(1, $this->deploys());
        $this->assertSame(1, Deployment::count());
    }

    /**
     * The delivery id is a header the signature doesn't cover. The
     * same signed body under another id is a replay, and deploys nothing.
     */
    public function testSameSignedBodyUnderAnotherDeliveryIdIsADuplicate(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-2'])
            ->assertStatus(202)
            ->assertJson(['message' => __('zimam.hooks.duplicate')]);

        $this->assertCount(1, $this->deploys());
        $this->assertSame(1, Deployment::count());
        // The replay's id isn't kept either.
        $this->assertSame(2, WebhookDelivery::count());
        // Another push is another body.
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: 'c0ffee0000000000000000000000000000000002'), ['X-GitHub-Delivery' => 'd-3'])
            ->assertStatus(202)
            ->assertJson(['message' => __('zimam.hooks.waiting')]);
    }

    /**
     * Two sites may deploy one repository. A delivery is remembered for its
     * own site only: the other site deploys too, whether the two deliveries
     * share the body or the id, and a replay to either is still a duplicate.
     */
    #[TestWith(['d-1', 'd-2', self::COMMIT])]
    #[TestWith(['d-1', 'd-1', 'c0ffee0000000000000000000000000000000002'])]
    public function testTwoSitesOnOneRepositoryBothDeploy(string $first, string $second, string $commit): void
    {
        $shop = $this->connected($this->site(), ['auto_deploy' => true]);
        $blog = $this->connected($this->site(name: 'blog'), ['auto_deploy' => true]);
        $deliver = fn (SiteRepository $repository, string $id, string $commit): TestResponse => $this->deliver($repository->site->name, $repository->webhook_secret, 'push', $this->push(commit: $commit), ['X-GitHub-Delivery' => $id]);

        $deliver($shop, $first, self::COMMIT)->assertJson(['message' => __('zimam.hooks.deploying')]);
        $deliver($blog, $second, $commit)->assertJson(['message' => __('zimam.hooks.deploying')]);

        $this->assertSame(['shop', 'blog'], array_column($this->deploys(), 'name'));
        $deliver($shop, $first, self::COMMIT)->assertJson(['message' => __('zimam.hooks.duplicate')]);
        $deliver($blog, 'd-3', $commit)->assertJson(['message' => __('zimam.hooks.duplicate')]);
        $this->assertSame(2, Deployment::count());
    }

    /** The longest delivery id a request may carry still fits its column with the site beside it. */
    public function testLongestDeliveryIdIsRemembered(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $id = ['X-GitHub-Delivery' => str_repeat('d', 255)];

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), $id)->assertJson(['message' => __('zimam.hooks.deploying')]);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: 'c0ffee0000000000000000000000000000000002'), $id)->assertJson(['message' => __('zimam.hooks.duplicate')]);

        $this->assertLessThanOrEqual(255, WebhookDelivery::all()->max(fn (WebhookDelivery $row): int => strlen($row->delivery_id)));
    }

    /**
     * Before v0.9.2 the id and the body were kept without the site. Such a
     * row still stops a redelivery and a replay to its own site, and never
     * holds back another site.
     */
    public function testDeliveryKeptBeforeTheUpgradeIsStillADuplicate(): void
    {
        $shop = $this->connected($site = $this->site(), ['auto_deploy' => true]);
        $blog = $this->connected($this->site(name: 'blog'), ['auto_deploy' => true]);
        $body = json_encode($this->push(), JSON_UNESCAPED_SLASHES);
        foreach (['d-1', 'sha256:'.hash('sha256', $body)] as $key) {
            WebhookDelivery::create(['delivery_id' => $key, 'site_id' => $site->id, 'received_at' => now()]);
        }

        $this->deliver('shop', $shop->webhook_secret, 'push', $body, ['X-GitHub-Delivery' => 'd-1'])->assertJson(['message' => __('zimam.hooks.duplicate')]);
        $this->deliver('shop', $shop->webhook_secret, 'push', $body, ['X-GitHub-Delivery' => 'd-2'])->assertJson(['message' => __('zimam.hooks.duplicate')]);
        $this->assertSame(0, Deployment::count());
        $this->deliver('blog', $blog->webhook_secret, 'push', $body, ['X-GitHub-Delivery' => 'd-1'])->assertJson(['message' => __('zimam.hooks.deploying')]);
    }

    /**
     * A push that waited out the busy limit never ran. Its delivery
     * is forgotten, so GitHub's redelivery deploys it instead of being
     * answered as a duplicate.
     */
    public function testDeliveryOfADeployThatNeverRanCanBeRedelivered(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $this->agent->respond('site.deploy', new AgentBusy('the server already runs two jobs'));

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])
            ->assertStatus(202)
            ->assertJson(['message' => __('zimam.hooks.waiting')]);
        $this->assertSame(2, WebhookDelivery::count());
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])
            ->assertJson(['message' => __('zimam.hooks.duplicate')]);

        $deployment = Deployment::sole();
        app(JobOutcomes::class)->fail($deployment->agentJob, 'busy', __('zimam.jobs.busy', ['minutes' => 35]));
        $this->assertSame(Deployment::FAILED, $deployment->fresh()->status);
        $this->assertSame(0, WebhookDelivery::count());

        $this->agent->respond('site.deploy', fn () => null);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])
            ->assertStatus(202)
            ->assertJson(['message' => __('zimam.hooks.deploying')]);
        $this->assertCount(2, Deployment::all());
    }

    /**
     * One waiting deploy stands for every push that found it waiting, and for
     * the one it took the place of. When it never runs, each of them can be
     * redelivered; a push whose deploy did run can't.
     */
    #[TestWith([Deployment::WEBHOOK])]
    #[TestWith([Deployment::MANUAL])]
    public function testEveryPushOfADeployThatNeverRanCanBeRedelivered(string $trigger): void
    {
        $repository = $this->connected($site = $this->site(), ['auto_deploy' => true]);
        $deliver = fn (int $n): TestResponse => $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: 'c0ffee000000000000000000000000000000000'.$n), ['X-GitHub-Delivery' => "d-{$n}"]);
        $deliver(1)->assertJson(['message' => __('zimam.hooks.deploying')]);
        $this->travel(5)->minutes();
        $this->agent->respond('site.deploy', new AgentBusy('site:shop already has a job running'));
        $deliver(2);
        $this->travel(5)->minutes();
        if ($trigger === Deployment::MANUAL) {
            app(StartDeployment::class)->run($site, $trigger);
            $this->travel(5)->minutes();
        }
        $deliver(3);
        $this->travel(5)->minutes();
        $deliver(4)->assertJson(['message' => __('zimam.hooks.waiting')]);

        $waiting = Deployment::where('status', Deployment::WAITING)->sole();
        $this->assertSame($trigger, $waiting->trigger);
        app(JobOutcomes::class)->fail($waiting->agentJob, 'busy', __('zimam.jobs.busy', ['minutes' => 35]));

        $this->agent->respond('site.deploy', fn () => null);
        $deliver(1)->assertJson(['message' => __('zimam.hooks.duplicate')]);
        foreach ([2, 3, 4] as $n) {
            $this->assertNotSame(__('zimam.hooks.duplicate'), $deliver($n)->json('message'), "push {$n}");
        }
    }

    /** A deploy that ran and failed keeps its delivery: redelivering it would only fail again. */
    public function testDeliveryOfADeployThatRanAndFailedIsKept(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);

        app(JobOutcomes::class)->fail(Deployment::sole()->agentJob, 'internal', 'The deploy script failed with exit code 1.');

        $this->assertSame(2, WebhookDelivery::count());
    }

    /** R02-D12: two different pushes both deploy; the later one waits for the first and goes last. */
    public function testTwoPushesDeployInOrder(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $second = 'c0ffee0000000000000000000000000000000002';

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push())->assertStatus(202);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: $second))->assertStatus(202);

        $this->assertSame([self::COMMIT, $second], Deployment::orderBy('id')->pluck('commit')->all());
        // The second found the site busy, so it waits for the D8 retry.
        $this->assertSame([Deployment::QUEUED, Deployment::WAITING], Deployment::orderBy('id')->pluck('status')->all());
    }

    public function testOversizedBodyRejected(): void
    {
        // The 413's debug error page copies the 1 MiB request several times;
        // PHP 8.3's CLI default of 128M runs out late in the suite.
        ini_set('memory_limit', '256M');
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $limit = 1024 * 1024;
        $body = $this->paddedPush($limit + 1);
        $this->assertSame($limit + 1, strlen($body));

        // Signed correctly, and still refused for its size.
        $this->deliver('shop', $repository->webhook_secret, 'push', $body)->assertStatus(413);
        // A Content-Length header over the limit is refused before the body is read.
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['Content-Length' => (string) ($limit + 1)])->assertStatus(413);

        $this->assertNoJob();
    }

    public function testBodyAtTheLimitAccepted(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $limit = 1024 * 1024;
        $body = $this->paddedPush($limit);

        $this->deliver('shop', $repository->webhook_secret, 'push', $body)->assertStatus(202);

        $this->assertCount(1, $this->deploys());
    }

    /** A10: only application/json; a caller that can't sign learns nothing from the content type. */
    public function testFormEncodedDeliveryRefused(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $body = 'payload='.urlencode(json_encode($this->push()));

        $this->deliver('shop', $repository->webhook_secret, 'push', $body, ['Content-Type' => 'application/x-www-form-urlencoded'])
            ->assertStatus(415);
        $this->deliver('shop', 'not the secret', 'push', $body, ['Content-Type' => 'application/x-www-form-urlencoded'])
            ->assertNotFound();
        $this->deliver('nosuchsite', 'not the secret', 'push', $body, ['Content-Type' => 'application/x-www-form-urlencoded'])
            ->assertNotFound();
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['Content-Type' => 'application/json; charset=utf-8'])
            ->assertStatus(202);

        $this->assertCount(1, $this->deploys());
    }

    public function testMalformedPushRefused(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', '{not json')->assertStatus(400);
        $this->deliver('shop', $repository->webhook_secret, 'push', '"main"')->assertStatus(400);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: 'C0FFEE0000000000000000000000000000000001'))->assertStatus(400);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(commit: 'main'))->assertStatus(400);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(extra: ['ref' => ['refs/heads/main']]))->assertStatus(400);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => ''])->assertStatus(400);

        $this->assertNoJob();
    }

    public function testRepositoryNotConnectedYet(): void
    {
        $site = $this->site();
        $repository = SiteRepository::createFor($site, 'octo/shop', 'main');
        $repository->update(['auto_deploy' => true]);

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push())->assertStatus(409);

        $this->assertNoJob();
    }

    /** SubmitAgentCommand halts when the agent is down; the hook answers 503 by itself, and GitHub may redeliver. */
    public function testAgentUnavailableAnswers503AndRedeliveryDeploys(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $this->agent->respond('site.deploy', new AgentUnavailable('down'));
        // There's no one to notify: nothing goes into Filament's mailbox, which would cache it under a throwaway session.
        $mailbox = $this->spy(NotificationMailbox::class);

        $response = $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1']);

        $response->assertStatus(503);
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame(0, Deployment::count());
        $this->assertSame(0, WebhookDelivery::count());
        $mailbox->shouldNotHaveReceived('push');

        // The agent is back: GitHub's redelivery keeps the delivery id.
        $this->agent = (new FakeAgentClient)->connectRepository('shop', 'octo/shop', 'main');
        $this->app->instance(AgentClient::class, $this->agent);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);
        $this->assertCount(1, $this->deploys());
    }

    /** Any other failure before the job is submitted forgets the delivery too, and is still reported. */
    public function testUnexpectedErrorForgetsTheDelivery(): void
    {
        $repository = $this->connected($this->site(), ['auto_deploy' => true]);
        $this->agent->respond('site.deploy', fn () => throw new RuntimeException('socket broke'));

        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])
            ->assertStatus(500);

        $this->assertSame(0, WebhookDelivery::count());
        $this->assertSame(0, Deployment::count());

        $this->agent = (new FakeAgentClient)->connectRepository('shop', 'octo/shop', 'main');
        $this->app->instance(AgentClient::class, $this->agent);
        $this->deliver('shop', $repository->webhook_secret, 'push', $this->push(), ['X-GitHub-Delivery' => 'd-1'])->assertStatus(202);
        $this->assertCount(1, $this->deploys());
    }

    /** A push padded with JSON whitespace to $bytes. */
    private function paddedPush(int $bytes): string
    {
        $json = json_encode($this->push());

        return str_pad(substr($json, 0, -1), $bytes - 1).'}';
    }

    private function unknownSiteBody(): string
    {
        return (string) $this->postRaw('/hooks/github/nosuchsite', '{}', ['Content-Type' => 'application/json'])->getContent();
    }
}
