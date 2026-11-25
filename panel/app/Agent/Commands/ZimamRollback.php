<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Rolls back to the release the last upgrade replaced (R07-D9). */
final class ZimamRollback extends AgentCommand
{
    public function name(): string
    {
        return 'zimam.rollback';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return [];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 900;
    }
}
