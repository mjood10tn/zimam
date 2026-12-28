<?php

namespace Tests\Feature\Ai;

use App\Mcp\CurrentConnection;
use App\Mcp\Tools\GetHealth;
use Closure;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use RuntimeException;
use Tests\Support\Ai;

/** What keeps an AI tool, or a stranger, from holding up the panel (D9). */
final class LimitsTest extends AiTestCase
{
    public function testSixtyRequestsAMinute(): void
    {
        // As on a server: with debug on, Laravel adds the trace to the answer.
        config(['app.debug' => false]);
        $this->freezeSecond();
        $token = $this->token($this->everything());
        for ($i = 0; $i < 60; $i++) {
            $this->rpc('ping', [], $token)->assertOk();
        }

        $this->rpc('ping', [], $token)->assertTooManyRequests()->assertHeader('Retry-After', 60)->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => __('zimam.ai.limits.requests')]);
        // Each tool has its own.
        $this->rpc('ping', [], $this->token($this->connection()))->assertOk();
        $this->travel(61)->seconds();
        $this->rpc('ping', [], $token)->assertOk();
    }

    public function testTwoCallsAtOnce(): void
    {
        config(['app.debug' => false]);
        $other = $this->connection(['status' => 'read']);
        $answers = [];
        $this->standIn(function () use (&$answers, $other): array {
            // Each call makes the next one before it ends, so all three run at once.
            if (count($answers) < 2) {
                $answers[] = null;
                $depth = count($answers);
                $answers[$depth - 1] = $this->callTool('get_health', as: $other);
            }

            return ['ok' => true];
        });

        $this->callTool('get_health')->assertOk();

        $answers[0]->assertOk();
        $answers[1]->assertTooManyRequests()->assertHeader('Retry-After', 1)->assertExactJson(['message' => __('zimam.ai.limits.busy')]);
        $this->assertSlotsFree();
    }

    public function testSlotsFreeUpAfterAFailure(): void
    {
        $this->standIn(fn () => throw new RuntimeException);
        $this->callTool('get_health')->assertOk();
        $this->assertSlotsFree();

        // One that no tool catches.
        config(['app.debug' => true]);
        $this->app->bind(GetHealth::class, fn () => throw new RuntimeException);
        $this->callTool('get_health')->assertServerError();
        $this->assertSlotsFree();
    }

    /**
     * A process that died can't free its slot, so the slot ends by itself,
     * but not while a call waits for a hung agent: three answers of 35 seconds.
     */
    public function testALostSlotEnds(): void
    {
        Cache::lock('ai-slot-0', 3600)->get();
        $other = $this->connection(['status' => 'read']);
        $meanwhile = [];
        $this->standIn(function () use (&$meanwhile, $other): array {
            if ($meanwhile === []) {
                foreach ([110, 11] as $seconds) {
                    $this->travel($seconds)->seconds();
                    $meanwhile[] = null;
                    $meanwhile[array_key_last($meanwhile)] = $this->callTool('get_health', as: $other);
                }
            }

            return ['ok' => true];
        });

        $this->callTool('get_health')->assertOk();

        $meanwhile[0]->assertTooManyRequests();
        $meanwhile[1]->assertOk();
    }

    public function testBadTokens(): void
    {
        config(['app.debug' => false]);
        $this->freezeSecond();
        for ($i = 0; $i < 60; $i++) {
            $this->rpc('ping', [], 'nonsense')->assertUnauthorized();
        }

        $this->rpc('ping', [], 'nonsense')->assertTooManyRequests()->assertHeader('Retry-After', 60)->assertExactJson(['message' => __('zimam.ai.limits.requests')]);
        // From the same address: a good token, and an app that doesn't have one yet and needs the 401 to get it.
        $this->rpc('ping', [], $this->token($this->everything()))->assertOk();
        $this->rpc('ping', [], null)->assertUnauthorized()->assertHeader('WWW-Authenticate');
    }

    public function testALargeBody(): void
    {
        $this->rpc('ping', ['x' => str_repeat('a', 300 * 1024)], $this->token($this->everything()))->assertStatus(413);
    }

    /** As a tool error, so the AI reads it. A read still answers. */
    public function testTenWriteCallsAMinute(): void
    {
        $this->freezeSecond();
        $current = app(CurrentConnection::class);
        $current->set($this->everything());
        $ran = 0;
        $write = new Ai\CancelJob(function () use (&$ran): array {
            return ['ran' => ++$ran];
        });
        for ($i = 0; $i < 10; $i++) {
            $write->handle(new Request, $current);
        }

        $refused = $write->handle(new Request, $current);

        $this->assertSame(10, $ran);
        $this->assertTrue($refused->isError());
        $this->assertSame(__('zimam.ai.limits.later'), (string) $refused->content());
        $this->assertSame(['ok' => true], (new Ai\GetHealth(fn (): array => ['ok' => true]))->handle(new Request, $current)->getStructuredContent());
        $this->travel(61)->seconds();
        $write->handle(new Request, $current);
        $this->assertSame(11, $ran);
    }

    private function assertSlotsFree(): void
    {
        foreach (['ai-slot-0', 'ai-slot-1'] as $slot) {
            $lock = Cache::lock($slot, 1);
            $this->assertTrue($lock->get(), $slot);
            $lock->release();
        }
    }

    private function standIn(Closure $script): void
    {
        $this->app->bind(GetHealth::class, fn (): Ai\GetHealth => new Ai\GetHealth($script));
    }
}
