<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteEnvRead;
use App\Agent\Commands\SiteEnvWrite;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Support\EnvFile;
use App\Support\MalformedEnvFile;
use SensitiveParameter;

/**
 * Sets keys in a site's shared .env: reads it, changes only those keys, and
 * writes it back, so every other line stays. It runs right after a
 * password was set, because that is the only moment the panel has the
 * password; it keeps nothing, and a write that finds the site busy is
 * refused rather than queued, so the password never waits in a queue table.
 */
final class WriteCredentialsToEnv
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly SubmitAgentCommand $submit,
    ) {}

    /**
     * The keys for a site's MySQL connection.
     *
     * @return array<string, string>
     */
    public static function mysqlValues(string $siteName, string $database, #[SensitiveParameter] string $password): array
    {
        return [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => $database,
            'DB_USERNAME' => SiteCredential::usernameFor($siteName),
            'DB_PASSWORD' => $password,
        ];
    }

    /**
     * The keys for a site's Valkey connection. The prefix is the site's own,
     * the only keys its user can reach. CACHE_STORE, QUEUE_CONNECTION and
     * SESSION_DRIVER stay as the site has them.
     *
     * @return array<string, string>
     */
    public static function valkeyValues(string $siteName, #[SensitiveParameter] string $password): array
    {
        return [
            'REDIS_CLIENT' => 'phpredis',
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
            'REDIS_USERNAME' => SiteCredential::usernameFor($siteName),
            'REDIS_PASSWORD' => $password,
            'REDIS_PREFIX' => SiteCredential::usernameFor($siteName).':',
        ];
    }

    /**
     * @param  array<string, string>  $values
     *
     * @throws AgentException when the site can't take a job now, the .env can't be read, the
     *                        result is too big for the agent, or the write is refused
     */
    public function run(Site $site, #[SensitiveParameter] array $values): AgentJob
    {
        // The Environment tab's rule: not while the site is being set up or deleted, or has a job
        // that hasn't finished, since a job waiting for the agent would be overtaken.
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }

        return $this->send($site, $this->merged($site, $values, 'zimam.databases.write_env.malformed'));
    }

    /**
     * Whether write() could set $keys now. For a password that isn't made
     * yet: a refusal after it is set would cut the site off (v1.1.0, D7).
     *
     * @param  list<string>  $keys
     *
     * @throws AgentException as run(); of a broken line it tells an AI tool the number, never the text
     */
    public function check(Site $site, array $keys): void
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        // As long as the longest value, so that what is written later fits too.
        $this->merged($site, array_fill_keys($keys, str_repeat('x', 64)), 'zimam.ai.env_malformed');
    }

    /**
     * run() without its look at the site's jobs, for right after a password
     * was set: a deploy that waits since then counts as unfinished here, but
     * the agent takes the write, and that deploy runs with the new .env.
     *
     * @param  array<string, string>  $values
     *
     * @throws AgentException as check()
     */
    public function write(Site $site, #[SensitiveParameter] array $values): AgentJob
    {
        return $this->send($site, $this->merged($site, $values, 'zimam.ai.env_malformed'));
    }

    /**
     * The site's .env with $values set, checked as the agent will.
     *
     * @param  array<string, string>  $values
     * @param  string  $malformed  the text for a quote that is never closed, given its :key and :line
     */
    private function merged(Site $site, #[SensitiveParameter] array $values, string $malformed): string
    {
        try {
            $content = (string) $this->agent->call(new SiteEnvRead($site->name))->data['content'];
        } catch (AgentNotFound) {
            // A site without a .env gets one holding these keys.
            $content = '';
        } catch (AgentBusy|AgentUnavailable $e) {
            // The callers already say the site is busy or the agent doesn't answer.
            throw $e;
        } catch (AgentException $e) {
            throw new AgentConflict(__('zimam.databases.write_env.unreadable', ['reason' => $e->getMessage()]));
        }
        try {
            $env = EnvFile::parse($content);
            foreach ($values as $key => $value) {
                $env->set($key, $value);
            }
            $merged = $env->toString();
        } catch (MalformedEnvFile $e) {
            // Nothing is written: setting a key would lose the lines the open quote swallows.
            throw new AgentConflict(__($malformed, ['key' => $e->key, 'line' => $e->envLine]));
        }
        if (SiteEnvWrite::contentError($merged) !== null) {
            throw new AgentConflict(__('zimam.databases.write_env.too_big'));
        }

        return $merged;
    }

    /** A write that finds the site busy is refused: the queue would hold the password. */
    private function send(Site $site, #[SensitiveParameter] string $content): AgentJob
    {
        return $this->submit->run(new SiteEnvWrite($site->name, $content), $site, waitWhenBusy: false);
    }
}
