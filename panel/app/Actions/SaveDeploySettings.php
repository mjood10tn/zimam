<?php

namespace App\Actions;

use App\Models\SiteRepository;

/**
 * Stores a repository's deploy settings; they need nothing from the agent
 * until the next deploy. Only the keys given are written.
 */
final class SaveDeploySettings
{
    /** @param array<string, mixed> $changes auto_deploy, deploy_script, run_composer, keep_releases */
    public function run(SiteRepository $repository, array $changes): void
    {
        $values = [];
        if (array_key_exists('auto_deploy', $changes)) {
            $values['auto_deploy'] = (bool) $changes['auto_deploy'];
        }
        if (array_key_exists('deploy_script', $changes)) {
            $values['deploy_script'] = (string) $changes['deploy_script'];
        }
        if (array_key_exists('run_composer', $changes)) {
            $values['run_composer'] = $repository->site->runsPhp() && (bool) $changes['run_composer'];
        }
        if (array_key_exists('keep_releases', $changes)) {
            $values['keep_releases'] = (int) $changes['keep_releases'];
        }
        $repository->update($values);
    }
}
