<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\AiAccess;
use App\Filament\Resources\AgentJobResource\Pages\ListAgentJobs;
use App\Mcp\Access;
use App\Mcp\AiAccess as AiSwitch;
use App\Mcp\Approvals;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Settings\PanelSettings;
use App\Support\DisplayTime;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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

    /** Private repositories without asking: on with the password and its warning, off at once. */
    public function testTheOptionForPrivateRepositories(): void
    {
        $access = app(AiSwitch::class);

        $page = $this->page()->assertSee(__('zimam.ai.page.private.is_off'))->assertActionHidden('askPrivate')
            ->mountAction('allowPrivate')->assertMountedActionModalSee(__('zimam.ai.page.private.warning'))
            ->callMountedAction()->assertHasActionErrors(['current_password']);
        $page->setActionData(['current_password' => 'not the password'])->callMountedAction()->assertHasActionErrors(['current_password']);
        $this->assertFalse($access->connectsPrivateUnasked());

        $page->setActionData(['current_password' => self::PASSWORD])->callMountedAction()->assertHasNoActionErrors()
            ->assertSee(__('zimam.ai.page.private.is_on'))->assertActionHidden('allowPrivate');
        $this->assertTrue($access->connectsPrivateUnasked());

        $page->callAction('askPrivate')->assertActionNotMounted()->assertSee(__('zimam.ai.page.private.is_off'));
        $this->assertFalse($access->connectsPrivateUnasked());
    }

    public function testTheOptionAndItsBoxAreThereOnlyWithTheGithubConnection(): void
    {
        $this->connection();
        $this->page()->assertSee(__('zimam.ai.rows.github_repositories'))->assertSee(__('zimam.ai.connect.github_warning'));

        config(['zimam.github.available' => false]);
        $this->page()->assertDontSee(__('zimam.ai.page.private.heading'))->assertActionHidden('allowPrivate')
            ->assertDontSee(__('zimam.ai.rows.github_repositories'))->assertDontSee(__('zimam.ai.connect.github_warning'));

        config(['zimam.github.available' => true]);
        app(AiSwitch::class)->turnOff();
        $this->page()->assertDontSee(__('zimam.ai.page.private.heading'))->assertActionHidden('allowPrivate');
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

    /** The buttons are Alpine's: this is what each tool's table hands them, and the browser suite presses them. */
    public function testEachToolHasItsOwnBoxButtons(): void
    {
        $this->connection(['sites' => 'read']);
        $this->connection();

        $html = $this->page()->html();

        foreach (['read_only', 'full_access', 'clear'] as $button) {
            $this->assertSame(2, preg_match_all('/>\s*'.preg_quote(__("zimam.ai.connect.{$button}"), '/').'\s*</', $html), $button);
        }
        // Read only needs to know the defaults here too.
        $defaults = count(array_filter(Row::cases(), fn (Row $row): bool => Permissions::defaults()->allows($row, Access::Read)));
        $this->assertSame(2 * $defaults, preg_match_all('/<input\s[^>]*data-default[^>]*>/', $html));
    }

    public function testSavingFullAccessAsksForThePasswordAndNamesEveryBox(): void
    {
        $this->site();
        $c = $this->connection(['sites' => 'read']);
        $page = $this->page();
        $added = [];
        $full = [];
        foreach (Row::cases() as $row) {
            foreach ($row->hasWrite() ? Access::cases() : [Access::Read] as $access) {
                $page->set("boxes.{$c->id}.{$row->value}.{$access->value}", true);
                $full[$row->value] = $access->value;
                if ($row !== Row::Sites || $access !== Access::Read) {
                    $added[] = self::adds($access->value, $row->value);
                }
            }
        }

        $page->call('save', $c->id)->assertActionMounted('addAccess')
            ->assertMountedActionModalSee(__('zimam.ai.page.adds', ['boxes' => implode('; ', $added)]));
        $this->assertSame(['sites' => 'read'], $c->refresh()->permissions);

        $this->confirm($page)->assertHasNoActionErrors();
        $this->assertEquals($full, $c->refresh()->permissions);

        // Every box, and what asks the owner still asks.
        $this->assertSame(AiRequest::OPEN, $this->ask('delete_site', ['site' => 'shop'], $c)->status);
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
            foreach (['disconnect', 'rename'] as $action) {
                $this->page()->call('mountAction', $action, ['connection' => $id])
                    ->set('mountedActions.0.data.name', 'Mine now')
                    ->call('callMountedAction')
                    ->assertNotified(__('zimam.ai.page.gone'));
            }
            $this->page()->call('mountAction', 'addAccess', ['connection' => $id])
                ->setActionData(['current_password' => self::PASSWORD])->callMountedAction();
        }
        $this->assertSame('Claude', $c->refresh()->name);
        $this->assertSame(['sites' => 'read'], $c->permissions);
    }

    /** The window for Write on Sites, opened and waiting for the password. */
    private function asking(AiConnection $c): Testable
    {
        return $this->page()->set("boxes.{$c->id}.sites.write", true)->call('save', $c->id)->assertActionMounted('addAccess');
    }

    private function confirm(Testable $page): Testable
    {
        return $page->setActionData(['current_password' => self::PASSWORD])->callMountedAction();
    }

    private static function adds(string $access, string $row): string
    {
        return __('zimam.ai.connect.box', ['access' => __("zimam.ai.connect.{$access}"), 'row' => __("zimam.ai.rows.{$row}")]);
    }

    public function testThePasswordNeverGivesBackWhatAnotherTabTookAway(): void
    {
        $c = $this->connection(['sites' => 'read', 'deploys' => 'write']);
        $page = $this->asking($c);
        $c->update(['permissions' => ['sites' => 'read', 'deploys' => 'read']]);

        $this->confirm($page)->assertNotified(__('zimam.ai.page.changed'))->assertActionMounted('addAccess')
            ->assertMountedActionModalSee(self::adds('write', 'deploys'));
        $this->assertSame(['sites' => 'read', 'deploys' => 'read'], $c->refresh()->permissions);

        // Named now, so the password covers it.
        $this->confirm($page)->assertActionNotMounted();
        $this->assertSame(['sites' => 'write', 'deploys' => 'write'], $c->refresh()->permissions);
    }

    public function testABoxTickedAfterTheWindowOpenedIsNotSaved(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $page = $this->asking($c)->set("boxes.{$c->id}.logs.read", true);

        $this->confirm($page)->assertSet("boxes.{$c->id}.logs.read", false);
        $this->assertSame(['sites' => 'write'], $c->refresh()->permissions);
    }

    public function testTheWindowIsForItsOwnToolOnly(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $d = $this->connection(['sites' => 'read']);
        $page = $this->page()->set("boxes.{$d->id}.env.write", true)->set("boxes.{$c->id}.sites.write", true)->call('save', $c->id);

        $page->setActionData(['current_password' => self::PASSWORD])->call('callMountedAction', ['connection' => $d->id]);

        $this->assertSame(['sites' => 'read'], $d->refresh()->permissions);
        $this->assertSame(['sites' => 'write'], $c->refresh()->permissions);
    }

    public function testAReconnectedToolIsNotOverwrittenByTheOpenWindow(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $page = $this->asking($c);
        $c->update(['approved_at' => now()->addMinute(), 'permissions' => ['logs' => 'read']]);

        // Nothing of the old ticks is proposed for the new approval: the page shows its boxes.
        $this->confirm($page)->assertNotified(__('zimam.ai.page.changed'))->assertActionNotMounted()
            ->assertSet('asked', null)->assertSet("boxes.{$c->id}.logs.read", true)->assertSet("boxes.{$c->id}.sites.write", false);
        $this->assertSame(['logs' => 'read'], $c->refresh()->permissions);
    }

    public function testAHandMadeWindowDoesNothing(): void
    {
        $c = $this->connection(['sites' => 'read']);

        $page = $this->page()->set("boxes.{$c->id}.sites.write", true)->call('mountAction', 'addAccess', ['connection' => $c->id]);
        // It would read "Add access for " and name no tool.
        $page->assertActionNotMounted();
        $this->confirm($page);

        $this->assertSame(['sites' => 'read'], $c->refresh()->permissions);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->page()->set('asked', ['id' => $c->id]);
    }

    public function testTicksDoNotOutliveAnApproval(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $page = $this->page()->set("boxes.{$c->id}.env.write", true);

        app(AiSwitch::class)->disconnect($c);
        $page->call('$refresh');
        $this->assertArrayNotHasKey($c->id, $page->get('boxes'));

        $c->update(['disconnected_at' => null, 'approved_at' => now()->addMinute(), 'permissions' => ['logs' => 'read']]);
        $page->call('$refresh')->assertSet("boxes.{$c->id}.logs.read", true)->assertSet("boxes.{$c->id}.env.write", false);

        // Gone and back between two renders.
        $c->update(['approved_at' => now()->addMinutes(2), 'permissions' => ['jobs' => 'write']]);
        $page->call('$refresh')->assertSet("boxes.{$c->id}.jobs.write", true)->assertSet("boxes.{$c->id}.logs.read", false);

        // Or before a save: the old ticks save nothing.
        $c->update(['approved_at' => now()->addMinutes(3), 'permissions' => ['sites' => 'write']]);
        $page->call('save', $c->id)->assertNotified(__('zimam.ai.page.changed'))->assertActionNotMounted()
            ->assertSet("boxes.{$c->id}.sites.write", true);
        $this->assertSame(['sites' => 'write'], $c->refresh()->permissions);
    }

    public function testTheWindowSaysThatRemovingWaitsToo(): void
    {
        $c = $this->connection(['sites' => 'read', 'jobs' => 'write']);
        $note = __('zimam.ai.page.nothing_yet');

        $this->asking($c)->assertMountedActionModalDontSee($note);
        $this->page()->set("boxes.{$c->id}.sites.write", true)->set("boxes.{$c->id}.jobs.write", false)->call('save', $c->id)
            ->assertMountedActionModalSee($note);
    }

    public function testWindowsAndButtonsNameTheTool(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $c->update(['name' => 'A" onclick="x <b>']);
        $name = e($c->name);

        $this->page()
            ->assertSeeHtml('aria-label="'.e(__('zimam.ai.page.rename_heading', ['name' => ''])))
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.rename_heading', ['name' => $name]).'"')
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.disconnect_label', ['name' => $name]).'"')
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.save_label', ['name' => $name]).'"')
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.read_only_label', ['name' => $name]).'"')
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.full_access_label', ['name' => $name]).'"')
            ->assertSeeHtml('aria-label="'.__('zimam.ai.page.clear_label', ['name' => $name]).'"')
            ->assertDontSeeHtml('onclick="x');
        $this->asking($c)->assertMountedActionModalSeeHtml(__('zimam.ai.page.add_access_heading', ['name' => "<bdi>{$name}</bdi>"]));
        $this->page()->mountAction('rename', ['connection' => $c->id])
            ->assertMountedActionModalSeeHtml(__('zimam.ai.page.rename_heading', ['name' => "<bdi>{$name}</bdi>"]));
    }

    public function testOverPlainHttpNoAddressIsOffered(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $this->requestOver('http');

        $this->page()
            ->assertSee(__('zimam.ai.blocker.https'))
            ->assertDontSee('panel.test/mcp')
            ->assertDontSee('claude mcp add')
            ->assertSee(__('zimam.ai.page.tools'))
            ->callAction('turnOff');

        $this->assertNotNull($c->refresh()->disconnected_at);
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

    public function testShowsWaitingRequests(): void
    {
        $this->site();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $expired = $this->ask('delete_site', ['site' => 'shop']);
        $expired->update(['expires_at' => now()->subMinute()]);

        $this->page()->assertSee(__('zimam.ai.page.waiting'))
            ->assertSeeHtml('href="https://panel.test/admin/ai-requests/'.$request->public_id.'"')
            ->assertSee(__('zimam.ai.tools.delete_site.title'))->assertSee('shop')
            ->assertSee(DisplayTime::format($request->expires_at, 'H:i'))
            ->assertDontSee($expired->public_id);

        app(Approvals::class)->refuse($request);
        $this->page()->assertDontSee(__('zimam.ai.page.waiting'));
    }

    public function testTheMenuCountsThem(): void
    {
        $this->assertNull(AiAccess::getNavigationBadge());
        $c = $this->connection(['sites' => 'write']);
        $this->request($c, 'delete_site');
        $this->request($c, 'delete_site');
        $this->request($c, 'delete_site')->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('2', AiAccess::getNavigationBadge());

        app(AiSwitch::class)->disconnect($c);
        $this->assertNull(AiAccess::getNavigationBadge());
    }
}
