<?php

namespace App\Mcp\Tools;

use App\Actions\ReconcileBackupPlans;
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

    /** @var array<string, mixed>|null the form's fields, read once: what is shown is what is sent */
    private ?array $fields = null;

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
        $data = $this->fields = $this->data($plan, $input);
        if (($errors = BackupPlan::errors($data, $plan)) !== []) {
            throw ValidationException::withMessages($errors);
        }
        // "Now" is what the server holds: the row takes a save's values before its job runs, and keeps them when it fails.
        $input['server'] = $this->onServer($plan);
        // A save that failed is worth sending again as it is.
        if ($plan->status !== BackupPlan::FAILED && $input['server'] === self::sending($data)) {
            $this->refuse('plan', 'nothing_changes');
        }

        return $input;
    }

    public function changes(array $arguments): array
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');
        $server = $arguments['server'];
        $sent = self::sending($this->fields($plan, $arguments));
        // Each one given, and each that differs. A plan the server doesn't have is new to it in every field.
        $changed = fn (string $field): bool => array_key_exists($field, $arguments) || $server === null || $server[$field] !== $sent[$field];
        $field = fn (string $name): Words => new Words("zimam.backups.plans.fields.{$name}");
        $changes = [Change::fact($this->text('changes.plan'), $plan->key)];
        if ($changed('destination')) {
            $changes[] = new Change($field('destination'), $server['destination'] ?? null, $sent['destination']);
        }
        foreach (['sites', 'databases'] as $list) {
            if ($changed($list)) {
                $changes[] = new Change($field($list), $server === null ? null : implode("\n", $server[$list]), implode("\n", $sent[$list]));
            }
        }
        if ($changed('include_panel')) {
            $on = fn (bool $value): Words => new Words($value ? 'zimam.ai.on' : 'zimam.ai.off');
            $changes[] = new Change($field('include_panel'), $server === null ? null : $on($server['include_panel']), $on($sent['include_panel']));
        }
        if (array_intersect_key($arguments, array_flip(['frequency', 'day', 'time'])) !== [] || ($server['schedule'] ?? null) !== $sent['schedule']) {
            $label = fn (string $schedule): string => (new BackupPlan(['schedule' => $schedule]))->scheduleLabel();
            $changes[] = new Change($this->text('changes.schedule'), $server === null ? null : $label($server['schedule']), $label($sent['schedule']));
        }
        foreach (self::KEEP as $keep) {
            if ($changed($keep)) {
                $changes[] = new Change($field($keep), $server === null ? null : (string) $server[$keep], (string) $sent[$keep]);
            }
        }
        $change = fn (string $key): Change => new Change($this->text("changes.{$key}"), $this->text("changes.{$key}_now"), $this->text("changes.{$key}_after"));
        if ($server !== null && $server['destination'] !== $sent['destination']) {
            $changes[] = $change('old_destination');
        }
        if (self::older($server, $sent)) {
            $changes[] = $change('older');
        }
        if ($plan->status === BackupPlan::FAILED) {
            $changes[] = $change('failed');
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');
        $now = $arguments['server']['destination'] ?? null;

        return $now === self::sending($this->fields($plan, $arguments))['destination'] ? [] : [$this->text('notes.new_destination')];
    }

    public function danger(array $arguments): bool
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');

        return self::older($arguments['server'], self::sending($this->fields($plan, $arguments)));
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');

        return app(SaveBackupPlan::class)->run($plan, $this->fields($plan, $arguments));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> what check() read, else read now
     */
    private function fields(BackupPlan $plan, array $arguments): array
    {
        return $this->fields ??= $this->data($plan, $arguments);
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
     * Whether older backups go sooner than the plan on the server lets them:
     * fewer kept, made faster, or a part left out, of which the agent keeps no
     * extra copies any more. Said too when the server's plan isn't known.
     *
     * @param  array<string, mixed>|null  $server
     * @param  array<string, mixed>  $sent
     */
    private static function older(?array $server, array $sent): bool
    {
        if ($server === null) {
            return true;
        }
        $rank = fn (array $plan): int => self::RANK[explode(' ', $plan['schedule'])[0]];

        return array_filter(self::KEEP, fn (string $keep): bool => $sent[$keep] < $server[$keep]) !== []
            || $rank($sent) > $rank($server)
            || array_diff($server['sites'], $sent['sites']) !== []
            || array_diff($server['databases'], $sent['databases']) !== []
            || ($server['include_panel'] && ! $sent['include_panel']);
    }

    /** @return array<string, mixed>|null the plan as the server has it, null when it has none */
    private function onServer(BackupPlan $plan): ?array
    {
        [, $plans] = ReconcileBackupPlans::read();
        foreach ($plans as $server) {
            if ($server['id'] === $plan->key) {
                return self::shape($server['destination'], $server['sites'] ?? [], $server['databases'] ?? [], (bool) ($server['panel'] ?? false), $server['schedule'], $server['retention']);
            }
        }

        return null;
    }

    /**
     * What SaveBackupPlan would send for these form fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function sending(array $data): array
    {
        return self::shape(
            (string) BackupDestination::whereKey($data['destination'])->value('key'),
            Site::whereKey($data['sites'])->pluck('name')->all(),
            Database::whereKey($data['databases'])->pluck('name')->all(),
            (bool) $data['include_panel'],
            SaveBackupPlan::schedule($data),
            $data,
        );
    }

    /**
     * A plan as the server takes it, so that two of them compare.
     *
     * @param  list<string>  $sites
     * @param  list<string>  $databases
     * @param  array<string, mixed>  $retention
     * @return array<string, mixed>
     */
    private static function shape(string $destination, array $sites, array $databases, bool $panel, string $schedule, array $retention): array
    {
        sort($sites);
        sort($databases);
        // The server leaves out the counts that are zero.
        $keep = array_replace(array_fill_keys(self::KEEP, 0), array_intersect_key($retention, array_flip(self::KEEP)));

        return [
            'destination' => $destination,
            'sites' => $sites,
            'databases' => $databases,
            'include_panel' => $panel,
            'schedule' => $schedule,
            ...array_map(intval(...), $keep),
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
