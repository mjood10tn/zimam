<?php

namespace Tests\Feature\Sites;

use App\Filament\Resources\SiteResource;
use App\Filament\Resources\SiteResource\Pages\CreateSite;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Filament\Resources\SiteResource\Pages\DomainsTab;
use App\Filament\Resources\SiteResource\Pages\ListSites;
use App\Filament\Resources\SiteResource\Pages\SecurityTab;
use App\Filament\Resources\SiteResource\Pages\ViewSite;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\SiteRepository;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Dashboard\DashboardTestCase;

/** How the site pages read: the list's facts, a site's own bulletin, its grouped tabs and where its actions stand. */
final class SitePagesTest extends DashboardTestCase
{
    private function page(Site $site): Testable
    {
        return Livewire::test(ViewSite::class, ['record' => $site->getRouteKey()]);
    }

    private function deployed(Site $site, int $hoursAgo, string $status = Deployment::SUCCEEDED): void
    {
        $job = AgentJob::query()->create(['command' => 'site.deploy', 'subject' => "site:{$site->name}", 'status' => $status, 'params' => []]);
        Deployment::query()->create(['site_id' => $site->id, 'agent_job_id' => $job->id, 'trigger' => Deployment::MANUAL, 'status' => $status, 'commit' => str_repeat('ab12', 10), 'started_at' => now()->subHours($hoursAgo), 'finished_at' => now()->subHours($hoursAgo)]);
    }

    private function finding(Site $site, string $check, string $status, string $detail = 'OK'): void
    {
        SecurityFinding::query()->create(['scope' => 'site', 'site_id' => $site->id, 'check' => $check, 'status' => $status, 'detail' => $detail, 'checked_at' => now()->subMinutes(11)]);
    }

