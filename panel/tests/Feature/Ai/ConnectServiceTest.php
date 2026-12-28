<?php

namespace Tests\Feature\Ai;

use App\Actions\ConnectService;
use App\Agent\AgentClient;
use App\Agent\AgentDeadline;
use App\Agent\AgentJobStatus;
use App\Agent\AgentTransport;
use App\Agent\AuditingAgentClient;
use App\Agent\Commands\SystemStatus;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentInternal;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Agent\SocketAgentClient;
use App\Agent\UnixSocketTransport;
use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Support\EnvFile;
use Closure;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use Tests\Support\MemoryTransport;

/** A site's new password reaches its .env, or the answer says what that left behind (D7, step 4). */
final class ConnectServiceTest extends AiTestCase
{
    private Site $shop;

    private Database $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AgentClient::class, new AuditingAgentClient($this->agent));
        Sleep::fake(syncWithCarbon: true);
        $this->agent->installMysql()->installValkey()->database('shop', 's_shop_main')->env('shop', "APP_KEY=keep\nDB_PASSWORD=old\n");
        $this->shop = $this->site();
        $this->main = Database::create(['site_id' => $this->shop->id, 'name' => 's_shop_main', 'status' => Database::ACTIVE]);
        $this->hasUser();
    }

    private function hasUser(): void
    {
        foreach ([SiteCredential::MYSQL, SiteCredential::VALKEY] as $kind) {
            $this->shop->credentials()->create(['kind' => $kind, 'username' => 's_shop', 'rotated_at' => now()->subYear()]);
        }
    }

    private function connect(): AgentJob
    {
        return app(ConnectService::class)->run($this->shop, SiteCredential::MYSQL, $this->main);
    }

    /** @return string why it wasn't done */
    private function refusal(): string
    {
        try {
            $this->connect();
        } catch (AgentConflict $e) {
            return $e->getMessage();
        }
        $this->fail('It was done.');
    }

    private function text(string $key, string $reason = ''): string
    {
        return __("zimam.ai.connect_service.{$key}", ['reason' => $reason]);
    }

    /** @return list<string> the methods and commands the agent got, without the polls */
    private function sent(): array
    {
        return array_values(array_diff(array_column($this->agent->calls(), 'command'), ['job.status']));
    }

    public function testWritesThePasswordOnlyToTheSite(): void
    {
        foreach (['connect_database' => ['db.user', 'DB_PASSWORD', 'DB_DATABASE="?s_shop_main"?'], 'connect_cache' => ['cache.user', 'REDIS_PASSWORD', 'REDIS_PREFIX="?s_shop:"?']] as $tool => [$command, $key, $line]) {
            $this->travel(61)->seconds();
            $this->shop->update(['ai_setup_connection_id' => $this->everything()->id]);

            $answer = $this->callTool($tool, ['site' => 'shop'])->assertOk()->assertJsonPath('result.isError', false);

            $password = $this->submitted($command)[0]['password'];
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}\z/', $password);
            $env = last($this->submitted('site.env.write'))['content'];
            $this->assertMatchesRegularExpression("/^{$key}=\"?{$password}\"?$/m", $env);
            $this->assertMatchesRegularExpression("/^{$line}$/m", $env);
            $this->assertStringStartsWith("APP_KEY=keep\n", $env);
            $this->assertStringNotContainsString($password, $answer->getContent());
            $this->assertStringNotContainsString($password, serialize(Queue::pushedJobs()));
            foreach (Schema::getTableListing(schemaQualified: false) as $table) {
                $this->assertStringNotContainsString($password, json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR), $table);
            }
            $this->assertSame(AgentJob::SUCCEEDED, AgentJob::where('command', $command)->sole()->status);
            AgentJob::query()->update(['status' => AgentJob::SUCCEEDED]);
            $this->agent->status(AgentJob::latest('id')->value('agent_job_id'));
            $this->agent->status(AgentJob::latest('id')->value('agent_job_id'));
        }
        $this->assertTrue($this->shop->credentials()->where('rotated_at', '>', now()->subDay())->count() === 2);
    }

    /** @return iterable<string, array{Closure(self): mixed}> */
    public static function busy(): iterable
    {
        yield 'an unfinished job' => [fn (self $t) => AgentJob::forceCreate(['command' => 'site.deploy', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => $t->shop->getMorphClass(), 'related_id' => $t->shop->id])];
        yield 'a site that is being deleted' => [fn (self $t) => $t->shop->update(['status' => Site::DELETING])];
        yield 'a busy agent' => [fn (self $t) => $t->agent->respond('db.user', new AgentBusy('site:shop already has a job running'))];
        yield 'an agent that refuses' => [fn (self $t) => $t->agent->respond('db.user', new AgentConflict('MySQL is not installed.'))];
        yield 'an agent that is away' => [fn (self $t) => $t->agent->respond('site.env.read', new AgentUnavailable('connect: refused'))];
    }

    #[DataProvider('busy')]
    public function testABusySiteKeepsItsPassword(Closure $busy): void
    {
        $busy($this);

        $this->assertStringStartsWith(rtrim($this->text('unchanged')), $this->refusal());

        $this->assertSame([], $this->submitted('site.env.write'));
        $this->assertNotContains('job.cancel', $this->sent());
        $this->assertSame(0, AgentJob::where('command', 'db.user')->count());
    }

    /** @return iterable<string, array{array<string, mixed>|AgentException}> */
    public static function broken(): iterable
    {
        yield 'an unclosed quote' => [['content' => "APP_KEY=keep\nS3CRET=\"never closed\nMORE=x\n"]];
        yield 'unreadable' => [new AgentInternal('Internal error')];
        yield 'too large once the keys are in it' => [['content' => str_repeat("A=0123456789\n", 5040)]];
    }

    #[DataProvider('broken')]
    public function testABrokenEnvKeepsThePassword(array|AgentException $answer): void
    {
        $this->agent->respond('site.env.read', $answer);

        $refusal = $this->refusal();

        $this->assertStringStartsWith(rtrim($this->text('unchanged')), $refusal);
        // The line's number, never its text.
        $this->assertStringNotContainsString('S3CRET', $refusal);
        if (is_array($answer) && str_contains($answer['content'], 'S3CRET')) {
            $this->assertSame($this->text('unchanged', __('zimam.ai.env_malformed', ['line' => 2])), $refusal);
        }
        $this->assertSame(['site.env.read'], $this->sent());
    }

    public function testATimeoutStopsTheJob(): void
    {
        $this->agent->scriptJob('db.user', ['running']);
        $start = now();

        $refusal = $this->refusal();

        $this->assertSame($this->text('password').' '.$this->text('cut_off').' '.$this->text('reason', $this->text('stopped')), $refusal);
        $this->assertSame(['site.env.read', 'db.user', 'job.cancel'], $this->sent());
        $this->assertSame(AgentJob::CANCELLED, AgentJob::sole()->status);
        $this->assertEqualsWithDelta(9.5, $start->diffInSeconds(now()), 1);
    }

    /** The agent may answer nothing at all about the job, not even whether it was stopped. */
    public function testAnAgentThatGoesAwayIsSaid(): void
    {
        $this->agent->respond('job.status', new AgentUnavailable('gone'))->respond('job.cancel', new AgentUnavailable('gone'));

        $this->assertStringContainsString($this->text('unknown'), $this->refusal());

        $this->assertSame([], $this->submitted('site.env.write'));
        // TrackAgentJob still follows it.
        $this->assertFalse(AgentJob::sole()->isFinished());
    }

    public function testAJobThatEndsWhileBeingStoppedCounts(): void
    {
        $this->agent->scriptJob('db.user', ['running']);
        $this->agent->respond('job.cancel', function (): AgentConflict {
            $this->agent->respond('job.status', ['job' => AgentJob::sole()->agent_job_id, 'command' => 'db.user', 'subject' => 'site:shop', 'status' => 'succeeded']);

            return new AgentConflict('Job X has already succeeded');
        });
        $this->agent->respond('site.env.write', ['job' => '01JAAAAAAAAAAAAAAAAAAAAAAA']);

        $job = $this->connect();

        $this->assertSame('site.env.write', $job->command);
        $this->assertStringContainsString($this->submitted('db.user')[0]['password'], $this->submitted('site.env.write')[0]['content']);
        $this->assertSame(AgentJob::SUCCEEDED, AgentJob::where('command', 'db.user')->sole()->status);
    }

    public function testAFailedPasswordJobIsSaid(): void
    {
        $this->agent->scriptJob('db.user', ['running', 'failed'], errorCode: 'internal', message: 'closing the open connections failed');

        $this->assertSame($this->text('password').' '.$this->text('cut_off').' '.$this->text('reason', 'closing the open connections failed'), $this->refusal());

        $this->assertSame([], $this->submitted('site.env.write'));
        $this->assertSame(AgentJob::FAILED, AgentJob::sole()->status);
    }

    /** A site that had no user yet has no connection to lose. */
    public function testAFirstConnectionThatFailsOnlySaysToDoItAgain(): void
    {
        $this->shop->credentials()->delete();
        $this->agent->scriptJob('db.user', ['failed'], errorCode: 'internal', message: 'no luck');

        $this->assertSame($this->text('password').' '.$this->text('again').' '.$this->text('reason', 'no luck'), $this->refusal());
    }

    /** The command may have arrived although no answer came back. */
    public function testASubmitWithoutAnAnswerIsNotCalledUnchanged(): void
    {
        $this->agent->respond('db.user', new AgentUnavailable('The agent stopped answering'));

        $this->assertSame($this->text('password').' '.$this->text('cut_off').' '.$this->text('reason', $this->text('no_answer')), $this->refusal());
    }

    public function testADeployThatStartsWaitingMeanwhile(): void
    {
        $polls = 0;
        $this->agent->respond('job.status', function () use (&$polls): array {
            if (++$polls === 1) {
                AgentJob::forceCreate(['command' => 'site.deploy', 'status' => AgentJob::WAITING, 'params' => [], 'related_type' => $this->shop->getMorphClass(), 'related_id' => $this->shop->id]);
            }

            return ['job' => 'x', 'command' => 'db.user', 'subject' => 'site:shop', 'status' => $polls > 1 ? 'succeeded' : 'running'];
        });
        $this->agent->respond('site.env.write', ['job' => '01JAAAAAAAAAAAAAAAAAAAAAAA']);

        $this->connect();

        $this->assertCount(1, $this->submitted('site.env.write'));
    }

    public function testABusyAnswerIsTriedAgain(): void
    {
        $this->agent->respond('site.env.write', new AgentBusy('busy'), new AgentBusy('busy'), ['job' => '01JAAAAAAAAAAAAAAAAAAAAAAA']);

        $this->assertSame('01JAAAAAAAAAAAAAAAAAAAAAAA', $this->connect()->agent_job_id);

        $this->assertCount(3, $this->submitted('site.env.write'));
        $this->assertSame(['error:busy', 'accepted'], AgentAction::where('command', 'site.env.write')->orderBy('id')->pluck('outcome')->all());
    }

    public function testAWriteThatNeverGetsThroughIsSaid(): void
    {
        $this->agent->respond('site.env.write', new AgentBusy('site:shop already has a job running'));
        $start = now();

        $refusal = $this->refusal();

        $this->assertSame($this->text('env').' '.$this->text('cut_off').' '.$this->text('reason', 'site:shop already has a job running'), $refusal);
        $this->assertStringNotContainsString($this->submitted('db.user')[0]['password'], $refusal);
        $this->assertGreaterThan(20, count($this->submitted('site.env.write')));
        $this->assertLessThanOrEqual(15, $start->diffInSeconds(now()));
        // One line in the audit log for what was tried, not two for each half second.
        $this->assertSame(['site.env.read' => 2, 'db.user' => 1, 'site.env.write' => 1], AgentAction::orderBy('id')->pluck('command')->countBy()->all());
        // No queued retry holds the password.
        $this->assertSame(0, AgentJob::where('command', 'site.env.write')->count());
    }

    /** @return iterable<string, array{Exception}> */
    public static function lost(): iterable
    {
        yield 'no answer' => [new AgentUnavailable('The agent stopped answering')];
        yield 'an answer that says nothing' => [new AgentInternal('Internal error')];
    }

    /** The write may have landed, and then the site isn't cut off. */
    #[DataProvider('lost')]
    public function testAWriteWithoutAnAnswerIsNotCalledFailed(Exception $lost): void
    {
        $this->agent->respond('site.env.write', $lost);

        $this->assertStringStartsWith($this->text('env_unknown').' '.$this->text('cut_off'), $this->refusal());
    }

    /** A password that is set with no time left for the .env cuts off a site that had nothing wrong. */
    public function testASlowReadKeepsThePassword(): void
    {
        $this->agent->respond('site.env.read', function (): array {
            $this->travel(6)->seconds();

            return ['content' => "APP_KEY=keep\n"];
        });

        $this->assertSame($this->text('unchanged', $this->text('slow')), $this->refusal());

        $this->assertSame(['site.env.read'], $this->sent());
    }

    /** A stack trace of an error on the way would hold it otherwise. */
    public function testNoTraceHoldsThePassword(): void
    {
        foreach ([[EnvFile::class, 'parse', 'text'], [EnvFile::class, 'set', 'value'], [EnvFile::class, 'quote', 'value'], [AgentTransport::class, 'send', 'line'], [UnixSocketTransport::class, 'send', 'line']] as [$class, $method, $name]) {
            $parameter = array_column(array_map(fn (ReflectionParameter $p): array => [$p->getName(), $p], (new ReflectionMethod($class, $method))->getParameters()), 1, 0)[$name];
            $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class), "{$class}::{$method}()");
        }
    }

    /** What the panel can't record must not keep the new password from the site. */
    public function testAnOutcomeThatCannotBeStoredDoesNotCutTheSiteOff(): void
    {
        Exceptions::fake();
        app(JobOutcomes::class)->register('db.user', fn (AgentJob $job, AgentJobStatus $status) => throw new RuntimeException('no such column'));

        $this->assertSame('site.env.write', $this->connect()->command);

        Exceptions::assertReported(RuntimeException::class);
    }

    /** An agent that answers slowly doesn't stretch the 15 seconds: each call gets no more than what is left. */
    public function testEachCallWaitsNoLongerThanTheTimeThatIsLeft(): void
    {
        $this->freezeTime();
        $transport = MemoryTransport::replying(['type' => 'result', 'ok' => true, 'data' => ['job' => 'x', 'status' => 'running']]);
        $client = new SocketAgentClient($transport);
        $deadline = app(AgentDeadline::class);

        $client->call(new SystemStatus);
        $deadline->within(15, function () use ($client, $deadline): void {
            $client->status('x');
            $this->travel(4)->seconds();
            $deadline->within(3.5, fn () => $client->status('x'));
            $deadline->within(60, fn () => $client->status('x'));
            $this->travel(11)->seconds();
            $client->status('x');
        });
        $client->call(new SystemStatus);

        $this->assertSame([35, 15, 3, 11, 1, 35], $transport->timeouts);
    }
}
