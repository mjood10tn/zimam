<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Reboots the server now, or at the next HH:MM in its time zone (R06-D14). */
final class SystemReboot extends AgentCommand
{
    /** A time of day, HH:MM, in the server's zone. */
    public const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    public function __construct(public readonly string $at) {}

    public function name(): string
    {
        return 'system.reboot';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return ['at' => $this->at];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 60;
    }
}
