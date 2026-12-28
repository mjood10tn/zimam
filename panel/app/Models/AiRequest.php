<?php

namespace App\Models;

use App\Mcp\ToolCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A change an AI tool asked for, which only the owner can approve (D6). */
class AiRequest extends Model
{
    use HasUlids;

    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const EXPIRED = 'expired';

    /** The tool was disconnected, or lost the permission, while the request waited. */
    public const ENDED = 'ended';

    public const FAILED = 'failed';

    protected $fillable = [
        'ai_connection_id', 'target_type', 'target_id', 'tool', 'arguments', 'status',
        'expires_at', 'decided_at', 'agent_job_id', 'error',
    ];

    /** The ULID is the address the owner gets; the key stays a number. */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'ai_connection_id' => 'integer',
            'target_id' => 'integer',
            'agent_job_id' => 'integer',
            'arguments' => 'array',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** The row the request is about, when it has one. */
    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    /** The tool that asked. */
    public function aiConnection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class);
    }

    /** The job the approval started, if it needed one. */
    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class);
    }

    /**
     * Those the owner can still decide: open, and their hour isn't over.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', self::OPEN)->where('expires_at', '>', now());
    }

    /** Its status, also right after its hour: nothing marks it then. */
    public function state(): string
    {
        return $this->status === self::OPEN && $this->expires_at <= now() ? self::EXPIRED : $this->status;
    }

    /** What it asks for, in Zimam's words. */
    public function title(): string
    {
        return ToolCatalog::kind($this->tool) === null ? $this->tool : __("zimam.ai.tools.{$this->tool}.title");
    }

    /** The site it is about, by the name it was asked for: the site itself may be gone. */
    public function siteName(): ?string
    {
        $named = $this->arguments['site'] ?? null;

        return is_string($named) ? $named : $this->target?->site?->name;
    }
}
