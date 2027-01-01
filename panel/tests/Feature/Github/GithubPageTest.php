<?php

namespace Tests\Feature\Github;

use App\Filament\Pages\Github;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;

/** The GitHub page: what is stored at once, what GitHub says after it, connecting and disconnecting. */
final class GithubPageTest extends GithubTestCase
{
    private const INSTALLATIONS = 'GET /app/installations';

    private function page(): Testable
    {
        return Livewire::test(Github::class);
    }

    /** @return array<string, mixed> GitHub's answers for a connection that works, with this many repositories */
    private static function working(int $count, string $selection = 'selected'): array
    {
        return [
            self::INSTALLATIONS => Http::response([self::installation(['repository_selection' => $selection])]),
            'POST /app/installations/3003/access_tokens' => Http::response(['token' => 'listing-token'], 201),
            'GET /installation/repositories' => Http::response(['total_count' => $count, 'repositories' => []]),
            'DELETE /installation/token' => Http::response('', 204),
        ];
    }

    public function testThePageDrawsWithoutAskingGithub(): void
    {
        $this->githubConnection(['repository_selection' => 'selected', 'checked_at' => now()]);

        $this->get(Github::getUrl())->assertOk()
            ->assertSee('acme')
            ->assertSee(__('zimam.github.statuses.connected'))
            ->assertSee('wire:init="load"', false)
            ->assertDontSee('wire:poll', false);

        Http::assertNothingSent();
    }

    public function testWithoutHttpsConnectingSaysWhy(): void
    {
        $this->requestOver('http');

        $this->page()->assertActionDisabled('connect')->assertSee(__('zimam.github.blocker.https'));
    }

