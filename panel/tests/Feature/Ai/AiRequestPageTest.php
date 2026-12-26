<?php

namespace Tests\Feature\Ai;

use App\Agent\Exceptions\AgentConflict;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\ServerSecurity;
use App\Filament\Resources\AgentJobResource;
use App\Mcp\Approvals;
use App\Mcp\Change;
use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestView;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Ai\WaitingRequest;

/** The page where the owner approves or refuses what an AI tool asked for (D6). */
final class AiRequestPageTest extends AiTestCase
{
    private const RULE = ['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => []];

    private function shop(string ...$databases): Site
    {
        $this->agent->installMysql()->siteOnServer('shop');
        array_map(fn (string $name) => $this->agent->database('shop', $name), $databases);

        return $this->site();
    }

    private function page(AiRequest $request): Testable
    {
        return Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
    }

    private function submits(): int
    {
        return count(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit'));
    }

    private function withTwoFactor(): void
    {
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
    }

    /** Everything the panel stored, as one text. */
    private function everyTable(): string
    {
        return implode("\n", array_map(fn (string $table): string => json_encode(DB::table($table)->get(), JSON_INVALID_UTF8_SUBSTITUTE), array_column(Schema::getTables(), 'name')));
    }

    private function assertHasNoForm(Testable $page): void
    {
        $page->assertDontSeeHtml('type="password"')->assertDontSee(__('zimam.ai.request.approve'))->assertDontSee(__('zimam.ai.request.refuse'));
    }

    public function testNeedsSignIn(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $url = "https://panel.test/admin/ai-requests/{$request->public_id}";
        // An owner without two-factor sign-in sets that up first, as on every page.
        $this->get($url)->assertRedirect();
        $this->withTwoFactor();
        $this->get($url)->assertOk()->assertSee(__('zimam.ai.tools.delete_site.title'));

        auth()->logout();

        $this->get($url)->assertRedirect('https://panel.test/admin/login');
    }

    public function testAnUnknownIdIsNotFound(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->withTwoFactor();
        foreach (['01JAAAAAAAAAAAAAAAAAAAAAAA', (string) $request->id, "{$request->public_id}x"] as $id) {
            $this->get("https://panel.test/admin/ai-requests/{$id}")->assertNotFound();
        }

        $page = $this->page($request);
        $request->delete();
        $page->call('approve', self::PASSWORD)->assertNotFound();
    }

    public function testWrongPasswordRunsNothing(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        $page = $this->page($request);
        foreach (['not the password', '', null, ['x']] as $wrong) {
            $page->call('approve', $wrong)->assertSee(__('zimam.confirm_password.wrong'));
        }
        $page->call('approve');
        $page->call('approve', self::PASSWORD)->assertSee('Too many');

        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertSame(0, $this->submits());
    }

    public function testApprovingShowsHowItWent(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        $page = $this->page($request)->assertSee('shop.example.com')->assertSeeHtml('<bdi>Claude</bdi>')
            ->call('approve', self::PASSWORD)
            ->assertHasNoErrors()->assertNoRedirect()
            ->assertSee(__('zimam.ai.request.state.approved'))
            ->assertSee(AgentJobResource::getUrl('view', ['record' => AgentJob::sole()]));

        $this->assertHasNoForm($page);
        $this->assertCount(1, $this->submitted('site.destroy'));
        // Called by hand once more.
        $page->call('approve', self::PASSWORD);
        $this->assertCount(1, $this->submitted('site.destroy'));
    }

    public function testRefusing(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        $page = $this->page($request)->call('refuse')->assertSee(__('zimam.ai.request.state.refused'));

        $this->assertHasNoForm($page);
        $this->assertSame(AiRequest::REFUSED, $request->refresh()->status);
        $this->assertSame(0, $this->submits());
    }

    public function testADecidedRequestHasNoForm(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        foreach ([AiRequest::APPROVED, AiRequest::REFUSED, AiRequest::EXPIRED, AiRequest::ENDED, AiRequest::FAILED] as $status) {
            $request->update(['status' => $status, 'error' => $status === AiRequest::FAILED ? 'It broke.' : null]);
            $page = $this->page($request)->assertSee(__("zimam.ai.request.state.{$status}"));
            $this->assertHasNoForm($page);
        }
        $page->assertSee('It broke.');

        $request->update(['status' => AiRequest::OPEN, 'error' => null, 'expires_at' => now()->subSecond()]);
        $this->assertHasNoForm($this->page($request)->assertSee(__('zimam.ai.request.state.expired')));
    }

    public function testShowsOldAndNew(): void
    {
        $this->agent->firewall([self::RULE, ['id' => 'games', 'proto' => 'udp', 'port_from' => 9000, 'port_to' => 9010, 'from' => ['203.0.113.0/24']] + self::RULE]);
        $request = $this->ask('set_firewall_rules', ['rules' => [['action' => 'deny'] + self::RULE]]);

        $this->page($request)
            ->assertSee(__('zimam.ai.request.now'))->assertSee(__('zimam.ai.request.after'))
            ->assertSeeInOrder(['app', 'Allow TCP 8080', 'from anywhere', 'Deny TCP 8080', 'from anywhere', 'games', 'Allow UDP 9000–9010', '203.0.113.0/24', __('zimam.ai.request.removed')])
            ->assertSee(__('zimam.ai.tools.set_firewall_rules.notes.countdown'));
    }

    public function testAPageOutOfDateRunsNothing(): void
    {
        $this->agent->firewall([self::RULE]);
        $request = $this->ask('set_firewall_rules', ['rules' => []]);
        $page = $this->page($request)->assertDontSee('9443');

        // The owner adds a rule in another tab.
        $this->agent->firewall([self::RULE, ['id' => 'added', 'port_from' => 9443, 'port_to' => 9443] + self::RULE]);
        $page->call('approve', self::PASSWORD)->assertSee(__('zimam.ai.request.changed'))->assertSee('9443');

        $this->assertSame(0, $this->submits());
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);

        $page->call('approve', self::PASSWORD)->assertRedirect(ServerSecurity::getUrl());
        $this->assertCount(1, $this->submitted('firewall.rules'));
    }

    /** The page takes the new list on any redraw, so it says so even when only the password was wrong. */
    public function testANewListIsSaidAlsoAfterAWrongPassword(): void
    {
        $this->agent->firewall([self::RULE]);
        $page = $this->page($this->ask('set_firewall_rules', ['rules' => []]));
        $this->agent->firewall([self::RULE, ['id' => 'added', 'port_from' => 9443, 'port_to' => 9443] + self::RULE]);

        $page->call('approve', 'not the password')->assertSee(__('zimam.ai.request.changed'))->assertSee('9443');
    }

    public function testDeletingASiteNamesItsDatabases(): void
    {
        $this->shop('s_shop_main', 's_shop_wiki');

        $this->page($this->ask('delete_site', ['site' => 'shop', 'drop_databases' => true]))
            ->assertSee('s_shop_main')->assertSee('s_shop_wiki')
            ->assertSee(__('zimam.ai.tools.delete_site.changes.databases_deleted'))
            ->assertDontSee(__('zimam.ai.tools.delete_site.changes.databases_stay'));
        $this->page($this->ask('delete_site', ['site' => 'shop']))
            ->assertSee('s_shop_main')
            ->assertSee(__('zimam.ai.tools.delete_site.changes.databases_stay'))
            ->assertSee(__('zimam.ai.tools.delete_site.notes.databases_block'))
            ->assertDontSee(__('zimam.ai.tools.delete_site.changes.databases_deleted'));
    }

    public function testMarkupInArgumentsIsText(): void
    {
        $this->shop();
        $this->everything()->update(['name' => '<b>Zimam</b>']);
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $request->update(['status' => AiRequest::FAILED, 'error' => '<script>alert(1)</script>']);

        $this->page($request)->assertDontSeeHtml('<b>Zimam</b>')->assertDontSeeHtml('<script>alert(1)</script>')
            ->assertSee('<b>Zimam</b>')->assertSee('<script>alert(1)</script>');

        $view = $this->change('<img src=x onerror=alert(1)>', "{{ 1 + 1 }}\n<b>two</b>");
        $view->assertDontSee('<img', false)->assertDontSee('<b>', false)->assertSee('<img src=x onerror=alert(1)>')->assertSee('{{ 1 + 1 }}');
    }

    /** One change as the page draws it: no tool with free text is here yet. */
    private function change(?string $old, ?string $new): TestView
    {
        return $this->view('ai.partials.change', ['change' => new Change('Script', $old, $new)]);
    }

    public function testHiddenCharactersAreShown(): void
    {
        $script = "npm ci\u{202E}\necho \u{200B}done";
        $this->change(null, $script)
            ->assertSee("npm ci[U+202E]\necho [U+200B]done")
            ->assertSee(__('zimam.ai.request.hidden'))
            ->assertDontSee("\u{202E}")->assertDontSee("\u{200B}");
        $this->change("npm ci\n", 'echo [U+200B]')->assertDontSee(__('zimam.ai.request.hidden'));
        // Nothing there, and an empty text, are said apart, outside the box that holds a value.
        $this->change(null, '')->assertSeeInOrder([__('zimam.ai.request.nothing'), __('zimam.ai.request.empty')])->assertDontSee('zimam-code');
    }

    public function testAFirewallChangeGoesToServerSecurity(): void
    {
        $request = $this->ask('set_firewall_rules', ['rules' => [self::RULE]]);

        $this->page($request)->call('approve', self::PASSWORD)->assertRedirect(ServerSecurity::getUrl());

        $this->assertCount(1, $this->submitted('firewall.rules'));
        $this->assertNotContains('change.confirm', array_column($this->agent->calls(), 'command'));
    }

    /** What the server refused has no countdown, so the page stays and says why. */
    public function testAFirewallChangeThatFailedStaysHere(): void
    {
        $request = $this->ask('set_firewall_rules', ['rules' => [self::RULE]]);
        $this->agent->respond('firewall.rules', new AgentConflict('Rule app would lock you out.'));

        $this->page($request)->call('approve', self::PASSWORD)->assertNoRedirect()->assertSee('Rule app would lock you out.');
    }

    public function testEnvValuesAreTypedByTheOwner(): void
    {
        $this->shop();
        $this->agent->env('shop', "APP_NAME=Shop\n");
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);

        $page = $this->page($request)->assertSee('API_KEY')->assertSeeHtml('data-typed="API_KEY"')->assertDontSeeHtml('wire:model');
        $page->call('approve', self::PASSWORD, ['API_KEY' => 's3cret-value'])->assertHasNoErrors()->assertSee(__('zimam.ai.request.state.approved'));

        $this->assertSame([['name' => 'shop', 'content' => "APP_NAME=Shop\nAPI_KEY=s3cret-value\n"]], $this->submitted('site.env.write'));
        $this->assertStringNotContainsString('s3cret-value', $this->everyTable());
        $this->assertStringNotContainsString('s3cret-value', json_encode($page->snapshot).$page->html());
    }

