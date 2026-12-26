<?php

namespace Tests\Feature\Ai;

use App\Actions\SubmitAgentCommand;
use App\Agent\AgentClient;
use App\Agent\AuditingAgentClient;
use App\Agent\Commands\E2eSleep;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Mcp\AiAccess;
use App\Mcp\CurrentConnection;
use App\Mcp\Permissions;
use App\Mcp\ToolCatalog;
use App\Mcp\Tools\GetHealth;
use App\Mcp\Tools\ZimamTool;
use App\Mcp\ZimamServer;
use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\User;
use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Ai;
use Tests\Support\MetricSamples;

/** /mcp: who gets in, which tools it offers, and what it says when a call fails (D3, D4). */
final class ServerTest extends AiTestCase
{
    use MetricSamples;

    public function testNoTokenPointsToTheMetadata(): void
    {
        $this->rpc('tools/list', [], null)->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="https://panel.test/.well-known/oauth-protected-resource/mcp"');
    }

    public function testListsOnlyTickedTools(): void
    {
        $always = array_filter(ToolCatalog::ALWAYS, fn (string $tool): bool => class_exists(ToolCatalog::className($tool)));

        $this->assertEqualsCanonicalizing(['get_health', 'get_server_status', 'get_metrics', ...$always], $this->toolNames($this->connection(['status' => 'read'])));
        $this->assertEqualsCanonicalizing($always, $this->toolNames($this->connection()));
    }

    public function testAReadBoxOffersNoToolThatChangesSomething(): void
    {
        $offered = function (array $permissions): bool {
            $current = new CurrentConnection;
            $current->set($this->connection($permissions));

            return (new Ai\CancelJob(fn (): array => []))->shouldRegister($current);
        };

        $this->assertFalse($offered(['jobs' => 'read']));
        $this->assertFalse($offered(['sites' => 'write']));
        $this->assertTrue($offered(['jobs' => 'write']));
        $this->assertFalse((new Ai\CancelJob(fn (): array => []))->shouldRegister(new CurrentConnection));
    }

    public function testAllToolsFitOnePage(): void
    {
        $answer = $this->rpc('tools/list', [], $this->token($this->everything()))->assertOk()->assertJsonMissingPath('result.nextCursor');

        $built = array_filter([...array_keys(ToolCatalog::TOOLS), 'get_request'], fn (string $tool): bool => class_exists(ToolCatalog::className($tool)));
        $this->assertSame(array_values($built), array_column($answer->json('result.tools'), 'name'));
        // The page holds all 79, also once they are all built, and an app can't ask for a longer one.
        $context = (new ZimamServer(new FakeTransporter))->createContext();
        $this->assertSame([100, 100], [$context->perPage(), $context->perPage(1000)]);
    }

    public function testAnUntickedToolIsRefused(): void
    {
        $answer = $this->callTool('get_health', as: $this->connection(['sites' => 'write', 'jobs' => 'read']));

        $answer->assertJsonPath('error.code', -32602)->assertJsonMissingPath('result');
        $this->assertSame([], $this->agent->calls());
    }

    public function testDisconnectWorksAtOnce(): void
    {
        $tool = $this->everything();
        $token = $this->token($tool);
        $this->rpc('ping', [], $token)->assertOk();

        app(AiAccess::class)->disconnect($tool);

        $this->rpc('ping', [], $token)->assertUnauthorized();
    }

    /** Also when only its row says so, as after a panel restore that brought the tokens back. */
    public function testTheRowCountsToo(): void
    {
        $tool = $this->everything();
        $token = $this->token($tool);
        $tool->update(['disconnected_at' => now()]);

        $this->rpc('ping', [], $token)->assertUnauthorized();
    }

    public function testPermissionChangesWorkAtOnce(): void
    {
        $tool = $this->connection(['status' => 'read']);
        $token = $this->token($tool);
        $offered = fn (): array => array_column($this->rpc('tools/list', [], $token)->assertOk()->json('result.tools'), 'name');
        $this->assertContains('get_health', $offered());

        app(AiAccess::class)->setPermissions($tool, Permissions::fromArray([]));

        $this->assertNotContains('get_health', $offered());
    }

