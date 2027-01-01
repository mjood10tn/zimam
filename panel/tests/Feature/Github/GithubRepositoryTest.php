<?php

namespace Tests\Feature\Github;

use App\Actions\ConnectRepository;
use App\Agent\Commands\SiteReleases;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Filament\Pages\Github;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Github\Repositories;
use App\Livewire\GithubRepositoryPicker;
use App\Models\AgentJob;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\GithubSites;

/** Choosing a repository of a connected account on the Deployments tab, and connecting a site to it. */
final class GithubRepositoryTest extends GithubTestCase
{
    use GithubSites;

    /** @param array<string, mixed> $with */
    private static function repository(int $id, string $name, array $with = []): array
    {
        return $with + ['id' => $id, 'full_name' => $name, 'private' => true, 'default_branch' => 'main'];
    }

    /**
     * What GitHub answers about the account's repositories and one's branches.
     *
     * @param  list<array<string, mixed>>  $repositories
     * @param  list<string>|null  $branches  null for an answer that never comes
     * @return array<string, mixed>
     */
    private static function lists(array $repositories, ?array $branches = ['develop', 'main']): array
    {
        return [
            'GET /installation/repositories' => Http::response(['total_count' => count($repositories), 'repositories' => $repositories]),
            'GET /repos/acme/shop/branches' => $branches === null ? Http::response('', 503) : Http::response(array_map(fn (string $name): array => ['name' => $name], $branches)),
        ];
    }

    private function picker(?Site $site = null): Testable
    {
        return Livewire::test(GithubRepositoryPicker::class, ['site' => $site ?? $this->site(), 'primary' => true]);
    }

    /** @return list<string> what the page asks GitHub for by itself, all at the same moment */
    private static function asks(Testable $picker): array
    {
        preg_match_all('/wire:init="([^"]+)"/', $picker->html(), $found);

        return $found[1];
    }

    private function tab(Site $site): Testable
    {
        return Livewire::test(DeploymentsTab::class, ['site' => $site->refresh()]);
    }

    public function testTheTabAsksGithubOnlyOnceItIsOnScreen(): void
    {
        $this->tokens(more: self::lists([self::repository(self::REPOSITORY_ID, 'acme/shop')]));
        $connection = $this->githubConnection();

        $this->tab($this->site())
            ->assertSeeLivewire(GithubRepositoryPicker::class)
            ->assertSee('wire:init="load('.$connection->id.')"', false)
            ->assertSee(__('zimam.deployments.github.asking', ['account' => 'acme']))
            ->assertDontSee(__('zimam.deployments.help.repository'));
        Http::assertNothingSent();
    }

