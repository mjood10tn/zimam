<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** A site's Let's Encrypt certificate (§7.6, §10). The agent renews it; the panel learns new expiry dates through security.check. */
class Certificate extends Model
{
    public const ISSUING = 'issuing';

    public const ISSUED = 'issued';

    public const FAILED = 'failed';

    /** How close to its end a certificate is a warning (§9.7). */
    public const WARN_DAYS = 14;

    protected $fillable = ['status', 'expires_at', 'last_error'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime'];
    }

    /** Whole days until it ends, counting a started one: 0 once it has ended. */
    public function daysLeft(): int
    {
        $now = CarbonImmutable::now();

        return $this->expires_at->lte($now) ? 0 : (int) max(1, ceil($now->diffInHours($this->expires_at) / 24));
    }

    /** How bad its state is: critical once it failed or ended, warning close to its end, null otherwise. */
    public function severity(): ?string
    {
        return match (true) {
            $this->status === self::FAILED, $this->status === self::ISSUED && $this->daysLeft() === 0 => 'critical',
            $this->status === self::ISSUED && $this->daysLeft() <= self::WARN_DAYS => 'warning',
            default => null,
        };
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** The cert.issue jobs whose outcome updates this certificate. */
    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }
}