    public function testNoPasswordInTheSnapshot(): void
    {
        $this->shop();
        $page = $this->page($this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY', 'API_URL']]));
        $holds = fn (string $text): bool => str_contains(json_encode($page->snapshot).$page->html().$this->everyTable(), $text);

        $page->call('approve', 'wr0ng-password', ['API_KEY' => 's3cret-value', 'API_URL' => 's3cret-too'])->assertSee(__('zimam.confirm_password.wrong'));
        $this->assertFalse($holds('wr0ng-password') || $holds('s3cret'));
        // Right, but a value is missing: said by its name.
        $page->call('approve', self::PASSWORD, ['API_KEY' => 's3cret-value'])->assertSee(__('zimam.ai.request.typed_missing', ['key' => 'API_URL']));
        $this->assertFalse($holds(self::PASSWORD) || $holds('s3cret'));
        // Not even a list where a text goes.
        $page->call('approve', self::PASSWORD, 's3cret-value')->assertSee(__('zimam.ai.request.typed_missing', ['key' => 'API_KEY']));
        $this->assertFalse($holds('s3cret'));

        $page->call('approve', self::PASSWORD, ['API_KEY' => 's3cret-value', 'API_URL' => 's3cret-too']);
        $this->assertFalse($holds(self::PASSWORD) || $holds('s3cret'));
        $this->assertCount(1, $this->submitted('site.env.write'));
    }

    public function testEnvValuesCantCarryOne(): void
    {
        $this->shop();

        $said = $this->toolError($this->callTool('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY'], 'values' => ['API_KEY' => 's3cret-value']]));

