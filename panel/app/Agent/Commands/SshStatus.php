<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** The SSH settings sshd uses now; they may lie outside what ssh.settings accepts. */
final class SshStatus extends AgentCommand
{
    public function name(): string
    {
        return 'ssh.status';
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
