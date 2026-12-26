<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\BackupPlan;

/** The Backups page's plans. Of a destination only its name: the rest holds its credentials. */
final class ListBackupPlans extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $plans = BackupPlan::query()->with(['destination', 'sites', 'databases', 'latestRun'])->orderBy('key')->get();

        return ['plans' => $plans->map(fn (BackupPlan $plan): array => [
            'key' => $plan->key,
            'destination' => $plan->destination->key,
            'sites' => $plan->sites->pluck('name')->all(),
            'databases' => $plan->databases->pluck('name')->all(),
            'panel_database' => $plan->include_panel,
            'schedule' => $plan->schedule,
            'keeps' => $plan->retention,
            'status' => $plan->status,
            'last_run' => $plan->latestRun === null ? null : ['status' => $plan->latestRun->status, 'started_at' => self::time($plan->latestRun->started_at)],
        ])->all()];
    }
}
