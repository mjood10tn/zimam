<?php

namespace Tests\Support;

use App\Github\GithubError;
use App\Models\GithubConnection;

/** A GitHub connection with a real RSA key, so signatures can be checked. */
trait GithubFixtures
{
    private static ?string $githubKey = null;

    protected static function githubPrivateKey(): string
    {
        if (self::$githubKey === null) {
            // An empty config file of our own: Windows PHP often points at one that isn't there.
            $config = tempnam(sys_get_temp_dir(), 'ssl');
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'config' => $config]), self::$githubKey, null, ['config' => $config]);
            unlink($config);
        }

        return self::$githubKey;
    }

    /** The GithubError $call ends in. */
    private function failure(callable $call): GithubError
    {
        try {
            $call();
        } catch (GithubError $e) {
            return $e;
        }
        $this->fail('No GithubError.');
    }

    /** @param array<string, mixed> $attributes */
    protected function githubConnection(array $attributes = []): GithubConnection
    {
        return GithubConnection::create($attributes + [
            'app_id' => 1001, 'client_id' => 'Iv23liTEST', 'slug' => 'zimam-test', 'html_url' => 'https://github.com/apps/zimam-test',
            'account_id' => 2002, 'account_login' => 'acme', 'account_type' => 'Organization',
            'private_key' => self::githubPrivateKey(), 'webhook_secret' => 'hook-secret-value', 'installation_id' => 3003,
        ]);
    }
}
