<?php

namespace Tests\Feature\Dashboard;

use App\Agent\AgentClient;
use App\Agent\FakeAgentClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every panel page carries a small footer that says this is a beta and
 * links to the public known-issues page (R08-D9).
 */
final class BetaNoticeTest extends TestCase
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

    public function testFooterShowsBetaAndKnownIssuesLink(): void
    {
        $this->signIn();

        $this->get('/admin')->assertOk()
            ->assertSee('<strong>Beta</strong>', false)
            ->assertSee('href="'.self::KNOWN_ISSUES.'"', false);
    }

    public function testFooterAlsoShowsOnSignInPage(): void
    {
        $this->app->instance(AgentClient::class, new FakeAgentClient);

        $this->get('/admin/login')->assertOk()
            ->assertSee('href="'.self::KNOWN_ISSUES.'"', false);
    }

    public function testFooterStringsComeFromLang(): void
    {
        $this->signIn();
        app()->setLocale('xx');
        app('translator')->addLines([
            'zimam.beta.label' => 'Probe label',
            'zimam.beta.known_issues' => 'Probe link text',
        ], 'xx');

        $this->get('/admin')->assertOk()
            ->assertSee('Probe link text')
            ->assertSee('<strong>Probe label</strong>', false)
            ->assertDontSee('<strong>Beta</strong>', false);
    }
}
