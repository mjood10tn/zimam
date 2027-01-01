<?php

namespace Tests\Feature\Github;

use App\Filament\Pages\Github;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Github\ManifestFlow;
use App\Livewire\GithubRepositoryPicker;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/** While the connection isn't finished, nothing shows that it is coming. */
final class SwitchedOffTest extends GithubTestCase
{
    protected function setUp(): void
    {
        // Read when the app starts, as on a server.
        $_ENV['ZIMAM_GITHUB_AVAILABLE'] = $_SERVER['ZIMAM_GITHUB_AVAILABLE'] = 'false';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_ENV['ZIMAM_GITHUB_AVAILABLE'] = $_SERVER['ZIMAM_GITHUB_AVAILABLE'] = 'true';
        parent::tearDown();
    }

    public function testItIsOffUnlessTurnedOn(): void
    {
        unset($_ENV['ZIMAM_GITHUB_AVAILABLE'], $_SERVER['ZIMAM_GITHUB_AVAILABLE']);
        putenv('ZIMAM_GITHUB_AVAILABLE');

        $this->assertFalse((require config_path('zimam.php'))['github']['available']);
    }

    public function testNoAddressExists(): void
    {
        foreach (['/admin/github', '/github/callback?code=x&state=y', '/github/installed', '/hooks/github-app'] as $address) {
            $this->get("https://panel.test{$address}")->assertNotFound();
            $this->post("https://panel.test{$address}")->assertNotFound();
        }
        // The webhook answers strangers with a 404 even when it is there.
        $this->assertNotContains(ManifestFlow::HOOK_PATH, array_map(fn ($route): string => $route->uri(), Route::getRoutes()->getRoutes()));
        auth()->logout();
        $this->get('https://panel.test/github/callback')->assertNotFound();
        $this->get('https://panel.test/admin/github')->assertNotFound();
    }

    public function testNoPageMentionsIt(): void
    {
        $this->get('https://panel.test/admin')->assertOk()->assertDontSee('admin/github');
        Livewire::test(Github::class)->assertForbidden();
    }

    /** Not even when an account is still connected from before. */
    public function testTheDeploymentsTabHasOnlyTheKeyForm(): void
    {
        $this->githubConnection();

        Livewire::test(DeploymentsTab::class, ['site' => $this->site()])
            ->assertSee(__('zimam.deployments.help.repository'))
            ->assertDontSee(__('zimam.deployments.github.source'))
            ->assertDontSeeLivewire(GithubRepositoryPicker::class);
    }
}
