<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Turns automatic patch updates on or off, with their daily window
 * (R07-D10): HH:MM in the server's time zone, open 1–12 hours.
 */
final class ZimamAutoPatch extends AgentCommand
{
    public const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    public const MIN_HOURS = 1;

    public const MAX_HOURS = 12;

    public function __construct(
        public readonly bool $enabled,
        public readonly string $windowStart,
        public readonly int $windowHours,
    ) {}

    public function name(): string
    {
        return 'zimam.auto_patch';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return ['enabled' => $this->enabled, 'window_start' => $this->windowStart, 'window_hours' => $this->windowHours];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 60;
    }
}
