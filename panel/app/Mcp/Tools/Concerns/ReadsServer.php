<?php

namespace App\Mcp\Tools\Concerns;

use App\Agent\ServerStatus;
use App\Mcp\Words;
use Carbon\CarbonInterface;
use Filament\Support\Exceptions\Halt;

/** What the tools about the server itself share: its status, its zone and its On and Off. */
trait ReadsServer
{
    /** Asked now: what the owner is shown has to be what the server has. */
    private function freshStatus(): ServerStatus
    {
        return ServerStatus::fresh() ?? throw new Halt;
    }

    private function zone(): string
    {
        return ServerStatus::current()?->timezone() ?? 'UTC';
    }

    /** A moment in the server's zone, with the zone: its times of day are read there. */
    private function when(CarbonInterface $at): string
    {
        $zone = $this->zone();

        return $at->copy()->setTimezone($zone)->format('j M Y, H:i')." ({$zone})";
    }

    private function onOff(bool $on): Words
    {
        return new Words($on ? 'zimam.ai.on' : 'zimam.ai.off');
    }
}
