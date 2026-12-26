<?php

namespace App\Actions;

use App\Agent\Commands\SiteDestroy;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentNotFound;
use App\Models\AgentJob;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;

/**
 * Submits site.destroy and marks the site deleting; its outcome removes the
 * rows. A site with nothing left on the server (not_found) loses its rows at
 * once, and the answer is null. Any other refusal puts the status back.
 */
final class DeleteSite
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Site $site, bool $dropDatabases = false): ?AgentJob
    {
        $status = $site->status;
        $site->update(['status' => Site::DELETING]);
        try {
            return $this->submit->run(new SiteDestroy($site->name, $dropDatabases), $site);
        } catch (AgentNotFound) {
            $site->delete();

            return null;
        } catch (AgentException|Halt $e) {
            $site->update(['status' => $status]);

            throw $e;
        }
    }
}
