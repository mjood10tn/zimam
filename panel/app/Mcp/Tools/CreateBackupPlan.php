<?php

namespace App\Mcp\Tools;

use App\Actions\SaveBackupPlan;
use App\Models\AiConnection;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The New plan form. The key gets four random characters (D4): a deleted
 * plan's backups stay on the destination under its key, and a new plan with
 * that key that keeps fewer would delete them.
 */
final class CreateBackupPlan extends ZimamTool
{
    private const SUFFIX = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /** A key has at most 24 characters, and the suffix takes 5. */
    private const MAX_NAME = 19;

    /** Each plan fills the destination by itself: hourly plans without end would use it up. The owner's page adds more. */
    private const MAX_PLANS = 20;

    private const KEEP = ['keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0];

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.create_backup_plan.{$input}");
        $count = fn (string $input, int $min) => $schema->integer()->min($min)->max(BackupPlan::MAX_KEEP)->description($text($input));

        return [
            'name' => $schema->string()->required()->description($text('name')),
            'destination' => $schema->string()->required()->description($text('destination')),
            'sites' => $schema->array()->items($schema->string())->description($text('sites')),
            'databases' => $schema->array()->items($schema->string())->description($text('databases')),
            'include_panel' => $schema->boolean()->description($text('include_panel')),
            'frequency' => $schema->string()->enum(['hourly', 'daily', 'weekly'])->required()->description($text('frequency')),
            'day' => $schema->string()->enum(BackupPlan::DAYS)->description($text('day')),
            'time' => $schema->string()->description($text('time')),
            'keep_last' => $count('keep_last', 1)->required(),
            'keep_daily' => $count('keep_daily', 0),
            'keep_weekly' => $count('keep_weekly', 0),
            'keep_monthly' => $count('keep_monthly', 0),
        ];
    }

    protected function rules(): array
    {
        // The ranges and options are BackupPlan::errors()'s to check.
        return [
            'name' => ['required', 'string', 'min:2', 'max:'.self::MAX_NAME],
            'destination' => ['required', 'string'],
            'sites' => ['array', 'list'],
            'databases' => ['array', 'list'],
            'include_panel' => ['boolean:strict'],
            'frequency' => ['required', 'string'],
            'day' => ['string'],
            'time' => ['string'],
            'keep_last' => ['required', 'integer'],
            'keep_daily' => ['integer'],
            'keep_weekly' => ['integer'],
            'keep_monthly' => ['integer'],
            // The rules of a list's entries come last.
            'sites.*' => ['string'],
            'databases.*' => ['string'],
        ];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $frequency = $input['frequency'];
        if (isset($input['day']) && in_array($frequency, ['hourly', 'daily'], true)) {
            $this->refuse('day', 'day_without_weekly');
        }
        if (isset($input['time']) && $frequency === 'hourly') {
            $this->refuse('time', 'time_with_hourly');
        }

        // Counted and made with no other call in between.
        return $this->alone('plans', fn (): array => $this->create($input));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function create(array $input): array
    {
        if (BackupPlan::count() >= self::MAX_PLANS) {
            $this->refuse('plans', 'too_many_plans', ['max' => self::MAX_PLANS]);
        }
        $this->needsAgent();
        do {
            $key = $input['name'].'-';
            for ($i = 0; $i < 4; $i++) {
                $key .= self::SUFFIX[random_int(0, strlen(self::SUFFIX) - 1)];
            }
        } while (BackupPlan::where('key', $key)->exists());
        $data = [
            'key' => $key,
            'destination' => BackupDestination::where('status', BackupDestination::ACTIVE)->where('key', $input['destination'])->value('id')
                ?? $this->refuse('destination', 'unknown_destination'),
            'sites' => $this->ids('sites', Site::where('status', Site::ACTIVE), $input['sites'] ?? []),
            'databases' => $this->ids('databases', Database::where('status', Database::ACTIVE), $input['databases'] ?? []),
        ] + $input + self::KEEP;
        if (($errors = BackupPlan::errors($data, null)) !== []) {
            // The key is made from the name.
            if (isset($errors['key'])) {
                $errors = ['name' => $errors['key']] + $errors;
                unset($errors['key']);
            }
            throw ValidationException::withMessages($errors);
        }

        return $this->started(app(SaveBackupPlan::class)->run(new BackupPlan(['key' => $key]), $data)) + ['plan' => $key];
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
