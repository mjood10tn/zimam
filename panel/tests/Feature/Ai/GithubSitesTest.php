<?php

namespace Tests\Feature\Ai;

use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\Http;
use Tests\Support\GithubSites;

/** The deploy tools on a site that uses the GitHub connection: they work, and speak of no key. */
final class GithubSitesTest extends AiTestCase
{
    use GithubSites;

    private Site $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->site();
        $this->githubConnection();
        $this->onGithub($this->shop);
        $this->tokens();
    }

    /** @return array<string, mixed> */
    private function answer(string $tool, array $with = []): array
    {
        $answer = $this->callTool($tool, ['site' => 'shop'] + $with)->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->json('result.content.0.text'));

        return $answer->json('result.structuredContent');
    }

    public function testGetRepositoryHasNoKeyToShowAndNoPageToAddOne(): void
    {
        // Left from before the site was connected through GitHub.
        SiteRepository::sole()->update(['deploy_key_public' => 'ssh-ed25519 AAAA', 'deploy_key_fingerprint' => 'SHA256:x']);

        $answer = $this->answer('get_repository');

        $this->assertSame([SiteRepository::SOURCE_GITHUB_APP, 'acme'], [$answer['source'], $answer['github_account']]);
        $this->assertSame([], array_filter(['2002', '4004', '3003'], fn (string $id): bool => str_contains((string) json_encode($answer), $id)));
        $this->assertSame([true, 'acme/shop', 'main', null, null, null], [$answer['connected'], $answer['repository'], $answer['branch'], $answer['public_key'], $answer['key_fingerprint'], $answer['key_page']]);
    }

    public function testDeployListAndRollBack(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $job = AgentJob::findOrFail($this->answer('deploy')['job']);
            $this->trackToTheEnd($job);
            $this->travel(2)->minutes();
        }
        $this->assertSame($this->tokens, array_column(array_column($this->submitted('site.deploy'), 'access'), 'token'));
        $releases = $this->answer('list_releases')['releases'];
        $this->assertCount(2, $releases);
        $this->ask('rollback_site', ['site' => 'shop', 'release' => $releases[1]['id']]);
        $this->assertNoTokenStored();
    }

    public function testADeployThatWaitsForGithubSaysSo(): void
    {
        $this->tokens([fn () => Http::response('', 503)]);

        $started = $this->answer('deploy');

        $this->assertSame([AgentJob::WAITING, __('zimam.github.access.waiting')], [$started['status'], $started['note']]);
        $job = $this->callTool('get_job', ['job' => $started['job']])->json('result.structuredContent');
        $this->assertSame([null, __('zimam.github.access.waiting')], [$job['error'], $job['note']]);
    }

    public function testADeployThatGithubRefusesTellsTheTool(): void
    {
        $this->tokens([fn () => Http::response('', 422)]);

        $this->assertStringContainsString(__('zimam.github.access.gone', ['repository' => 'acme/shop']), $this->toolError($this->callTool('deploy', ['site' => 'shop'])));
    }

    /** It would take the site off the connection and give it a key that nobody has added on GitHub. */
    public function testWithTheConnectionSwitchedOffTheSiteGetsNoKey(): void
    {
        config(['zimam.github.available' => false]);

        $this->assertSame('site: '.__('zimam.deployments.repository.uses_github'), $this->toolError($this->callTool('connect_repository', ['site' => 'shop', 'repository' => 'octo/shop'])));
        $this->assertSame([], $this->submitted('site.repo'));
    }
}
