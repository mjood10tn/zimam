<?php

namespace App\Models;

use App\Agent\AgentJobStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/** One agent job as the panel tracks it (§7.4, §7.6). */
class AgentJob extends Model
{
    /** Retrying after `busy`, before the agent accepted it (D8). */
    public const WAITING = 'waiting';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** The error code of a waiting deploy that a newer one took the place of. */
    public const SUPERSEDED = 'superseded';

    /** The error code of a waiting deploy that GitHub holds up, and of one that ended so. */
    public const GITHUB = 'github';

    /** The error code of a job that was sent and never answered. */
    public const LOST = 'unavailable';

    /**
     * Error codes that a job gets when nobody heard how it really ended, so it
     * may have done all of its work: no answer to its submit, or the panel gave
     * up on it after the agent had it. `not_found` is a job's own answer, such
     * as a deploy's for a branch that isn't there. Before v1.1.0 the panel gave
     * it too, but only sites that an AI tool made since then ask this.
     */
    public const UNHEARD = [self::LOST, 'untracked'];

    /**
     * What the agent says of a job whose process it lost (reconcile.go):
     * "unit gone", or systemd's one word for it, such as timeout or oom-kill.
     * It may have done its work first. "never started" isn't one of them, and
     * neither is a job's own failure, which has a sentence.
     */
    private const PROCESS_LOST = '/^(unit gone|[a-z]+(-[a-z]+)*)\z/';

    public const FINISHED = [self::SUCCEEDED, self::FAILED, self::CANCELLED];

    protected $fillable = [
        'agent_job_id', 'command', 'subject', 'status', 'error_code', 'error_message', 'created_by',
        'runtime_max_seconds', 'queued_at', 'started_at', 'finished_at', 'params', 'result', 'ai_connection_id',
    ];

    /**
     * A deploy's row follows its job through every change: queued after a
     * busy wait, running, the outcome, and the panel giving up (R02-D12).
     */
    protected static function booted(): void
    {
        static::updated(function (AgentJob $job): void {
            if ($job->command === 'site.deploy') {
                Deployment::follow($job);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'created_by' => 'integer',
            'ai_connection_id' => 'integer',
            'runtime_max_seconds' => 'integer',
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'params' => 'array',
            'result' => 'array',
        ];
    }

    /**
     * The job in words: what it does, then what it works on. Until the agent
     * names the subject, the record the job is about stands in.
     */
    public function title(): string
    {
        $subject = str_contains((string) $this->subject, ':') ? Str::after($this->subject, ':') : null;
        if ($this->subject === null) {
            $subject = match (true) {
                $this->related instanceof Site => $this->related->name,
                $this->related instanceof Certificate => $this->related->site?->name,
                $this->related instanceof BackupPlan => $this->related->key,
                default => null,
            };
        }
        $name = __('zimam.jobs.names')[$this->command] ?? $this->command;

        return $subject === null ? $name : "{$name} · {$subject}";
    }

    /** The site, PHP version or certificate the outcome updates (D16). */
    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    /** The AI tool that started it, also when it has been disconnected since (D8). */
    public function aiConnection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class);
    }

