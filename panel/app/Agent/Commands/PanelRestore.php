<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Restores the panel's own database from a backup of this server (v0.9.0,
 * D9), or with undoLast() puts back the database the last restore kept. No
 * other job runs while it does.
 */
final class PanelRestore extends AgentCommand
{
    public function __construct(
        public readonly ?string $plan = null,
        public readonly ?string $backup = null,
        public readonly bool $undo = false,
    ) {}

    /** Undo restore: the database kept by the last restore goes back in place. */
    public static function undoLast(): self
    {
        return new self(undo: true);
    }

    public function name(): string
    {
        return 'panel.restore';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return $this->undo ? ['undo' => true] : ['plan' => (string) $this->plan, 'backup' => (string) $this->backup];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 1800;
    }
}