    /** @return array<string, array{Closure(self): ?string}> */
    public static function badTokens(): array
    {
        return [
            'not a token' => [fn (self $t): string => 'nonsense'],
            'three parts of nothing' => [fn (self $t): string => '..'],
            'control characters' => [fn (self $t): string => "a\x01b\xff"],
            'expired' => [fn (self $t): string => $t->token($t->everything(), expires: '-1 minute')],
            'without the scope' => [fn (self $t): string => $t->token($t->everything(), [])],
            'changed' => [fn (self $t): string => substr($t->token($t->everything()), 0, -8).'AAAAAAAA'],
            'of an app that was never connected' => [function (self $t): string {
                $tool = $t->connection();
                $token = $t->token($tool);
                $tool->delete();

                return $token;
            }],
            'of another user' => [function (self $t): string {
                $tool = $t->everything();
                $tool->user_id = User::factory()->create()->id;

                return $t->token($tool);
            }],
        ];
    }

    #[DataProvider('badTokens')]
    public function testABadTokenIsRefused(Closure $token): void
    {
        Exceptions::fake();

        $this->rpc('ping', [], $token($this))->assertUnauthorized();

        Exceptions::assertNothingReported();
    }

    /** Only a token counts. The owner's own sign-in in a browser gets nobody in. */
    public function testASessionIsNoToken(): void
    {
        $this->actingAs($this->user)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertUnauthorized();
    }

    public function testLastUseIsKept(): void
    {
        $this->freezeSecond();
        $tool = $this->everything();
        $token = $this->token($tool);
        $use = function (string $ip) use ($token): void {
            $this->serverVariables = ['REMOTE_ADDR' => $ip];
            $this->rpc('ping', [], $token)->assertOk();
        };

        $use('198.51.100.7');
        $first = now()->toImmutable();
        $this->assertEquals([$first, '198.51.100.7'], [$tool->refresh()->last_used_at, $tool->last_used_ip]);

        $this->travel(59)->seconds();
        $use('198.51.100.8');
        $this->assertEquals([$first, '198.51.100.7'], [$tool->refresh()->last_used_at, $tool->last_used_ip]);

        $this->travel(1)->seconds();
        $use('198.51.100.8');
        $this->assertEquals([now()->toImmutable(), '198.51.100.8'], [$tool->refresh()->last_used_at, $tool->last_used_ip]);
    }

    public function testJobsCarryTheTool(): void
    {
        $this->app->instance(AgentClient::class, new AuditingAgentClient($this->agent));
        $tool = $this->everything();
        $current = app(CurrentConnection::class);

        $job = $current->during($tool, fn (): AgentJob => app(SubmitAgentCommand::class)->run(new E2eSleep(1, 'shop')));

        $this->assertSame([$tool->id, $this->user->id], [$job->ai_connection_id, $job->created_by]);
        $this->assertSame([$tool->id, $this->user->id], [AgentAction::sole()->ai_connection_id, AgentAction::sole()->actor_id]);
        $this->assertNull($current->get());
        $this->assertNull(app(SubmitAgentCommand::class)->run(new E2eSleep(1, 'blog'))->ai_connection_id);
    }

    /** The same through the address itself, where only the token says who asks. */
    public function testACallActsForTheOwnerAndTheTool(): void
    {
        $tool = $this->everything();
        $this->standIn(fn (): array => ['job' => app(SubmitAgentCommand::class)->run(new E2eSleep(1, 'shop'))->id]);

        $this->callTool('get_health')->assertJsonPath('result.structuredContent.job', AgentJob::sole()->id);

        $this->assertSame([$tool->id, $this->user->id], [AgentJob::sole()->ai_connection_id, AgentJob::sole()->created_by]);
    }