    public function testConnectingAsksForThePasswordAndPostsTheManifest(): void
    {
        $page = $this->page()->assertDontSee(__('zimam.github.accounts'));
        $page->callAction('connect', ['account' => 'personal', 'current_password' => 'not the password'])->assertHasActionErrors(['current_password'])->assertNotDispatched('github-manifest');

        $page->setActionData(['account' => 'organization', 'organization' => 'acme-inc', 'current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors();

        $page->assertDispatched('github-manifest', fn (string $event, array $sent): bool => str_starts_with($sent['url'], 'https://github.com/organizations/acme-inc/settings/apps/new?state=')
            && json_decode($sent['manifest'], true)['public'] === false);
        $state = substr($page->effects['dispatches'][0]['params']['url'], -64);
        $this->assertStringNotContainsString($state, $page->html());
        $this->assertTrue(Cache::has(self::attemptKey($state)));
    }

    #[TestWith([''])]
    #[TestWith(['-acme'])]
    #[TestWith(['acme/shop'])]
    #[TestWith(['a?state=x'])]
    #[TestWith(['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'])]
    public function testAnOrganizationMustHaveAGithubName(string $name): void
    {
        $this->page()->callAction('connect', ['account' => 'organization', 'organization' => $name, 'current_password' => self::PASSWORD])
            ->assertHasActionErrors(['organization'])->assertNotDispatched('github-manifest');
    }

    #[TestWith(['selected', 0])]
    #[TestWith(['selected', 3])]
    #[TestWith(['all', 12])]
    public function testTheInstallationIsFoundAndItsRepositoriesCounted(string $selection, int $count): void
    {
        $connection = $this->githubConnection(['installation_id' => null]);
        $json = 0;
        $this->github(self::working($count, $selection) + ['PATCH /app/hook/config' => function () use (&$json) {
            $json++;

            return Http::response([]);
        }]);

        $page = $this->page()->assertSee(__('zimam.github.statuses.unfinished'))->assertSee('https://github.com/apps/zimam-test/installations/new', false)->call('load');

        $page->assertSee(__('zimam.github.statuses.connected'))
            ->assertSee(trans_choice("zimam.github.repositories_count.{$selection}", $count, ['count' => $count]))
            ->assertSee('https://github.com/organizations/acme/settings/installations/3003', false);
        $connection->refresh();
        $this->assertSame([3003, $selection], [$connection->installation_id, $connection->repository_selection]);
        $this->assertNotNull($connection->checked_at);

        // Known by now, so the webhook isn't set again.
        $page->call('load');
        $this->assertSame(1, $json);
    }

    public function testAnInstallationOnAnotherAccountIsNotTaken(): void
    {
        $connection = $this->githubConnection(['installation_id' => null]);
        $this->github([self::INSTALLATIONS => Http::response([self::installation(['id' => 666, 'account' => ['id' => 9, 'login' => 'acme']])])]);

        $this->page()->call('load')->assertSee(__('zimam.github.statuses.awaiting_approval'));

        $this->assertNull($connection->refresh()->installation_id);
    }

    /** Until GitHub takes the webhook's setting, the installation isn't stored, so the next check tries again. */
    public function testAWebhookSettingThatDidNotArriveIsSentAgain(): void
    {
        $connection = $this->githubConnection(['installation_id' => null]);
        $this->github(['PATCH /app/hook/config' => Http::response([], 503)] + self::working(1));

        $this->page()->call('load')->assertSee(__('zimam.github.error.unreachable'));
        $this->assertNull($connection->refresh()->installation_id);

        $this->github(['PATCH /app/hook/config' => Http::response([], 422)] + self::working(1));
        $this->page()->call('load')->assertSee(__('zimam.github.statuses.connected'));
        $this->assertSame(3003, $connection->refresh()->installation_id);
    }

    public function testASuspendedInstallation(): void
    {
        $connection = $this->githubConnection(['repository_selection' => 'all']);
        $this->github([self::INSTALLATIONS => Http::response([self::installation(['suspended_at' => '2026-12-31T10:00:00+03:00'])])]);

        $this->page()->call('load')->assertSee(__('zimam.github.statuses.suspended'))->assertSee(__('zimam.github.explained.suspended', ['account' => 'acme']));

        $this->assertSame('2026-12-31 07:00:00', $connection->refresh()->suspended_at->toDateTimeString());
    }

    /** Uninstalled, or the app deleted. */
    #[TestWith([200])]
    #[TestWith([404])]
    public function testAConnectionThatIsGoneOnGithubCanBeConnectedAgain(int $status): void
    {
        $connection = $this->githubConnection(['repository_selection' => 'all']);
        $this->github([self::INSTALLATIONS => Http::response([], $status)]);

        $this->page()->call('load')->assertSee(__('zimam.github.statuses.lost'))->assertSee(__('zimam.github.connect.again'))
            ->mountAction('connect', ['connection' => $connection->id])
            ->assertActionDataSet(['account' => 'organization', 'organization' => 'acme']);

        $this->assertNull($connection->refresh()->installation_id);
    }

    /** Refused by GitHub, or unreadable here: then GitHub isn't asked. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARefusedKeyChangesNothingStored(bool $readable): void
    {
        $this->githubConnection(['repository_selection' => 'selected', 'checked_at' => now()]);
        if (! $readable) {
            DB::table('github_connections')->update(['private_key' => 'not encrypted']);
        }
        $before = DB::table('github_connections')->get()->toArray();
        $this->travel(1)->hours();
        $this->github([self::INSTALLATIONS => Http::response([], 401)]);

        $this->page()->call('load')
            ->assertSee(__('zimam.github.statuses.refused'))->assertSee(__('zimam.github.explained.refused', ['account' => 'acme']))
            ->assertDontSee(__('zimam.github.statuses.connected'));

        $this->assertEquals($before, DB::table('github_connections')->get()->toArray());
        Http::assertSentCount($readable ? 1 : 0);
    }

    public function testGithubDownChangesNothingStored(): void
    {
        $this->travelTo('2026-12-31 09:00:00');
        $connection = $this->githubConnection(['repository_selection' => 'selected', 'suspended_at' => now(), 'checked_at' => now()]);
        $this->githubConnection(['app_id' => 1, 'account_id' => 2, 'account_login' => 'other']);
        $before = GithubConnection::orderBy('id')->get()->toArray();
        $this->travel(1)->hours();
        $this->github([self::INSTALLATIONS => Http::response([], 503)]);

        $this->page()->call('load')->assertSee(__('zimam.github.error.unreachable'))->assertSee('<s>31 Dec 2026, 09:00</s>', false)
            ->assertSet("live.{$connection->id}.error", __('zimam.github.error.unreachable'));

        $this->assertSame($before, GithubConnection::orderBy('id')->get()->toArray());
        // The second account isn't asked: it would wait as long.
        Http::assertSentCount(1);
    }

    public function testARateLimitSaysUntilWhen(): void
    {
        $this->travelTo('2026-12-31 14:00:00');
        $this->githubConnection();
        $this->github([self::INSTALLATIONS => Http::response([], 429, ['retry-after' => '1200'])]);

        $this->page()->call('load')->assertSee(__('zimam.github.error.wait', ['time' => '14:20']));
    }

    /** An answer that can't be read is not an uninstalled app. */
    #[TestWith([[['id' => 1, 'account' => ['id' => 2002, 'login' => 'acme'], 'repository_selection' => 'none']]])]
    #[TestWith([[['id' => 1, 'account' => ['id' => 2002, 'login' => 'acme'], 'repository_selection' => 'all', 'suspended_at' => 'soon']]])]
    public function testAnAnswerThatMakesNoSenseChangesNothing(array $answer): void
    {
        $connection = $this->githubConnection();
        $this->github([self::INSTALLATIONS => Http::response($answer)]);

        $this->page()->call('load')->assertSee(__('zimam.github.error.unexpected'));

        $this->assertSame(3003, $connection->refresh()->installation_id);
    }

    public function testAFullPageWithoutTheAccountIsNoAnswer(): void
    {
        $connection = $this->githubConnection();
        $this->github([self::INSTALLATIONS => Http::response(array_fill(0, 100, self::installation(['account' => ['id' => 9, 'login' => 'x']])))]);

        $this->page()->call('load')->assertSee(__('zimam.github.error.unexpected'));

        $this->assertSame(3003, $connection->refresh()->installation_id);
    }

    private function repository(string $site, string $source, int $account): void
    {
        SiteRepository::createFor($this->site(Site::PHP, $site), "acme/{$site}", 'main')->update(['source' => $source, 'github_account_id' => $account, 'github_repository_id' => 1]);
    }

    public function testDisconnectingNamesTheSitesAndAsksForThePassword(): void
    {
        $connection = $this->githubConnection();
        $this->repository('shop', SiteRepository::SOURCE_GITHUB_APP, 2002);
        $this->repository('blog', SiteRepository::SOURCE_GITHUB_APP, 2002);
        $this->repository('other', SiteRepository::SOURCE_GITHUB_APP, 9);
        $this->repository('keyed', SiteRepository::SOURCE_DEPLOY_KEY, 2002);
        $uninstalled = 0;
        $this->github(['DELETE /app/installations/3003' => function () use (&$uninstalled) {
            $uninstalled++;

            return Http::response('', 202);
        }]);

        $page = $this->page()->mountAction('disconnect', ['connection' => $connection->id])
            ->assertMountedActionModalSee(trans_choice('zimam.github.disconnect.sites', 2, ['count' => 2, 'sites' => 'blog, shop']))
            ->setActionData(['current_password' => 'not the password'])->callMountedAction()->assertHasActionErrors(['current_password']);
        $this->assertSame([1, 0], [GithubConnection::count(), $uninstalled]);

        $page->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified(__('zimam.github.disconnect.done', ['account' => 'acme']));

        $this->assertSame([0, 1], [GithubConnection::count(), $uninstalled]);
        // The sites still say which account they need.
        $this->assertSame(2, SiteRepository::where('github_account_id', 2002)->where('source', SiteRepository::SOURCE_GITHUB_APP)->count());
    }

    /** Gone already is as good as removed; no answer deletes the key here all the same, and says so. */
    #[TestWith([404, 'done'])]
    #[TestWith([503, 'half'])]
    #[TestWith([401, 'half'])]
    public function testDisconnectingWhenGithubDoesNotTakeIt(int $status, string $said): void
    {
        $connection = $this->githubConnection();
        $this->github(['DELETE /app/installations/3003' => Http::response([], $status)]);

        $this->page()->callAction('disconnect', ['current_password' => self::PASSWORD], ['connection' => $connection->id])
            ->assertNotified(__("zimam.github.disconnect.{$said}", ['account' => 'acme']));

        $this->assertSame(0, GithubConnection::count());
    }

    /** The owner may have installed the app since the last check, so GitHub is asked first. */
    #[TestWith([200, true, 'done', 1])]
    #[TestWith([200, false, 'done', 0])]
    #[TestWith([404, false, 'done', 0])]
    #[TestWith([503, false, 'half', 0])]
    #[TestWith([401, false, 'half', 0])]
    public function testRemovingAnUnfinishedConnectionLooksForItsInstallation(int $status, bool $found, string $said, int $deletions): void
    {
        $connection = $this->githubConnection(['installation_id' => null]);
        $deleted = 0;
        $this->github([
            self::INSTALLATIONS => Http::response($found ? [self::installation()] : [], $status),
            'DELETE /app/installations/3003' => function () use (&$deleted) {
                $deleted++;

                return Http::response('', 202);
            },
        ]);

        $page = $this->page()->mountAction('disconnect', ['connection' => $connection->id])
            ->assertMountedActionModalSee(__('zimam.github.disconnect.not_installed.what'))->unmountAction()
            ->callAction('disconnect', ['current_password' => self::PASSWORD], ['connection' => $connection->id])
            ->assertNotified(__("zimam.github.disconnect.{$said}", ['account' => 'acme']));

        $this->assertSame([0, $deletions], [GithubConnection::count(), $deleted]);

        // From a page that still shows it.
        $page->callAction('disconnect', ['current_password' => self::PASSWORD], ['connection' => $connection->id])
            ->assertNotified(__('zimam.github.disconnect.gone'));
    }
}
