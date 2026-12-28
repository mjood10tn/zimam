<?php

namespace App\Actions;

use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;

/** Submits site.provision again; the agent continues where the last attempt stopped. */
final class RetrySiteSetup
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Site $site): AgentJob
    {
        [$status, $lastError] = [$site->status, $site->last_error];
        $site->update(['status' => Site::PROVISIONING, 'last_error' => null]);
        try {
            return $this->submit->run($site->provisionCommand(), $site);
        } catch (Halt $e) {
            $site->update(['status' => $status, 'last_error' => $lastError]);

            throw $e;
        } catch (AgentException $e) {
            // The status goes back, and the refusal becomes the site's last error.
            $site->update(['status' => $status, 'last_error' => $e->getMessage()]);

            throw $e;
        }
    }
}
