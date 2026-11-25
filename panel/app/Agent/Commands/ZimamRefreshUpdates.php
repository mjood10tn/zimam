<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Downloads the signed channel again (R07-D6). */
final class ZimamRefreshUpdates extends AgentCommand
{
    public function name(): string
    {
        return 'zimam.refresh_updates';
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
        return 120;
    }
}
