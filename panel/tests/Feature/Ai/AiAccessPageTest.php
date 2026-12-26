<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\AiAccess;
use App\Filament\Resources\AgentJobResource\Pages\ListAgentJobs;
use App\Mcp\AiAccess as AiSwitch;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Settings\PanelSettings;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** The AI access page: the switch, the address and the connected tools (D1, D2). */
final class AiAccessPageTest extends AiTestCase
{
    private function page(): Testable
    {
        return Livewire::test(AiAccess::class);
    }

    private function enabled(): bool
    {
        // A new instance each time: the settings are remembered per object.
        $this->app->forgetInstance(PanelSettings::class);

        return app(PanelSettings::class)->aiAccess();
    }

    private function request(AiConnection $c, string $tool): AiRequest
    {
        return $c->requests()->create(['tool' => $tool, 'arguments' => [], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()]);
    }

    public function testTurningOnAsksForThePassword(): void
    {
        app(PanelSettings::class)->setAiAccess(false);

        $page = $this->page()->assertDontSee('https://panel.test/mcp');
        $page->callAction('turnOn', ['current_password' => 'not the password'])->assertHasActionErrors(['current_password']);
        $this->assertFalse($this->enabled());

        $this->page()->callAction('turnOn', ['current_password' => self::PASSWORD])->assertHasNoActionErrors()->assertSee('https://panel.test/mcp');
        $this->assertTrue($this->enabled());
    }

    public function testWithoutHttpsTheSwitchSaysWhy(): void
    {
        app(PanelSettings::class)->setAiAccess(false);
        $this->requestOver('http');

        $this->page()->assertActionDisabled('turnOn')->assertSee(__('zimam.ai.blocker.https'));
        $this->assertFalse($this->enabled());
    }

    public function testTurningOffDisconnects(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $this->connection();

        $this->page()->mountAction('turnOff')->assertMountedActionModalSee(trans_choice('zimam.ai.page.off_confirm', 2, ['count' => 2]));
        $this->assertNull($c->refresh()->disconnected_at);

        $this->page()->callAction('turnOff');
        $this->assertNotNull($c->refresh()->disconnected_at);
        $this->assertFalse($this->enabled());
    }

    public function testAddingAccessAsksForThePassword(): void
    {
        $c = $this->connection(['sites' => 'read', 'jobs' => 'write']);

        // Adds in one row and removes in another: the password covers the whole change.
        $page = $this->page()
            ->set("boxes.{$c->id}.sites.write", true)
            ->set("boxes.{$c->id}.jobs.write", false)
            ->call('save', $c->id)
            ->assertActionMounted('addAccess')
            ->assertMountedActionModalSee(__('zimam.ai.page.adds', ['boxes' => __('zimam.ai.connect.box', ['access' => __('zimam.ai.connect.write'), 'row' => __('zimam.ai.rows.sites')])]));
        $this->assertSame(['sites' => 'read', 'jobs' => 'write'], $c->refresh()->permissions);

        $page->callMountedAction()->assertHasActionErrors(['current_password']);
        $page->setActionData(['current_password' => 'not the password'])->callMountedAction()->assertHasActionErrors(['current_password']);
        $this->assertSame(['sites' => 'read', 'jobs' => 'write'], $c->refresh()->permissions);

        $page->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(['jobs' => 'read', 'sites' => 'write'], $c->refresh()->permissions);
    }

    public function testRemovingAccessDoesNot(): void
    {
        $c = $this->connection(['sites' => 'write', 'jobs' => 'write']);
        $sites = $this->request($c, 'delete_site');
        $jobs = $this->request($c, 'cancel_job');

        $this->page()->set("boxes.{$c->id}.sites.write", false)->call('save', $c->id)->assertActionNotMounted();

        $this->assertSame(['jobs' => 'write', 'sites' => 'read'], $c->refresh()->permissions);
        $this->assertSame(AiRequest::ENDED, $sites->refresh()->status);
        $this->assertSame(AiRequest::OPEN, $jobs->refresh()->status);
    }

    public function testAStalePageCannotAddAccessWithoutThePassword(): void
    {
        $c = $this->connection(['sites' => 'write']);
        $page = $this->page();
        // Taken away in another tab: this page still shows Write ticked.
        $c->update(['permissions' => ['sites' => 'read']]);

        $page->call('save', $c->id)->assertActionMounted('addAccess');

        $this->assertSame(['sites' => 'read'], $c->refresh()->permissions);
    }

