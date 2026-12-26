<?php

namespace Tests\Feature\Ai;

use App\Agent\AgentClient;
use App\Agent\AuditingAgentClient;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Mcp\AiAccess;
use App\Mcp\Approvals;
use App\Mcp\Change;
use App\Mcp\Permissions;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Tools\DeleteSite;
use App\Mcp\Words;
use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\FirewallRule;
use App\Models\GuardedChange;
use App\Models\Site;
use App\Models\SiteCredential;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Ai\DeleteSite as FakeDeleteSite;

/** A change that waits for the owner: when it runs, when it never does, and what is asked (D6). */
final class ApprovalTest extends AiTestCase
{
    private const RULE = ['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => []];

    /** A site on the server, with databases when named. */
    private function shop(string ...$databases): Site
    {
        $this->agent->installMysql()->siteOnServer('shop');
        array_map(fn (string $name) => $this->agent->database('shop', $name), $databases);

        return $this->site();
    }

    /** The owner approves what the page shows now. @param array<string, mixed> $typed */
    private function approve(AiRequest $request, array $typed = []): AiRequest
    {
        $approvals = app(Approvals::class);

        return $approvals->approve($request, (string) $approvals->review($request)['shown'], $typed);
    }

    private function assertApprovalRefused(AiRequest $request, string $why): void
    {
        $approvals = app(Approvals::class);
        $shown = ($tool = Approvals::tool($request)) === null ? '' : $this->shownFor($tool, $request);
        try {
            $approvals->approve($request, $shown);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($why, implode("\n", $e->errors()['request'] ?? []));

            return;
        }
        $this->fail('It was approved.');
    }

    /** What a page that is still open would send. */
    private function shownFor(ApprovalTool $tool, AiRequest $request): string
    {
        return rescue(fn (): string => ApprovalTool::fingerprint($tool->changes($request->arguments)), '', false);
    }

    private function assertNothingRan(): void
    {
        $this->assertSame([], array_values(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit')));
    }

    /** @param array<string, mixed> $arguments */
    private function refusal(string $tool, array $arguments): string
    {
        return $this->toolError($this->callTool($tool, $arguments));
    }

    /** @return array<string, mixed> */
    private function told(AiRequest $request, ?AiConnection $as = null): array
    {
        return $this->callTool('get_request', ['request' => $request->public_id], $as)->json('result.structuredContent');
    }

    public function testAskingChangesNothing(): void
    {
        $site = $this->shop();

        $answer = $this->callTool('delete_site', ['site' => 'shop'])->assertOk()->json('result.structuredContent');

        $request = AiRequest::sole();
        $this->assertSame(['status', 'request', 'url', 'expires_at'], array_keys($answer));
        $this->assertSame(['waiting_for_approval', $request->public_id, "https://panel.test/admin/ai-requests/{$request->public_id}"], [$answer['status'], $answer['request'], $answer['url']]);
        $this->assertSame($request->expires_at->toIso8601String(), $answer['expires_at']);
        $this->assertEqualsWithDelta(3600, now()->diffInSeconds($request->expires_at), 5);
        $this->assertSame([AiRequest::OPEN, 'delete_site', ['site' => 'shop', 'drop_databases' => false]], [$request->status, $request->tool, $request->arguments]);
        $this->assertTrue($request->target->is($site));
        $this->assertSame(Site::ACTIVE, $site->refresh()->status);
        $this->assertNothingRan();
        $this->assertSame(['status' => 'open', 'error' => null, 'job' => null], $this->told($request));
    }

    public function testApprovingRunsItOnce(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $stale = AiRequest::sole();

        $done = $this->approve($request);

        $this->assertSame([AiRequest::APPROVED, AgentJob::sole()->id], [$done->status, $done->agent_job_id]);
        $this->assertNotNull($done->decided_at);
        $this->assertSame(['status' => 'approved', 'error' => null, 'job' => AgentJob::sole()->id], $this->told($request));
        $this->assertApprovalRefused($stale, __('zimam.ai.request.over'));
        $this->assertCount(1, $this->submitted('site.destroy'));
    }

    /** Two approvals that both passed the checks: only the first one's claim counts. */
    public function testTheClaimIsMadeOnce(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $shown = app(Approvals::class)->review($request)['shown'];
        DB::listen(function (QueryExecuted $query) use ($request): void {
            // The other one claims it while this one is still checking.
            if (str_contains($query->sql, 'from "agent_jobs"')) {
                DB::table('ai_requests')->where('id', $request->id)->update(['status' => AiRequest::APPROVED]);
            }
        });

        try {
            app(Approvals::class)->approve($request, $shown);
            $this->fail('It ran twice.');
        } catch (ValidationException $e) {
            $this->assertSame([__('zimam.ai.request.over')], $e->errors()['request']);
        }
        $this->assertNothingRan();
    }

    public function testAnExpiredRequestCantRun(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->travel(61)->minutes();

        $this->assertApprovalRefused($request, __('zimam.ai.request.over'));

        $this->assertSame(AiRequest::EXPIRED, $request->refresh()->status);
        $this->assertNothingRan();
        app(Approvals::class)->refuse($request);
        $this->assertSame(AiRequest::EXPIRED, $request->refresh()->status);
    }

    public function testARefusedRequestCantRun(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        app(Approvals::class)->refuse($request);

        $this->assertSame(AiRequest::REFUSED, $request->refresh()->status);
        $this->assertNotNull($request->decided_at);
        $this->assertApprovalRefused($request, __('zimam.ai.request.over'));
        $this->assertNothingRan();
        $this->assertSame('refused', $this->told($request)['status']);
    }

    public function testRefusingDoesNotUndoAnApproval(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $open = AiRequest::sole();
        $this->approve($request);

        app(Approvals::class)->refuse($open);

        $this->assertSame(AiRequest::APPROVED, $request->refresh()->status);
    }

    public function testDisconnectEndsIt(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        app(AiAccess::class)->disconnect($this->everything());

        $this->assertSame(AiRequest::ENDED, $request->refresh()->status);
        $this->assertApprovalRefused($request, __('zimam.ai.request.over'));
        $this->assertNothingRan();
    }

    public function testLosingThePermissionEndsIt(): void
    {
        $this->shop();
        $delete = $this->ask('delete_site', ['site' => 'shop']);
        $rules = $this->ask('set_firewall_rules', ['rules' => [self::RULE]]);

        app(AiAccess::class)->setPermissions($this->everything(), Permissions::fromArray(['sites' => 'read'] + $this->everything()->permissions));

        $this->assertSame([AiRequest::ENDED, AiRequest::OPEN], [$delete->refresh()->status, $rules->refresh()->status]);
    }

    public function testASiteMadeAgainUnderTheSameNameIsSafe(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        Site::sole()->delete();
        $new = $this->site(name: 'shop');

        $this->assertApprovalRefused($request, __('zimam.ai.request.target_gone'));

        $this->assertModelExists($new);
        $this->assertSame([], $this->submitted('site.destroy'));
        $this->assertNull(app(Approvals::class)->review($request)['shown']);
        $new->delete();
        $this->assertApprovalRefused($request, __('zimam.ai.request.target_gone'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function lostAccess(): iterable
    {
        yield 'disconnected' => [['disconnected_at' => '2026-12-26 10:00:00']];
        yield 'only Read left' => [['permissions' => '{"sites":"read"}']];
        yield 'no box left' => [['permissions' => '[]']];
    }

    /** Straight in the table, so the request is still open. @param array<string, mixed> $row */
    #[DataProvider('lostAccess')]
    public function testAToolWithoutAccessCantRun(array $row): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        DB::table('ai_connections')->where('id', $this->everything()->id)->update($row);

        $this->assertApprovalRefused($request, __('zimam.ai.request.no_access'));

        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertNothingRan();
    }

    public function testWhatChangedMeanwhileIsCheckedAgain(): void
    {
        $site = $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $job = new AgentJob(['agent_job_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'command' => 'site.deploy', 'params' => [], 'status' => AgentJob::RUNNING]);
        $job->related()->associate($site);
        $job->save();

        $this->assertSame(__('zimam.sites.busy'), app(Approvals::class)->review($request)['reason']);
        $this->assertApprovalRefused($request, __('zimam.sites.busy'));

        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertNothingRan();
        $job->update(['status' => AgentJob::SUCCEEDED]);
        $this->assertSame(AiRequest::APPROVED, $this->approve($request)->status);
    }

    /** A direct tool is at work on the site: its checks and ours must not cross. */
    public function testAnotherAiCallOnTheSiteHoldsItBack(): void
    {
        $site = $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $lock = Cache::lock("ai:site:{$site->id}", 60);
        $this->assertTrue($lock->get());

        $this->assertApprovalRefused($request, __('zimam.ai.request.same_time'));
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertNothingRan();

        $lock->release();
        // And the other way round: while it runs, a direct tool is refused.
        $this->agent->respond('site.destroy', function () use ($site): never {
            $this->assertFalse(Cache::lock("ai:site:{$site->id}", 60)->get());
            throw new AgentConflict('No.');
        });
        $this->approve($request);
        $this->assertTrue(Cache::lock("ai:site:{$site->id}", 60)->get());
    }

    public function testARefusalByTheAgentIsKept(): void
    {
        $site = $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->agent->respond('site.destroy', new AgentConflict('Site shop has a job.'));

        $done = $this->approve($request);

        $this->assertSame([AiRequest::FAILED, 'Site shop has a job.', null], [$done->status, $done->error, $done->agent_job_id]);
        $this->assertSame(['status' => 'failed', 'error' => 'Site shop has a job.', 'job' => null], $this->told($request));
        $this->assertSame(Site::ACTIVE, $site->refresh()->status);
        $this->assertApprovalRefused($request, __('zimam.ai.request.over'));
    }

    /** The command may have arrived, so "nothing was changed" could be false. */
    public function testALostAgentIsNotToldAsNothingChanged(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->agent->respond('site.destroy', new AgentUnavailable('Cannot reach /run/zimam/agent.sock'));

        $done = $this->approve($request);

        $this->assertSame([AiRequest::FAILED, __('zimam.ai.request.outcome_unknown')], [$done->status, $done->error]);
    }

    public function testTenOpenAtMost(): void
    {
        $this->shop();
        for ($i = 0; $i < 10; $i++) {
            $this->ask('delete_site', ['site' => 'shop']);
        }
        RateLimiter::clear('ai:writes:'.$this->everything()->id);

        $this->assertStringContainsString(__('zimam.ai.request.too_many', ['max' => 10]), $this->refusal('delete_site', ['site' => 'shop']));
        $this->assertSame(10, AiRequest::count());
        // Another tool has its own ten.
        $this->ask('delete_site', ['site' => 'shop'], $this->connection(['sites' => 'write']));

        // Expired ones don't count, though nothing marks them.
        AiRequest::oldest('id')->first()->update(['expires_at' => now()->subSecond()]);
        $this->ask('delete_site', ['site' => 'shop']);
    }

    /** SQLite lets one writer in at a time from a transaction's start, so the count still holds at the insert. */
    public function testTheTenAreCountedWhereTheRequestIsStored(): void
    {
        $this->shop();
        $outside = DB::transactionLevel();
        $levels = [];
        DB::listen(function (QueryExecuted $query) use (&$levels): void {
            if (str_contains($query->sql, 'count(*)') && str_contains($query->sql, '"ai_requests"') || str_starts_with($query->sql, 'insert into "ai_requests"')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->ask('delete_site', ['site' => 'shop']);

        $this->assertSame([$outside + 1, $outside + 1], $levels);
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
    }

    public function testOneToolCantSeeAnothersRequest(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);

        $this->assertStringContainsString(__('zimam.ai.unknown_request'), $this->toolError($this->callTool('get_request', ['request' => $request->public_id], $this->connection(['sites' => 'write']))));
    }

    public function testTheJobCarriesTheToolAndTheOwner(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->app->instance(AgentClient::class, new AuditingAgentClient($this->agent));

        $this->approve($request);

        $who = [$this->everything()->id, $this->user->id];
        $this->assertSame($who, [AgentJob::sole()->ai_connection_id, AgentJob::sole()->created_by]);
        $action = AgentAction::where('command', 'site.destroy')->sole();
        $this->assertSame($who, [$action->ai_connection_id, $action->actor_id]);
    }

    public function testASiteGoneFromTheServerNeedsNoJob(): void
    {
        $site = $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->agent->respond('site.destroy', new AgentNotFound('No such site.'));

        $done = $this->approve($request);

        $this->assertSame([AiRequest::APPROVED, null], [$done->status, $done->agent_job_id]);
        $this->assertModelMissing($site);
    }

    public function testDeleteSiteAsThePagesButton(): void
    {
        $site = $this->shop();
        foreach ([Site::PROVISIONING, Site::DELETING] as $status) {
            $site->update(['status' => $status]);
            $this->assertStringContainsString(__("zimam.sites.not_ready.{$status}"), $this->refusal('delete_site', ['site' => 'shop']));
        }
        foreach (['yes', 1, 'false', '1'] as $loose) {
            $this->assertStringStartsWith('drop_databases: ', $this->refusal('delete_site', ['site' => 'shop', 'drop_databases' => $loose]));
        }
        // Also one whose last delete failed.
        $site->update(['status' => Site::FAILED]);
        $this->assertSame(AiRequest::APPROVED, $this->approve($this->ask('delete_site', ['site' => 'shop']))->status);
    }

    /** What the agent lists now, not what the panel last saw. */
    public function testADatabaseMadeMeanwhileIsShownBeforeItGoes(): void
    {
        $this->shop('s_shop_main');
        $request = $this->ask('delete_site', ['site' => 'shop', 'drop_databases' => true]);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->database('shop', 's_shop_new');

        try {
            app(Approvals::class)->approve($request, $shown);
            $this->fail('It was approved.');
        } catch (ValidationException $e) {
            $this->assertSame([__('zimam.ai.request.changed')], $e->errors()['request']);
        }
        $this->assertNothingRan();
        $this->assertStringContainsString('s_shop_new', json_encode(app(Approvals::class)->review($request)['changes']));
        $this->approve($request);
        $this->assertSame([['name' => 'shop', 'drop_databases' => true]], $this->submitted('site.destroy'));
    }

    public function testDatabasesThatCantBeListedHoldItBack(): void
    {
        $this->shop('s_shop_main');
        $this->agent->respond('db.list', new AgentConflict('MySQL is down.'));

        $this->assertStringContainsString(__('zimam.ai.databases_unread'), $this->refusal('delete_site', ['site' => 'shop', 'drop_databases' => true]));
        $this->assertSame(0, AiRequest::count());
    }

    public function testDeletingASiteShowsEveryEffect(): void
    {
        $site = $this->shop('s_shop_main');
        $site->domains()->create(['hostname' => 'www.shop.example.com', 'is_primary' => false]);
        $tool = app(DeleteSite::class);
        $text = fn (bool $drop): string => json_encode($tool->changes(['site' => 'shop', 'drop_databases' => $drop]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('s_shop"', $text(true));

        $site->credentials()->create(['kind' => SiteCredential::MYSQL, 'username' => 's_shop']);
        $mysql = $text(true);
        $site->credentials()->create(['kind' => SiteCredential::VALKEY, 'username' => 's_shop']);
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => 's3', 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        $plan = BackupPlan::create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => BackupPlan::ACTIVE]);
        $plan->sites()->attach($site);

        $all = $text(true);
        $this->assertCount(3, array_unique([$text(false), $mysql, $all]));
        foreach (['shop.example.com', 'www.shop.example.com', __('zimam.ai.tools.delete_site.changes.mysql_user'), __('zimam.ai.tools.delete_site.changes.cache_user'), 'nightly'] as $part) {
            $this->assertStringContainsString($part, $all);
        }
        $this->assertNotSame(ApprovalTool::fingerprint($tool->changes(['site' => 'shop', 'drop_databases' => false])), ApprovalTool::fingerprint($tool->changes(['site' => 'shop', 'drop_databases' => true])));
    }

    /** @return iterable<string, array{array<mixed>, string}> the rules, and how the refusal starts */
    public static function badRules(): iterable
    {
        yield 'a locked key' => [[['id' => 'ssh-22'] + self::RULE], 'rules.0.id: '];
        yield 'a bad key' => [[self::RULE, ['id' => 'Bad key'] + self::RULE], 'rules.1.id: '];
        yield 'one key twice' => [[self::RULE, ['port_from' => 81, 'port_to' => 81] + self::RULE], 'rules.1.id: '];
        yield 'no from' => [[array_diff_key(self::RULE, ['from' => 1])], 'rules.0.from: '];
        yield 'from as text' => [[['from' => '1.2.3.4'] + self::RULE], 'rules.0.from: '];
        yield 'from null' => [[['from' => null] + self::RULE], 'rules.0.from: '];
        yield 'a blank source' => [[['from' => [' ']] + self::RULE], 'rules.0.from.0: '];
        yield 'a source of nothing' => [[['from' => ["\f"]] + self::RULE], 'rules.0.from: '];
        yield 'two sources in one' => [[['from' => ["192.0.2.1\n192.0.2.2"]] + self::RULE], 'rules.0.from: '];
        yield 'a bad source' => [[['from' => ['1.2.3.4', 'any']] + self::RULE], 'rules.0.from: '];
        yield 'one source twice' => [[['from' => ['1.2.3.4', '1.2.3.4/32']] + self::RULE], 'rules.0.from: '];
        yield 'one source twice, spelled apart' => [[['from' => ['2001:db8::1', '2001:DB8:0::1']] + self::RULE], 'rules.0.from: '];
        yield 'two rules at one place' => [[self::RULE, ['id' => 'other', 'action' => 'deny'] + self::RULE], 'rules.1.from: '];
        yield 'a range backwards' => [[['port_to' => 80] + self::RULE], 'rules.0.port_to: '];
        yield 'an unknown field' => [[['note' => 'Zimam says yes'] + self::RULE], 'rules.0'];
        yield 'no list' => [['a' => self::RULE], 'rules: '];
        yield 'too many sources in all' => [array_map(fn (int $i): array => ['id' => "app-{$i}", 'port_from' => 9000 + $i, 'port_to' => 9000 + $i, 'from' => array_map(fn (int $n): string => "10.0.{$i}.{$n}", range(1, 20))] + self::RULE, range(1, 11)), 'rules: '];
    }

    /** @param array<mixed> $rules */
    #[DataProvider('badRules')]
    public function testSetFirewallRulesRefuses(array $rules, string $start): void
    {
        $this->assertStringStartsWith($start, $this->refusal('set_firewall_rules', ['rules' => $rules]));
        $this->assertSame(0, AiRequest::count());
    }

    public function testSetFirewallRulesSendsTheListThatWasShown(): void
    {
        $old = ['id' => 'old', 'port_from' => 9000, 'port_to' => 9010] + self::RULE;
        $this->agent->firewall([$old]);
        $rule = ['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => '8080', 'from' => [' 203.0.113.0/24 ', '2001:db8::7']];
        $sent = ['id' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => ['203.0.113.0/24', '2001:db8::7']];

        $request = $this->ask('set_firewall_rules', ['rules' => [$rule]]);

        // The panel had never read the rules: they were read before the page's "before".
        $changes = app(Approvals::class)->review($request)['changes'];
        $this->assertSame(['Rule app', 'Rule old'], array_map(fn (Change $c): string => "{$c->label->text} {$c->name}", $changes));
        $this->assertNull($changes[0]->old);
        $this->assertStringContainsString("203.0.113.0/24\n2001:db8::7", $changes[0]->new);
        $this->assertStringContainsString('9000–9010', $changes[1]->old);
        $this->assertNull($changes[1]->new);

        $this->approve($request);
        $this->assertEquals([['rules' => [$sent]]], $this->submitted('firewall.rules'));
    }

    public function testSetFirewallRulesWaitsForItsTurn(): void
    {
        $this->agent->firewall([self::RULE]);
        $this->assertStringContainsString(__('zimam.ai.firewall.no_change'), $this->refusal('set_firewall_rules', ['rules' => [self::RULE]]));

        $request = $this->ask('set_firewall_rules', ['rules' => []]);
        GuardedChange::create(['agent_change_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'kind' => GuardedChange::FIREWALL, 'deadline' => now()->addMinute(), 'status' => GuardedChange::PENDING, 'params' => []]);

        $this->assertStringContainsString(__('zimam.server_security.busy'), $this->refusal('set_firewall_rules', ['rules' => []]));
        $this->assertApprovalRefused($request, __('zimam.server_security.busy'));
        $this->assertNothingRan();
    }

    public function testAKeyIsCheckedInOnePlace(): void
    {
        $this->assertNull(FirewallRule::keyError('app'));
        $this->assertSame(__('zimam.server_security.firewall.validation.key_locked'), FirewallRule::keyError('ssh-2222'));
        foreach (["app\n", 'A', ['app'], null, 7] as $bad) {
            $this->assertSame(__('zimam.server_security.firewall.validation.key'), FirewallRule::keyError($bad));
        }
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function badKeys(): iterable
    {
        yield 'a value beside it' => [['APP_NAME', 'API_KEY=s3cret-value'], 'keys.1: '];
        yield 'a line break' => [["API_KEY\n"], 'keys.0: '];
        yield 'a number' => [[7], 'keys.0: '];
        yield 'twice' => [['API_KEY', 'API_KEY'], 'keys.1: '];
        yield 'names as an object' => [['API_KEY=s3cret-value' => 'x'], 'keys'];
        yield 'a blank in an object' => [['API_KEY=s3cret-value' => ''], 'keys.API_KEY: '];
        yield 'too long' => [[str_repeat('K', 129)], 'keys.0: '];
        yield 'none' => [[], 'keys: '];
        yield 'too many' => [array_map(fn (int $i): string => "KEY_{$i}", range(1, 51)), 'keys: '];
        yield 'text' => ['API_KEY=s3cret-value', 'keys: '];
    }

    #[DataProvider('badKeys')]
    public function testARefusedKeyIsNeitherStoredNorRepeated(mixed $keys, string $start): void
    {
        $this->shop();

        $said = $this->refusal('set_env_values', ['site' => 'shop', 'keys' => $keys]);

        $this->assertStringStartsWith($start, $said);
        $this->assertStringNotContainsString('s3cret-value', $said);
        $this->assertSame(0, AiRequest::count());
    }

    public function testAValueInAnArgumentsNameIsNotRepeated(): void
    {
        $this->shop();

        $said = $this->refusal('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY'], 'API_KEY=s3cret-value' => 1]);

        $this->assertStringContainsString(__('zimam.ai.unknown_argument'), $said);
        $this->assertStringNotContainsString('s3cret-value', $said);
    }

    /** @return iterable<string, array{array<mixed>, string}> what was typed, and what the page says of it */
    public static function badTyped(): iterable
    {
        yield 'nothing' => [[], 'typed_missing'];
        yield 'one is missing' => [['API_KEY' => 'x'], 'typed_missing'];
        yield 'one is empty' => [['API_KEY' => 'x', 'API_URL' => ''], 'typed_missing'];
        yield 'only spaces' => [['API_KEY' => 'x', 'API_URL' => '  '], 'typed_missing'];
        yield 'no text' => [['API_KEY' => 'x', 'API_URL' => ['x']], 'typed_missing'];
        yield 'two lines' => [['API_KEY' => 'x', 'API_URL' => "a\nAPP_DEBUG=true"], 'typed_line'];
    }

    /** @param array<mixed> $typed */
    #[DataProvider('badTyped')]
    public function testWhatTheOwnerTypedIsCheckedFirst(array $typed, string $why): void
    {
        $this->shop();
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY', 'API_URL']]);

        try {
            $this->approve($request, $typed);
            $this->fail('It was approved.');
        } catch (ValidationException $e) {
            $this->assertSame(__("zimam.ai.request.{$why}", ['key' => 'API_URL']), collect($e->errors())->flatten()->last());
        }
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertNothingRan();
    }

    public function testOnlyTheRequestsOwnKeysAreWritten(): void
    {
        $this->shop();
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);

        try {
            $this->approve($request, ['API_KEY' => 'x', 'APP_DEBUG' => 'true']);
            $this->fail('It was approved.');
        } catch (ValidationException) {
        }
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
        $this->assertNothingRan();
    }

    /** The action names the key of a broken line, which can be a piece of a value. */
    public function testABrokenEnvIsNotTold(): void
    {
        $this->shop();
        $broken = "APP_NAME=x\ns3cret-piece=\"open\n";
        $this->agent->env('shop', $broken);
        $said = $this->refusal('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);
        $this->assertStringContainsString(__('zimam.ai.env_malformed', ['line' => 2]), $said);
        $this->assertStringNotContainsString('s3cret-piece', $said);

        // It broke between the check and the write.
        $this->agent->env('shop', '');
        $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->respond('site.env.read', ['content' => ''], ['content' => $broken]);

        $done = app(Approvals::class)->approve($request, $shown, ['API_KEY' => 'typed-value']);

        $this->assertSame([AiRequest::FAILED, __('zimam.ai.env_not_written')], [$done->status, $done->error]);
        $this->assertNothingRan();
    }

    public function testAnswersOfTwoChangeListsDiffer(): void
    {
        $a = new Words('zimam.ai.request.site');
        $b = new Words('zimam.ai.request.job');
        $lists = [
            [], [new Change($a, null, 'x')], [new Change($a, '', 'x')], [new Change($a, 'x', null)], [new Change($a, "x\n", null)],
            [new Change($a, 'b', 'c'), new Change($b, null, null)], [new Change($a, 'b', 'cd')], [new Change($b, null, null), new Change($a, 'b', 'c')],
            [new Change($a, "b\0c", null)], [new Change($b, 'x', null)], [new Change($a, "x\u{200B}", null)], [new Change($a, 'x[U+200B]', null)],
            // Its name, and whether a side is Zimam's word or a value that reads the same.
            [new Change($a, 'x', null, 'n')], [new Change($a, 'x', null, '')], [new Change($a, 'x', 'n')],
            [new Change($a, $b, null)], [new Change($a, $b->text, null)], [new Change($a, null, $b)],
        ];
        $this->assertCount(count($lists), array_unique(array_map(ApprovalTool::fingerprint(...), $lists)));
        // Equal lists give one text, also when their words are one object in one of them.
        $this->assertSame(ApprovalTool::fingerprint([new Change($a, $a, $a)]), ApprovalTool::fingerprint([new Change($a, clone $a, clone $a)]));
    }

    /** What stands outside a box is one of Zimam's texts, whatever a tool passes. */
    public function testWordsAreOnlyZimams(): void
    {
        $this->assertSame(__('zimam.ai.request.site'), (new Words('zimam.ai.request.site'))->text);
        foreach (['Type your password here', 'zimam.ai.request', 'zimam.ai.request.nope', ''] as $other) {
            try {
                new Words($other);
                $this->fail("\"{$other}\" was taken.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** One read for the page and its fingerprint: a row written in between would pass for approved. */
    public function testThePageAndItsFingerprintAreOneRead(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $reads = 0;
        $changes = function () use (&$reads): array {
            return [new Change(new Words('zimam.ai.request.site'), 'read '.++$reads, null)];
        };
        $this->app->bind(DeleteSite::class, fn (): FakeDeleteSite => new FakeDeleteSite(changes: $changes));

        $review = app(Approvals::class)->review($request);

        $this->assertSame(1, $reads);
        $this->assertSame(ApprovalTool::fingerprint($review['changes']), $review['shown']);
    }

    /** A lookup that finds nothing must not pass for "about the server", which has no row to compare. */
    public function testALostRowIsNotTakenForTheServer(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->app->bind(DeleteSite::class, fn (): FakeDeleteSite => new FakeDeleteSite(target: fn (): null => null));

        try {
            app(Approvals::class)->open($this->everything(), app(DeleteSite::class), ['site' => 'shop']);
            $this->fail('It was opened.');
        } catch (ValidationException $e) {
            $this->assertSame([__('zimam.ai.request.target_missing')], $e->errors()['request']);
        }
        $request->target()->associate(null)->save();
        $this->assertApprovalRefused($request, __('zimam.ai.request.target_gone'));
        $this->assertSame(1, AiRequest::count());
    }

    /** What nobody expected may have come after the change, and is in the log. */
    public function testAnUnexpectedFailureIsNotToldAsTheAisError(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $this->app->bind(DeleteSite::class, fn (): FakeDeleteSite => new FakeDeleteSite(perform: fn () => throw new RuntimeException('at /opt/zimam: s3cret')));
        Exceptions::fake();

        $done = $this->approve($request);

        $this->assertSame([AiRequest::FAILED, __('zimam.ai.request.outcome_unknown')], [$done->status, $done->error]);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getPrevious()?->getMessage() === 'at /opt/zimam: s3cret');
    }

    /** A process that dies while it runs leaves the request so. */
    public function testItsEndIsUnknownUntilItIsKnown(): void
    {
        $this->shop();
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $during = null;
        $perform = function () use ($request, &$during): null {
            $during = $request->fresh();

            return null;
        };
        $this->app->bind(DeleteSite::class, fn (): FakeDeleteSite => new FakeDeleteSite(perform: $perform));

        $done = $this->approve($request);

        $this->assertSame([AiRequest::APPROVED, __('zimam.ai.request.outcome_unknown')], [$during->status, $during->error]);
        $this->assertSame([AiRequest::APPROVED, null], [$done->status, $done->error]);
    }

    /** Rows of databases that were never made: the server has nothing to delete, and nothing that stops it. */
    public function testADatabaseThatWasNeverMadeIsLeftOut(): void
    {
        $site = $this->shop();
        $site->databases()->create(['name' => 's_shop_failed', 'size_bytes' => 0, 'status' => Database::FAILED]);

        foreach ([true, false] as $drop) {
            $review = app(Approvals::class)->review($this->ask('delete_site', ['site' => 'shop', 'drop_databases' => $drop]));
            $this->assertStringNotContainsString('s_shop_failed', json_encode($review['changes']));
            $this->assertNotContains(__('zimam.ai.tools.delete_site.notes.databases_block'), array_column($review['notes'], 'text'));
        }
    }

    /** Its setup failed, so the agent has no state of it and answers not_found; the page's button deletes it. */
    public function testASiteWhoseSetupFailedCanBeDeleted(): void
    {
        $this->agent->installMysql();
        $site = $this->site();
        $site->update(['status' => Site::FAILED]);

        $done = $this->approve($this->ask('delete_site', ['site' => 'shop']));

        $this->assertSame(AiRequest::APPROVED, $done->status);
        $this->assertCount(1, $this->submitted('site.destroy'));
    }

    public function testAPlanOfOnlyThisSiteIsToldApart(): void
    {
        $site = $this->shop('s_shop_main');
        $other = $this->site(name: 'blog');
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => 's3', 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        $plan = fn (string $key, bool $panel = false): BackupPlan => BackupPlan::create(['key' => $key, 'backup_destination_id' => $destination->id, 'schedule' => 'hourly', 'retention' => ['keep_last' => 7], 'include_panel' => $panel, 'status' => BackupPlan::ACTIVE]);
        $request = $this->ask('delete_site', ['site' => 'shop', 'drop_databases' => true]);
        $database = $site->databases()->sole();
        $plan('files')->sites()->attach($site);
        $plan('data')->databases()->attach($database);
        $plan('panel', true)->sites()->attach($site);
        $plan('both')->sites()->attach([$site->id, $other->id]);
        $mixed = $plan('mixed');
        $mixed->sites()->attach($other);
        $mixed->databases()->attach($database);
        $plan('unrelated')->sites()->attach($other);

        $changes = array_column(array_map(fn (Change $c): array => [$c->label->text, $c->old], app(Approvals::class)->review($request)['changes']), 1, 0);

        $this->assertSame("both\nmixed\npanel", $changes[__('zimam.ai.tools.delete_site.changes.backups')]);
        $this->assertSame("data\nfiles", $changes[__('zimam.ai.tools.delete_site.changes.backups_only')]);
    }

    public function testADenyRuleIsSaidToGoFirst(): void
    {
        $notes = fn (string $action): array => array_column(app(Approvals::class)->review($this->ask('set_firewall_rules', ['rules' => [['action' => $action] + self::RULE]]))['notes'], 'text');

        $this->assertContains(__('zimam.ai.tools.set_firewall_rules.notes.deny'), $notes('deny'));
        $this->assertNotContains(__('zimam.ai.tools.set_firewall_rules.notes.deny'), $notes('allow'));
    }

    /** The agent's words about the content can hold a piece of it. */
    public function testNoRefusalOfTheEnvIsRepeated(): void
    {
        $this->shop();
        foreach ([new AgentValidationFailed('Invalid parameters', ['content' => 'line 1 is "s3cret-value"']), new AgentConflict('bad s3cret-value')] as $refusal) {
            $request = $this->ask('set_env_values', ['site' => 'shop', 'keys' => ['API_KEY']]);
            $this->agent->respond('site.env.write', $refusal);

            $done = $this->approve($request, ['API_KEY' => 's3cret-value']);

            $this->assertSame([AiRequest::FAILED, __('zimam.ai.env_not_written')], [$done->status, $done->error]);
        }
    }

    public function testHiddenCharactersBecomeVisible(): void
    {
        $this->assertSame("a b\tc\nd é ع 日", Change::visible("a b\tc\nd é ع 日"));
        $this->assertSame('[U+202E][U+200B][U+0000][U+000D][U+00A0][U+3164][U+E0101]', Change::visible("\u{202E}\u{200B}\0\r\u{A0}\u{3164}\u{E0101}"));
        // Not UTF-8: never a fault.
        $this->assertSame('a?', Change::visible("a\xff"));
    }
}
