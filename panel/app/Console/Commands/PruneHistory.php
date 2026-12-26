<?php

namespace App\Console\Commands;

use App\Models\AgentAction;
use App\Models\AgentJob;
use App\Models\BackupRun;
use App\Models\NotificationState;
use App\Models\Site;
use App\Models\SiteRepository;
use App\Models\WebhookDelivery;
use App\Settings\PanelSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps agent_jobs for the log retention period and agent_actions, the
 * panel's copy of the audit log, for the audit log's own (§7.1, D24). A
 * deployment goes with its job. GitHub delivery ids are kept 24 hours
 * (R02-D11). Scheduled daily.
 */
final class PruneHistory extends Command
{
    /** What says which code a site ran. */
    private const CODE = ['site.repo', 'site.deploy'];

    /** How many of each of these a site keeps past their time: a deploy's row holds its script, up to 64 KiB. */
    public const UNREAD_KEPT = 200;

    protected $signature = 'zimam:prune-history';

    protected $description = 'Delete job history older than the log retention period, agent actions older than the audit retention period, and webhook deliveries older than a day';

    public function handle(PanelSettings $settings): int
    {
        $before = now()->subDays($settings->logRetentionDays());

        // A job still waiting or tracked stays, however old. Its deployment
        // row, if it has one, goes with it (cascade). So does the code that an
        // AI tool chose for a site, until the owner has read it: only these
        // jobs know it (App\Mcp\SiteCode).
        $finished = fn (): Builder => AgentJob::query()->whereIn('status', AgentJob::FINISHED)->where('created_at', '<', $before);
        $unread = SiteRepository::query()->whereNotNull('ai_changed_at')->pluck('site_id')->all();
        $jobs = $finished()
            ->whereNot(fn ($q) => $q->whereIn('command', self::CODE)->where('related_type', (new Site)->getMorphClass())->whereIn('related_id', $unread))
            ->delete();
        foreach ($unread as $site) {
            // Each command by itself, or many deploys would push out the one job that says which repository they ran.
            foreach (self::CODE as $command) {
                $kept = fn (): Builder => $finished()->where('command', $command)->where('related_type', (new Site)->getMorphClass())->where('related_id', $site);
                $last = $kept()->orderByDesc('id')->skip(self::UNREAD_KEPT)->value('id');
                $jobs += $last === null ? 0 : $kept()->where('id', '<=', $last)->delete();
            }
        }
        $actionsBefore = now()->subDays($settings->auditRetentionDays());
        $actions = AgentAction::query()->where('created_at', '<', $actionsBefore)->delete();
        $deliveries = WebhookDelivery::query()->where('received_at', '<', now()->subHours(WebhookDelivery::KEEP_HOURS))->delete();
        // Only backup runs that left nothing: any other goes with its backup,
        // in zimam:sync-backup-lists. An event's debounce row once it can't
        // repeat: cleared, or one that only notifies once (R05-D12).
        BackupRun::query()->leftNothing()->where('started_at', '<', $before)->delete();
        NotificationState::query()->where('last_sent_at', '<', $before)
            ->where(fn ($q) => $q->whereNotNull('cleared_at')->orWhere(fn ($q) => $q->where('event_key', 'not like', 'warning:%')->where('event_key', 'not like', 'agent:%')))
            ->delete();

        $this->line("Deleted {$jobs} jobs from before {$before->toDateTimeString()}, {$actions} agent actions from before {$actionsBefore->toDateTimeString()} and {$deliveries} webhook deliveries.");

        return self::SUCCESS;
    }
}
