<?php

namespace App\Filament\Resources\AgentJobResource\Pages;

use App\Filament\Resources\AgentJobResource;
use App\Filament\Widgets\Warnings;
use App\Models\AgentJob;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;

class ListAgentJobs extends ListRecords
{
    /** How many days back the opening counts failed jobs. */
    private const FAILED_DAYS = 7;

    protected static string $resource = AgentJobResource::class;

    /** How many jobs run, how many wait, and how many failed lately. */
    public function getHeader(): ?View
    {
        $count = fn (string ...$statuses): int => AgentJob::query()->whereIn('status', $statuses)->count();
        $running = $count(AgentJob::QUEUED, AgentJob::RUNNING);
        $waiting = $count(AgentJob::WAITING);
        $failed = AgentJob::query()->where('status', AgentJob::FAILED)->where('finished_at', '>=', now()->subDays(self::FAILED_DAYS))->count();
        $say = fn (string $key, int $n): string => trans_choice("zimam.jobs.opening.{$key}", $n, ['number' => ucfirst(Warnings::word($n)), 'days' => self::FAILED_DAYS]);

        return view('filament.opening', [
            'headline' => $say('running', $running),
            'lede' => AgentJob::query()->exists()
                ? ($waiting === 0 ? '' : $say('waiting', $waiting).' ').$say('failed', $failed)
                : __('zimam.jobs.opening.none'),
            'actions' => [],
        ]);
    }
}
