<?php

namespace App\Actions;

use App\Agent\Commands\SitePhp;
use App\Models\AgentJob;
use App\Models\Site;

/** Submits site.php. The site stays active on its version until the outcome moves it. */
final class SwitchSitePhp
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Site $site, string $version): AgentJob
    {
        $job = $this->submit->run(new SitePhp($site->name, $version), $site);
        $site->update(['last_error' => null]);

        return $job;
    }
}
