<?php

namespace Tests\Feature\Ai;

use App\Actions\Notify;
use App\Actions\SubmitAgentCommand;
use App\Agent\AgentClient;
use App\Agent\AuditingAgentClient;
use App\Agent\Commands\BackupDestination as SaveDestination;
use App\Agent\Commands\CertIssue;
use App\Agent\FakeJobLogReader;
use App\Agent\JobLogReader;
use App\Filament\Pages\AiAccess;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\Logs;
use App\Filament\Pages\Notifications;
use App\Mcp\Approvals;
use App\Mcp\LogText;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\GithubConnection;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Notifications\PanelEvent;
use App\Settings\PanelSettings;
use App\Support\SmtpHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use SensitiveParameter;
use Symfony\Component\Process\Process;
use Tests\Support\Ai\ApprovalCases;
use Tests\Support\GithubFixtures;

/**
 * No secret gets out through AI access (D9). Every secret on the server of
 * ApprovalCases starts with MARK, so one look finds any of them: in an answer,
 * a page, a table or the panel's log. Logs, job errors, deploy scripts and
 * commands can hold what a program or the owner wrote; only setup-link and
 * deploy tokens are taken out of those, so only those are planted there.
 */
final class SecretsTest extends AiTestCase
{
    use ApprovalCases { setUp as setUpServer; }
    use GithubFixtures;

    private const MARK = 'zimam-secret-';

    /** A password hash has to be bcrypt's, which has no room for MARK's dashes. */
    private const HASH = '$2y$12$zimamSecretHash.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SETUP_TOKEN = self::MARK.'1-bBbBbBbBbBbBbBbBbBbBbBbBbBbBbB';

    private const DEPLOY_TOKEN = self::MARK.'2-cCcCcCcCcCcCcCcCcCcCcCcCcCcCcC';

    private const TELEGRAM_TOKEN = '123456:'.self::MARK.'3-dDdDdDdDdDdDdDdDdDdDdD';

    private const SLACK_URL = 'https://hooks.slack.com/services/T0/B0/'.self::MARK.'4';

    /** What a mail server's refused sign-in makes Symfony say. */
    private const REFUSED = 'Failed to authenticate on SMTP server with username "%s" using the following authenticators: "LOGIN".';

    private ?Process $mail = null;

    /** @var array<string, mixed> the connected GitHub account as it was planted */
    private array $github = [];

    /** @var list<string> every body /mcp answered with, and every page the owner was shown */
    private array $seen = [];

    /** @var list<string> every row jobs got: the worker removes a row once it has run */
    private array $queued = [];

