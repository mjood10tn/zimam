<?php

namespace App\Filament\Concerns;

use App\Agent\ServerStatus;
use App\Models\ServerService;
use Filament\Schemas\Components\View;

/**
 * The first sheet of a service's page (filament/pages/service.blade.php):
 * the service's facts while it is installed, or one sentence on why there
 * are none. The sentences are the page's own, under zimam.$lang.
 */
trait StatesService
{
    private function serviceSheet(string $name, int $port, string $lang): View
    {
        return View::make('filament.pages.service')->viewData(fn (): array => $this->serviceState($name, $port, $lang));
    }

    /** @return array{facts: list<array{0: string, 1: string, 2?: ?string}>, stale: bool, failed: bool, text: string} */
    private function serviceState(string $name, int $port, string $lang): array
    {
        $status = ServerStatus::current();
        $service = $status?->service($name);
        $row = ServerService::named($name);
        $installed = $service['installed'] ?? $row?->status === ServerService::INSTALLED;
        if ($installed) {
            return [
                'facts' => array_values(array_filter([
                    [__('zimam.service.version'), $service['version'] ?? $row?->version ?? ''],
                    // Without an answer from the agent, whether it runs is unknown and not claimed.
                    isset($service['active']) ? [__('zimam.service.state'), __($service['active'] ? 'zimam.service.running' : 'zimam.service.stopped'), $service['active'] ? null : 'critical'] : null,
                    [__('zimam.service.listens'), __('zimam.service.local', ['port' => $port])],
                ])),
                'stale' => $status !== null && ! $status->fresh,
                'failed' => false,
                'text' => __("zimam.{$lang}.installed"),
            ];
        }
        $failed = $row?->status === ServerService::FAILED;

        return [
            'facts' => [],
            'stale' => false,
            'failed' => $failed,
            'text' => match (true) {
                $row?->status === ServerService::INSTALLING => __("zimam.{$lang}.installing"),
                $failed => __("zimam.{$lang}.install_failed", ['reason' => (string) $row->last_error]),
                $status?->serviceUnknown($name) === true => __("zimam.{$lang}.unknown"),
                default => __("zimam.{$lang}.offer"),
            },
        ];
    }
}
