<?php

namespace Tests\Feature\Platform;

use App\Agent\AgentClient;
use App\Agent\FakeAgentClient;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sidebar: the two overview pages, then the other pages in named groups. */
final class NavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AgentClient::class, new FakeAgentClient);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    public function testPagesAreGrouped(): void
    {
        $this->get('/admin')->assertOk();

        $groups = [];
        foreach (Filament::getPanel('admin')->getNavigation() as $group) {
            $this->assertFalse($group->isCollapsible());
            $groups[$group->getLabel() ?? ''] = array_map(fn ($item) => $item->getLabel(), collect($group->getItems())->values()->all());
        }

        $this->assertSame([
            '' => ['Dashboard', 'Monitoring'],
            'Sites' => ['Sites', 'Jobs', 'Logs'],
            'Server' => ['PHP versions', 'MySQL', 'Cache', 'Node.js'],
            'Security' => ['Security checks', 'Server security', 'Backups'],
            'Panel' => ['Notifications', 'Settings', 'Updates', 'AI access', 'GitHub'],
        ], $groups);
    }

    /** The page is named Security checks, apart from Server security; its address stays. */
    public function testSecurityChecksKeepsItsAddress(): void
    {
        $this->get('/admin/security')->assertOk()->assertSee('Security checks');
    }
}
