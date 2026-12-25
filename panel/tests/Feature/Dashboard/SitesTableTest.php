<?php

namespace Tests\Feature\Dashboard;

use App\Filament\Resources\SiteResource;
use App\Filament\Widgets\SitesTable;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\SecurityFinding;
use App\Models\Site;
use Livewire\Livewire;

/** Every site with its state, its certificate, its PHP version and its last deploy, on the Dashboard. */
final class SitesTableTest extends DashboardTestCase
{
    public function testListsTheSitesByName(): void
    {
        $shop = $this->site('shop', 6);
        $this->site('blog', 71, ['type' => Site::STATIC, 'php_version' => null]);
        $this->site('api', null);
        foreach (['succeeded' => 2, 'failed' => 1] as $status => $hours) {
            $job = AgentJob::query()->create(['command' => 'site.deploy', 'subject' => 'site:shop', 'status' => $status, 'params' => []]);
            Deployment::query()->create(['site_id' => $shop->id, 'agent_job_id' => $job->id, 'trigger' => Deployment::MANUAL, 'status' => $status, 'started_at' => now()->subHours($hours), 'finished_at' => now()->subHours($hours)]);
        }
        SecurityFinding::query()->create(['scope' => 'site', 'site_id' => $shop->id, 'check' => 'certificate_valid', 'status' => 'pass', 'detail' => 'OK', 'checked_at' => now()->subMinutes(11)]);

        Livewire::test(SitesTable::class)
            ->assertSee('3 sites')
            ->assertSeeInOrder([
                'api', 'api.example.com', 'Active', 'HTTP only', '8.4',
                'blog', 'blog.example.com', 'Active', 'HTTPS on', 'cert 71 d', 'Static',
                'shop', 'shop.example.com', 'Active', 'HTTPS on', 'cert 6 d', '8.4', '2h ago', '03:30',
            ])
            ->assertSeeHtml('<span class="zimam-word-warning">cert 6 d</span>')
            ->assertDontSeeHtml('<span class="zimam-word-warning">cert 71 d</span>')
            ->assertSeeHtml('href="'.SiteResource::getUrl('view', ['record' => $shop]).'"');
    }

    public function testCertificateStates(): void
    {
        $this->site('expired', -1);
        $this->site('failed', 20)->certificate->update(['status' => Certificate::FAILED]);
        $this->site('issuing', 20)->certificate->update(['status' => Certificate::ISSUING]);

        Livewire::test(SitesTable::class)->assertSeeInOrder([
            '<span class="zimam-word-critical">cert expired</span>',
            '<span class="zimam-word-critical">cert failed</span>',
            'requesting a cert',
        ], false);
    }

    /** A job on the site, its certificate or its databases counts, and one that ended doesn't. */
    public function testShowsWhichSiteHasAJob(): void
    {
        $shop = $this->site('shop');
        $this->site('blog');
        $job = new AgentJob(['command' => 'cert.issue', 'status' => AgentJob::RUNNING, 'params' => []]);
        $job->related()->associate($shop->certificate)->save();

        $html = Livewire::test(SitesTable::class)->assertSee('Job running')->html();
        $this->assertSame(1, substr_count($html, 'Job running'));

        $job->update(['status' => AgentJob::SUCCEEDED]);
        Livewire::test(SitesTable::class)->assertDontSee('Job running');
    }

    public function testSitesThatAreNotReady(): void
    {
        $this->site('old', null, ['status' => Site::FAILED, 'last_error' => "nginx -t failed\nline 2"]);
        $this->site('wiki', null, ['status' => Site::PROVISIONING]);

        Livewire::test(SitesTable::class)
            ->assertSeeInOrder(['old', 'Failed while setting up.', 'nginx -t failed', 'wiki', 'Setting up'])
            ->assertDontSee('line 2')
            ->assertSeeHtml('zimam-pending');
    }

    /** A name of 253 characters keeps both its ends and gives its whole self on hover. */
    public function testLongDomainIsCutInTheMiddle(): void
    {
        $long = implode('.', [str_repeat('a', 60), str_repeat('b', 60), str_repeat('c', 60), str_repeat('d', 57), 'example.com']);
        $this->site('long')->primaryDomain->update(['hostname' => $long]);

        Livewire::test(SitesTable::class)
            ->assertSeeHtml('title="'.$long.'"')
            ->assertSee('…')
            ->assertSee('dd.example.com')
            ->assertDontSeeHtml(">{$long}<");
    }

    public function testNoSitesYet(): void
    {
        Livewire::test(SitesTable::class)
            ->assertSee('Create your first site')
            ->assertSeeHtml('href="'.SiteResource::getUrl('create').'"')
            ->assertDontSeeHtml('<table');
    }

    /** Only the first warning's button is the primary one, so an empty list's is primary only without warnings. */
    public function testFirstSiteButtonLeavesTheAccentToAWarning(): void
    {
        Livewire::test(SitesTable::class)->assertSee('New site')->assertSeeHtml('fi-color-primary');

        $this->agent->respond('system.status', $this->statusWith(['reboot_required' => true]));
        $this->travel(11)->seconds();
        Livewire::test(SitesTable::class)->assertSee('New site')->assertDontSeeHtml('fi-color-primary');
    }

    /** What the panel stored stays, dimmed with its times struck, and nothing can be created. */
    public function testAgentDown(): void
    {
        $shop = $this->site('shop');
        SecurityFinding::query()->create(['scope' => 'site', 'site_id' => $shop->id, 'check' => 'certificate_valid', 'status' => 'pass', 'detail' => 'OK', 'checked_at' => now()->subMinutes(11)]);
        $create = 'href="'.SiteResource::getUrl('create').'"';
        Livewire::test(SitesTable::class)->assertSeeHtml($create);

        $this->agentDown();

        Livewire::test(SitesTable::class)
            ->assertSeeHtml(['zimam-stale', '<s>03:30</s>'])
            ->assertSee('Paused until the agent answers.')
            ->assertDontSeeHtml($create);
    }

    /** The Dashboard isn't the Sites page: past 20 it links there. */
    public function testManySitesLinkToTheSitesPage(): void
    {
        foreach (range(1, 21) as $n) {
            $this->site(sprintf('site%02d', $n));
        }

        Livewire::test(SitesTable::class)
            ->assertSee('site20')
            ->assertDontSee('site21')
            ->assertSee('All 21 sites');
    }
}
