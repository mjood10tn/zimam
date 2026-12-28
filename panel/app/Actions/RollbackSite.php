<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteReleases;
use App\Agent\Commands\SiteRollback;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentNotFound;
use App\Models\AgentJob;
use App\Models\Site;

/**
 * Rolls a site back to a release the server keeps now and that isn't live
 * (R02-D9). The Deployments tab reads the releases itself, to show them, and
 * calls submit(); everything else calls run().
 */
final class RollbackSite
{
    public function __construct(private readonly SubmitAgentCommand $submit, private readonly AgentClient $agent) {}

    /** @throws AgentNotFound when $release is not one to roll back to */
    public function run(Site $site, string $release): AgentJob
    {
        $data = ($site->repository?->isConnected() ?? false) ? $this->agent->call(new SiteReleases($site->name))->data : null;
        if (! in_array($release, self::targets($data), true)) {
            throw new AgentNotFound(__('zimam.deployments.rollback.gone', ['release' => $release]));
        }

        return $this->submit($site, $release);
    }

    /** For a caller that has just checked $release against targets(). */
    public function submit(Site $site, string $release): AgentJob
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $job = $this->submit->run(new SiteRollback($site->name, $release), $site);
        $site->update(['last_error' => null]);

        return $job;
    }

    /**
     * The kept releases that aren't live, from site.releases's answer.
     *
     * @param  array<string, mixed>|null  $releases
     * @return list<string>
     */
    public static function targets(?array $releases): array
    {
        $ids = [];
        foreach ($releases['releases'] ?? [] as $release) {
            if (! ($release['active'] ?? false)) {
                $ids[] = (string) $release['id'];
            }
        }

        return $ids;
    }
}
