<?php

namespace Tests\Feature\Github;

use App\Actions\StartDeployment;
use App\Agent\AgentClient;
use App\Agent\AgentCommand;
use App\Agent\AuditingAgentClient;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentInternal;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Agent\Exceptions\NoAnswer;
use App\Agent\JobOutcomes;
use App\Filament\Resources\AgentJobResource;
use App\Jobs\SubmitAgentJob;
use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\GithubConnection;
use App\Models\Site;
use Closure;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\GithubSites;

/** A deploy through the GitHub connection: its token, what GitHub's and the agent's answers do to it, and waiting for GitHub. */
final class GithubDeployTest extends GithubTestCase
{
    use GithubSites;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->site = $this->site();
        $this->githubConnection();
        $this->onGithub($this->site);
        $this->tokens();
    }

    private function deploy(string $trigger = Deployment::MANUAL, ?string $commit = null): Deployment
    {
        return app(StartDeployment::class)->run($this->site->refresh(), $trigger, $commit, $this->user);
    }

    /** Runs the retry of a waiting job once, as the queue would at its $attempt. */
    private function retry(AgentJob $job, int $attempt = 1): SubmitAgentJob
    {
        $queued = null;
        Queue::assertPushed(SubmitAgentJob::class, function (SubmitAgentJob $pushed) use ($job, &$queued): bool {
            if ($pushed->agentJob->is($job)) {
                $queued = unserialize(serialize($pushed));
            }

            return $queued !== null;
        });
        $queued->withFakeQueueInteractions();
        $queued->job->attempts = $attempt;
        app()->call([$queued, 'handle']);

        return $queued;
    }

    private static function down(): Closure
    {
        return fn () => Http::response('', 503);
    }

    public function testADeployGetsATokenThatNothingKeeps(): void
    {
        $deployment = $this->deploy();

        $this->assertSame(AgentJob::QUEUED, $deployment->status);
        $this->assertSame([[
            'name' => 'shop', 'composer' => true, 'trigger' => 'manual', 'keep_releases' => 5,
            'access' => ['repository_id' => self::REPOSITORY_ID, 'repository' => 'acme/shop', 'token' => $this->tokens[0]],
        ]], $this->submitted('site.deploy'));
        // The agent has it, and revokes it after its fetch.
        $this->assertSame([], $this->revoked());
        $this->assertArrayNotHasKey('access', $deployment->agentJob->params);
        $this->assertNoTokenStored();

        $this->trackToTheEnd($deployment->agentJob);
        $this->assertSame(AgentJob::SUCCEEDED, $deployment->refresh()->status);
        $this->assertNoTokenStored();
    }

    public function testTheActionLogShowsThatATokenWasSentAndNotTheToken(): void
    {
        $this->app->instance(AgentClient::class, new AuditingAgentClient($this->agent));

        $this->deploy();

        $this->assertSame(AgentCommand::REDACTED, AgentAction::sole()->params['access']['token']);
        $this->assertNoTokenStored();
    }

    /** A command with a token can't get into a queue, a cache or a dump by mistake. */
    public function testACommandWithATokenIsNeverSerializedOrPrinted(): void
    {
        $command = new SiteDeploy('shop', 'manual', true, 5);
        $sent = $command->withAccess(['repository_id' => 1, 'repository' => 'acme/shop', 'token' => 'ghs_x']);

        $this->assertArrayNotHasKey('access', $command->params());
        $this->assertStringNotContainsString('ghs_x', print_r($sent, true).var_export($sent->redactedParams(), true));
        $this->expectException(Exception::class);
        serialize($sent);
    }

    /** @return array<string, array{AgentException, bool}> what the agent answers, and whether that revokes the token */
    public static function answers(): array
    {
        return [
            'a validation error' => [new AgentValidationFailed('Invalid parameters', ['script' => 'no']), true],
            'no answer' => [new AgentUnavailable('The agent stopped answering'), false],
            'an internal error' => [new AgentInternal('oops'), false],
        ];
    }

    #[DataProvider('answers')]
    public function testATokenIsRevokedOnlyWhenTheAgentClearlyRefused(AgentException $answer, bool $revoked): void
    {
        $this->agent->respond('site.deploy', $answer);
        try {
            $this->deploy();
            $this->fail('No error.');
        } catch (AgentException|NoAnswer) {
        }

        $this->assertCount(1, $this->tokens);
        $this->assertSame($revoked ? $this->tokens : [], $this->revoked());
        $this->assertNoTokenStored();
    }

    /** Whatever else goes wrong before the agent has the token, it is given back. */
    #[TestWith(['update "site_repositories"'])]
    #[TestWith(['select * from "agent_jobs"'])]
    public function testATokenIsRevokedWhenTheDatabaseFailsBeforeItIsSent(string $query): void
    {
        $given = false;
        $this->tokens([self::down(), function () use (&$given) {
            $given = true;

            return Http::response(['token' => 'ghs_given', 'repositories' => [['id' => self::REPOSITORY_ID, 'full_name' => 'acme/shop']]], 201);
        }]);
        $job = $this->deploy()->agentJob;
        DB::connection()->beforeExecuting(function (string $sql) use (&$given, $query): void {
            if ($given && str_starts_with($sql, $query)) {
                $given = false;

                throw new RuntimeException('database is locked');
            }
        });

        try {
            $this->retry($job);
            $this->fail('No error.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is locked', $e->getMessage());
        }
        $this->assertSame(['ghs_given'], $this->revoked());
        $this->assertSame([], $this->submitted('site.deploy'));
    }

    /** With a real queue table: what waits in it has no token, and every try gets its own. */
    public function testEachRetryAfterBusyUsesANewToken(): void
    {
        $this->useDatabaseQueue();
        $this->agent->respond('site.deploy', new AgentBusy('busy'), new AgentBusy('busy'), new AgentConflict('Not today.'));

        $job = $this->deploy()->agentJob;
        $this->assertNoTokenStored();
        $this->work();
        $this->assertNoTokenStored();
        $this->assertNull($job->refresh()->waitingForGithub());
        $this->work();

        $this->assertSame([AgentJob::FAILED, 'Not today.'], [$job->refresh()->status, $job->error_message]);
        $this->assertCount(3, array_unique($this->tokens));
        $this->assertSame($this->tokens, array_column(array_column($this->submitted('site.deploy'), 'access'), 'token'));
        $this->assertSame($this->tokens, $this->revoked());
    }

    /** A push, the deploy URL and Deploy now all wait here; none of them stays without an answer. */
    public function testADeployWaitsWhileGithubDoesNotAnswer(): void
    {
        $this->tokens([self::down(), self::down()]);

        $deployment = $this->deploy();
        $job = $deployment->agentJob;
        $this->assertSame([AgentJob::WAITING, AgentJob::WAITING], [$deployment->status, $job->status]);
        $this->assertSame(__('zimam.github.access.waiting'), $job->waitingForGithub());
        $this->assertNull($deployment->error_message);
        $this->assertSame([], $this->submitted('site.deploy'));
        Queue::assertPushed(SubmitAgentJob::class, fn (SubmitAgentJob $queued): bool => $queued->delay === 5);
        $this->get(AgentJobResource::getUrl('view', ['record' => $job]))->assertOk()->assertSee(__('zimam.github.access.waiting'));

        $this->retry($job)->assertReleased(10);
        $this->assertSame(__('zimam.github.access.waiting'), $job->refresh()->waitingForGithub());

        $this->retry($job, 2)->assertNotReleased();
        $this->assertSame([AgentJob::QUEUED, null, null], [$job->refresh()->status, $job->error_code, $job->error_message]);
        $this->assertSame($this->tokens[0], $this->submitted('site.deploy')[0]['access']['token']);
        $this->trackToTheEnd($job);
        $this->assertSame([AgentJob::SUCCEEDED, null], [$deployment->refresh()->status, $deployment->error_message]);
    }

    public function testARateLimitIsWaitedOutUntilTheTimeGithubNamed(): void
    {
        $limited = fn (int $seconds) => fn () => Http::response(['message' => 'slow down'], 429, ['retry-after' => (string) $seconds]);
        $this->tokens([$limited(600), $limited(3), $limited(7200)]);

        $job = $this->deploy()->agentJob;

        $this->assertSame(__('zimam.github.access.wait', ['time' => now()->addMinutes(10)->format('H:i')]), $job->waitingForGithub());
        Queue::assertPushed(SubmitAgentJob::class, fn (SubmitAgentJob $queued): bool => $queued->delay === 601);
        // Never sooner than the backoff, and never past the end of the tries, so the job always gets an end.
        $this->retry($job, 3)->assertReleased(40);
        $this->retry($job, 4)->assertReleased(35 * 60 + 1);
    }

    /** With $sent, one try reached the agent and got no answer: then nobody can say that nothing was deployed. */
    #[TestWith([false, 'unanswered'])]
    #[TestWith([true, 'unanswered_sent'])]
    public function testAfter35MinutesADeployEndsAndSaysThatGithubDidNotAnswer(bool $sent, string $says): void
    {
        $this->useDatabaseQueue();
        $this->tokens([self::down(), $sent ? null : self::down(), ...array_fill(0, 100, self::down())]);
        $this->agent->respond('site.deploy', new AgentUnavailable('The agent stopped answering'));
        $start = now()->toImmutable();

        $deployment = $this->deploy();
        for ($i = 0; $i < 100 && DB::table('jobs')->exists(); $i++) {
            $this->work();
        }

        $this->assertSame([AgentJob::FAILED, AgentJob::GITHUB], [$deployment->agentJob->refresh()->status, $deployment->agentJob->error_code]);
        $this->assertSame(__("zimam.github.access.{$says}", ['minutes' => 35]), $deployment->refresh()->error_message);
        $this->assertEqualsWithDelta(35 * 60, $start->diffInSeconds(now()), 61);
        $this->assertCount($sent ? 1 : 0, $this->submitted('site.deploy'));
    }

    /** @return array<string, array{int, array<string, mixed>, ?string, string, bool}> */
    public static function refusals(): array
    {
        return [
            // status, body, suspended_at of the installation, the sentence, whether the repository is lost
            'uninstalled' => [404, [], null, 'lost', false],
            'a repository that is gone' => [422, [], null, 'gone', true],
            'suspended' => [403, [], '2026-12-01T00:00:00Z', 'suspended', false],
            'a refused key' => [401, [], null, 'refused', false],
            'another refusal' => [403, [], null, 'unexpected', false],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('refusals')]
    public function testARefusalFailsAtOnceWithItsOwnReason(int $status, array $body, ?string $suspended, string $sentence, bool $lost): void
    {
        $refuse = fn () => Http::response($body, $status);
        $this->tokens([$refuse, self::down(), $refuse], more: [
            'GET /app/installations/3003' => Http::response(self::installation(['suspended_at' => $suspended])),
        ]);
        $reason = __("zimam.github.access.{$sentence}", ['account' => 'acme', 'repository' => 'acme/shop']);

        try {
            $this->deploy();
            $this->fail('No refusal.');
        } catch (AgentConflict $e) {
            $this->assertSame($reason, $e->getMessage());
        }
        $this->assertSame(0, AgentJob::count());
        $this->assertSame($lost, $this->site->repository->refresh()->access_lost_at !== null);

        // The same while it waits: the deploy ends instead of trying on.
        $job = $this->deploy()->agentJob;
        $this->retry($job)->assertNotReleased();
        $this->assertSame([AgentJob::FAILED, $reason], [$job->refresh()->status, $job->error_message]);
        $this->assertSame([], $this->submitted('site.deploy'));
    }

    public function testWithoutItsConnectionADeployNamesTheAccount(): void
    {
        GithubConnection::query()->delete();

        $this->expectExceptionObject(new AgentConflict(__('zimam.github.access.disconnected', ['account' => 'acme'])));
        $this->deploy();
    }

    /** The next token that GitHub gives clears the mark, and brings the name the repository has now. */
    public function testASuccessClearsTheLostMarkAndFollowsARename(): void
    {
        $this->site->repository->update(['access_lost_at' => now()->subHour()]);
        $this->tokens(name: 'acme/shop-renamed');
        // Even when this deploy fails later: GitHub said the name, not the deploy.
        $this->agent->scriptJob('site.deploy', ['failed'], errorCode: 'internal', message: 'The build failed.');

        $deployment = $this->deploy();
        $this->trackToTheEnd($deployment->agentJob);

        $repository = $this->site->repository()->first();
        $this->assertSame(['acme/shop-renamed', null], [$repository->repository, $repository->access_lost_at]);
        $this->assertSame('acme/shop-renamed', $this->submitted('site.deploy')[0]['access']['repository']);
        $this->assertSame(AgentJob::FAILED, $deployment->refresh()->status);
    }

    /** A token for another repository, whoever is wrong, goes nowhere. */
    public function testATokenForAnotherRepositoryIsRefusedAndRevoked(): void
    {
        $this->github([
            'POST /app/installations/3003/access_tokens' => Http::response(['token' => 'ghs_other', 'repositories' => [['id' => 9, 'full_name' => 'acme/other']]], 201),
            'DELETE /installation/token' => Http::response('', 204),
        ]);

        try {
            $this->deploy();
            $this->fail('No refusal.');
        } catch (AgentConflict) {
            $this->assertSame(['ghs_other'], $this->revoked());
            $this->assertSame([], $this->submitted('site.deploy'));
        }
    }

    #[TestWith(['1.1.3', false])]
    #[TestWith(['1.2.0', true])]
    #[TestWith(['1.2.0-rc.1', true])]
    #[TestWith(['1.10.0', true])]
    #[TestWith(['0.0.0-e2e', true])]
    #[TestWith(['0.0.0', false])]
    public function testAnOlderAgentIsNeverSentATokenAndGithubIsNotAsked(string $version, bool $works): void
    {
        $this->agent->respond('agent.version', ['version' => $version, 'protocols' => [1], 'build' => 'release']);
        try {
            $this->deploy();
            $this->assertTrue($works);
        } catch (AgentConflict $e) {
            $this->assertFalse($works);
            $this->assertSame(__('zimam.github.access.old_agent'), $e->getMessage());
        }
        $this->assertCount($works ? 1 : 0, $this->tokens);
    }

    public function testADeployKeySiteAsksNeitherGithubNorTheAgentsVersion(): void
    {
        $this->github([]);
        $other = $this->site(name: 'blog');
        $this->connected($other);
        $this->agent->respond('agent.version', new AgentUnavailable('must not be asked'));

        app(StartDeployment::class)->run($other->refresh(), Deployment::MANUAL);

        $this->assertArrayNotHasKey('access', $this->submitted('site.deploy')[0]);
        Http::assertNothingSent();
    }

    /** A deploy that waits for GitHub is replaced by a newer one and cancelled like one that waits for the server. */
    public function testWaitingForGithubCanBeSupersededAndCancelled(): void
    {
        $this->tokens([self::down(), null, self::down()]);
        $commit = str_repeat('a', 40);

        // A push waits; Deploy now goes through and takes its place.
        $push = $this->deploy(Deployment::WEBHOOK, $commit);
        $this->retry($push->agentJob)->assertReleased(10);
        $newer = $this->deploy();
        $this->assertSame(AgentJob::SUPERSEDED, $push->agentJob->refresh()->error_code);
        $this->assertSame(__('zimam.deployments.deploy.superseded'), $push->refresh()->error_message);
        $this->retry($push->agentJob)->assertNotReleased();
        $this->trackToTheEnd($newer->agentJob);

        $waiting = $this->deploy();
        $this->assertTrue(app(JobOutcomes::class)->cancelWaiting($waiting->agentJob, 'cancelled', 'By me.'));
        $this->retry($waiting->agentJob)->assertNotReleased();
        $this->assertSame([AgentJob::CANCELLED, 'By me.'], [$waiting->refresh()->status, $waiting->error_message]);
        $this->assertCount(1, $this->submitted('site.deploy'));
    }

    /** Cancelled while GitHub is being asked: the token is given back, and nothing is sent. */
    public function testADeployCancelledWhileGithubAnswersIsNotSent(): void
    {
        $this->tokens([self::down(), function () use (&$job) {
            app(JobOutcomes::class)->cancelWaiting($job, 'cancelled', 'By me.');

            return Http::response(['token' => 'ghs_late', 'repositories' => [['id' => self::REPOSITORY_ID, 'full_name' => 'acme/shop']]], 201);
        }]);
        $job = $this->deploy()->agentJob;

        $this->retry($job)->assertNotReleased();

        $this->assertSame(['ghs_late'], $this->revoked());
        $this->assertSame([], $this->submitted('site.deploy'));
        $this->assertSame(AgentJob::CANCELLED, $job->refresh()->status);
    }

    /** The exact bytes that v1.1.3 put in the queue, for a deploy that was waiting when the panel was upgraded. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testADeployQueuedByAnOlderPanelStillRuns(bool $github): void
    {
        $this->useDatabaseQueue();
        $site = $github ? $this->site : $this->site(name: 'blog');
        if (! $github) {
            $this->connected($site);
        }
        $job = new AgentJob(['command' => 'site.deploy', 'status' => AgentJob::WAITING, 'params' => []]);
        $job->related()->associate($site)->save();
        $command = 'O:23:"App\Jobs\SubmitAgentJob":2:{s:8:"agentJob";O:45:"Illuminate\Contracts\Database\ModelIdentifier":5:{s:5:"class";s:19:"App\Models\AgentJob";s:2:"id";i:'.$job->id.';s:9:"relations";a:0:{}s:10:"connection";N;s:15:"collectionClass";N;}s:7:"command";O:29:"App\Agent\Commands\SiteDeploy":6:{s:4:"site";s:4:"'.$site->name.'";s:7:"trigger";s:7:"webhook";s:8:"composer";b:1;s:12:"keepReleases";i:5;s:6:"script";s:28:"php artisan migrate --force'."\n".'";s:6:"commit";s:40:"c0ffee0000000000000000000000000000000001";}}';
        Queue::connection('database')->pushRaw(json_encode([
            'uuid' => (string) str()->uuid(), 'displayName' => SubmitAgentJob::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'maxTries' => null, 'maxExceptions' => 3, 'failOnTimeout' => false, 'backoff' => null, 'timeout' => null, 'retryUntil' => now()->addMinutes(35)->getTimestamp(),
            'data' => ['commandName' => SubmitAgentJob::class, 'command' => Crypt::encrypt($command)],
        ]));

        $this->work();

        $this->assertSame(AgentJob::QUEUED, $job->refresh()->status, (string) $job->error_message);
        $sent = $this->submitted('site.deploy')[0];
        $this->assertSame([$site->name, 'c0ffee0000000000000000000000000000000001', "php artisan migrate --force\n"], [$sent['name'], $sent['commit'], $sent['script']]);
        $this->assertSame($github ? $this->tokens[0] : null, $sent['access']['token'] ?? null);
    }

    private function useDatabaseQueue(): void
    {
        // Undoes Queue::fake().
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        config(['queue.default' => 'database']);
    }

    /** Moves the clock to the next queued job, and runs it with a real worker. */
    private function work(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(max(now()->getTimestamp(), (int) DB::table('jobs')->min('available_at'))));
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    }
}
