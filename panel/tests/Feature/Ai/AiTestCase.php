<?php

namespace Tests\Feature\Ai;

use App\Mcp\OAuth\SigningKeys;
use App\Models\AiConnection;
use App\Settings\PanelSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Tests\Feature\Deployments\DeploymentsTestCase;

/** What this release's tests share: AI access on, a panel on HTTPS, and a connected tool. */
abstract class AiTestCase extends DeploymentsTestCase
{
    /** @var array<string, string> one key pair per test process: making a 4096-bit key takes a while */
    private static array $keys = [];

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        // Its own storage folder, so no key lands in the checkout.
        $this->storage = sys_get_temp_dir().'/zimam-ai-'.Str::random(12);
        File::makeDirectory($this->storage.'/framework/views', 0700, true);
        $this->app->useStoragePath($this->storage);
        $this->putKeys();
        config(['app.url' => 'https://panel.test']);
        $this->requestOver('https');
        app(PanelSettings::class)->setAiAccess(true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** Every request from here on goes to panel.test over $scheme, and route() agrees. */
    protected function requestOver(string $scheme): void
    {
        URL::forceRootUrl("{$scheme}://panel.test");
        URL::forceScheme($scheme);
        $this->app->instance('request', Request::create("{$scheme}://panel.test"));
    }

    /** @param array<string, string> $permissions */
    protected function connection(array $permissions = []): AiConnection
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);

        return AiConnection::create([
            'oauth_client_id' => $client->getKey(),
            'user_id' => $this->user->id,
            'name' => 'Claude',
            'return_host' => 'claude.ai',
            'permissions' => $permissions,
            'approved_at' => now(),
        ]);
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        // Passport remembers a client it looked up, and a test's requests share one process.
        Once::flush();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function putKeys(): void
    {
        $names = ['oauth-private.key', 'oauth-public.key'];
        if (self::$keys === []) {
            SigningKeys::ensure();
            foreach ($names as $name) {
                self::$keys[$name] = file_get_contents(storage_path($name));
            }

            return;
        }
        foreach (self::$keys as $name => $key) {
            file_put_contents(storage_path($name), $key);
            chmod(storage_path($name), 0600);
        }
    }
}