        $this->assertSame('values: '.__('zimam.ai.unknown_argument'), $said);
        $this->assertStringNotContainsString('s3cret-value', $this->everyTable());
    }

    public function testAReasonHoldsItBackButNotRefusing(): void
    {
        $site = $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $page = $this->page($request);
        $job = new AgentJob(['agent_job_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'command' => 'site.deploy', 'params' => [], 'status' => AgentJob::RUNNING]);
        $job->related()->associate($site);
        $job->save();

        $page->call('approve', self::PASSWORD)->assertSee(__('zimam.sites.busy'))->assertSee(__('zimam.ai.request.approve'));
        $this->assertSame(0, $this->submits());

        // The site is another one now: nothing to approve, and it can still be refused.
        $site->delete();
        $page = $this->page($request)->assertSee(__('zimam.ai.request.target_gone'))->assertDontSeeHtml('type="password"');
        $page->call('approve', self::PASSWORD);
        $this->assertSame(0, $this->submits());
        $page->call('refuse');
        $this->assertSame(AiRequest::REFUSED, $request->refresh()->status);
    }

    /** Its site went right as it was asked for, or as the page reads it. */
    public function testARequestWithoutItsSiteCanStillBeRefused(): void
    {
        $request = WaitingRequest::create($this->user);

        $this->page($request)->assertSee(__('zimam.ai.unknown_site'))->assertDontSeeHtml('type="password"')->call('refuse');

        $this->assertSame(AiRequest::REFUSED, $request->refresh()->status);
    }

    public function testWhatThePageShowedCantBeSetByHand(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        foreach (['requestId', 'shown'] as $property) {
            try {
                $this->page($request)->set($property, 'x');
                $this->fail("{$property} was set.");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(app(Approvals::class)->review($request)['shown'], $this->page($request)->get('shown'));
    }
}
