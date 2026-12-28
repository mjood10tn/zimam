<?php

namespace App\Models;

use App\Support\CronSchedule;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * One cron job of a site (v0.4.0, R04-D5): a command that runs as the site
 * user on a schedule. The id pattern and limits mirror the agent's
 * CronJobSpec, anchored with \z; the command rules are the workers' (the
 * agent's OwnerCommand).
 */
class SiteCronJob extends Model
{
    /** Saved and sent; the outcome marks it active or failed. */
    public const APPLYING = 'applying';

    /** Left out of the submitted list: the row goes once the job succeeds. */
    public const REMOVING = 'removing';

    public const ACTIVE = 'active';

    public const FAILED = 'failed';

    public const ID_PATTERN = SiteWorker::ID_PATTERN;

    /** The id of the Laravel scheduler's script, which no job may take. */
    public const RESERVED_ID = 'scheduler';

    /** OQ3's cap: cron jobs per site. */
    public const MAX_JOBS = 50;

    protected $fillable = ['job_id', 'schedule', 'command', 'enabled', 'status'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Why a cron job of $site can't be saved from $data (the Schedule tab's
     * fields), by field; $editing keeps its id. The form calls this too; its
     * fields keep their own required, length and range rules, and both must
     * match.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => message
     */
    public static function errors(#[SensitiveParameter] array $data, Site $site, ?self $editing): array
    {
        $rules = [];
        if ($editing === null) {
            $rules['job_id'] = ['bail', 'required', 'string', 'max:16', 'regex:'.self::ID_PATTERN, function (string $attribute, mixed $value, Closure $fail) use ($site): void {
                if ($value === self::RESERVED_ID) {
                    $fail(__('zimam.schedule.validation.job_id_reserved'));
                } elseif ($site->cronJobs()->where('job_id', $value)->exists()) {
                    $fail(__('zimam.schedule.validation.job_id_taken'));
                }
            }];
        }
        $rules += [
            'schedule' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (($error = CronSchedule::error($value)) !== null) {
                    $fail($error);
                }
            }],
            'command' => ['bail', 'required', 'string', function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void {
                if (($error = self::commandError($value)) !== null) {
                    $fail($error);
                }
            }],
            'enabled' => ['sometimes', 'boolean'],
        ];
        $validator = Validator::make($data, $rules, [
            'job_id.regex' => __('zimam.schedule.validation.job_id'),
        ], array_map(fn (string $field): string => Str::lcfirst(__("zimam.schedule.fields.{$field}")), array_combine(array_keys($rules), array_keys($rules))));
        $errors = array_map(fn (array $messages): string => $messages[0], $validator->errors()->toArray());
        // The validator skips blank text, which casts to true.
        if (is_string($data['enabled'] ?? null) && trim($data['enabled']) === '') {
            $errors['enabled'] = __('validation.boolean', ['attribute' => Str::lcfirst(__('zimam.schedule.fields.enabled'))]);
        }

        return $errors;
    }

    /** The agent's OwnerCommand checks: null when $command can be saved. */
    public static function commandError(#[SensitiveParameter] string $command): ?string
    {
        return SiteWorker::commandError($command);
    }

    /** @return list<DateTimeInterface> the next $count runs, in the server's zone */
    public function nextRuns(int $count, string $zone): array
    {
        return CronSchedule::parse($this->schedule)->nextRuns($count, now()->setTimezone($zone));
    }

    /**
     * The job as site.cron takes it (CronJobSpec).
     *
     * @return array{id: string, schedule: string, command: string, enabled: bool}
     */
    public function spec(): array
    {
        return ['id' => $this->job_id, 'schedule' => $this->schedule, 'command' => $this->command, 'enabled' => $this->enabled];
    }
}