    public function testChoosingARepositoryPreselectsItsDefaultBranchAndConnectsWithoutAKey(): void
    {
        $connection = $this->githubConnection();
        $this->tokens(more: self::lists([self::repository(self::REPOSITORY_ID, 'acme/shop', ['default_branch' => 'develop']), self::repository(5, 'acme/blog')]));
        $site = $this->site();
        $key = "{$connection->id}:".self::REPOSITORY_ID;

        $picker = $this->picker($site)
            ->call('load', $connection->id)
            ->assertDontSee('wire:init', false)
            ->fillForm(['repository' => $key])
            ->assertSchemaStateSet(['branch' => 'develop'])
            // The branches are a request of their own: until then nothing can be connected.
            ->assertSee('wire:init="loadBranches"', false)
            ->assertSee('wire:key="connect-waiting"', false)
            ->call('submit')->assertNotDispatched('github-repository-chosen')
            ->call('loadBranches')
            ->assertDontSee('wire:init', false)
            // A new element: overlapping requests make Livewire put back the look the old one had.
            ->assertSee('wire:key="connect-ready"', false)
            ->assertSchemaStateSet(['branch' => 'develop'])
            ->call('submit')->assertHasNoFormErrors()
            ->assertDispatched('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'acme/shop', branch: 'develop');
        $this->assertStringNotContainsString('ghs_', $picker->html().json_encode($picker->snapshot));

        $tab = $this->tab($site)
            ->dispatch('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'acme/shop', branch: 'develop')
            ->assertActionMounted('confirmGithubRepository');
        $this->assertSame([], $this->submitted('site.repo'));
        $asked = count($this->tokens);
        $tab->callMountedAction(['current_password' => 'wrong'])->assertHasActionErrors(['current_password']);
        $this->assertCount($asked, $this->tokens);
        $tab->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified(__('zimam.deployments.repository.submitted', ['name' => 'shop']))
            // Its deploy URL is shown once. There is no webhook, so no secret to copy.
            ->assertSee(SiteRepository::sole()->deployUrl(''))
            ->assertSee(__('zimam.deployments.github.connecting'))
            ->assertDontSee(__('zimam.deployments.webhook.heading'));

        $this->assertSame([[
            'name' => 'shop', 'repository' => 'acme/shop', 'branch' => 'develop',
            'github' => ['account_id' => 2002, 'repository_id' => self::REPOSITORY_ID],
        ]], $this->submitted('site.repo'));
        // Every token was only for asking, and is given back.
        $this->assertSame([], array_diff($this->tokens, $this->revoked()));
        $this->assertFalse(SiteRepository::sole()->isConnected());

        $this->trackToTheEnd(AgentJob::sole());
        $repository = SiteRepository::sole();
        $this->assertTrue($repository->isConnected() && $repository->usesGithub());
        $this->assertSame([2002, self::REPOSITORY_ID, 'acme/shop', 'develop', null], [$repository->github_account_id, $repository->github_repository_id, $repository->repository, $repository->branch, $repository->deploy_key_fingerprint]);
        $this->assertNoTokenStored();
    }

    public function testSeveralAccountsAreAskedOneAtATimeAndNamed(): void
    {
        $first = $this->githubConnection();
        $second = $this->githubConnection(['app_id' => 1002, 'account_id' => 2003, 'account_login' => 'octo', 'installation_id' => 3004]);
        $this->github([
            'POST /app/installations/3003/access_tokens' => Http::response(['token' => 'one'], 201),
            'POST /app/installations/3004/access_tokens' => Http::response('', 503),
            'DELETE /installation/token' => Http::response('', 204),
        ] + self::lists([self::repository(1, 'acme/shop'), self::repository(2, 'acme/site.git'), self::repository(3, 'acme/open', ['private' => false])]));

        $picker = $this->picker()->call('load', $first->id)
            ->assertSee('wire:init="load('.$second->id.')"', false)
            ->call('load', $second->id)
            ->assertDontSee('wire:init', false)
            ->assertSee(__('zimam.deployments.github.unreachable'));

        $select = $picker->instance()->form->getComponent('repository');
        $all = ['acme' => [
            "{$first->id}:1" => __('zimam.deployments.github.private', ['name' => 'acme/shop']),
            "{$first->id}:2" => __('zimam.deployments.github.unusable', ['name' => 'acme/site.git']),
            "{$first->id}:3" => 'acme/open',
        ]];
        $this->assertSame($all, $select->getOptions());
        $this->assertSame(['acme' => ["{$first->id}:3" => 'acme/open']], $select->getSearchResults('OPEN'));
        $this->assertSame([], $select->getSearchResults('nothing'));
        // A name Zimam can't use is in the list, and can't be chosen.
        $this->assertTrue($select->isOptionDisabled("{$first->id}:2", 'x'));
        $picker->fillForm(['repository' => "{$first->id}:2"])->assertSet('chosen', null)->call('submit')->assertHasFormErrors(['repository']);
        // Nor can an id that no list has.
        $picker->fillForm(['repository' => "{$second->id}:1"])->assertSet('chosen', null)->call('submit')->assertHasFormErrors(['repository']);
    }

    /** The list is kept for minutes, and a dropdown can be open for longer. */
    public function testAChoiceFromAListThatRanOutWaitsForItsReload(): void
    {
        $connection = $this->githubConnection();
        $this->tokens([null, fn () => Http::response('', 503)], more: self::lists([self::repository(self::REPOSITORY_ID, 'acme/shop')]));
        $key = "{$connection->id}:".self::REPOSITORY_ID;
        $picker = $this->picker()->call('load', $connection->id);

        Cache::flush();
        $picker->fillForm(['repository' => $key])
            ->assertSet('data.repository', $key)
            ->assertSee(__('zimam.deployments.github.asking', ['account' => 'acme']))
            ->call('submit')->assertNotDispatched('github-repository-chosen');
        // GitHub is down: the field is empty again, and the account's line says why.
        $picker->call('load', $connection->id)->assertSet('data.repository', null)->assertSee(__('zimam.deployments.github.unreachable'));

        $picker->call('refresh')->fillForm(['repository' => $key])->call('load', $connection->id)
            ->assertSet('chosen.key', $key)->assertSchemaStateSet(['branch' => 'main']);
        $this->assertSame(['loadBranches'], self::asks($picker));
    }

    /** The other account's list has the repository that the site deploys with its key. The owner chose another one. */
    public function testAChoiceThatWaitsForItsListIsNotReplaced(): void
    {
        $first = $this->githubConnection();
        $second = $this->githubConnection(['app_id' => 1002, 'account_id' => 2003, 'account_login' => 'octo', 'installation_id' => 3004]);
        $this->tokens(more: ['POST /app/installations/3004/access_tokens' => Http::response(['token' => 'two'], 201)]
            + self::lists([self::repository(5, 'acme/blog'), self::repository(self::REPOSITORY_ID, 'acme/shop')]));
        $site = $this->site();
        $this->connected($site);
        SiteRepository::sole()->update(['repository' => 'acme/shop']);
        $key = "{$first->id}:5";
        $picker = $this->picker($site->refresh())->call('load', $first->id);

        Cache::flush();
        $picker->fillForm(['repository' => $key])
            ->call('load', $second->id)->assertSet('data.repository', $key)->assertSet('chosen', null)
            ->call('load', $first->id)->assertSet('chosen.key', $key)->assertSchemaStateSet(['branch' => 'main']);
    }

    public function testAnEmptyRepositoryCannotBeConnected(): void
    {
        $connection = $this->githubConnection();
        $this->tokens(more: self::lists([self::repository(self::REPOSITORY_ID, 'acme/shop')], branches: []));

        $this->picker()->call('load', $connection->id)
            ->fillForm(['repository' => "{$connection->id}:".self::REPOSITORY_ID])
            ->call('loadBranches')
            ->assertSee(__('zimam.deployments.github.empty'))
            ->call('submit')->assertNotDispatched('github-repository-chosen');
    }

    /** Also when the branches can't be read: the name is known, and connecting asks GitHub again anyway. */
    #[TestWith([['main', 'has space', '12']])]
    #[TestWith([null])]
    public function testABranchCanBeTyped(?array $branches): void
    {
        $connection = $this->githubConnection();
        $this->tokens(more: self::lists([self::repository(self::REPOSITORY_ID, 'acme/shop')], $branches));
        $picker = $this->picker()->call('load', $connection->id)
            ->fillForm(['repository' => "{$connection->id}:".self::REPOSITORY_ID])
            ->call('loadBranches');

        $select = $picker->instance()->form->getComponent('branch');
        $this->assertSame(['feature/x' => __('zimam.deployments.github.typed', ['name' => 'feature/x'])], $select->getSearchResults('feature/x'));
        $this->assertSame([], $select->getSearchResults('no..good'));
        if ($branches === null) {
            $picker->assertSee(__('zimam.deployments.github.unreachable'));
        } else {
            $this->assertSame(['main' => 'main', 'has space' => __('zimam.deployments.github.unusable', ['name' => 'has space']), 12 => '12'], $select->getOptions());
            $this->assertTrue($select->isOptionDisabled('has space', 'x'));
            // An option's key, which PHP made an int. It leaves here as the name it is.
            $this->assertFalse($select->isOptionDisabled(12, '12'));
            $picker->fillForm(['branch' => 12])->call('submit')->assertHasNoFormErrors()->assertDispatched('github-repository-chosen', branch: '12');
        }

        $picker->fillForm(['branch' => 'has space'])->call('submit')->assertHasFormErrors(['branch'])
            ->fillForm(['branch' => 'feature/x'])->call('submit')->assertHasNoFormErrors()
            ->assertDispatched('github-repository-chosen', branch: 'feature/x');
    }

    /** @return array<string, array{int, ?string, string}> */
    public static function listProblems(): array
    {
        return [
            'GitHub is down' => [503, null, 'zimam.deployments.github.unreachable'],
            'uninstalled' => [404, null, 'zimam.github.access.lost'],
            'suspended' => [403, '2026-12-01T00:00:00Z', 'zimam.github.access.suspended'],
            'a refused key' => [401, null, 'zimam.github.access.refused'],
            'something else' => [418, null, 'zimam.deployments.github.unexpected'],
        ];
    }

    #[DataProvider('listProblems')]
    public function testWhyAnAccountHasNoListIsSaid(int $status, ?string $suspended, string $says): void
    {
        $connection = $this->githubConnection();
        $this->tokens([fn () => Http::response('', $status)], more: self::lists([]) + [
            'GET /app/installations/3003' => Http::response(self::installation(['suspended_at' => $suspended])),
        ]);

        $picker = $this->picker()->call('load', $connection->id)
            ->assertSee(__($says, ['account' => 'acme']))
            ->assertDontSee('wire:init', false);

        // Refresh asks again; now GitHub answers that nothing is allowed.
        $picker->call('refresh')->assertSee('wire:init="load(', false)
            ->call('load', $connection->id)
            ->assertDontSee(__($says, ['account' => 'acme']))
            ->assertSee(__('zimam.deployments.github.none_allowed'))
            ->assertSee($connection->manageUrl());
    }

    public function testRefreshReplacesTheKeptListAndAFailedOneKeepsIt(): void
    {
        $connection = $this->githubConnection();
        $this->tokens(more: self::lists([self::repository(1, 'acme/old')]));
        $picker = $this->picker()->call('load', $connection->id);
        $this->tokens([fn () => Http::response('', 503)], more: self::lists([self::repository(2, 'acme/new')]));

        $picker->call('refresh')->call('load', $connection->id)->assertSee(__('zimam.deployments.github.unreachable'));
        $this->assertSame('acme/old', app(Repositories::class)->cached($connection)[0]['name']);
        $picker->call('refresh')->call('load', $connection->id);
        $this->assertSame('acme/new', app(Repositories::class)->cached($connection)[0]['name']);
    }

    public function testAnAccountThatIsNotInstalledLeadsToTheGithubPage(): void
    {
        $this->githubConnection(['installation_id' => null]);

        $this->picker()->assertSee(__('zimam.deployments.github.not_installed'))->assertSee(Github::getUrl())->assertDontSee('wire:init', false);
    }

    public function testWithoutAConnectionTheKeyFormStaysAndGithubLeadsToItsPage(): void
    {
        $this->tab($this->site())
            ->assertSchemaStateSet(['source' => SiteRepository::SOURCE_DEPLOY_KEY], 'sourceForm')
            ->assertSee(__('zimam.deployments.help.repository'))
            ->fillForm(['source' => SiteRepository::SOURCE_GITHUB_APP], 'sourceForm')
            ->assertDontSee(__('zimam.deployments.help.repository'))
            ->assertSee(__('zimam.deployments.github.none'))
            ->assertSee(Github::getUrl());
    }

    /** With an account connected, a deploy key can still be chosen. Nothing but the owner's own choice takes a site off it (SwitchSourceTest). */
    public function testADeployKeyStaysPossible(): void
    {
        $this->githubConnection();
        $site = $this->site();

        $this->tab($site)
            ->fillForm(['source' => SiteRepository::SOURCE_DEPLOY_KEY], 'sourceForm')
            ->fillForm(['repository' => 'octo/shop', 'branch' => 'main'], 'repositoryForm')
            ->callAction('confirmRepository', ['current_password' => self::PASSWORD])
            ->assertHasNoFormErrors([], 'repositoryForm');
        $this->trackToTheEnd(AgentJob::sole());

        $this->assertTrue($site->repository()->first()->isConnected());
        $this->tab($site)
            ->assertDontSee(__('zimam.deployments.github.source'))
            ->assertDontSeeLivewire(GithubRepositoryPicker::class)
            ->assertSee(__('zimam.deployments.key.heading'))
            ->assertSee(__('zimam.deployments.webhook.heading'));
        $this->expectExceptionObject(new AgentConflict(__('zimam.deployments.repository.uses_key')));
        app(ConnectRepository::class)->fromGithub($site->refresh(), 2002, self::REPOSITORY_ID, 'acme/shop', 'main');
    }

    public function testAConnectedSiteShowsItsRepositoryAndNoKeyOrWebhook(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site);

        $this->tab($site)
            ->assertSee('https://github.com/acme/shop')
            ->assertSee(__('zimam.deployments.github.account_value', ['account' => 'acme']))
            ->assertSee(__('zimam.deployments.deploy_url.heading'))
            ->assertDontSee(__('zimam.deployments.key.heading'))
            ->assertDontSee(__('zimam.deployments.webhook.heading'))
            ->assertDontSee('/hooks/github')
            ->assertSee(__('zimam.deployments.settings.auto_deploy_help_github'))
            ->assertDontSee(__('zimam.deployments.help.repository'))
            ->assertActionHidden('regenerateWebhookSecret')
            ->assertDontSeeLivewire(GithubRepositoryPicker::class)
            ->set('choosing', true)
            ->assertSeeLivewire(GithubRepositoryPicker::class);
        // It opens with the repository and branch the site has, and asks GitHub one thing at a time.
        $this->tokens(more: self::lists([]));
        $connection = GithubConnection::sole();
        $picker = $this->picker($site)->assertSchemaStateSet(['branch' => 'main']);
        $this->assertSame(["load({$connection->id})"], self::asks($picker));
        $this->assertSame(['loadBranches'], self::asks($picker->call('load', $connection->id)));
        $this->assertSame([], self::asks($picker->call('loadBranches')));
        $this->assertSame(["load({$connection->id})"], self::asks($picker->call('refresh')));
        // Another element each time, or a request that got no answer would never be sent again.
        $this->assertStringContainsString("load-{$connection->id}-1", $picker->html());
        $this->assertStringContainsString("load-{$connection->id}-2", $picker->call('refresh')->html());
        $this->assertSame(['loadBranches'], self::asks($picker->call('load', $connection->id)));
        $this->assertStringContainsString('branches-'.$connection->id.':'.self::REPOSITORY_ID.'-2', $picker->html());
        $picker->call('loadBranches')
            ->fillForm(['branch' => 'develop'])->call('submit')->assertHasNoFormErrors()
            ->assertDispatched('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'acme/shop', branch: 'develop');
    }

    /** @param array<string, mixed>|null $connection */
    #[TestWith([null, [], 'disconnected'])]
    #[TestWith([['installation_id' => null], [], 'lost'])]
    #[TestWith([['suspended_at' => '2026-12-01'], [], 'suspended'])]
    #[TestWith([[], ['access_lost_at' => '2026-12-01'], 'gone'])]
    #[TestWith([[], [], null])]
    public function testTheTabSaysWhyTheNextDeployWouldFail(?array $connection, array $repository, ?string $says): void
    {
        if ($connection !== null) {
            $this->githubConnection($connection);
        }
        $site = $this->site();
        $this->onGithub($site, $repository);
        $tab = $this->tab($site);

        foreach (['disconnected', 'lost', 'suspended', 'gone'] as $key) {
            $text = __("zimam.github.access.{$key}", ['account' => 'acme', 'repository' => 'acme/shop']);
            $key === $says ? $tab->assertSee($text) : $tab->assertDontSee($text);
        }
    }

    /** Whether the server or GitHub ends it, the site keeps the repository it had. */
    public function testAFailedConnectLeavesTheOldRepository(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site);
        $before = SiteRepository::sole()->getAttributes();
        $this->tokens(name: 'acme/other');
        $this->agent->scriptJob('site.repo', ['failed'], errorCode: 'internal', message: 'The disk is full.');

        $job = app(ConnectRepository::class)->fromGithub($site->refresh(), 2002, self::REPOSITORY_ID, 'acme/other', 'develop')['job'];
        $this->trackToTheEnd($job);

        $this->assertSame('main', SiteRepository::sole()->branch);
        $this->assertSame('The disk is full.', $site->refresh()->last_error);
        $this->assertSame($before['github_repository_id'], SiteRepository::sole()->github_repository_id);
        $this->assertTrue(SiteRepository::sole()->isConnected());

        // Refused before a job: GitHub no longer allows it.
        $this->tokens([fn () => Http::response('', 422)]);
        try {
            app(ConnectRepository::class)->fromGithub($site->refresh(), 2002, 9, 'acme/third', 'main');
            $this->fail('No refusal.');
        } catch (AgentConflict $e) {
            $this->assertSame(__('zimam.github.access.gone', ['repository' => 'acme/third']), $e->getMessage());
        }
        $this->assertNull(SiteRepository::sole()->access_lost_at);
        $this->assertCount(1, $this->submitted('site.repo'));
    }

    /** A first connect that ends badly leaves nothing that looks connected, and a deploy key can be used next. */
    public function testAFirstConnectThatFailsCanBeFollowedByAKey(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->tokens();
        $this->agent->scriptJob('site.repo', ['failed'], errorCode: 'internal', message: 'No.');
        $this->trackToTheEnd(app(ConnectRepository::class)->fromGithub($site, 2002, self::REPOSITORY_ID, 'acme/shop', 'main')['job']);
        $this->assertFalse(SiteRepository::sole()->isConnected());
        $this->tab($site)->assertSee(__('zimam.deployments.github.source'))->assertSeeLivewire(GithubRepositoryPicker::class);

        $this->agent->scriptJob('site.repo', ['succeeded'], result: ['name' => 'shop', 'repository' => 'octo/shop', 'branch' => 'main', 'public_key' => 'ssh-ed25519 AAAA', 'fingerprint' => 'SHA256:x']);
        $this->trackToTheEnd(app(ConnectRepository::class)->run($site->refresh(), 'octo/shop', 'main')['job']);
        $repository = SiteRepository::sole();
        $this->assertSame([SiteRepository::SOURCE_DEPLOY_KEY, null, true], [$repository->source, $repository->github_repository_id, $repository->isConnected()]);
    }

    /** Refused at the submit: a busy agent keeps the row for the retry, any other answer takes it away. */
    public function testAFirstConnectThatIsRefusedLeavesNoRow(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->tokens([fn () => Http::response('', 503)]);
        $connect = fn () => app(ConnectRepository::class)->fromGithub($site->refresh(), 2002, self::REPOSITORY_ID, 'acme/shop', 'main');

        foreach ([__('zimam.github.access.unreachable') => null, 'no' => new AgentConflict('no')] as $message => $answer) {
            if ($answer !== null) {
                $this->agent->respond('site.repo', $answer);
            }
            try {
                $connect();
                $this->fail('No refusal.');
            } catch (AgentConflict $e) {
                $this->assertSame($message, $e->getMessage());
            }
            $this->assertSame(0, SiteRepository::count());
        }

        $this->agent->respond('site.repo', new AgentBusy('busy'));
        $this->assertSame(AgentJob::WAITING, $connect()['job']->status);
        $this->assertTrue(SiteRepository::sole()->usesGithub());
    }

    /** The id is the browser's. GitHub's answer for it decides which repository this is, and its name now. */
    public function testTheNameComesFromGithubAndNotFromTheBrowser(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->tokens(name: 'acme/really-this');

        $this->tab($site)
            ->dispatch('github-repository-chosen', accountId: 2002, repositoryId: self::REPOSITORY_ID, name: 'acme/shop', branch: 'main')
            ->callMountedAction()
            ->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame('acme/really-this', $this->submitted('site.repo')[0]['repository']);
    }

    /** @param array<string, mixed> $forged */
    #[TestWith([['accountId' => 999]])]
    #[TestWith([['repositoryId' => 999]])]
    #[TestWith([['branch' => '--upload-pack=x']])]
    public function testAForgedChoiceReachesNoServer(array $forged): void
    {
        $this->githubConnection();
        $this->tokens();

        $this->tab($this->site())
            ->dispatch('github-repository-chosen', ...$forged + ['accountId' => 2002, 'repositoryId' => self::REPOSITORY_ID, 'name' => 'acme/shop', 'branch' => 'main'])
            ->setActionData(['current_password' => self::PASSWORD])->callMountedAction();

        $this->assertSame([], $this->submitted('site.repo'));
        $this->assertSame(0, SiteRepository::count());
    }

    public function testAnOldAgentIsToldBeforeGithubIsAsked(): void
    {
        $this->githubConnection();
        $this->github([]);
        $this->agent->respond('agent.version', ['version' => '1.1.3', 'protocols' => [1], 'build' => 'release']);

        $this->expectExceptionObject(new AgentConflict(__('zimam.github.access.old_agent')));
        app(ConnectRepository::class)->fromGithub($this->site(), 2002, self::REPOSITORY_ID, 'acme/shop', 'main');
    }

    /** Deploy now with GitHub's no: the owner reads the reason, and no deploy is listed. */
    public function testDeployNowSaysWhyGithubRefused(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site);
        $this->tokens([fn () => Http::response('', 422), fn () => Http::response('', 503)]);

        $this->tab($site)->call('deployNow')
            ->assertNotified(__('zimam.github.access.gone', ['repository' => 'acme/shop']))
            // Still allowed: the owner may have put it right on GitHub.
            ->call('deployNow')
            ->assertSee(__('zimam.github.access.waiting'));
        $this->assertSame([], $this->submitted('site.deploy'));
    }

    public function testDeployNowAndRollbackWorkOnASiteOnGithub(): void
    {
        $this->githubConnection();
        $site = $this->site();
        $this->onGithub($site);
        $this->tokens();
        for ($i = 0; $i < 2; $i++) {
            $this->tab($site)->call('deployNow');
            $this->trackToTheEnd(AgentJob::latest('id')->first());
            $this->travel(1)->minutes();
        }
        $old = collect($this->agent->call(new SiteReleases('shop'))->data['releases'])->firstWhere('active', false)['id'];

        $this->tab($site)->assertSee($old)
            ->callAction(TestAction::make('rollback')->arguments(['release' => $old]), ['current_password' => self::PASSWORD])
            ->assertHasNoActionErrors();
        $this->assertSame([['name' => 'shop', 'release' => $old]], $this->submitted('site.rollback'));
    }
}
