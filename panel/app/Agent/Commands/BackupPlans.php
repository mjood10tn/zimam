<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Every backup destination, without its secrets, and every backup plan on
 * the server. The panel takes its backup rows from it after a restore of
 * its database (v0.9.0, D10).
 */
final class BackupPlans extends AgentCommand
{
    public function name(): string
    {
        return 'backup.plans';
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