    /** @var list<string> the access and refresh tokens there were */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->setUpServer();
        // The real queue, so that its table holds what a job takes along; the fake holds it in memory.
        config(['queue.default' => 'database']);
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        Event::listen(fn (JobQueued $event) => $this->queued[] = $event->payload);
        // The panel's log in this test's own folder, which is also the one read_log reads.
        config(['logging.default' => 'single', 'logging.channels.single.path' => storage_path('logs/laravel.log')]);
        Log::forgetChannel('single');
        // Their tables too, so that there is something to look through.
        config(['cache.default' => 'database', 'session.driver' => 'database']);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');
        Log::info('SecretsTest starts.');
        // As on a server: each command leaves its row in agent_actions.
        $this->app->instance(AgentClient::class, new AuditingAgentClient($this->agent));
        $this->app->instance(JobLogReader::class, new FakeJobLogReader($this->agent));
        $this->plant();
    }

    protected function tearDown(): void
    {
        $this->mail?->stop();
        // Windows can't delete a folder with the log still open in it.
        Log::channel('single')->getLogger()->close();
        parent::tearDown();
    }

    /** Puts a secret everywhere the panel or the server keeps one. */
    private function plant(): void
    {
        $this->githubConnection(['webhook_secret' => self::MARK.'15']);
        $this->github = GithubConnection::sole()->getAttributes();
        foreach (['shop', 'blog'] as $site) {
            $this->agent->env($site, 'APP_KEY='.self::MARK."5\nDB_PASSWORD=".self::MARK."6\n");
        }
        $shop = Site::where('name', 'shop')->sole();
        $shop->repository->update(['webhook_secret' => self::MARK.'7']);
        $shop->repository->forceFill(['deploy_token_hash' => hash('sha256', self::DEPLOY_TOKEN)])->save();
        // As a script that deploys another site would have it.
        Site::where('name', 'blog')->sole()->repository->update(['deploy_script' => 'curl -X POST https://panel.test/hooks/deploy/shop/'.self::DEPLOY_TOKEN."\n"]);
        $shop->basicAuthUsers()->create(['username' => 'zed', 'password_hash' => self::HASH]);
        app(PanelSettings::class)->setSmtp(['host' => 'smtp.example.com', 'port' => 587, 'security' => 'starttls', 'username' => self::MARK.'14', 'password' => self::MARK.'9', 'from' => 'zimam@example.com']);

        $this->channels();
        NotificationChannel::where('name', 'ops-mail')->sole()->update(['last_error' => sprintf(self::REFUSED, self::MARK.'14').' 535 No such user '.self::MARK.'14']);
        NotificationChannel::where('name', 'ops-chat')->sole()->update(['settings' => ['webhook_url' => self::SLACK_URL], 'last_error' => 'cURL error 6 for '.self::SLACK_URL]);
        NotificationChannel::create([
            'type' => NotificationChannel::TELEGRAM, 'name' => 'ops-phone', 'events' => [], 'enabled' => true,
            'settings' => ['bot_token' => self::TELEGRAM_TOKEN, 'chat_id' => '42'],
            'last_error' => 'cURL error 6 for https://api.telegram.org/bot'.self::TELEGRAM_TOKEN.'/sendMessage',
        ]);

        // S3 keys and the backup password, sent as the Backups page sends them.
        $vault = BackupDestination::create(['key' => 'vault', 'type' => 's3', 'settings' => [], 'status' => BackupDestination::SAVING]);
        $secret = fn (int $n): string => str_pad(self::MARK.$n.'-', 43, 'e');
        $job = app(SubmitAgentCommand::class)->run(new SaveDestination('vault', 's3', [
            'endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'zimam-backups', 'prefix' => 'one',
            'access_key_id' => self::MARK.'10', 'secret_access_key' => self::MARK.'11',
        ], $secret(12), $secret(13)), $vault, waitWhenBusy: false);
        $this->trackToTheEnd($job);
    }

    public function testNoReadOrWriteToolTellsASecret(): void
    {
        $connection = $this->signIn();
        Http::fake([
            'api.github.com/app/installations/*' => Http::response(['token' => self::MARK.'16'], 201),
            'api.github.com/installation/token' => Http::response('', 204),
            'api.github.com/installation/repositories*' => Http::response(['repositories' => [['id' => 1, 'full_name' => 'acme/shop', 'private' => true, 'default_branch' => 'main']]]),
        ]);

        $this->failedJob();
        $this->readEverything($connection);
        $this->writeEverything($connection);
        // Again, over everything the writes left behind.
        $this->readEverything($connection);
        $this->look(Livewire::test(AiAccess::class)->html());

        $this->assertNoSecrets();
    }

    /** @return iterable<string, array{string}> */
    public static function asking(): iterable
    {
        foreach (ToolCatalog::TOOLS as $name => [, $kind]) {
            if ($kind === ToolKind::Approval || $kind === ToolKind::SetupApproval) {
                yield $name => [$name];
            }
        }
    }

    #[DataProvider('asking')]
    public function testNoApprovedRequestTellsASecret(string $tool): void
    {
        $this->assertArrayHasKey($tool, self::cases(), 'Add its case to ApprovalCases::cases().');
        if (($at = self::cases()[$tool]['at'] ?? null) !== null) {
            $this->travelTo($at);
        }
        $case = $this->fixture($tool);
        $request = $this->ask($tool, $case['input']);
        // What the owner types is a secret too.
        $typed = [];
        foreach (array_keys($case['typed'] ?? []) as $i => $name) {
            $typed[$name] = self::MARK.'typed-'.$i;
        }
        $page = fn (): string => Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->html();
        $this->look($page());

        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown'], $typed);

        $this->assertSame(AiRequest::APPROVED, $request->status, (string) $request->error);
        if ($request->agentJob !== null) {
            $this->assertSame(AgentJob::SUCCEEDED, $this->trackToTheEnd($request->agentJob)->status, (string) $request->agentJob->error_message);
            $this->succeed($this->callTool('get_job', ['job' => $request->agent_job_id]));
        }
        $this->succeed($this->callTool('get_request', ['request' => $request->public_id]));
        $this->look($page());
        $this->look(Livewire::test(AiAccess::class)->html());
        if ($typed !== []) {
            // It did arrive where it was meant to.
            $this->assertStringContainsString(self::MARK.'typed-0', $this->agent->envOf('shop'));
        }

        $this->assertNoSecrets();
    }

    /** The one request that takes the stored password hashes along to the agent. */
    public function testAProtectedSitesHashGoesToTheAgentOnly(): void
    {
        Site::where('name', 'shop')->sole()->securitySettings->update(['password_protection' => true]);
        $request = $this->ask('set_site_security', ['site' => 'shop', 'headers_preset' => false]);
        $this->look(Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->html());

        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $this->assertSame(AiRequest::APPROVED, $request->status, (string) $request->error);
        $this->assertSame(self::HASH, $this->submitted('site.security')[0]['password_protection']['users'][0]['password_hash']);
        $this->assertSame(AgentJob::SUCCEEDED, $this->trackToTheEnd($request->agentJob)->status);
        $this->succeed($this->callTool('get_job', ['job' => $request->agent_job_id]));
        $this->succeed($this->callTool('get_site_security', ['site' => 'shop']));
        $this->look(Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->html());

        $this->assertNoSecrets();
    }

    /**
     * A mail server that refuses the sign-in names the user: from the queue,
     * whose worker logs the error, and from a test message.
     */
    public function testARefusedMailSignInTellsNoUsername(): void
    {
        $this->mail = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Support/smtp-server.php', 'refuse-auth'], timeout: 40);
        $this->mail->start();
        $this->mail->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));
        // The settings refuse a sign-in without TLS, and this server has none.
        $this->app->instance(SmtpHost::class, new class extends SmtpHost
        {
            public function noTlsRefusal(string $host, string $username, #[SensitiveParameter] string $password): ?string
            {
                return null;
            }
        });
        app(PanelSettings::class)->setSmtp(['host' => '127.0.0.1', 'port' => (int) $this->mail->getOutput(), 'security' => 'none'] + app(PanelSettings::class)->smtp());
        $channel = NotificationChannel::where('name', 'ops-mail')->sole();
        // Only what this test makes fail: the planted errors show on the owner's own page.
        NotificationChannel::query()->update(['last_error' => null]);

        app(Notify::class)->send(new PanelEvent('deploy', 'A title', 'A body'));
        // Three tries, a minute and five apart.
        for ($i = 0; $i < 3; $i++) {
            $this->work();
            $this->travel(301)->seconds();
        }

        // The owner still reads why.
        $this->assertStringContainsString('535', (string) $channel->refresh()->last_error);
        $this->assertStringContainsString('username "[redacted]"', $channel->last_error);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('Failed to authenticate on SMTP server', file_get_contents(storage_path('logs/laravel.log')));

        $request = $this->ask('test_channel', ['channel' => $channel->id]);
        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);
        $this->assertSame(AiRequest::FAILED, $request->status);
        $this->assertStringContainsString('535', (string) $channel->refresh()->last_error);
        $this->succeed($this->callTool('get_request', ['request' => $request->public_id]));
        $this->succeed($this->callTool('list_notification_channels'));
        $lines = $this->succeed($this->callTool('read_log', ['source' => 'panel.laravel']))->json('result.structuredContent.lines');
        $this->assertStringContainsString('Failed to authenticate on SMTP server', implode("\n", $lines));
        $this->look(Livewire::test(Notifications::class)->html());

        $this->assertNoSecrets();
        // A log written before this release holds the sentence as it was.
        $this->assertStringNotContainsString(self::MARK, LogText::mask('production.ERROR: '.sprintf(self::REFUSED, self::MARK.'14')));
    }

    /** A provider's error names the address it was sent to, and the address holds the token. */
    public function testAFailedTestMessageTellsNoToken(): void
    {
        Http::fake(fn (Request $sent) => throw new ConnectionException('cURL error 6 for '.$sent->url()));

        foreach (['ops-chat', 'ops-phone'] as $name) {
            $request = $this->ask('test_channel', ['channel' => NotificationChannel::where('name', $name)->value('id')]);
            $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

            $this->assertSame(AiRequest::FAILED, $request->status, $name);
            $this->succeed($this->callTool('get_request', ['request' => $request->public_id]));
            $this->look(Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->html());
        }
        $this->succeed($this->callTool('list_notification_channels'));

        $this->assertNoSecrets();
    }

    /** A value the AI sends where only a name belongs isn't repeated, stored or logged. */
    public function testAValueSentToSetEnvValuesGoesNowhere(): void
    {
        $value = self::MARK.'sent';

        foreach ([['keys' => ["API_KEY={$value}"]], ['keys' => ['API_KEY'], 'values' => ['API_KEY' => $value]], ['keys' => ['API_KEY'], "API_KEY={$value}" => '1']] as $arguments) {
            $this->toolError($this->callTool('set_env_values', ['site' => 'shop'] + $arguments));
        }

        $this->assertSame(0, AiRequest::count());
        $this->assertNoSecrets();
    }

    private function readEverything(AiConnection $connection): void
    {
        $tools = array_keys(array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => $tool[1] === ToolKind::Read));
        $required = array_map(
            fn (array $tool): array => $tool['inputSchema']['required'] ?? [],
            array_column($this->succeed($this->rpc('tools/list', [], $this->token($connection)))->json('result.tools'), null, 'name'),
        );
        foreach ($tools as $tool) {
            $takes = array_keys(app(ToolCatalog::className($tool))->schema(new JsonSchemaTypeFactory));
            if ($tool === 'read_log') {
                $this->readEveryLog($connection);
            } elseif ($tool === 'get_job') {
                foreach (AgentJob::pluck('id') as $id) {
                    $this->callLater($tool, ['job' => $id], $connection);
                }
            } elseif (in_array('site', $takes, true)) {
                foreach (['shop', 'blog'] as $site) {
                    $this->callLater($tool, ['site' => $site], $connection);
                }
                // Without its site a tool answers for all of them.
                if (! in_array('site', $required[$tool], true)) {
                    $this->callLater($tool, [], $connection);
                }
            } else {
                // A tool with another required input fails here until it gets one.
                $this->callLater($tool, [], $connection);
            }
        }
        $this->toolError($this->callTool('get_request', ['request' => 'none'], $connection));

        $this->assertSame(['acme/shop'], $this->callLater('list_github_repositories', [], $connection)->json('result.structuredContent.repositories.*.name'));
        // The secrets were there to be told: the answers say what they left out.
        $this->assertStringContainsString('[redacted]', (string) $this->callLater('get_repository', ['site' => 'blog'], $connection)->json('result.structuredContent.deploy_script'));
        $this->assertSame(['APP_KEY', 'DB_PASSWORD'], array_slice($this->callLater('list_env_keys', ['site' => 'blog'], $connection)->json('result.structuredContent.keys'), 0, 2));
    }

    /** Every source, whole and searched for the first half of each token. */
    private function readEveryLog(AiConnection $connection): void
    {
        $sources = array_map(fn (string $id): array => ['source' => $id], array_keys(Logs::serverSources()));
        foreach (Site::whereIn('name', ['shop', 'blog'])->get() as $site) {
            array_push($sources, ...array_map(fn (string $id): array => ['source' => $id, 'site' => $site->name], $site->logSources()));
            $this->callLater('list_logs', ['site' => $site->name], $connection);
        }
        $this->assertContains('file.nginx-error', array_column($sources, 'source'));
        // Every log the agent reads holds both tokens; the fake searches and pages them as the agent does.
        foreach ($sources as $source) {
            $this->agent->setLog($source['source'], $this->tokenLines(), $source['site'] ?? null);
        }

        foreach ($sources as $source) {
            $lines = $this->callLater('read_log', $source, $connection)->json('result.structuredContent.lines');
            // The panel's own log has no planted line: nothing may put a token there.
            if ($source['source'] !== 'panel.laravel') {
                $this->assertStringContainsString('/setup/[redacted]', implode("\n", $lines), $source['source']);
                $this->assertStringContainsString('/hooks/deploy/shop/[redacted]', implode("\n", $lines), $source['source']);
            }
            // Half a token is told neither by a line nor by anything else in the answer: it reads as a miss does.
            $search = fn (string $for): array => $this->callLater('read_log', $source + ['search' => $for], $connection)->json('result.structuredContent');
            $miss = $search('no line holds this');
            foreach ([self::SETUP_TOKEN, self::DEPLOY_TOKEN] as $token) {
                $this->assertSame($miss, $search(substr($token, 0, intdiv(strlen($token), 2))), $source['source']);
            }
        }
    }

    private function writeEverything(AiConnection $connection): void
    {
        $broken = $this->site(Site::PHP, 'broken');
        $broken->update(['status' => Site::FAILED]);
        // In the order they are called: cancel_job ends the checks' job.
        $calls = [
            'run_security_checks' => fn (): array => [],
            'cancel_job' => fn (): array => ['job' => AgentJob::whereNotIn('status', AgentJob::FINISHED)->value('id')],
            'create_site' => fn (): array => ['name' => 'fresh', 'domain' => 'fresh.example.com', 'type' => Site::PHP],
            'retry_site_setup' => fn (): array => ['site' => 'broken'],
            'switch_php' => fn (): array => ['site' => 'shop', 'version' => '8.3'],
            'add_domain' => fn (): array => ['site' => 'shop', 'domain' => 'new.shop.example.com'],
            'issue_certificate' => fn (): array => ['site' => 'blog'],
            'deploy' => fn (): array => ['site' => 'shop'],
            'set_deploy_settings' => fn (): array => ['site' => 'blog', 'keep_releases' => 3],
            'create_database' => fn (): array => ['site' => 'shop', 'suffix' => 'extra'],
            'restart_workers' => fn (): array => ['site' => 'shop'],
            'set_scheduler' => fn (): array => ['site' => 'shop', 'enabled' => true],
            'run_backup' => fn (): array => ['plan' => 'hourly-plan'],
            'create_backup_plan' => fn (): array => ['name' => 'fresh', 'destination' => 'vault', 'sites' => ['shop'], 'frequency' => 'daily', 'time' => '04:00', 'keep_last' => 3],
        ];
        $this->assertEqualsCanonicalizing(
            array_keys(array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => $tool[1] === ToolKind::Write)),
            array_keys($calls),
            'Each tool that changes something needs arguments it takes here.',
        );

        foreach ($calls as $tool => $arguments) {
            $this->callLater($tool, $arguments(), $connection);
            if ($tool !== 'run_security_checks') {
                $this->runTheQueue();
            }
        }
    }

    /** Every job that is due. Its memory limit is for a worker's process, not for one full of tests. */
    private function work(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048]);
    }

    /** As the panel's worker does, until no job is left: a waiting one is sent once the server has room. */
    private function runTheQueue(): void
    {
        for ($i = 0; $i < 30 && AgentJob::whereNotIn('status', AgentJob::FINISHED)->exists(); $i++) {
            $this->travel(61)->seconds();
            $this->work();
        }
        // Each job succeeded, but the one planted to fail and the one cancel_job cancelled.
        $this->assertEqualsCanonicalizing(
            ['cert.issue failed', 'security.check cancelled'],
            AgentJob::where('status', '!=', AgentJob::SUCCEEDED)->get()->map(fn (AgentJob $job): string => "{$job->command} {$job->status}")->all(),
        );
    }

    /** A job that failed with tokens in its error and its log, for get_job, list_jobs and get_health. */
    private function failedJob(): void
    {
        $lines = $this->tokenLines();
        $this->agent->scriptJob('cert.issue', ['failed'], log: $lines, errorCode: 'failed', message: implode("\n", $lines));
        $job = app(SubmitAgentCommand::class)->run(new CertIssue('shop'), Site::where('name', 'shop')->sole());
        $this->trackToTheEnd($job);
        $this->assertSame(AgentJob::FAILED, $job->status);
        $this->assertStringContainsString(self::SETUP_TOKEN, (string) $job->error_message);
        // The script was for this one job: the next certificate is issued.
        $this->agent->scriptJob('cert.issue', ['running', 'succeeded']);

        $answer = $this->succeed($this->callTool('get_job', ['job' => $job->id]));
        $this->assertStringContainsString('/setup/[redacted]', (string) $answer->json('result.structuredContent.error'));
        $this->assertStringContainsString('/setup/[redacted]', implode("\n", $answer->json('result.structuredContent.log.lines')));
    }

    /** @return list<string> */
    private function tokenLines(): array
    {
        return [
            '"GET https://panel.test/setup/'.self::SETUP_TOKEN.' HTTP/2.0"',
            'upstream timed out, request: "POST /hooks/deploy/shop/'.self::DEPLOY_TOKEN.' HTTP/1.1"',
        ];
    }

    /**
     * Connects a tool as an AI app does, so that there is a refresh token too.
     * Its answers hold the tokens, so they aren't among what is looked at.
     */
    private function signIn(): AiConnection
    {
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $address = 'https://claude.ai/api/mcp/auth_callback';
        $verifier = Str::random(64);
        $client = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$address]])->assertCreated()->json('client_id');
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $client, 'redirect_uri' => $address, 'scope' => 'mcp:use', 'state' => 's',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]))->assertOk();
        $back = $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'password' => self::PASSWORD, 'permissions' => array_map(fn (string $access): array => [$access => '1'], $this->everything()->permissions)]);
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $answer);
        $grant = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => $address,
            'code' => $answer['code'], 'code_verifier' => $verifier,
        ])->assertOk();
        $this->tokens = [$grant->json('access_token'), $grant->json('refresh_token')];
        $grant = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $grant->json('refresh_token')])->assertOk();
        array_push($this->tokens, $grant->json('access_token'), $grant->json('refresh_token'));

        $connection = AiConnection::latest('id')->firstOrFail();
        $this->assertSame($this->everything()->permissions, $connection->permissions);
        $this->succeed($this->rpc('tools/list', [], $grant->json('access_token')));

        return $connection;
    }

    /** Calls a tool a minute on, so that the limits don't answer instead of it. It has to do its work. */
    private function callLater(string $tool, array $arguments, AiConnection $as): TestResponse
    {
        $this->travel(61)->seconds();

        return $this->succeed($this->callTool($tool, $arguments, $as), $tool.' '.json_encode($arguments));
    }

    private function succeed(TestResponse $answer, string $what = ''): TestResponse
    {
        $answer->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), $what.': '.$answer->json('result.content.0.text'));

        return $answer;
    }

    private function look(string $text): void
    {
        $this->seen[] = $text;
    }

    protected function token(AiConnection $c, array $scopes = ['mcp:use'], string $expires = '+1 hour'): string
    {
        return $this->tokens[] = parent::token($c, $scopes, $expires);
    }

    protected function mcp(array|string $body, ?string $token, array $headers = []): TestResponse
    {
        $answer = parent::mcp($body, $token, $headers);
        $this->look((string) $answer->getContent());

        return $answer;
    }

    private function assertNoSecrets(): void
    {
        // And no tool connects, changes or disconnects a GitHub account.
        $this->assertSame($this->github, GithubConnection::sole()->getAttributes());
        $where = ['answers and pages' => implode("\n", $this->seen)];
        foreach (['ai_connections', 'ai_requests', 'agent_actions', 'jobs'] as $table) {
            $where[$table] = json_encode(DB::table($table)->get(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }
        $where['jobs'] .= implode("\n", $this->queued);
        foreach (['failed_jobs', 'cache', 'agent_jobs'] as $table) {
            $rows = DB::table($table)->get($table === 'agent_jobs' ? ['params', 'result'] : ['*']);
            $where[$table] = ($where[$table] ?? '').json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }
        $where['sessions'] = DB::table('sessions')->pluck('payload')->map(fn (string $payload): string => (string) base64_decode($payload))->implode("\n");
        $where["the panel's log"] = file_get_contents(storage_path('logs/laravel.log'));
        // There is something to look through.
        $this->assertStringContainsString('SecretsTest starts.', $where["the panel's log"]);
        $this->assertNotSame('[]', $where['agent_actions']);
        $this->assertNotSame([], $this->queued);

        // Also the passwords Zimam itself made for a service's user, and the owner's.
        $secrets = [self::MARK, 'zimamSecretHash', self::PASSWORD, ...$this->tokens];
        foreach ($this->agent->calls() as $call) {
            if (in_array($call['command'], ['db.user', 'cache.user'], true)) {
                $secrets[] = $call['params']['password'];
            }
        }
        foreach ($where as $place => $text) {
            foreach ($secrets as $secret) {
                $at = stripos($text, $secret);
                // Not assertStringNotContainsString: its message would print the whole text.
                $this->assertFalse($at, $at === false ? '' : "A secret is in {$place}: ...".substr($text, max(0, $at - 200), 260).'...');
            }
        }
    }
}
