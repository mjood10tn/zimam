<?php

namespace Tests\Feature\Sites;

use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Filament\Resources\SiteResource\Pages\DomainsTab;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Site;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A site's Domains tab (v0.9.0, D1, D4): extra names, sent as the whole list. */
final class DomainsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    /** @param list<string> $aliases */
    private function site(array $aliases = ['shop.net'], bool $https = false, string $name = 'shop', string $main = 'shop.com'): Site
    {
        $site = Site::create(['name' => $name, 'type' => Site::STATIC, 'status' => Site::ACTIVE]);
        $site->domains()->create(['hostname' => $main, 'is_primary' => true]);
        $site->securitySettings()->create();
        foreach ($aliases as $alias) {
            $site->domains()->create(['hostname' => $alias, 'is_primary' => false]);
        }
        if ($https) {
            $site->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->addDays(80)]);
        }

        return $site;
    }

    /** @return list<array<string, mixed>> */
    private function submitted(): array
    {
        return array_values(array_column(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit' && $c['command'] === 'site.domains'), 'params'));
    }

    private function trackToTheEnd(AgentJob $job): AgentJob
    {
        for ($i = 0; $i < 10 && ! $job->refresh()->isFinished(); $i++) {
            $track = (new TrackAgentJob($job->fresh()))->withFakeQueueInteractions();
            app()->call([$track, 'handle']);
        }

        return $job;
    }

    public function testAddDomainSendsTheWholeSortedList(): void
    {
        $site = $this->site();

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->callAction('addWww')
            ->assertNotified(__('zimam.domains.submitted', ['name' => 'shop']));

        $this->assertSame([['name' => 'shop', 'aliases' => ['shop.net', 'www.shop.com'], 'redirect' => true]], $this->submitted());
        $this->assertSame(['shop.net'], $site->aliasNames(), 'the rows change with the outcome, not before');
    }

    /** Review Focus 1: never a raw name. */
    public function testNameIsNormalized(): void
    {
        $site = $this->site([]);

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->callAction('add', ['domain' => 'Bücher.De.'])
            ->assertHasActionErrors(['domain']);
        $this->assertSame([], $this->submitted());

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->callAction('add', ['domain' => 'Bücher.de']);
        $this->assertSame(['xn--bcher-kva.de'], $this->submitted()[0]['aliases']);
        $this->trackToTheEnd(AgentJob::sole());

        Livewire::test(DomainsTab::class, ['site' => $site->fresh()])
            ->callAction('add', ['domain' => 'SHOP.org']);
        $this->assertSame(['shop.org', 'xn--bcher-kva.de'], $this->submitted()[1]['aliases']);
    }

    public function testRefusesMainPanelAndOtherSitesNames(): void
    {
        $site = $this->site();
        $this->site([], false, 'blog', 'blog.com')->domains()->create(['hostname' => 'blog.net', 'is_primary' => false]);

        foreach (['shop.com', 'panel.example.com', 'blog.com', 'blog.net', 'shop.net'] as $name) {
            Livewire::test(DomainsTab::class, ['site' => $site])
                ->callAction('add', ['domain' => $name])
                ->assertHasActionErrors(['domain']);
        }
        $this->assertSame([], $this->submitted());
    }

    public function testRefusesThe21stName(): void
    {
        $site = $this->site(array_map(fn (int $i): string => sprintf('d%02d.example.net', $i), range(1, Site::MAX_ALIASES)));

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->assertActionDisabled('add')
            ->assertActionDisabled('addWww')
            ->callAction('add', ['domain' => 'extra.example.net']);

        $this->assertSame([], $this->submitted());
    }

    public function testWwwButtonShownOnlyWhileMissing(): void
    {
        $site = $this->site();

        Livewire::test(DomainsTab::class, ['site' => $site])->assertActionVisible('addWww');

        $site->domains()->create(['hostname' => 'www.shop.com', 'is_primary' => false]);

        Livewire::test(DomainsTab::class, ['site' => $site->fresh()])->assertActionHidden('addWww');
    }

    /** A hidden action still draws itself, disabled, unless the view asks first. */
    public function testWwwButtonIsNotDrawnOnceTheNameIsThere(): void
    {
        Livewire::test(DomainsTab::class, ['site' => $this->site()])->assertSee('Add www.shop.com');
        Livewire::test(DomainsTab::class, ['site' => $this->site(['www.wiki.com'], name: 'wiki', main: 'wiki.com')])->assertDontSee('Add www.wiki.com');
    }

    /** Several Remove buttons on one page each say what they remove. */
    public function testRemoveNamesItsDomain(): void
    {
        Livewire::test(DomainsTab::class, ['site' => $this->site(['shop.net', 'www.shop.com'])])
            ->assertSeeHtml(['aria-label="Remove shop.net"', 'aria-label="Remove www.shop.com"']);
    }

    /** The list changes when the job ends, without a reload. */
    public function testFollowsTheSitesJob(): void
    {
        $site = $this->site();
        Livewire::test(DomainsTab::class, ['site' => $site])->assertDontSeeHtml('wire:poll');

        AgentJob::forceCreate(['command' => 'site.domains', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => $site->getMorphClass(), 'related_id' => $site->id]);
        Livewire::test(DomainsTab::class, ['site' => $site->fresh()])
            ->assertSeeHtml('wire:poll.5s')
            ->assertSee(__('zimam.sites.busy'));
    }

    public function testRemoveSendsTheListWithoutIt(): void
    {
        $site = $this->site(['shop.net', 'www.shop.com']);

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->callAction(TestAction::make('remove')->arguments(['domain' => 'shop.net']), ['current_password' => 'password']);

        $this->assertSame([['name' => 'shop', 'aliases' => ['www.shop.com'], 'redirect' => true]], $this->submitted());
    }

    public function testRemoveNeedsThePasswordAndWarnsOnHttps(): void
    {
        $site = $this->site(['shop.net'], true);

        foreach ([['current_password' => 'not the password'], ['current_password' => '']] as $wrong) {
            Livewire::test(DomainsTab::class, ['site' => $site])
                ->callAction(TestAction::make('remove')->arguments(['domain' => 'shop.net']), $wrong)
                ->assertHasActionErrors(['current_password']);
        }
        $this->assertSame([], $this->submitted());

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->mountAction(TestAction::make('remove')->arguments(['domain' => 'shop.net']))
            ->assertMountedActionModalSee(__('zimam.domains.reissue_warning'));
    }

    /** A refused switch is drawn again from the stored value, so the radios can't show a choice that wasn't saved. */
    public function testRefusedRedirectClickKeepsTheStoredRadio(): void
    {
        $site = $this->site();
        AgentJob::forceCreate(['command' => 'site.php', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => $site->getMorphClass(), 'related_id' => $site->id]);

        $tab = Livewire::test(DomainsTab::class, ['site' => $site]);
        $tab->call('setRedirect', false)->assertNotified(__('zimam.sites.busy'));

        $this->assertSame([], $this->submitted());
        $html = $tab->html();
        $this->assertMatchesRegularExpression('/value="1"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="0"\s+checked/', $html);
        $this->assertStringContainsString('wire:key="redirect-1"', $html, 'a new key makes the browser draw the radios again');
    }

    public function testSwitchingToServeKeepsTheList(): void
    {
        $site = $this->site();

        Livewire::test(DomainsTab::class, ['site' => $site])->call('setRedirect', false);

        $this->assertSame([['name' => 'shop', 'aliases' => ['shop.net'], 'redirect' => false]], $this->submitted());
        $this->trackToTheEnd(AgentJob::sole());
        $this->assertFalse($site->fresh()->redirect_aliases);
    }

    public function testRedirectSwitchIsRefusedWhileTheAgentIsDown(): void
    {
        $site = $this->site();
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));

        Livewire::test(DomainsTab::class, ['site' => $site])->call('setRedirect', false)->assertNotified(__('zimam.agent.paused'));

        $this->assertSame([], $this->submitted());
        $this->assertTrue($site->fresh()->redirect_aliases);
    }

    public function testRedirectSwitchIsRefusedWhileTheSiteIsBeingDeleted(): void
    {
        $site = $this->site();
        $site->update(['status' => Site::DELETING]);

        Livewire::test(DomainsTab::class, ['site' => $site])->call('setRedirect', false)->assertNotified(__('zimam.sites.not_ready.deleting'));

        $this->assertSame([], $this->submitted());
    }

    /** D4: what the agent reports is what is stored. */
    public function testOutcomeWritesAgentsList(): void
    {
        $site = $this->site(['shop.net']);
        $this->agent->scriptJob('site.domains', ['running', 'succeeded'], result: ['name' => 'shop', 'aliases' => ['shop.org', 'www.shop.com'], 'redirect' => false]);

        Livewire::test(DomainsTab::class, ['site' => $site])->callAction('addWww');
        $this->trackToTheEnd(AgentJob::sole());

        $site->refresh();
        $this->assertSame(['shop.org', 'www.shop.com'], $site->aliasNames());
        $this->assertFalse($site->redirect_aliases);
    }

    /** A reissue's new expiry is stored on the site's certificate. */
    public function testOutcomeStoresTheCertificatesNewExpiry(): void
    {
        $site = $this->site(['shop.net'], true);
        $expires = now()->addDays(90)->startOfSecond();
        $this->agent->scriptJob('site.domains', ['running', 'succeeded'], result: ['name' => 'shop', 'aliases' => ['shop.net', 'www.shop.com'], 'redirect' => true, 'certificate_expires' => $expires->toIso8601String()]);

        Livewire::test(DomainsTab::class, ['site' => $site])->callAction('addWww');
        $this->trackToTheEnd(AgentJob::sole());

        $this->assertTrue($site->certificate()->first()->expires_at->equalTo($expires));
    }

    /** With no extra names the agent says redirect is false; the owner's choice stays. */
    public function testEmptyListKeepsTheRedirectChoice(): void
    {
        $site = $this->site(['shop.net']);
        $this->agent->scriptJob('site.domains', ['running', 'succeeded'], result: ['name' => 'shop', 'aliases' => [], 'redirect' => false]);

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->callAction(TestAction::make('remove')->arguments(['domain' => 'shop.net']), ['current_password' => 'password']);
        $this->trackToTheEnd(AgentJob::sole());

        $site->refresh();
        $this->assertSame([], $site->aliasNames());
        $this->assertTrue($site->redirect_aliases);
    }

    /** Review Focus 2: the agent's reason reaches the owner and the rows stay. */
    public function testFailedOutcomeShowsAgentMessage(): void
    {
        $site = $this->site(['shop.net']);
        $this->agent->scriptJob('site.domains', ['running', 'failed'], errorCode: 'conflict', message: 'Site blog already uses www.shop.com.');

        Livewire::test(DomainsTab::class, ['site' => $site])->callAction('addWww');
        $this->trackToTheEnd(AgentJob::sole());

        $site->refresh();
        $this->assertSame(['shop.net'], $site->aliasNames());
        Livewire::test(DomainsTab::class, ['site' => $site])->assertSee('Site blog already uses www.shop.com.');
    }

    #[DataProvider('reissuingActions')]
    public function testHttpsSiteWarnsBeforeReissue(string $action): void
    {
        Livewire::test(DomainsTab::class, ['site' => $this->site(['shop.net'], true)])
            ->mountAction($action)
            ->assertMountedActionModalSee(__('zimam.domains.reissue_warning'));
    }

    /** @return array<string, array{string}> */
    public static function reissuingActions(): array
    {
        return ['the add form' => ['add'], 'the www button' => ['addWww']];
    }

    public function testNoWarningWithoutHttps(): void
    {
        $site = $this->site(['shop.net']);

        Livewire::test(DomainsTab::class, ['site' => $site])
            ->mountAction('add')
            ->assertMountedActionModalDontSee(__('zimam.domains.reissue_warning'));
    }

    public function testSiteListShowsExtraCount(): void
    {
        $this->site(['shop.net', 'www.shop.com']);

        $this->get('/admin/sites')->assertOk()->assertSee('shop.com +2');
    }

    public function testTabIsOnTheSitePage(): void
    {
        $site = $this->site();

        $this->get("/admin/sites/{$site->getRouteKey()}")
            ->assertOk()
            ->assertSee(__('zimam.domains.main'))
            ->assertSee('shop.net');
    }
}