    public function testDuringPutsTheEarlierOneBack(): void
    {
        $current = new CurrentConnection;
        $current->set($tool = $this->connection());
        try {
            $current->during($this->connection(), function () use ($current, $tool): never {
                $this->assertNotSame($tool->id, $current->id());
                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($tool, $current->get());
    }

    /** @return array<string, array{Closure, string}> */
    public static function failures(): array
    {
        return [
            'validation' => [fn () => throw ValidationException::withMessages(['site' => ['Too long.', 'Not a name.'], 'type' => 'Unknown.']), "site: Too long.\nsite: Not a name.\ntype: Unknown."],
            'the agent\'s validation' => [fn () => throw new AgentValidationFailed('validation failed', ['domain' => 'is taken']), 'domain: is taken'],
            'the agent\'s validation without fields' => [fn () => throw new AgentValidationFailed('The request is too large'), 'The request is too large'],
            'another refusal' => [fn () => throw new AgentBusy('The site has a running job'), 'The site has a running job'],
            'agent away' => [fn () => throw new Halt, 'zimam.agent.unavailable.body'],
            'a limit' => [fn () => abort(429), 'zimam.ai.limits.later'],
        ];
    }

    #[DataProvider('failures')]
    public function testAFailureIsSaid(Closure $script, string $text): void
    {
        Exceptions::fake();

        $this->assertSame(__($text), $this->toolError($this->standIn($script)->callTool('get_health')));

        Exceptions::assertNothingReported();
    }

    /** @return array<string, array{Closure}> */
    public static function surprises(): array
    {
        return [
            'an exception' => [fn () => throw new RuntimeException('password=s3cret')],
            'an error' => [fn () => throw new \TypeError('s3cret')],
            'a 404' => [fn () => abort(404, 's3cret')],
            'an answer that is not text' => [fn () => ['s3cret' => "\xC3\x28"]],
        ];
    }

    #[DataProvider('surprises')]
    public function testASurpriseIsReportedAndNotShown(Closure $script): void
    {
        Exceptions::fake();

        $answer = $this->standIn($script)->callTool('get_health');

        $this->assertSame(__('zimam.ai.error'), $this->toolError($answer));
        $this->assertStringNotContainsString('s3cret', $answer->content());
        Exceptions::assertReportedCount(1);
    }

    public function testArgumentsAreChecked(): void
    {
        $this->standIn(fn (array $input): array => ['got' => $input]);

        $this->callTool('get_health', ['count' => 5])->assertJsonPath('result.structuredContent.got', ['count' => 5]);
        $this->assertStringStartsWith('count: ', $this->toolError($this->callTool('get_health', ['count' => 6])));
        $this->assertSame('site: '.__('zimam.ai.unknown_argument'), $this->toolError($this->callTool('get_health', ['count' => 1, 'site' => 'shop'])));
        // As many names as fit in a request don't come back in the answer.
        $this->assertLessThan(5000, strlen($this->toolError($this->callTool('get_health', array_fill_keys(array_map(fn (int $i): string => str_repeat('x', 200).$i, range(1, 500)), 1)))));
    }

    /** Laravel skips most rules for a blank string, so it would reach run() unchecked. */
    public function testABlankStringIsRefused(): void
    {
        foreach (['', '  ', "\t\n"] as $blank) {
            foreach (['get_health', 'get_metrics'] as $tool) {
                $this->assertSame('hours: '.__('zimam.ai.blank'), $this->toolError($this->callTool($tool, ['hours' => $blank])));
            }
            $this->assertSame('request: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_request', ['request' => $blank])));
        }
    }

    public function testABlankStringOnlyWhereTheToolSaysSo(): void
    {
        $this->standIn(fn (array $input): array => ['got' => $input]);

        $allowed = ['note' => '', 'tags' => ['', 'x'], 'lines' => [['name' => 'a', 'text' => ''], ['name' => 'b', 'text' => ' ']]];
        $this->callTool('get_health', $allowed)->assertJsonPath('result.structuredContent.got', $allowed);
        $this->assertSame('lines.1.name: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_health', ['lines' => [['name' => 'a'], ['name' => ' ']]])));
        $this->assertSame('tags: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_health', ['tags' => ''])));
        // Not the list's own entries, nor something deeper.
        $this->assertSame('lines.0: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_health', ['lines' => ['']])));
        $this->assertSame('note.0: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_health', ['note' => ['']])));
        $this->assertSame('lines.0.text.x: '.__('zimam.ai.blank'), $this->toolError($this->callTool('get_health', ['lines' => [['text' => ['x' => '']]]])));
    }

    /** For the 79 tools: an input without a rule would be dropped without a word, and one without a description can't be used. */
    public function testEveryToolDescribesItsInputs(): void
    {
        foreach ([...array_keys(ToolCatalog::TOOLS), 'get_request'] as $name) {
            if (! class_exists($class = ToolCatalog::className($name))) {
                continue;
            }
            $tool = app($class);
            $this->assertInstanceOf(ZimamTool::class, $tool);
            $this->assertSame($name, $tool->name());
            $this->assertStringNotContainsString('zimam.ai', $tool->description(), $name);
            $inputs = array_map(fn ($type): array => $type->toArray(), $tool->schema(new JsonSchemaTypeFactory));
            foreach ($inputs as $input => $type) {
                $this->assertNotEmpty($type['description'] ?? '', "{$name}: {$input}");
                $this->assertStringNotContainsString('zimam.ai', $type['description'], "{$name}: {$input}");
            }
            $rules = array_filter(array_keys((fn (): array => $this->rules())->call($tool)), fn (string $rule): bool => ! str_contains($rule, '.'));
            $this->assertEqualsCanonicalizing(array_keys($inputs), $rules, $name);
        }
    }

    public function testMarksWhatOnlyReads(): void
    {
        $tools = array_column($this->rpc('tools/list', [], $this->token($this->everything()))->json('result.tools'), 'annotations', 'name');

        $this->assertSame([true, false], [$tools['get_health']['readOnlyHint'], $tools['get_health']['destructiveHint']]);
        $this->assertTrue($tools['get_request']['readOnlyHint']);
        $this->assertFalse((new Ai\CancelJob(fn (): array => []))->annotations()['readOnlyHint']);
    }

    /** What Claude sends when it connects. */
    public function testTheHandshake(): void
    {
        $token = $this->token($this->everything());

        $answer = $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude', 'version' => '1']], $token)->assertOk();
        $this->assertSame('2025-11-25', $answer->json('result.protocolVersion'));
        $this->assertSame('Zimam', $answer->json('result.serverInfo.name'));
        $this->assertSame(__('zimam.ai.instructions'), $answer->json('result.instructions'));
        $this->assertSame(['tools'], array_keys($answer->json('result.capabilities')));
        $this->mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $token, ['MCP-Protocol-Version' => '2025-11-25'])->assertStatus(202);
    }

    /** The version of MCP after it, which has no handshake and repeats the method and the name in headers. */
    public function testTheNewerProtocol(): void
    {
        $this->standIn(fn (): array => ['ok' => true]);

        $this->mcp(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'tools/call', 'params' => ['name' => 'get_health', '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ]]], $this->token($this->everything()), ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'get_health'])
            ->assertOk()->assertJsonPath('result.structuredContent.ok', true);
    }

    /** Tools are all there is: nothing to read or complete, and no stream to hold a process with. */
    public function testOtherMethodsAreUnknown(): void
    {
        $token = $this->token($this->everything());

        foreach (['resources/list', 'resources/read', 'resources/templates/list', 'prompts/list', 'prompts/get', 'completion/complete', 'logging/setLevel', 'subscriptions/listen', 'skills/list', 'nonsense'] as $method) {
            $this->rpc($method, [], $token)->assertJsonPath('error.code', -32601);
        }
    }

    public function testWhatIsNotOneRequestIsRefused(): void
    {
        Exceptions::fake();
        $token = $this->token($this->everything());
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        foreach ([[$ping, $ping], '', '[]', 'null', '{', "\xff", str_repeat('[', 100_000), ['id' => ['x']] + $ping, ['params' => [1]] + $ping] as $body) {
            $this->mcp($body, $token)->assertBadRequest()->assertHeader('Content-Type', 'application/json');
        }
        $this->mcp(['method' => 'tools/call', 'params' => ['name' => 'get_health', 'arguments' => ['x']]] + $ping, $token)->assertBadRequest();
        $this->mcp(['method' => 'tools/call', 'params' => ['name' => ['get_health']]] + $ping, $token)->assertBadRequest();

        Exceptions::assertNothingReported();
    }

    public function testOnlyPost(): void
    {
        foreach (['GET', 'DELETE', 'PUT', 'PATCH', 'OPTIONS'] as $method) {
            $this->call($method, '/mcp')->assertMethodNotAllowed()->assertHeader('Allow', 'POST');
        }
    }

    public function testGetServerStatus(): void
    {
        $answer = $this->callTool('get_server_status', as: $this->connection(['status' => 'read']))->json('result.structuredContent');

        $this->assertTrue($answer['agent_reachable']);
        $this->assertSame(['0.1.0', '1.28.3', 'panel.example.com', 'UTC', 1021453], [$answer['agent_version'], $answer['nginx_version'], $answer['panel_domain'], $answer['timezone'], $answer['uptime_seconds']]);
        $this->assertEquals(['load1' => 0.42, 'load5' => 0.31, 'load15' => 0.27], $answer['load']);
        $this->assertEquals(31.3, $answer['memory']['used_percent']);
        $this->assertEquals(['mount' => '/', 'total_bytes' => 40 * 1024 ** 3, 'used_bytes' => 16 * 1024 ** 3, 'available_bytes' => 22 * 1024 ** 3, 'used_percent' => 42.1], $answer['disks'][0]);
        $this->assertContains(['unit' => 'nginx.service', 'state' => 'active'], $answer['services']);
    }

    /** Two readings, each with its own time. */
    public function testServerStatusTellsWhenEachPartWasRead(): void
    {
        $this->travelTo('2026-11-01 04:00:00');
        $this->callTool('get_server_status');
        $this->agent->respond('system.status', new AgentUnavailable('gone'));
        $this->travelTo('2026-11-01 04:05:00');

        $answer = $this->callTool('get_server_status')->json('result.structuredContent');

        $this->assertSame(['2026-11-01T04:05:00+00:00', '2026-11-01T04:00:00+00:00'], [$answer['as_of'], $answer['status_as_of']]);
    }

    /** An agent that never answered: said, not an error. */
    public function testServerStatusWithoutTheAgent(): void
    {
        $this->agent->respond('agent.version', new AgentUnavailable('gone'));

        $answer = $this->callTool('get_server_status')->assertJsonPath('result.isError', false)->json('result.structuredContent');

        $this->assertSame([false, null, null, []], [$answer['agent_reachable'], $answer['as_of'], $answer['load'], $answer['services']]);
    }

    public function testGetMetrics(): void
    {
        $this->travelTo('2026-11-01 04:00:30');
        for ($minute = 180; $minute >= 1; $minute--) {
            $this->sample(now()->subMinutes($minute), cpu: ['user' => 100 + 60 * (180 - $minute), 'idle' => 800 + 60 * (180 - $minute)], rx: 6000 * (180 - $minute), load1: (float) $minute);
        }

        $answer = $this->callTool('get_metrics')->json('result.structuredContent');
        $this->assertSame([1, 60], [$answer['hours'], $answer['step_seconds']]);
        $this->assertCount(60, $answer['times']);
        $this->assertSame('2026-11-01T03:59:30+00:00', end($answer['times']));
        foreach (['cpu_percent', 'load1', 'load5', 'load15', 'memory_percent', 'swap_percent', 'network_rx_bytes_per_second', 'network_tx_bytes_per_second'] as $series) {
            $this->assertCount(60, $answer[$series], $series);
        }
        $this->assertCount(60, $answer['disks_percent']['/']);
        // The first point has a rate too: it is measured from the sample before the hour.
        $this->assertEquals([50.0, 100.0, 60.0, 50.0, null], [$answer['cpu_percent'][0], $answer['network_rx_bytes_per_second'][0], $answer['load1'][0], $answer['memory_percent'][0], $answer['swap_percent'][0]]);

        $longer = $this->callTool('get_metrics', ['hours' => 3])->json('result.structuredContent');
        $this->assertSame(180, $longer['step_seconds']);
        $this->assertLessThanOrEqual(60, count($longer['times']));
        $this->assertGreaterThanOrEqual(59, count($longer['times']));
        foreach ([0, 169, 'x'] as $hours) {
            $this->assertStringStartsWith('hours: ', $this->toolError($this->callTool('get_metrics', ['hours' => $hours])));
        }
    }

    public function testGetMetricsWithoutSamples(): void
    {
        $this->callTool('get_metrics')->assertJsonPath('result.structuredContent.times', []);
    }

    public function testGetRequest(): void
    {
        $request = fn (string $status, array $more = []): AiRequest => $this->everything()->requests()->create($more + [
            'tool' => 'delete_site', 'arguments' => [], 'status' => $status, 'expires_at' => now()->addHour(),
        ]);
        $job = AgentJob::create(['command' => 'site.destroy', 'status' => AgentJob::QUEUED, 'runtime_max_seconds' => 60, 'params' => []]);
        $answer = fn (AiRequest $r): array => $this->callTool('get_request', ['request' => $r->public_id])->json('result.structuredContent');

        $this->assertSame(['status' => 'open', 'error' => null, 'job' => null], $answer($open = $request(AiRequest::OPEN)));
        $this->assertSame(['status' => 'approved', 'error' => null, 'job' => $job->id], $answer($request(AiRequest::APPROVED, ['agent_job_id' => $job->id])));
        $this->assertSame(['status' => 'failed', 'error' => 'No.', 'job' => null], $answer($request(AiRequest::FAILED, ['error' => 'No.'])));
        $this->travel(61)->minutes();
        $this->assertSame('expired', $answer($open)['status']);

        // Another tool's request is unknown, as one that was never made.
        foreach ([$open->public_id, 'nothing'] as $id) {
            $this->assertSame('request: '.__('zimam.ai.unknown_request'), $this->toolError($this->callTool('get_request', ['request' => $id], $this->connection())));
        }
    }

    public function testAnUnknownSiteIsNamed(): void
    {
        $this->site(name: 'shop');
        $find = fn (string $name) => (fn () => $this->site($name))->call(new Ai\GetHealth(fn (): array => []));

        $this->assertSame('shop', $find('shop')->name);
        $this->expectExceptionObject(ValidationException::withMessages(['site' => __('zimam.ai.unknown_site')]));
        $find('blog');
    }

    private function standIn(Closure $script): static
    {
        $this->app->bind(GetHealth::class, fn (): Ai\GetHealth => new Ai\GetHealth($script));

        return $this;
    }
}
