<?php

namespace App\Models;

use App\Mcp\SiteSetup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deploy of a site (R02-D5). Its status follows its site.deploy job's
 * through every change, from waiting after busy to the outcome; its log is
 * the job's.
 */
class Deployment extends Model
{
    public const MANUAL = 'manual';

    public const WEBHOOK = 'webhook';

    public const URL = 'url';

    public const TRIGGERS = [self::MANUAL, self::WEBHOOK, self::URL];

    public const WAITING = AgentJob::WAITING;

    public const QUEUED = AgentJob::QUEUED;

    public const RUNNING = AgentJob::RUNNING;

    public const SUCCEEDED = AgentJob::SUCCEEDED;

    public const FAILED = AgentJob::FAILED;

    public const CANCELLED = AgentJob::CANCELLED;

    /**
     * What the agent says of a job whose process it lost (reconcile.go):
     * "unit gone", or systemd's one word for it, such as timeout or oom-kill.
     * Its release may have gone live first. "never started" isn't one of them,
     * and neither is a script's own failure, which has a sentence.
     */
    private const PROCESS_LOST = '/^(unit gone|[a-z]+(-[a-z]+)*)\z/';

    protected $fillable = [
        'site_id', 'agent_job_id', 'trigger', 'commit', 'release', 'status', 'error_message',
        'created_by', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'created_by' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, AgentJob::FINISHED, true);
    }

    /**
     * Brings the deployments of $job up to its state. A succeeded one gets
     * its release and commit. So does a failed one whose job has a result:
     * the agent keeps the result of a deploy that failed after its release
     * went live, so the row names the release that is serving. A job that
     * ended in the panel while it waited (cancelled, superseded) shows why.
     * A deploy that failed before the agent ever had it gives back the
     * deliveries of the pushes it stood for, whoever started it, so GitHub's
     * redelivery can deploy them.
     */
    public static function follow(AgentJob $job): void
    {
        foreach (self::query()->where('agent_job_id', $job->id)->get() as $deployment) {
            $result = in_array($job->status, [AgentJob::SUCCEEDED, AgentJob::FAILED], true) && is_array($job->result) ? $job->result : [];
            $deployment->update([
                'status' => $job->status,
                'started_at' => $job->started_at,
                'finished_at' => $job->finished_at,
                'error_message' => in_array($job->status, [AgentJob::FAILED, AgentJob::CANCELLED], true) ? $job->error_message : null,
                'release' => is_string($result['release'] ?? null) ? $result['release'] : $deployment->release,
                'commit' => is_string($result['commit'] ?? null) ? $result['commit'] : $deployment->commit,
            ]);
            $lost = $job->status === AgentJob::FAILED && $job->error_code === 'internal' && $result === [] && preg_match(self::PROCESS_LOST, (string) $job->error_message) === 1;
            if (filled($deployment->release) || $lost) {
                // Live, or nobody can tell, whoever started it and however the job ended: no AI tool sets the site up any more (v1.1.0, D7).
                SiteSetup::end($deployment->site);
            }
            if ($job->status === AgentJob::FAILED && $job->agent_job_id === null) {
                WebhookDelivery::forgetFor($deployment);
            }
        }
    }
}
