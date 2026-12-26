<?php

namespace App\Mcp\Tools\Concerns;

use App\Actions\ConnectService;
use App\Actions\WriteCredentialsToEnv;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteCredential;

/**
 * What connect_database and connect_cache share: a new password for the
 * site's MySQL or Valkey user, written to its .env (D7). The password is
 * made and used in ConnectService alone, so no request, page or answer can
 * hold it.
 */
trait ConnectsAService
{
    /** SiteCredential::MYSQL or VALKEY. */
    abstract private static function kind(): string;

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    /** What ConnectService would refuse, before anyone approves it. */
    private function needsWritableEnv(Site $site): void
    {
        app(WriteCredentialsToEnv::class)->check($site, ConnectService::keys(self::kind()));
    }

    /** @return list<Change> the .env's keys, the password, and the workers that restart with it */
    private function connectionChanges(string $name): array
    {
        $site = $this->site($name);
        $words = fn (string $key): Words => new Words("zimam.ai.connect_service.changes.{$key}");
        $changes = [
            new Change($words('password'), $this->hasUser($site) ? $words('password_now') : null, $words('password_after')),
            new Change($words('keys'), $words('keys_now'), implode("\n", ConnectService::keys(self::kind()))),
        ];
        if ($site->workers()->exists()) {
            $changes[] = new Change(...array_map(fn (string $key): Words => new Words("zimam.ai.tools.set_env_values.changes.{$key}"), ['workers', 'workers_now', 'workers_after']));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [
            ...($this->hasUser($this->site($arguments['site'])) ? [new Words('zimam.ai.connect_service.notes.password')] : []),
            new Words('zimam.ai.connect_service.notes.cached_config'),
        ];
    }

    /** The password in use now stops working and can't be brought back; without one there is nothing to lose. */
    public function danger(array $arguments): bool
    {
        return $this->hasUser($this->site($arguments['site']));
    }

    protected function answer(array $arguments, ?AgentJob $job): array
    {
        return parent::answer($arguments, $job) + ['keys' => ConnectService::keys(self::kind()), 'next' => __('zimam.ai.connect_service.next')];
    }

    private function hasUser(Site $site): bool
    {
        return $site->credentials()->where('kind', self::kind())->exists();
    }
}
