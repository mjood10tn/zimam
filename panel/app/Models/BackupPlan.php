<?php

namespace App\Models;

use App\Support\CronSchedule;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A backup plan (v0.5.0): which sites' files, which databases and whether
 * the panel's own database, a schedule, a retention and one destination.
 * The panel's editing copy of what backup.plan applies.
 *
 * @property array{keep_last: int, keep_daily?: int, keep_weekly?: int, keep_monthly?: int} $retention
 */
class BackupPlan extends Model
{
    public const SAVING = 'saving';

    public const ACTIVE = 'active';

    public const FAILED = 'failed';

    public const DELETING = 'deleting';

    /** R05-D7, mirroring the agent's BackupSchedule. */
    public const SCHEDULE_PATTERN = '/^(hourly|daily ([01][0-9]|2[0-3]):[0-5][0-9]|weekly (mon|tue|wed|thu|fri|sat|sun) ([01][0-9]|2[0-3]):[0-5][0-9])\z/';

    public const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]\z/';

    public const FREQUENCIES = ['hourly', 'daily', 'weekly'];

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** R05-D8's bound on every retention count. */
    public const MAX_KEEP = 365;

    public const DEFAULT_KEEP_LAST = 7;

    public const MAX_SITES = 50;

    public const MAX_DATABASES = 100;

    protected $fillable = ['key', 'backup_destination_id', 'schedule', 'retention', 'include_panel', 'status', 'last_error'];

    protected function casts(): array
    {
        return ['retention' => 'array', 'include_panel' => 'boolean'];
    }

    /**
     * Why a plan can't be saved from $data (the plan form's fields), by field;
     * $editing keeps its key. The form calls this for the key and the time;
     * its other fields have their own required, range and option rules, and
     * both must match.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => message
     */
    public static function errors(array $data, ?self $editing): array
    {
        // Every item must be one of the ids the form's list offers.
        $listed = fn (Builder $query): Closure => function (string $attribute, mixed $value, Closure $fail) use ($query): void {
            $ids = $query->pluck('id')->map(fn (int $id): string => (string) $id)->all();
            foreach ($attribute === 'destination' ? [$value] : (array) $value as $id) {
                if (! (is_int($id) || is_string($id)) || ! in_array((string) $id, $ids, true)) {
                    $fail(__('validation.in', ['attribute' => Str::lcfirst(__("zimam.backups.plans.fields.{$attribute}"))]));

                    return;
                }
            }
        };
        $frequency = $data['frequency'] ?? null;
        $rules = [];
        if ($editing === null) {
            $rules['key'] = ['bail', 'required', 'string', 'regex:'.BackupDestination::KEY_PATTERN, Rule::unique(self::class, 'key')];
        }
        $rules += [
            'destination' => ['bail', 'required', $listed(BackupDestination::query()->where('status', BackupDestination::ACTIVE))],
            'sites' => ['bail', 'nullable', 'array', 'max:'.self::MAX_SITES, $listed(Site::query()->where('status', Site::ACTIVE))],
            'databases' => ['bail', 'nullable', 'array', 'max:'.self::MAX_DATABASES, $listed(Database::query()->where('status', Database::ACTIVE))],
            'include_panel' => ['bail', 'nullable', 'boolean'],
            'frequency' => ['bail', 'required', 'string', Rule::in(self::FREQUENCIES)],
        ];
        if ($frequency === 'weekly') {
            $rules['day'] = ['bail', 'required', 'string', Rule::in(self::DAYS)];
        }
        if ($frequency !== 'hourly') {
            $rules['time'] = ['bail', 'required', 'string', 'regex:'.self::TIME_PATTERN];
        }
        foreach (['keep_last' => 1, 'keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0] as $keep => $min) {
            $rules[$keep] = ['bail', 'required', 'numeric', 'integer', "min:{$min}", 'max:'.self::MAX_KEEP];
        }
        $validator = Validator::make($data, $rules, [
            'key.regex' => __('zimam.backups.validation.key'),
            'key.unique' => __('zimam.backups.validation.key_taken'),
            'time.regex' => __('zimam.backups.validation.time'),
        ], array_map(fn (string $field): string => Str::lcfirst(__("zimam.backups.plans.fields.{$field}")), array_combine(array_keys($rules), array_keys($rules))));
        $errors = array_map(fn (array $messages): string => $messages[0], $validator->errors()->toArray());
        // The validator skips blank text, which sync() would take for an id.
        foreach (['sites', 'databases'] as $list) {
            if (isset($data[$list]) && ! is_array($data[$list])) {
                $errors[$list] = __('validation.array', ['attribute' => Str::lcfirst(__("zimam.backups.plans.fields.{$list}"))]);
            }
        }
        // The validator skips blank text too, which casts to true.
        if (is_string($data['include_panel'] ?? null) && trim($data['include_panel']) === '') {
            $errors['include_panel'] = __('validation.boolean', ['attribute' => Str::lcfirst(__('zimam.backups.plans.fields.include_panel'))]);
        }
        if (empty($data['include_panel']) && empty($data['databases']) && empty($data['sites'])) {
            $errors['sites'] = __('zimam.backups.validation.nothing');
        }

        return $errors;
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class);
    }

    public function databases(): BelongsToMany
    {
        return $this->belongsToMany(Database::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /** Its newest run. */
    public function latestRun(): HasOne
    {
        return $this->hasOne(BackupRun::class)->ofMany('backup_id', 'max');
    }

    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }

    public function hasUnfinishedJob(): bool
    {
        return $this->jobs()->whereNotIn('status', AgentJob::FINISHED)->exists();
    }

    /**
     * The plan form's fields as they are now: what its edit form starts from.
     *
     * @return array<string, mixed>
     */
    public function formData(): array
    {
        $f = explode(' ', $this->schedule);

        return [
            'key' => $this->key,
            'destination' => $this->backup_destination_id,
            'sites' => $this->sites()->pluck('sites.id')->all(),
            'databases' => $this->databases()->pluck('databases.id')->all(),
            'include_panel' => $this->include_panel,
            'frequency' => $f[0],
            'day' => $f[0] === 'weekly' ? $f[1] : 'sun',
            'time' => $f[0] === 'hourly' ? '02:00' : end($f),
            'keep_last' => $this->retention['keep_last'],
            'keep_daily' => $this->retention['keep_daily'] ?? 0,
            'keep_weekly' => $this->retention['keep_weekly'] ?? 0,
            'keep_monthly' => $this->retention['keep_monthly'] ?? 0,
        ];
    }

    /**
     * When the plan's timer runs it next, in $zone, the server's (R05-D7).
     * The timer adds up to 5 minutes at random.
     */
    public function nextRunAt(string $zone): CarbonImmutable
    {
        $f = explode(' ', $this->schedule);
        [$hour, $minute] = explode(':', end($f)) + [1 => '0'];
        $cron = match ($f[0]) {
            'daily' => (int) $minute.' '.(int) $hour.' * * *',
            'weekly' => (int) $minute.' '.(int) $hour." * * {$f[1]}",
            default => '@hourly',
        };

        return CarbonImmutable::instance(CronSchedule::parse($cron)->nextRuns(1, now($zone))[0]);
    }

    /** The schedule in words. */
    public function scheduleLabel(): string
    {
        $f = explode(' ', $this->schedule);

        return match ($f[0]) {
            'daily' => __('zimam.backups.schedule.daily_at', ['time' => $f[1]]),
            'weekly' => __('zimam.backups.schedule.weekly_at', ['day' => __("zimam.backups.schedule.days.{$f[1]}"), 'time' => $f[2]]),
            default => __('zimam.backups.schedule.hourly'),
        };
    }
}
