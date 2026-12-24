<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A GitHub delivery already handled, kept 24 hours so a redelivery deploys
 * once (R02-D11). Each push leaves two rows: one for GitHub's delivery id,
 * and one for the signed body, since the id is a header the signature
 * doesn't cover and a replay can change it.
 */
class WebhookDelivery extends Model
{
    /** How long a delivery id is remembered. */
    public const KEEP_HOURS = 24;

    /** How long before its deployment row a delivery may have been recorded: one submit to the agent. */
    public const FORGET_WINDOW_SECONDS = 60;

    /**
     * What a push to the site is remembered by: its delivery id, and its
     * body whatever id came with it. The site is part of both, since two
     * sites may deploy one repository. Both are hashed, so the longest id
     * fits the column.
     *
     * @return list<string>
     */
    public static function keys(int $siteId, string $delivery, string $body): array
    {
        return ["{$siteId}:id:".hash('sha256', $delivery), "{$siteId}:body:".hash('sha256', $body)];
    }

    /**
     * Whether a row from before v0.9.2, which has no site in its key, stands
     * for this push to the site. The check stays: a panel restore can bring
     * such rows back at any time.
     */
    public static function keptWithoutSite(int $siteId, string $delivery, string $body): bool
    {
        return self::query()
            ->where('site_id', $siteId)
            ->whereIn('delivery_id', [$delivery, 'sha256:'.hash('sha256', $body)])
            ->exists();
    }

    /**
     * Forgets the deliveries $deployment stood for, which never ran, so
     * GitHub's redelivery isn't answered as a duplicate: the one that started
     * it, those of the waiting deploys it took the place of, and every later
     * one, since a push that finds a deploy waiting starts none. The table
     * has no link to the deployments, so they are the site's since the moment
     * before the first of those rows was made. Another delivery of that
     * minute goes too, which at worst lets it be redelivered: the agent
     * refuses a commit older than the live one.
     */
    public static function forgetFor(Deployment $deployment): void
    {
        $first = Deployment::query()
            ->where('site_id', $deployment->site_id)
            ->whereHas('agentJob', fn ($job) => $job->where('error_code', AgentJob::SUPERSEDED)->where('finished_at', '>=', $deployment->agentJob->created_at))
            ->oldest('id')
            ->first() ?? $deployment;
        self::query()
            ->where('site_id', $deployment->site_id)
            ->where('received_at', '>=', $first->created_at->copy()->subSeconds(self::FORGET_WINDOW_SECONDS))
            ->delete();
    }

    public $timestamps = false;

    protected $fillable = ['delivery_id', 'site_id', 'received_at'];

    protected function casts(): array
    {
        return ['received_at' => 'immutable_datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
