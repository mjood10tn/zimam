<?php

namespace App\Actions;

use App\Agent\Commands\BackupPlan as BackupPlanCommand;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;

/**
 * Saves the plan's rows and sends it whole with backup.plan. A refusal puts a
 * new plan away and an edited one back as it was. BackupPlan::errors() checks
 * $data first.
 */
final class SaveBackupPlan
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /**
     * @param  BackupPlan  $plan  a saved plan, or a new one with its key
     * @param  array<string, mixed>  $data  the plan form's fields
     */
    public function run(BackupPlan $plan, array $data): AgentJob
    {
        $new = ! $plan->exists;
        $before = $new ? null : [$plan->only(['backup_destination_id', 'schedule', 'retention', 'include_panel', 'status', 'last_error']), $plan->sites()->pluck('sites.id')->all(), $plan->databases()->pluck('databases.id')->all()];
        $retention = ['keep_last' => (int) $data['keep_last'], 'keep_daily' => (int) ($data['keep_daily'] ?? 0), 'keep_weekly' => (int) ($data['keep_weekly'] ?? 0), 'keep_monthly' => (int) ($data['keep_monthly'] ?? 0)];
        DB::transaction(function () use ($plan, $data, $retention): void {
            $plan->fill([
                'backup_destination_id' => $data['destination'],
                'schedule' => self::schedule($data),
                'retention' => $retention,
                'include_panel' => (bool) ($data['include_panel'] ?? false),
                'status' => BackupPlan::SAVING,
                'last_error' => null,
            ])->save();
            $plan->sites()->sync($data['sites'] ?? []);
            $plan->databases()->sync($data['databases'] ?? []);
        });
        // The page loads the destination with the plan, and fill() keeps what was loaded.
        $plan->unsetRelation('destination');
        $command = new BackupPlanCommand(
            $plan->key,
            $plan->destination->key,
            $plan->sites()->orderBy('name')->pluck('name')->all(),
            $plan->databases()->orderBy('name')->pluck('name')->all(),
            $plan->include_panel,
            $plan->schedule,
            $retention,
        );
        try {
            return $this->submit->run($command, $plan);
        } catch (AgentException|Halt $e) {
            if ($before === null) {
                $plan->delete();
            } else {
                $plan->update($before[0]);
                $plan->unsetRelation('destination');
                $plan->sites()->sync($before[1]);
                $plan->databases()->sync($before[2]);
            }

            throw $e;
        }
    }

    /**
     * The plan's schedule as it is stored.
     *
     * @param  array<string, mixed>  $data  the plan form's fields
     */
    public static function schedule(array $data): string
    {
        return match ($data['frequency']) {
            'daily' => "daily {$data['time']}",
            'weekly' => "weekly {$data['day']} {$data['time']}",
            default => 'hourly',
        };
    }
}
