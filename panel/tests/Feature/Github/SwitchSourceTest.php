<?php

namespace Tests\Feature\Github;

use App\Actions\ConnectRepository;
use App\Actions\StartDeployment;
use App\Agent\AgentClient;
use App\Filament\Pages\Github;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Jobs\SubmitAgentJob;
use App\Livewire\GithubRepositoryPicker;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\GithubSites;

/** Moving a connected site from its deploy key to the GitHub connection, and back. */
final class SwitchSourceTest extends GithubTestCase
{
    use GithubSites;

    private const IDS = ['account_id' => 2002, 'repository_id' => self::REPOSITORY_ID];

    private function tab(Site $site): Testable
    {
        return Livewire::test(DeploymentsTab::class, ['site' => $site->refresh()]);
    }

    private function connect(): ConnectRepository
    {
        return app(ConnectRepository::class);
    }

    /** Going back is for acme/shop; to GitHub, the repository is the one tokens() names. */
    private function startSwitch(Site $site, bool $toGithub): AgentJob
    {
        return $toGithub
            ? $this->connect()->fromGithub($site->refresh(), 2002, self::REPOSITORY_ID, 'acme/shop', 'main', switch: true)['job']
            : $this->connect()->run($site->refresh(), 'acme/shop', 'main', switch: true)['job'];
    }

    /** Moves the site to the connection, to the end. */
    private function toGithub(Site $site): void
    {
        $this->trackToTheEnd($this->startSwitch($site, toGithub: true));
        $this->assertTrue($site->repository()->first()->usesGithub());
    }

    private function deploy(Site $site): Deployment
    {
        $deployment = app(StartDeployment::class)->run($site->refresh(), Deployment::MANUAL);
        $this->trackToTheEnd($deployment->agentJob);
        $this->travel(1)->minutes();

        return $deployment->refresh();
    }

    /** @return array{?string, ?string} */
    private static function key(): array
    {
        return array_values(SiteRepository::sole()->only(['deploy_key_public', 'deploy_key_fingerprint']));
    }

    /** @param list<array<string, mixed>> $repositories */
    private function listing(array $repositories, string $name = 'Octo/Shop'): void
    {
        $this->tokens(name: $name, more: [
            'GET /installation/repositories' => Http::response(['total_count' => count($repositories), 'repositories' => $repositories]),
            "GET /repos/{$name}/branches" => Http::response([['name' => 'develop'], ['name' => 'main']]),
        ]);
    }

