<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Sets which releases this server is offered (R10-D9): stable ones, or
 * pre-releases such as 1.0.0-rc.1 too. The agent then checks that channel
 * at once and answers as zimam.refresh_updates does.
 */
final class ZimamChannel extends AgentCommand
{
    public const STABLE = 'stable';

    public const CHANNELS = [self::STABLE, 'pre-release'];

    public function __construct(public readonly string $channel) {}

    public function name(): string
    {
        return 'zimam.channel';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return ['channel' => $this->channel];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 120;
    }
}
