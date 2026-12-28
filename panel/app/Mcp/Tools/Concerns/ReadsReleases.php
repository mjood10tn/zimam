<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\ZimamUpgrade;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/** zimam.updates for the tools of the Updates page: asked once, and what was checked is what they pass on. */
trait ReadsReleases
{
    /** @var array<string, mixed>|null */
    private ?array $releases = null;

    /** @return array<string, mixed> asked now */
    private function fresh(): array
    {
        $this->needsAgent();

        return $this->releases = ZimamUpgrade::releases() ?: throw new Halt;
    }

    /** @return array<string, mixed> what check() read, else asked now */
    private function releases(): array
    {
        return $this->releases ?? $this->fresh();
    }

    /** As the page disables Upgrade and Roll back. */
    private function needsNoUpgrade(string $field): void
    {
        if (ZimamUpgrade::running() !== null) {
            throw ValidationException::withMessages([$field => __('zimam.upgrades.upgrade.running')]);
        }
    }
}