    /** The owner typed the name of a key's repository, in any case; the branch is the site's, not GitHub's default. */
    public function testTheListStartsFromTheSitesRepositoryAndBranch(): void
    {
        $connection = $this->githubConnection();
        $site = $this->site();
        $this->connected($site, ['branch' => 'develop']);
        $this->listing([
            ['id' => 5, 'full_name' => 'acme/blog', 'private' => true, 'default_branch' => 'main'],
            ['id' => self::REPOSITORY_ID, 'full_name' => 'Octo/Shop', 'private' => true, 'default_branch' => 'main'],
        ]);

        $this->tab($site)
            ->assertDontSeeLivewire(GithubRepositoryPicker::class)
            ->assertSee(__('zimam.deployments.github.switch'))
            ->set('choosing', true)
            ->assertSeeLivewire(GithubRepositoryPicker::class)
            ->assertSee(__('zimam.deployments.github.keep_key'))
            // The key and the webhook are still what the site uses.
            ->assertSee(__('zimam.deployments.key.heading'));
        $picker = Livewire::test(GithubRepositoryPicker::class, ['site' => $site->refresh()])
            ->assertSchemaStateSet(['repository' => null, 'branch' => null])
            ->call('load', $connection->id)
            ->assertSchemaStateSet(['repository' => "{$connection->id}:".self::REPOSITORY_ID, 'branch' => 'develop'])
            ->call('loadBranches')->call('submit')->assertHasNoFormErrors()
            ->assertDispatched('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'Octo/Shop', branch: 'develop');
        // Another choice stays when a list comes in after it.
        $picker->fillForm(['repository' => "{$connection->id}:5"])->call('load', $connection->id)
            ->assertSchemaStateSet(['repository' => "{$connection->id}:5", 'branch' => 'main']);
        // With the list still kept, it starts there at once.
        Livewire::test(GithubRepositoryPicker::class, ['site' => $site])->assertSchemaStateSet(['branch' => 'develop']);
    }

    public function testARepositoryThatIsNotAllowedIsNotPreselected(): void
    {
        $connection = $this->githubConnection();
        $site = $this->site();
        $this->connected($site);
        $this->listing([['id' => 5, 'full_name' => 'acme/shop', 'private' => true, 'default_branch' => 'main']]);

        Livewire::test(GithubRepositoryPicker::class, ['site' => $site->refresh()])->call('load', $connection->id)
            ->assertSchemaStateSet(['repository' => null, 'branch' => null]);
    }

    public function testWithoutAnAccountTheOfferLeadsToTheGithubPage(): void
    {
        $site = $this->site();
        $this->connected($site);

        $this->tab($site)->assertSee(__('zimam.deployments.github.switch_none'))->assertSee(Github::getUrl());
    }

    /** The whole way: the key goes only with a deploy that succeeded, and going back then makes a new one. */
    public function testASiteIsSwitchedAndLosesItsKeyAfterASuccessfulDeploy(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->trackToTheEnd($this->connect()->run($site, 'octo/shop', 'main')['job']);
        $key = self::key();
        $this->assertNotNull($key[1]);
        $this->tokens(name: 'octo/shop');

        $tab = $this->tab($site)->set('choosing', true)
            ->dispatch('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'octo/shop', branch: 'main')
            ->assertActionMounted('confirmGithubRepository')
            ->assertMountedActionModalSee(__('zimam.deployments.github.switch_description'))
            ->setActionData(['current_password' => 'wrong'])->callMountedAction()->assertHasActionErrors(['current_password']);
        $this->assertCount(1, $this->submitted('site.repo'));
        $tab->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors()
            ->assertSet('choosing', false);
        $this->assertSame(['name' => 'shop', 'repository' => 'octo/shop', 'branch' => 'main', 'github' => self::IDS], $this->submitted('site.repo')[1]);
        // Nothing changes before the server has.
        $this->assertFalse(SiteRepository::sole()->usesGithub());
        $this->trackToTheEnd(AgentJob::latest('id')->first());
        $repository = SiteRepository::sole();
        $this->assertSame([true, true, self::REPOSITORY_ID], [$repository->usesGithub(), $repository->isConnected(), $repository->github_repository_id]);
        $this->assertSame($key, self::key());

        // A deploy that failed, also one that was live by then, leaves the key.
        $live = ['name' => 'shop', 'release' => '20261231120000-c0ffee0', 'commit' => str_repeat('c', 40)];
        foreach ([null, $live] as $result) {
            $this->agent->scriptJob('site.deploy', ['failed'], result: $result, errorCode: 'internal', message: 'No.');
            $this->assertSame(Deployment::FAILED, $this->deploy($site)->status);
            $this->assertSame($key, self::key());
            $this->tab($site)->assertDontSee(SiteRepository::settingsUrl('octo/shop', 'hooks'))
                ->mountAction('useDeployKey')->assertMountedActionModalSee(__('zimam.deployments.github.back_same_key', ['repository' => 'octo/shop']));
        }

        $this->agent->scriptJob('site.deploy', ['succeeded'], result: $live + ['deploy_key_removed' => true]);
        $this->assertSame(Deployment::SUCCEEDED, $this->deploy($site)->status);
        $this->assertSame([null, null], self::key());
        $left = __('zimam.deployments.github.left', ['repository' => 'octo/shop', 'url' => $repository->webhookUrl()]);
        $this->tab($site)->assertSee($left)
            ->assertSeeHtml('href="https://github.com/octo/shop/settings/keys"')
            ->assertSeeHtml('href="https://github.com/octo/shop/settings/hooks"')
            ->assertSeeHtml('rel="noopener noreferrer"');

        $this->tab($site)
            ->mountAction('useDeployKey')->assertMountedActionModalSee(__('zimam.deployments.github.back_new_key', ['repository' => 'octo/shop']))
            ->setActionData(['current_password' => 'wrong'])->callMountedAction()->assertHasActionErrors(['current_password'])
            ->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors()
            ->assertSchemaStateSet(['repository' => 'octo/shop', 'branch' => 'main'], 'repositoryForm');
        $this->assertSame(['name' => 'shop', 'repository' => 'octo/shop', 'branch' => 'main'], $this->submitted('site.repo')[2]);
        $this->assertTrue(SiteRepository::sole()->usesGithub());
        $this->trackToTheEnd(AgentJob::latest('id')->first());
        $repository = SiteRepository::sole();
        $this->assertSame([false, true, null, null], [$repository->usesGithub(), $repository->isConnected(), $repository->github_account_id, $repository->github_repository_id]);
        $this->assertNotContains(self::key()[1], [null, $key[1]]);
        $this->tab($site)->assertSee(self::key()[0])->assertSee($repository->webhookUrl())->assertDontSee($left)
            ->assertActionVisible('regenerateWebhookSecret')->assertActionHidden('useDeployKey');
        $this->assertNoTokenStored();
    }

    public function testGoingBackBeforeADeployKeepsTheKey(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->trackToTheEnd($this->connect()->run($site, 'octo/shop', 'main')['job']);
        $key = self::key();
        $secret = SiteRepository::sole()->webhook_secret;
        $this->tokens(name: 'octo/shop');
        $this->toGithub($site);

        $this->tab($site)->callAction('useDeployKey', ['current_password' => self::PASSWORD])->assertHasNoActionErrors();
        $this->trackToTheEnd(AgentJob::latest('id')->first());

        $this->assertFalse(SiteRepository::sole()->usesGithub());
        $this->assertSame($key, self::key());
        $this->assertSame($secret, SiteRepository::sole()->webhook_secret);
    }

    /**
     * The key and the webhook that are left on GitHub are the old repository's, which the owner may have left with the
     * move. No other is named once the job that says which it was is out of the history.
     */
    public function testTheOwnerIsSentToTheRepositoryTheKeyWasFor(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->trackToTheEnd($this->connect()->run($site, 'octo/old', 'main')['job']);
        $this->travel(15)->days();
        $this->tokens(name: 'acme/shop');
        $this->toGithub($site);
        $this->tab($site)->mountAction('useDeployKey')
            ->assertMountedActionModalSee(__('zimam.deployments.github.back_same_key', ['repository' => 'acme/shop']));
        $this->deploy($site);
        $unnamed = __('zimam.deployments.github.left_unnamed', ['url' => SiteRepository::sole()->webhookUrl()]);
        $this->tab($site)->assertSeeHtml('href="https://github.com/octo/old/settings/keys"')
            ->assertDontSee('acme/shop/settings')->assertDontSee($unnamed);

        $this->artisan('zimam:prune-history')->assertSuccessful();
        $this->tab($site)->assertSee($unnamed)->assertDontSee('/settings/keys')->assertDontSee('/settings/hooks');

        // As long as that deployment is in the list.
        for ($i = 0; $i < DeploymentsTab::LISTED; $i++) {
            $this->deploy($site);
        }
        $this->tab($site)->assertDontSee($unnamed);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testASwitchThatFailsChangesNothing(bool $toGithub): void
    {
        $this->githubConnection();
        $site = $this->site();
        $toGithub ? $this->connected($site) : $this->onGithub($site);
        $this->tokens();
        $before = SiteRepository::sole()->getAttributes();
        $this->agent->scriptJob('site.repo', ['failed'], errorCode: 'internal', message: 'The disk is full.');

        $this->trackToTheEnd($this->startSwitch($site, $toGithub));

        $this->assertSame($before, SiteRepository::sole()->getAttributes());
        $this->assertNotNull($site->refresh()->last_error);
    }

    /** Only the dialog that says so moves a site. One that was opened before the site moved asks for a repository, not for a move. */
    public function testADialogOpenedBeforeTheSiteMovedMovesNothing(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site);
        $this->tokens();
        $tab = $this->tab($site)->dispatch('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'acme/shop', branch: 'main')
            ->assertMountedActionModalDontSee(__('zimam.deployments.github.switch_description'));
        $this->trackToTheEnd($this->startSwitch($site, toGithub: false));

        $tab->setActionData(['current_password' => self::PASSWORD])->callMountedAction()
            ->assertNotified(__('zimam.deployments.repository.uses_key'));

        $this->assertCount(1, $this->submitted('site.repo'));
    }

    /** A site is back on a key, a new one, when an old deploy's outcome is heard: that key stays. */
    public function testOnlyASiteOnGithubLosesItsKey(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site, ['deploy_key_public' => 'ssh-ed25519 AAAA', 'deploy_key_fingerprint' => 'SHA256:x']);
        $this->tokens();
        $this->agent->scriptJob('site.deploy', ['succeeded'], result: ['name' => 'shop', 'release' => '20261231120000-c0ffee0', 'commit' => str_repeat('c', 40), 'deploy_key_removed' => true]);
        $job = app(StartDeployment::class)->run($site->refresh(), Deployment::MANUAL)->agentJob;
        SiteRepository::sole()->update(['source' => SiteRepository::SOURCE_DEPLOY_KEY]);

        $this->trackToTheEnd($job);

        $this->assertSame(['ssh-ed25519 AAAA', 'SHA256:x'], self::key());
    }

    /**
     * The server has already moved the site and the panel hasn't heard it yet:
     * a deploy sent now would fit neither. It waits, and then goes the new way.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testADeployThatMeetsASwitchWaitsForItsEnd(bool $toGithub): void
    {
        $this->githubConnection();
        $site = $this->site();
        $toGithub ? $this->connected($site) : $this->onGithub($site);
        $this->tokens();
        $switch = $this->startSwitch($site, $toGithub);
        $asked = count($this->tokens);
        for ($i = 0; $i < 5; $i++) {
            app(AgentClient::class)->status($switch->agent_job_id);
        }

        $deployment = app(StartDeployment::class)->run($site->refresh(), Deployment::URL);
        $retry = fn () => Queue::pushed(SubmitAgentJob::class)->each(fn (SubmitAgentJob $job) => app()->call([$job->withFakeQueueInteractions(), 'handle']));
        $retry();
        $this->assertSame([Deployment::WAITING, []], [$deployment->refresh()->status, $this->submitted('site.deploy')]);
        $this->assertCount($asked, $this->tokens);

        $this->trackToTheEnd($switch);
        $retry();
        $this->assertSame($toGithub, isset($this->submitted('site.deploy')[0]['access']));
        $this->trackToTheEnd($deployment->agentJob);
        $this->assertSame(Deployment::SUCCEEDED, $deployment->refresh()->status);
    }
}
