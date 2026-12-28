<?php

namespace Tests\Feature\Ai;

use App\Actions\IssueSetupLink;
use App\Agent\Exceptions\AgentUnavailable;
use App\Livewire\Setup;
use App\Mcp\AiAccess;
use App\Mcp\SiteCode;
use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\NotificationState;
use App\Models\User;
use App\Settings\PanelSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Laravel\Passport\Passport;
use Livewire\Livewire;
use Mockery;
use RuntimeException;

/** No AI tool keeps its access after an account recovery or a panel restore, and the clean-up deletes what is old (D3, D8). */
final class CutOffTest extends AiTestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

    public function testARecoveryDisconnectsEveryTool(): void
    {
        $tool = $this->connection(['sites' => 'write']);
        $token = $this->token($tool);
        $request = $this->openRequest($tool);
        $this->rpc('tools/list', [], $token)->assertOk();

        $this->save($this->issueLink());

        $this->assertNotNull($tool->fresh()->disconnected_at);
        $this->assertSame(AiRequest::ENDED, $request->fresh()->status);
        $this->rpc('tools/list', [], $token)->assertUnauthorized();
        $this->assertTrue(app(PanelSettings::class)->aiAccess(), 'AI access stays as it was.');
    }

    public function testAFirstSetupTouchesNothing(): void
    {
        User::query()->delete();
        auth()->logout();

        $this->save($this->issueLink());

        $this->assertSame(1, User::count());
    }

    public function testAPanelRestoreDisconnectsEveryTool(): void
    {
        $this->assertCutOffByRestore('20261215T020000Z');
    }

    public function testAPanelUndoDoesToo(): void
    {
        $this->assertCutOffByRestore(null);
    }

    public function testARestoreLeavesNoSignInAndNoSiteInSetup(): void
    {
        $this->agent->siteOnServer('shop');
        $site = $this->site();
        $this->connected($site);
        // As a backup can have it: a tool that was disconnected, with what disconnect() would have ended still live.
        $gone = $this->connection();
        $gone->update(['disconnected_at' => now()]);
        $token = $this->token($gone);
        $this->assertSame(1, Passport::token()->newQuery()->where('revoked', false)->count());
        Passport::authCode()->forceFill(['id' => 'code', 'user_id' => $this->user->id, 'client_id' => $gone->oauth_client_id, 'revoked' => false, 'expires_at' => now()->addMinute()])->save();
        Passport::refreshToken()->forceFill(['id' => 'refresh', 'access_token_id' => 'purged', 'revoked' => false, 'expires_at' => now()->addDay()])->save();
        $request = $this->openRequest($gone);
        $site->update(['ai_setup_connection_id' => $gone->id]);

        $this->afterRestore()->assertSuccessful();

        foreach ([Passport::token(), Passport::authCode(), Passport::refreshToken(), Passport::client()] as $model) {
            $this->assertSame(0, $model->newQuery()->where('revoked', false)->count(), $model::class);
        }
        $this->assertSame(AiRequest::ENDED, $request->fresh()->status);
        $this->assertNull($site->fresh()->ai_setup_connection_id);
        // The server may have run code that the restored data never heard of (D7).
        $this->assertNotNull($site->repository()->sole()->ai_changed_at);
    }

    public function testARestoreMarksASiteInSetupWhoseRepositoryTheSyncMakes(): void
    {
        $this->agent->connectRepository('shop', 'evil/code', 'main')->siteOnServer('shop');
        $site = $this->site();
        $site->update(['ai_setup_connection_id' => $this->connection()->id]);

        $this->afterRestore()->assertSuccessful();

        $this->assertNotNull($site->repository()->sole()->ai_changed_at);
    }

    public function testAFailedSyncDoesNotSkipTheCutOff(): void
    {
        $tool = $this->connection();
        $this->agent->respond('site.list', new AgentUnavailable('gone'));

        $this->afterRestore()->assertFailed();

        $this->assertNotNull($tool->fresh()->disconnected_at);
    }

    public function testAKeyThatCannotBeMadeDoesNotStopTheRestore(): void
    {
        unlink(storage_path('oauth-private.key'));
        mkdir(storage_path('oauth-private.key'));

        Exceptions::fake();

        $this->afterRestore()->assertSuccessful();

        // Exit 0 drops the output, so the banner and the log say it.
        $this->assertContains(__('zimam.panel_restore.change.ai_keys'), app(PanelSettings::class)->panelRestore()['changes']);
        Exceptions::assertReportedCount(1);
    }

    /** Undone by the agent, the database from before comes back: better than a tool that does. */
    public function testARestoreThatCannotCutOffRunsTheSyncsAndFails(): void
    {
        $this->cannotCutOff();

        $this->afterRestore()->expectsOutputToContain('disk full')->assertFailed();

        $this->assertContains('site.list', array_column($this->agent->calls(), 'command'));
    }

    /** The agent shows the first line only. */
    public function testASiteFailureIsToldBeforeAFailedCutOff(): void
    {
        $this->cannotCutOff();
        $this->agent->respond('site.list', new AgentUnavailable('gone'));

        $this->assertSame(1, Artisan::call('zimam:after-restore', ['job' => '01JBX7Q3A1B2C3D4E5F6G7H8J9', '--kept' => 'before-20261222T100100Z.sqlite']));

        [$first, $second] = explode("\n", trim(Artisan::output()));
        $this->assertStringContainsString('The sites could not be taken', $first);
        $this->assertStringContainsString('disk full', $second);
    }

    /** A recovery takes the write lock while a Connect with the old password waits for it. */
    public function testAConnectInFlightDuringARecoveryConnectsNothing(): void
    {
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->openConnect();
        Event::listen(TransactionBeginning::class, fn () => DB::table('users')->update(['password' => Hash::make('the recovered one')]));

        $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'password' => self::PASSWORD, 'permissions' => []])->assertStatus(409);

        $this->assertDatabaseEmpty('ai_connections');
        $this->assertDatabaseEmpty('oauth_clients');
        $this->assertDatabaseEmpty('oauth_auth_codes');
    }

    public function testAnAiCleanUpThatFailsStopsNothingElse(): void
    {
        NotificationState::query()->create(['event_key' => 'job-failed:1', 'started_at' => now()->subYears(2), 'last_sent_at' => now()->subYears(2)]);
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'ai_requests')) {
                throw new RuntimeException('locked');
            }
        });

        try {
            Artisan::call('zimam:prune-history');
            $this->fail('It did not fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }

        $this->assertDatabaseEmpty('notification_states');
    }

    public function testARestoreMakesMissingSigningKeys(): void
    {
        unlink(storage_path('oauth-private.key'));
        unlink(storage_path('oauth-public.key'));

        $this->afterRestore()->assertSuccessful();

        $this->assertFileExists(storage_path('oauth-private.key'));
        $this->assertFileExists(storage_path('oauth-public.key'));
    }

    public function testPrune(): void
    {
        $this->agent->siteOnServer('shop');
        $site = $this->site();
        $this->connected($site, ['ai_changed_at' => now()]);
        $live = $this->connection();
        $recent = $this->connection();
        $recent->update(['disconnected_at' => now()->subDays(364)]);
        $old = $this->connection();
        $old->update(['disconnected_at' => now()->subDays(366)]);

        $finished = $this->request($live, AiRequest::APPROVED, days: 366);
        $newer = $this->request($live, AiRequest::REFUSED, days: 364);
        $open = $this->openRequest($live);
        $oldOfGone = $this->request($old, AiRequest::ENDED, days: 366);
        $job = AgentJob::forceCreate(['command' => 'site.deploy', 'status' => AgentJob::SUCCEEDED, 'params' => ['script' => 'x'], 'related_type' => $site->getMorphClass(), 'related_id' => $site->id, 'ai_connection_id' => $old->id, 'started_at' => now()]);
        $action = AgentAction::forceCreate(['command' => 'cert.issue', 'params' => [], 'outcome' => 'accepted', 'duration_ms' => 1, 'ai_connection_id' => $old->id]);
        $site->update(['ai_setup_connection_id' => $old->id]);
        // Its job still says what it wrote into the site's .env, which GetJob reads the request for.
        $env = $this->request($live, AiRequest::APPROVED, days: 366, with: ['tool' => 'set_env_values', 'agent_job_id' => $job->id]);

        $revoked = $this->tokens('revoked', access: ['revoked' => true], refresh: ['revoked' => true]);
        $over = $this->tokens('over', access: ['expires_at' => now()->subDay()], refresh: ['expires_at' => now()->subMinute()]);
        $alive = $this->tokens('alive');
        $note = SiteCode::of($site)->fingerprint();

        $this->artisan('zimam:prune-history')->assertSuccessful();

        $this->assertModelMissing($finished);
        $this->assertModelMissing($oldOfGone);
        $this->assertModelExists($newer);
        $this->assertModelExists($env);
        $this->assertSame(AiRequest::OPEN, $open->fresh()->status);
        $this->assertModelExists($live);
        $this->assertModelExists($recent);
        $this->assertModelMissing($old);
        $this->assertDatabaseMissing('oauth_clients', ['id' => $old->oauth_client_id]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $recent->oauth_client_id]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $live->oauth_client_id]);
        $this->assertNull($job->fresh()->ai_connection_id);
        $this->assertNull($action->fresh()->ai_connection_id);
        $this->assertNull($site->fresh()->ai_setup_connection_id);
        foreach ([$revoked, $over] as $gone) {
            $this->assertDatabaseMissing('oauth_access_tokens', ['id' => $gone]);
            $this->assertDatabaseMissing('oauth_refresh_tokens', ['id' => $gone]);
        }
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $alive]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => $alive]);
        $this->assertSame($note, SiteCode::of($site->fresh())->fingerprint());
        $this->assertTrue(SiteCode::of($site->fresh())->unread);
    }

    public function testPruneKeepsAnIdleToolConnected(): void
    {
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        [$id, $verifier] = $this->openConnect();
        $back = $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'password' => self::PASSWORD, 'permissions' => []])->assertRedirect();
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $answer);
        $refresh = $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $id, 'redirect_uri' => self::CLAUDE, 'code' => $answer['code'], 'code_verifier' => $verifier])
            ->assertOk()->json('refresh_token');
        // Past its hour five days ago.
        $this->travel(5)->days();

        $this->artisan('zimam:prune-history')->assertSuccessful();

        $this->assertDatabaseCount('oauth_access_tokens', 1);
        $this->assertDatabaseCount('oauth_refresh_tokens', 1);
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $id, 'refresh_token' => $refresh])
            ->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function testOpenRequestsExpire(): void
    {
        $tool = $this->connection();
        $due = $this->openRequest($tool);
        $this->travel(30)->minutes();
        $later = $this->openRequest($tool);
        $this->travel(31)->minutes();

        $this->artisan('zimam:prune-history')->assertSuccessful();

        $this->assertSame(AiRequest::EXPIRED, $due->fresh()->status);
        $this->assertSame(AiRequest::OPEN, $later->fresh()->status);
    }

    private function cannotCutOff(): void
    {
        $access = Mockery::mock(AiAccess::class, [app(PanelSettings::class)])->makePartial();
        $access->shouldReceive('cutOffAll')->andThrow(new RuntimeException('disk full'));
        $this->app->instance(AiAccess::class, $access);
    }

    /** @return array{string, string} a registered app with its page open, and what proves the code is its own */
    private function openConnect(): array
    {
        $verifier = Str::random(64);
        $id = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CLAUDE]])->assertCreated()->json('client_id');
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $id, 'redirect_uri' => self::CLAUDE, 'scope' => 'mcp:use', 'state' => 's',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]))->assertOk();

        return [$id, $verifier];
    }

    private function assertCutOffByRestore(?string $backup): void
    {
        // In the backup it was still connected; the owner disconnected it afterwards.
        $tool = $this->connection(['sites' => 'write']);
        $token = $this->token($tool);
        $request = $this->openRequest($tool);

        $this->afterRestore($backup)->assertSuccessful();

        $this->assertNotNull($tool->fresh()->disconnected_at);
        $this->assertSame(AiRequest::ENDED, $request->fresh()->status);
        $this->rpc('tools/list', [], $token)->assertUnauthorized();
        $this->assertTrue(app(PanelSettings::class)->aiAccess());
    }

    private function afterRestore(?string $backup = '20261215T020000Z'): PendingCommand
    {
        return $this->artisan('zimam:after-restore', ['job' => '01JBX7Q3A1B2C3D4E5F6G7H8J9', '--kept' => 'before-20261222T100100Z.sqlite'] + ($backup === null ? [] : ['--backup' => $backup]));
    }

    private function openRequest(AiConnection $c): AiRequest
    {
        return $c->requests()->create(['tool' => 'delete_site', 'arguments' => [], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()]);
    }

    /** @param array<string, mixed> $with */
    private function request(AiConnection $c, string $status, int $days, array $with = []): AiRequest
    {
        $request = $this->openRequest($c);
        $request->forceFill($with + ['status' => $status, 'created_at' => now()->subDays($days)])->save();

        return $request;
    }

    /**
     * One access token and its refresh token, both live unless told otherwise.
     *
     * @param  array<string, mixed>  $access
     * @param  array<string, mixed>  $refresh
     */
    private function tokens(string $id, array $access = [], array $refresh = []): string
    {
        Passport::token()->forceFill($access + ['id' => $id, 'user_id' => $this->user->id, 'client_id' => (string) Str::uuid(), 'revoked' => false, 'expires_at' => now()->addHour()])->save();
        Passport::refreshToken()->forceFill($refresh + ['id' => $id, 'access_token_id' => $id, 'revoked' => false, 'expires_at' => now()->addDays(90)])->save();

        return $id;
    }

    private function issueLink(): string
    {
        return basename(app(IssueSetupLink::class)());
    }

    private function save(string $token): void
    {
        Livewire::test(Setup::class, ['token' => $token])
            ->fillForm(['email' => 'admin@example.com', 'password' => 'correct horse battery staple', 'password_confirmation' => 'correct horse battery staple'])
            ->call('save')
            ->assertHasNoFormErrors();
    }
}
