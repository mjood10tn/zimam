<?php

namespace Tests\Feature\Ai;

use App\Mcp\AiAccess;
use App\Mcp\OAuth\SigningKeys;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Settings\PanelSettings;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

/** The switch: AI access on and off, and what disconnecting a tool cuts (D1, D9). */
final class AiAccessSwitchTest extends AiTestCase
{
    public function testTurningOnMakesTheKeysOnce(): void
    {
        unlink(storage_path('oauth-private.key'));
        unlink(storage_path('oauth-public.key'));

        app(AiAccess::class)->turnOn();
        $key = storage_path('oauth-private.key');
        $this->assertFileExists($key);
        $first = file_get_contents($key);
        app(AiAccess::class)->turnOff();
        app(AiAccess::class)->turnOn();
        $this->assertSame($first, file_get_contents($key));
        $this->assertTrue(app(AiAccess::class)->enabled());
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($key) & 0777);
            $this->assertSame(0600, fileperms(storage_path('oauth-public.key')) & 0777);
        }
    }

    public function testNeedsHttps(): void
    {
        $this->requestOver('http'); // APP_URL still says https: the installer always writes that
        $this->assertSame(__('zimam.ai.blocker.https'), app(AiAccess::class)->blocker());
        $this->expectException(LogicException::class);
        app(AiAccess::class)->turnOn();
    }

    public function testAKeyThatCannotBePutInPlaceLeavesNoCopyOfItBehind(): void
    {
        $folder = sys_get_temp_dir().'/zimam-keys-'.bin2hex(random_bytes(4));
        // A folder where the key belongs: the rename onto it fails.
        mkdir("{$folder}/oauth-private.key", recursive: true);
        Passport::loadKeysFrom($folder);

        try {
            $this->assertThrows(SigningKeys::ensure(...));
            $this->assertSame([], glob("{$folder}/oauth-private.key.*"));
        } finally {
            Passport::$keyPath = null;
            array_map(unlink(...), glob("{$folder}/oauth-private.key.*"));
            rmdir("{$folder}/oauth-private.key");
            rmdir($folder);
        }
    }

    public function testTurningOffDisconnectsEveryTool(): void
    {
        $c = $this->connection(['sites' => 'read']);
        $request = $c->requests()->create($this->openRequest());

        app(AiAccess::class)->turnOff();

        $this->assertFalse(app(AiAccess::class)->enabled());
        $this->assertNotNull($c->refresh()->disconnected_at);
        $this->assertSame(AiRequest::ENDED, $request->refresh()->status);
        $this->assertTrue((bool) DB::table('oauth_clients')->where('id', $c->oauth_client_id)->value('revoked'));
    }

    /** Connecting private repositories without asking: a choice for the tools that are connected now. */
    #[TestWith(['turnOff'])]
    #[TestWith(['cutOffAll'])]
    public function testWhatDisconnectsEveryToolEndsTheOptionToo(string $all): void
    {
        $access = app(AiAccess::class);
        $access->setConnectsPrivateUnasked(true);
        $this->assertTrue($access->connectsPrivateUnasked());

        $access->{$all}();
        // Not back with the switch either.
        $access->turnOn();

        $this->assertFalse($access->connectsPrivateUnasked());
    }

    public function testTheOptionCountsOnlyWhereItIsShown(): void
    {
        $access = app(AiAccess::class);
        $access->setConnectsPrivateUnasked(true);

        config(['zimam.github.available' => false]);
        $this->assertFalse($access->connectsPrivateUnasked());

        config(['zimam.github.available' => true]);
        $access->turnOff();
        $access->setConnectsPrivateUnasked(true);
        $this->assertFalse(app(PanelSettings::class)->aiPrivateRepositories());
    }

    public function testDisconnectingRevokesOnlyThatToolsTokensAndEndsItsSiteSetup(): void
    {
        [$gone, $kept] = [$this->connection(), $this->connection()];
        foreach ([$gone, $kept] as $i => $c) {
            Passport::token()->forceCreate(['id' => "access{$i}", 'user_id' => $this->user->id, 'client_id' => $c->oauth_client_id, 'revoked' => false]);
            Passport::refreshToken()->forceCreate(['id' => "refresh{$i}", 'access_token_id' => "access{$i}", 'revoked' => false]);
        }
        $site = $this->site();
        $site->forceFill(['ai_setup_connection_id' => $gone->id])->save();
        $done = $gone->requests()->create(['status' => AiRequest::APPROVED] + $this->openRequest());

        app(AiAccess::class)->disconnect($gone);

        $this->assertSame([true, false], [(bool) Passport::token()->find('access0')->revoked, (bool) Passport::token()->find('access1')->revoked]);
        $this->assertSame([true, false], [(bool) Passport::refreshToken()->find('refresh0')->revoked, (bool) Passport::refreshToken()->find('refresh1')->revoked]);
        $this->assertNull($site->refresh()->ai_setup_connection_id);
        $this->assertSame(AiRequest::APPROVED, $done->refresh()->status);
        $this->assertSame([$kept->id], AiConnection::connected()->pluck('id')->all());
    }

    /** @return array<string, mixed> */
    private function openRequest(): array
    {
        return ['tool' => 'delete_site', 'arguments' => ['site' => 'shop'], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()];
    }
}
