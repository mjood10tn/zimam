<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The Backups page's runs, newest first, as the minute's sync left them. */
final class ListBackupRuns extends ZimamTool
{
    private const LIMIT = 20;

    private const MAX_LIMIT = 50;

    public function schema(JsonSchema $schema): array
    {
        return [
            'plan' => $schema->string()->description(__('zimam.ai.tools.list_backup_runs.plan')),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::LIMIT)->description(__('zimam.ai.tools.list_backup_runs.limit')),
        ];
    }

    protected function rules(): array
    {
        return ['plan' => ['string'], 'limit' => ['integer', 'between:1,'.self::MAX_LIMIT]];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $query = BackupRun::query()->with('plan')->orderByDesc('backup_id')->orderByDesc('id');
        if (isset($input['plan'])) {
            $plan = BackupPlan::query()->where('key', $input['plan'])->first()
                ?? throw ValidationException::withMessages(['plan' => __('zimam.ai.unknown_plan')]);
            $query->whereBelongsTo($plan, 'plan');
        }
        [$runs, $more] = $this->newest($query, (int) ($input['limit'] ?? self::LIMIT));

        return ['runs' => $runs->map(fn (BackupRun $run): array => [
            'id' => $run->id,
            'backup' => $run->backup_id,
            'plan' => $run->plan->key,
            'status' => $run->status,
            'started_at' => self::time($run->started_at),
            'finished_at' => self::time($run->finished_at),
            'size_bytes' => $run->status === BackupRun::RUNNING ? null : $run->size_bytes,
            'restorable' => $run->restorable(),
        ])->all(), 'more' => $more];
    }
}
