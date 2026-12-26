<?php

namespace App\Mcp\Tools;

use App\Actions\SaveBackupPlan;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\FindsBackupPlans;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Edit plan form. What isn't given stays as the plan has it. */
final class EditBackupPlan extends ApprovalTool
{
    use FindsBackupPlans;

    private const KEEP = ['keep_last', 'keep_daily', 'keep_weekly', 'keep_monthly'];

    /** How often each runs: a higher one makes backups faster. */
    private const RANK = ['weekly' => 0, 'daily' => 1, 'hourly' => 2];

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.edit_backup_plan.{$input}");
        $count = fn (string $input, int $min) => $schema->integer()->min($min)->max(BackupPlan::MAX_KEEP)->description($text($input));

        return [
            'plan' => $schema->string()->required()->description($text('plan')),
            'destination' => $schema->string()->description($text('destination')),
            'sites' => $schema->array()->items($schema->string())->description($text('sites')),
            'databases' => $schema->array()->items($schema->string())->description($text('databases')),
            'include_panel' => $schema->boolean()->description($text('include_panel')),
            'frequency' => $schema->string()->enum(['hourly', 'daily', 'weekly'])->description($text('frequency')),
            'day' => $schema->string()->enum(BackupPlan::DAYS)->description($text('day')),
            'time' => $schema->string()->description($text('time')),
            'keep_last' => $count('keep_last', 1),
            'keep_daily' => $count('keep_daily', 0),
            'keep_weekly' => $count('keep_weekly', 0),
            'keep_monthly' => $count('keep_monthly', 0),
        ];
    }

    protected function rules(): array
    {
        // The ranges and options are BackupPlan::errors()'s to check.
        return [
            'plan' => ['required', 'string'],
            'destination' => ['string'],
            'sites' => ['array', 'list'],
            'databases' => ['array', 'list'],
            'include_panel' => ['boolean:strict'],
            'frequency' => ['string'],
            'day' => ['string'],
            'time' => ['string'],
            ...array_fill_keys(self::KEEP, ['integer']),
            // The rules of a list's entries come last.
            'sites.*' => ['string'],
            'databases.*' => ['string'],
        ];
    }

    public function check(array $input): array
    {
        $plan = $this->idlePlan($input['plan']);
        $frequency = $input['frequency'] ?? $plan->formData()['frequency'];
        if (isset($input['day']) && in_array($frequency, ['hourly', 'daily'], true)) {
            $this->refuse('day', 'day_without_weekly');
        }
        if (isset($input['time']) && $frequency === 'hourly') {
            $this->refuse('time', 'time_with_hourly');
        }
        foreach (self::KEEP as $keep) {
            if (isset($input[$keep])) {
                $input[$keep] = (int) $input[$keep];
            }
        }
        $data = $this->data($plan, $input);
        if (($errors = BackupPlan::errors($data, $plan)) !== []) {
            throw ValidationException::withMessages($errors);
        }
        // A save that failed is worth sending again as it is.
        if ($plan->status !== BackupPlan::FAILED && self::saved($data) === self::saved($plan->formData())) {
            $this->refuse('plan', 'nothing_changes');
        }

        return $input;
    }

    public function changes(array $arguments): array
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');
        $now = $plan->formData();
        $data = $this->data($plan, $arguments);
        [$old, $new] = [self::saved($now), self::saved($data)];
        $changed = fn (string $field): bool => array_key_exists($field, $arguments) || $old[$field] !== $new[$field];
        $field = fn (string $name): Words => new Words("zimam.backups.plans.fields.{$name}");
        $changes = [new Change($this->text('changes.plan'), $plan->key, $plan->key)];
        if ($changed('destination')) {
            $key = fn (mixed $id): ?string => BackupDestination::whereKey($id)->value('key');
            $changes[] = new Change($field('destination'), $key($now['destination']), $key($data['destination']));
        }
        foreach (['sites' => Site::query(), 'databases' => Database::query()] as $list => $query) {
            if ($changed($list)) {
                $names = fn (array $ids): string => (clone $query)->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode("\n");
                $changes[] = new Change($field($list), $names($now[$list]), $names($data[$list]));
            }
        }
        if ($changed('include_panel')) {
            $on = fn (bool $value): Words => new Words($value ? 'zimam.ai.on' : 'zimam.ai.off');
            $changes[] = new Change($field('include_panel'), $on($old['include_panel']), $on($new['include_panel']));
        }
        if (array_intersect_key($arguments, array_flip(['frequency', 'day', 'time'])) !== [] || $old['schedule'] !== $new['schedule']) {
            $label = fn (string $schedule): string => (new BackupPlan(['schedule' => $schedule]))->scheduleLabel();
            $changes[] = new Change($this->text('changes.schedule'), $label($old['schedule']), $label($new['schedule']));
        }
        foreach (self::KEEP as $keep) {
            if ($changed($keep)) {
                $changes[] = new Change($field($keep), (string) $old[$keep], (string) $new[$keep]);
            }
        }
        $change = fn (string $key): Change => new Change($this->text("changes.{$key}"), $this->text("changes.{$key}_now"), $this->text("changes.{$key}_after"));
        if ($old['destination'] !== $new['destination']) {
            $changes[] = $change('old_destination');
        }
        // Fewer kept, or made faster than before: either way some go sooner.
        if (array_filter(self::KEEP, fn (string $keep): bool => $new[$keep] < $old[$keep]) !== [] || self::RANK[$data['frequency']] > self::RANK[$now['frequency']]) {
            $changes[] = $change('older');
        }
        if ($plan->status === BackupPlan::FAILED) {
            $changes[] = $change('failed');
        }

        return $changes;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');

        return app(SaveBackupPlan::class)->run($plan, $this->data($plan, $arguments));
    }

    /**
     * The form's fields: the plan's own, with what was given over them, names
     * turned into the ids the form holds.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function data(BackupPlan $plan, array $input): array
    {
        $data = array_intersect_key($input, array_flip(['include_panel', 'frequency', 'day', 'time', ...self::KEEP]));
        if (isset($input['destination'])) {
            $data['destination'] = BackupDestination::where('status', BackupDestination::ACTIVE)->where('key', $input['destination'])->value('id')
                ?? $this->refuse('destination', 'unknown_destination');
        }
        if (isset($input['sites'])) {
            $data['sites'] = $this->ids('sites', Site::where('status', Site::ACTIVE), $input['sites']);
        }
        if (isset($input['databases'])) {
            $data['databases'] = $this->ids('databases', Database::where('status', Database::ACTIVE), $input['databases']);
        }

        return $data + $plan->formData();
    }

    /**
     * What the plan would hold, so that two sets of fields compare.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function saved(array $data): array
    {
        $ids = function (array $ids): array {
            $ids = array_map(intval(...), $ids);
            sort($ids);

            return $ids;
        };

        return [
            'destination' => (int) $data['destination'],
            'sites' => $ids($data['sites']),
            'databases' => $ids($data['databases']),
            'include_panel' => (bool) $data['include_panel'],
            'schedule' => SaveBackupPlan::schedule($data),
            ...array_map(intval(...), array_intersect_key($data, array_flip(self::KEEP))),
        ];
    }

    /**
     * @param  Builder<Site>|Builder<Database>  $active
     * @param  list<string>  $names
     * @return list<int>
     */
    private function ids(string $field, Builder $active, array $names): array
    {
        $ids = $active->whereIn('name', $names)->pluck('id', 'name')->all();
        $unknown = array_diff($names, array_keys($ids));
        if ($unknown !== []) {
            $this->refuse($field, "unknown_{$field}", ['names' => implode(', ', $unknown)]);
        }

        return array_values($ids);
    }
}
