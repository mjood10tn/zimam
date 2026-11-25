<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** The installed release, the one kept for a rollback and the newer ones, from the cached signed channel (R07-D6). */
final class ZimamUpdates extends AgentCommand
{
    public function name(): string
    {
        return 'zimam.updates';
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