    /** The part of $html between two marks. */
    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, "no {$from}");
        $end = strpos($html, $to, $start);
        $this->assertNotFalse($end, "no {$to} after {$from}");

        return substr($html, $start, $end - $start);
    }

    public function testListShowsHttpsCertificateAndLastDeploy(): void
    {
        $this->deployed($this->site('shop', 6), 2);
        $this->deployed($this->site('blog', 71, ['type' => Site::STATIC, 'php_version' => null]), 1, Deployment::FAILED);
        $this->site('api', null);

        Livewire::test(ListSites::class)
            ->assertSeeInOrder([
                'api', 'api.example.com', 'Active', 'HTTP only', '8.4', 'Never',
                'blog', 'blog.example.com', 'Active', 'HTTPS on', '71 days left', 'Static', 'Never',
                'shop', 'shop.example.com', 'Active', 'HTTPS on', '6 days left', '8.4', '2 hours ago',
            ]);
    }

    public function testListSaysWhichCertificatesAreInTrouble(): void
    {
        $this->site('expired', -1);
        $this->site('failed', 20)->certificate->update(['status' => Certificate::FAILED]);
        $this->site('issuing', 20)->certificate->update(['status' => Certificate::ISSUING]);

        Livewire::test(ListSites::class)->assertSeeInOrder([
            'expired.example.com', 'Certificate expired',
            'failed.example.com', 'HTTP only, certificate failed',
            'issuing.example.com', 'HTTP only, certificate requested',
        ])->assertSeeHtml(['zimam-word-critical']);
    }

    public function testListOpensWithItsCountAndWhatNeedsAttention(): void
    {
        $this->site('blog');
        Livewire::test(ListSites::class)
            ->assertSeeInOrder(['zimam-opening', 'One site.', 'Nothing needs your attention.'], false)
            ->assertActionExists('create', fn ($action): bool => $action->getColor() === 'gray');

        $this->site('shop', 6);
        $this->site('old', null, ['status' => Site::FAILED]);
        Livewire::test(ListSites::class)
            ->assertSeeInOrder(['Three sites.', 'Site old failed to set up. The certificate for shop expires in 6 days.']);
    }

    public function testAnEmptyListSaysWhatASiteIs(): void
    {
        Livewire::test(ListSites::class)
            ->assertSeeInOrder(['No sites yet.', 'Create your first site', 'A site is a domain served from its own folder'])
            ->assertDontSee('Nothing needs your attention.');
    }

    /** Below the opening on the pages that have one, above the heading on the others. */
    public function testTheAgentBannerStandsOnce(): void
    {
        $site = $this->site('shop');
        $this->agentDown();

        foreach ([SiteResource::getUrl('index'), SiteResource::getUrl('view', ['record' => $site]), SiteResource::getUrl('create')] as $url) {
            $this->assertSame(1, substr_count((string) $this->get($url)->assertOk()->getContent(), 'class="zimam-banner"'), $url);
        }
    }

    public function testCreatePageIsNamedAfterItsButton(): void
    {
        Livewire::test(CreateSite::class)->assertSee('New site')->assertDontSee('Create Site');
    }

    public function testAHealthySiteOpensWithItsNameAndAddress(): void
    {
        $site = $this->site('blog');
        $opening = $this->between($this->page($site)->html(), 'zimam-opening', '</header>');

        $this->assertMatchesRegularExpression('/<h1[^>]*>\s*blog\s*<\/h1>/', $opening);
        $this->assertStringContainsString('No warnings. Nothing needs your attention.', $opening);
        $this->assertStringContainsString('href="https://blog.example.com"', $opening);
        $this->assertStringContainsString('href="'.SiteResource::getUrl('index').'"', $opening);
    }

    public function testASiteOpensWithItsOwnWarnings(): void
    {
        $shop = $this->site('shop', 6, ['last_error' => "nginx -t failed\nline 2"]);
        $this->finding($shop, 'home_permissions', SecurityFinding::FAIL, 'The home folder is open to others.');
        $this->finding($shop, 'certificate_valid', SecurityFinding::WARN, 'The certificate ends in 6 days.');
        $this->finding($shop, 'https_redirect', SecurityFinding::INCONCLUSIVE, 'Could not ask.');
        $this->finding($this->site('blog', 3), 'home_permissions', SecurityFinding::FAIL, 'Not this one.');

        $this->page($shop)
            ->assertSeeInOrder([
                'One critical, two warnings.',
                'Home folder permissions', 'Fail', 'The home folder is open to others.',
                'The certificate for shop expires in 6 days', 'Warning',
                'The last change to shop failed', 'Warning', 'nginx -t failed', 'line 2',
            ])
            // The panel's own row says it, and its answer isn't known.
            ->assertDontSee(['The certificate ends in 6 days.', 'Could not ask.'])
            ->assertDontSee(['The certificate for blog expires', 'Not this one.']);
    }

    public function testAFailedCertificateIsAWarningWithItsReason(): void
    {
        $shop = $this->site('shop', 20);
        $shop->certificate->update(['status' => Certificate::FAILED, 'last_error' => 'Timeout during connect']);

        $page = $this->page($shop)->assertSeeInOrder(['One critical problem.', 'The certificate for shop wasn’t issued', 'Timeout during connect']);
        $this->assertStringContainsString('Retry certificate', $this->between($page->html(), 'zimam-opening', '</header>'));
    }

    public function testASiteInTheMakingSaysSo(): void
    {
        $this->page($this->site('wiki', null, ['status' => Site::PROVISIONING]))->assertSeeInOrder(['zimam-opening', 'This site is being set up.'], false)->assertDontSee('No warnings.');
        $this->page($this->site('gone', null, ['status' => Site::DELETING]))->assertSeeInOrder(['zimam-opening', 'This site is being deleted.'], false);
    }

    public function testAFailedSiteOffersRetryInItsOpening(): void
    {
        $page = $this->page($this->site('old', null, ['status' => Site::FAILED, 'last_error' => 'nginx -t failed']))
            ->assertSeeInOrder(['One critical problem.', 'Site old failed to set up', 'nginx -t failed']);
        $this->assertStringContainsString("mountAction('retry'", $this->between($page->html(), 'zimam-opening', '</header>'));
    }

    public function testOverviewStatesTheSitesFacts(): void
    {
        $shop = $this->site('shop', 48, ['type' => Site::LARAVEL, 'template_version' => 7]);
        $this->deployed($shop, 2);
        $this->finding($shop, 'home_permissions', SecurityFinding::PASS);
        $this->finding($shop, 'dotfiles_blocked', SecurityFinding::WARN);

        $facts = $this->between($this->page($shop)->html(), 'zimam-fact-grid', '</dl>');
        $text = preg_replace('/\s+/', ' ', strip_tags($facts));
        foreach (['Status Active', 'Address https://shop.example.com', 'Type Laravel', 'PHP version 8.4', 'Certificate Issued, expires 19 Dec 2026', 'Last deploy 2 hours ago, ab12ab1', 'Security checks 1 of 2 pass', 'Config template version 7'] as $fact) {
            $this->assertStringContainsString($fact, $text);
        }
    }

    /** Switching PHP is rare and deleting is final: neither is a primary button nor stands in the opening. */
    public function testRareActionsStandInOverview(): void
    {
        $page = $this->page($this->site('shop', null));
        $html = $page->html();
        $opening = $this->between($html, 'zimam-opening', '</header>');

        $this->assertStringContainsString("mountAction('issueCertificate'", $opening);
        $this->assertStringNotContainsString("mountAction('switchPhp'", $opening);
        $this->assertStringNotContainsString("mountAction('delete'", $opening);
        $this->assertStringContainsString("mountAction('switchPhp'", $this->between($html, 'zimam-fact-grid', '</dl>'));
        $this->assertGreaterThan(strpos($html, '</dl>'), strpos($html, "mountAction('delete'"));
        $page->assertActionHasColor('issueCertificate', 'gray')
            ->assertActionHasColor('switchPhp', 'gray')
            ->assertActionHasColor('delete', 'danger');
    }

    /** The banner says that actions are paused: a button that would only answer the same is off, as every guarded action is. */
    public function testFormsArePausedWhileTheAgentIsUnreachable(): void
    {
        $site = $this->site('shop');
        $site->domains()->create(['hostname' => 'shop.net', 'is_primary' => false]);
        $this->agent->connectRepository($site->name, 'octo/shop', 'main');
        SiteRepository::createFor($site, 'octo/shop', 'main')->fill(['deploy_key_public' => 'ssh-ed25519 AAAA', 'deploy_key_fingerprint' => 'SHA256:x'])->save();
        $off = fn (string $tab): int => preg_match_all('/<(?:button|fieldset)(?=[^>]*\sdisabled)[^>]*(?:type="submit"|wire:click="deployNow"|wire:key="redirect-)/', Livewire::test($tab, ['site' => $site])->html());

        $this->assertSame([0, 0, 0], array_map($off, [DomainsTab::class, SecurityTab::class, DeploymentsTab::class]));
        $this->agentDown();
        // Deployments has Deploy now and Save repository.
        $this->assertSame([1, 1, 2], array_map($off, [DomainsTab::class, SecurityTab::class, DeploymentsTab::class]));
    }

    public function testTabsStandInGroups(): void
    {
        $tabs = function (Site $site): array {
            preg_match_all('/<button(?=[^>]*role="tab")(?:[^>]*?data-group="([^"]*)")?[^>]*>\s*<span[^>]*>\s*(.*?)\s*<\/span>/s', $this->page($site)->html(), $found, PREG_SET_ORDER);

            return array_map(fn (array $m): string => ltrim($m[1].': '.$m[2], ': '), $found);
        };

        $this->assertSame([
            'Site: Overview', 'Domains', 'Security',
            'Code: Deployments', 'Environment', 'Workers', 'Schedule',
            'Data: Database', 'Cache', 'Backups',
            'Activity: Jobs', 'Logs',
        ], $tabs($this->site('shop')));
        $this->assertNotContains('Workers', $tabs($this->site('docs', null, ['type' => Site::STATIC, 'php_version' => null])));
    }
}
