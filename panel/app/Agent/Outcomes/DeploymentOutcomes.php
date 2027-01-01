<?php

namespace App\Agent\Outcomes;

use App\Agent\AgentJobStatus;
use App\Agent\JobOutcomes;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;

/**
 * What site.repo's, site.rollback's and site.env.write's outcomes change
 * (R02-D4, R02-D5, R02-D10).
 * site.deploy's are on its deployments row, which follows its job through
 * every change (Deployment::follow), so a failed build leaves the site as
 * it is: its live release still serves. Only the deploy key that a deploy
 * through the GitHub connection deleted goes from the site here (v1.2.0).
 */
final class DeploymentOutcomes
{
    public static function register(JobOutcomes $outcomes): void
    {
        // The repository, branch and key, or GitHub's ids, are stored once the agent has them;
        // a failed connect keeps the ones before it.
        $outcomes->register('site.repo', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            $result = $status->result;
            if ($status->status !== AgentJob::SUCCEEDED || ! is_array($result)) {
                $site->update(['last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.deployments.repository.cancelled') : $status->message]);

                return;
            }
            $github = $result['github'] ?? null;
            $site->repository?->update([
                'repository' => $result['repository'],
                'branch' => $result['branch'],
                'source' => $github === null ? SiteRepository::SOURCE_DEPLOY_KEY : SiteRepository::SOURCE_GITHUB_APP,
                'github_account_id' => $github['account_id'] ?? null,
                'github_repository_id' => $github['repository_id'] ?? null,
                'access_lost_at' => null,
                // Through the GitHub connection no key is made, and one from before stays as it is.
                ...($github === null ? [
                    'deploy_key_public' => $result['public_key'],
                    'deploy_key_fingerprint' => $result['fingerprint'],
                ] : []),
            ]);
            $site->update(['last_error' => null]);
        });
        $outcomes->register('site.deploy', function (AgentJob $job, AgentJobStatus $status): void {
            if ($job->related instanceof Site && is_array($status->result) && ($status->result['deploy_key_removed'] ?? false)) {
                // Not from a site that is back on a key by now: that one is new.
                $job->related->repository()->where('source', SiteRepository::SOURCE_GITHUB_APP)
                    ->update(['deploy_key_public' => null, 'deploy_key_fingerprint' => null]);
            }
        });
        // A failed .env save is the site's last error; its message names the
        // file and the reason, never the content (R02-D10).
        $outcomes->register('site.env.write', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            $site->update(['last_error' => match ($status->status) {
                AgentJob::SUCCEEDED => null,
                AgentJob::CANCELLED => __('zimam.environment.cancelled'),
                default => $status->message,
            }]);
        });
        $outcomes->register('site.rollback', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            $site->update(['last_error' => match ($status->status) {
                AgentJob::SUCCEEDED => null,
                AgentJob::CANCELLED => __('zimam.deployments.rollback.cancelled'),
                default => $status->message,
            }]);
        });
    }
}
