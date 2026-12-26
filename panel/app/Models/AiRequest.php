<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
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
}
