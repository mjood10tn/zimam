<?php

namespace Tests\Feature\Dashboard;

use App\Agent\AgentClient;
use App\Agent\FakeAgentClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every panel page carries a small footer that links to the public
 * known-issues page (R08-D9) and no longer calls Zimam a beta.
 */
final class FooterTest extends TestCase
{
    use RefreshDatabase;

    private const KNOWN_ISSUES = 'https://github.com/mjood10tn/zimam/blob/master/docs/known-issues.md';

    private function signIn(): void
    {
        $this->app->instance(AgentClient::class, new FakeAgentClient);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    public function testFooterShowsTheKnownIssuesLinkAndNoBeta(): void
    {
        $this->signIn();

        $this->get('/admin')->assertOk()
            ->assertSee('href="'.self::KNOWN_ISSUES.'"', false)
            ->assertDontSee('Beta');
    }

    public function testFooterAlsoShowsOnSignInPage(): void
    {
        $this->app->instance(AgentClient::class, new FakeAgentClient);

        $this->get('/admin/login')->assertOk()
            ->assertSee('href="'.self::KNOWN_ISSUES.'"', false)
            ->assertDontSee('Beta');
    }

    public function testFooterStringsComeFromLang(): void
    {
        $this->signIn();
        app()->setLocale('xx');
        app('translator')->addLines([
            'zimam.footer.known_issues' => 'Probe link text',
        ], 'xx');

        $this->get('/admin')->assertOk()
            ->assertSee('Probe link text');
    }
}
