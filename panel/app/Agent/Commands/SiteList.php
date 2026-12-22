<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Every site the server has, as the agent's state holds it, without
 * secrets; workers and cron with the commands read from the site's
 * scripts. The panel takes its sites from it after a restore of its
 * database (v0.9.0, D10).
 */
final class SiteList extends AgentCommand
{
    public function name(): string
    {
        return 'site.list';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Read;
    }

    public function params(): array
    {
        return [];
    }
}