    /**
     * The jobs whose outcome updates the site: its own, its certificate's and
     * its databases'.
     */
    public function scopeOfSite(Builder $query, Site $site): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereMorphedTo('related', $site)
            ->orWhere(fn (Builder $query) => $query
                ->where('related_type', (new Certificate)->getMorphClass())
                ->whereIn('related_id', Certificate::query()->where('site_id', $site->id)->select('id')))
            ->orWhere(fn (Builder $query) => $query
                ->where('related_type', (new Database)->getMorphClass())
                ->whereIn('related_id', Database::query()->where('site_id', $site->id)->select('id'))));
    }

    /** With what title() and siteName() read, for a list of jobs. */
    public function scopeWithSubject(Builder $query): void
    {
        $query->with(['related' => fn (MorphTo $related) => $related->morphWith([Certificate::class => ['site'], Database::class => ['site']])]);
    }

    /** The name of the site the job is about, or null when it is about none or the site is gone. */
    public function siteName(): ?string
    {
        return match (true) {
            $this->related instanceof Site => $this->related->name,
            $this->related instanceof Certificate, $this->related instanceof Database => $this->related->site?->name,
            default => null,
        };
    }

    /** Whether a Node.js install or uninstall is under way. */
    public static function nodeWorking(): bool
    {
        return self::whereIn('command', ['node.install', 'node.uninstall'])->whereNotIn('status', self::FINISHED)->exists();
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }

    /** Whether it ended failed, but nobody heard how it really ended: it may have done all of its work. */
    public function unheard(): bool
    {
        if ($this->status !== self::FAILED) {
            return false;
        }

        return in_array($this->error_code, self::UNHEARD, true)
            || $this->error_code === 'internal' && ! $this->result && preg_match(self::PROCESS_LOST, (string) $this->error_message) === 1;
    }

    /** How long it has run so far, in seconds, or null unless it runs. */
    public function elapsed(): ?int
    {
        return $this->status === self::RUNNING && $this->started_at !== null ? (int) $this->started_at->diffInSeconds(now(), true) : null;
    }

    /** The agent accepted the job. */
    public function markQueued(string $agentJobId): void
    {
        $this->update(['agent_job_id' => $agentJobId, 'status' => self::QUEUED, 'queued_at' => now(), 'error_code' => null, 'error_message' => null]);
    }

    /** What a waiting job waits for: GitHub, with the reason, or with null the server. Not for one that ended meanwhile. */
    public function waitFor(?string $githubReason): void
    {
        self::whereKey($this->id)->where('status', self::WAITING)->update([
            'error_code' => $githubReason === null ? null : self::GITHUB,
            'error_message' => $githubReason,
        ]);
        $this->refresh();
    }

    /** Why GitHub holds the job up, or null when it doesn't wait for GitHub. */
    public function waitingForGithub(): ?string
    {
        return $this->status === self::WAITING && $this->error_code === self::GITHUB ? $this->error_message : null;
    }

    /**
     * The row of a job that hasn't ended, for a write that must not touch one
     * that has: this copy of the row may be older than its outcome.
     *
     * @return Builder<self>
     */
    public static function unfinished(self $job): Builder
    {
        return self::whereKey($job->id)->whereNotIn('status', self::FINISHED);
    }

    /** The agent reports the job queued or running, unless its end was heard meanwhile. */
    public function markRunning(AgentJobStatus $status): void
    {
        $changed = self::unfinished($this)->update([
            'status' => $status->status === self::QUEUED ? self::QUEUED : self::RUNNING,
        ] + array_filter(['subject' => $status->subject ?: null, 'started_at' => $status->startedAt]));
        $this->refresh();
        // One UPDATE on the table fires no model event, which is what moves a deploy's row.
        if ($changed > 0 && $this->command === 'site.deploy') {
            Deployment::follow($this);
        }
    }

    /** The agent reports the job ended. */
    public function markFinished(AgentJobStatus $status): void
    {
        $failed = $status->status === self::FAILED;
        $this->update([
            'status' => $status->status,
            'subject' => $status->subject ?: $this->subject,
            'error_code' => $failed ? $status->errorCode : null,
            'error_message' => $failed ? $status->message : null,
            'result' => is_array($status->result) ? $status->result : null,
            'started_at' => $status->startedAt ?? $this->started_at,
            'finished_at' => $status->finishedAt ?? now(),
        ]);
    }

    /**
     * The job ended in the panel before the agent ever had it: the owner
     * cancelled it while it waited, or a newer deploy took its place. The
     * reason shows where an error would.
     */
    public function markCancelled(string $reason, string $message): void
    {
        $this->update([
            'status' => self::CANCELLED,
            'error_code' => $reason,
            'error_message' => $message,
            'finished_at' => now(),
        ]);
    }

    /** The panel gave up on the job, or the agent refused it. */
    public function markFailed(string $errorCode, string $message): void
    {
        $this->update([
            'status' => self::FAILED,
            'error_code' => $errorCode,
            'error_message' => $message,
            'finished_at' => now(),
        ]);
    }
}
