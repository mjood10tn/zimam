<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Upgrades the agent and the panel to a newer signed release (R07-D7). */
final class ZimamUpgrade extends AgentCommand
{
    public function __construct(public readonly string $version) {}

    public function name(): string
    {
        return 'zimam.upgrade';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return ['version' => $this->version];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 1800;
    }
}