    public function testADisconnectedOrUnknownToolChangesNothing(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $page = $this->page()->set("boxes.{$c->id}.sites.write", true)->call('save', $c->id);
        app(AiSwitch::class)->disconnect($c);

        // The password was asked for, and the tool went meanwhile.
        $page->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertNotified(__('zimam.ai.page.gone'));
        $this->assertSame(['sites' => 'read'], $c->refresh()->permissions);

        foreach ([$c->id, 999999, 'x', null] as $id) {
            $this->page()->call('save', $id)->assertNotified(__('zimam.ai.page.gone'));
            foreach (['disconnect', 'rename', 'addAccess'] as $action) {
                $this->page()->call('mountAction', $action, ['connection' => $id])->call('callMountedAction')->assertHasNoErrors('boxes');
            }
        }
        $this->assertSame('Claude', $c->refresh()->name);
        $this->assertSame(['sites' => 'read'], $c->permissions);
    }

    public function testRename(): void
    {
        $c = $this->connection();
        $rename = fn (string $name) => $this->page()->callAction('rename', ['name' => $name], ['connection' => $c->id]);

        foreach (['', "\u{202E} \u{200B}", str_repeat('a', 65)] as $bad) {
            $rename($bad)->assertHasActionErrors(['name']);
        }
        $this->assertSame('Claude', $c->refresh()->name);

        $rename("Work\u{202E} laptop")->assertHasNoActionErrors();
        $this->assertSame('Work laptop', $c->refresh()->name);
        $rename(str_repeat('a', 64))->assertHasNoActionErrors();
        $this->assertSame(64, strlen($c->refresh()->name));

        // Only the name: the return host isn't a field, and a hand-made value for it goes nowhere.
        $this->page()->callAction('rename', ['name' => 'x', 'return_host' => 'evil.test'], ['connection' => $c->id]);
        $this->assertSame('claude.ai', $c->refresh()->return_host);
    }

    public function testAHostileNameIsPrintedAsText(): void
    {
        $this->connection()->update(['name' => '<script>alert(1)</script>', 'return_host' => '<img src=x>']);

        $this->page()
            ->assertSeeHtml('<bdi>&lt;script&gt;alert(1)&lt;/script&gt;</bdi>')
            ->assertDontSeeHtml('<script>alert(1)')
            ->assertDontSeeHtml('<img src=x>');
    }

    public function testDisconnect(): void
    {
        $c = $this->connection();
        $c->update(['name' => 'Laptop', 'last_used_at' => now(), 'last_used_ip' => '203.0.113.9']);

        $this->page()
            ->assertSee('Laptop')->assertSee('claude.ai')->assertSee('203.0.113.9')
            ->callAction('disconnect', arguments: ['connection' => $c->id])
            ->assertDontSee('Laptop')->assertSee(__('zimam.ai.page.none'));

        $this->assertNotNull($c->refresh()->disconnected_at);
    }

    public function testJobsSayWhichTool(): void
    {
        $c = $this->connection();
        $job = AgentJob::create(['command' => 'site.destroy', 'status' => AgentJob::SUCCEEDED, 'params' => [], 'ai_connection_id' => $c->id]);
        $by = __('zimam.ai.by', ['name' => '<bdi>Claude</bdi>']);

        Livewire::test(ListAgentJobs::class)->assertSeeHtml($by);

        app(AiSwitch::class)->disconnect($c);
        Livewire::test(ListAgentJobs::class)->assertSeeHtml($by);

        $c->delete();
        Livewire::test(ListAgentJobs::class)->assertOk()->assertCanSeeTableRecords([$job])->assertDontSeeHtml($by);
    }

    public function testTheJobsListAsksForTheToolsOnce(): void
    {
        $job = fn () => AgentJob::create(['command' => 'site.destroy', 'status' => AgentJob::SUCCEEDED, 'params' => [], 'ai_connection_id' => $this->connection()->id]);
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListAgentJobs::class)->assertOk();

            return count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ai_connections')));
        };

        $job();
        $this->assertSame(1, $queries());
        $job();
        $job();
        $this->assertSame(1, $queries());
    }

    public function testTheAddressAndTheStepsShowOnlyWhenOn(): void
    {
        $this->page()->assertSee('claude mcp add --transport http zimam https://panel.test/mcp');
        app(PanelSettings::class)->setAiAccess(false);
        $this->page()->assertDontSee('claude mcp add');
    }

    public function testSignedOutIsRefused(): void
    {
        auth()->logout();

        $this->get(AiAccess::getUrl())->assertRedirect();
        $this->assertGuest();
    }
}
