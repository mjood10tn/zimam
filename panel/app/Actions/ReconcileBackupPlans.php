<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\BackupPlans;
use App\Agent\Exceptions\AgentException;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * Makes the panel's backup destinations and plans match the server after a
 * restore of the panel's database (D10), as ReconcileSites does for sites,
 * which it runs after: a plan's sites and databases must be rows already.
 * A destination or plan only on the server is added, one only in the panel
 * is removed, and one in both takes the server's settings. It writes rows
 * only and sends no agent command.
 *
 * The panel never held a destination's secrets (R05-D3): the S3
 * credentials and the crypt keys stay in the server's rclone.conf, and
 * "Show keys again" reads them from there. So a destination added from the
 * server works as it is, and nothing needs entering again.
 */
final class ReconcileBackupPlans
{
    /** States a row passes through while its job runs: the server's state replaces them. */
    private const PASSING = [BackupPlan::SAVING, BackupPlan::DELETING];

    /** @var list<string> */
    private array $changes = [];

    /**
     * @return list<string> what changed, as the banner lists it (D7)
     *
     * @throws AgentException when the agent's lists can't be read or aren't complete
     */
    public function run(): array
    {
        [$destinations, $plans] = self::read();
        $this->changes = [];
        DB::transaction(function () use ($destinations, $plans): void {
            $planKeys = array_column($plans, 'id');
            foreach (BackupPlan::whereNotIn('key', $planKeys)->orderBy('key')->get() as $plan) {
                $plan->delete();
                $this->changes[] = __('zimam.panel_restore.change.backup_plan_removed', ['plan' => $plan->key]);
            }
            foreach ($destinations as $server) {
                $this->destination($server);
            }
            foreach ($plans as $server) {
                $this->plan($server);
            }
            // Last, once no plan points at them any more.
            foreach (BackupDestination::whereNotIn('key', array_column($destinations, 'id'))->orderBy('key')->get() as $destination) {
                $destination->delete();
                $this->changes[] = __('zimam.panel_restore.change.backup_destination_removed', ['destination' => $destination->key]);
            }
        });

        return $this->changes;
    }

    /**
     * The server's destinations and plans, without writing anything.
     *
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     *
     * @throws AgentException
     */
    public static function read(): array
    {
        return self::lists(app(AgentClient::class)->call(new BackupPlans)->data);
    }

    /** @param array<string, mixed> $server */
    private function destination(array $server): void
    {
        $row = BackupDestination::firstOrNew(['key' => $server['id']]);
        $sftp = $server['sftp'] ?? null;
        $settings = $sftp === null
            ? self::filled($server['s3'] ?? [], ['endpoint', 'region', 'bucket', 'prefix'])
            : self::filled($sftp, ['host', 'port', 'user', 'path']);
        $row->fill([
            'type' => $server['type'],
            'host_key_fingerprint' => $sftp['host_key_fingerprint'] ?? null,
            'public_key' => ($server['public_key'] ?? '') !== '' ? $server['public_key'] : null,
        ]);
        // The same settings saved in another order are no change.
        if (! $row->exists || self::sorted(self::filled($row->settings ?? [], array_keys($row->settings ?? []))) !== self::sorted($settings)) {
            $row->settings = $settings;
        }
        if (! $row->exists || in_array($row->status, self::PASSING, true)) {
            $row->fill(['status' => BackupDestination::ACTIVE, 'last_error' => null]);
        }
        [$new, $changed] = [! $row->exists, $row->isDirty()];
        $row->save();
        $this->line('backup_destination', ['destination' => $row->key], $new, $changed);
    }

    /** @param array<string, mixed> $server */
    private function plan(array $server): void
    {
        $plan = BackupPlan::firstOrNew(['key' => $server['id']]);
        $retention = array_map('intval', ($server['retention'] ?? []) + ['keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0]);
        $plan->fill([
            'backup_destination_id' => BackupDestination::where('key', $server['destination'])->value('id'),
            'schedule' => $server['schedule'],
            'include_panel' => (bool) ($server['panel'] ?? false),
        ]);
        if (! $plan->exists || self::sorted(($plan->retention ?? []) + ['keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0]) !== self::sorted($retention)) {
            $plan->retention = ['keep_last' => $retention['keep_last'], 'keep_daily' => $retention['keep_daily'], 'keep_weekly' => $retention['keep_weekly'], 'keep_monthly' => $retention['keep_monthly']];
        }
        if (! $plan->exists || in_array($plan->status, self::PASSING, true)) {
            $plan->fill(['status' => BackupPlan::ACTIVE, 'last_error' => null]);
        }
        [$new, $changed] = [! $plan->exists, $plan->isDirty()];
        $plan->save();
        $sites = Site::whereIn('name', $server['sites'] ?? [])->pluck('id')->all();
        $databases = Database::whereIn('name', $server['databases'] ?? [])->pluck('id')->all();
        foreach ([$plan->sites()->sync($sites), $plan->databases()->sync($databases)] as $synced) {
            $changed = $changed || $synced['attached'] !== [] || $synced['detached'] !== [];
        }
        $this->line('backup_plan', ['plan' => $plan->key], $new, $changed);
    }

    /**
     * The banner's line for a row: added, updated, or none.
     *
     * @param  array<string, string>  $names
     */
    private function line(string $line, array $names, bool $new, bool $changed): void
    {
        if ($new) {
            $this->changes[] = __("zimam.panel_restore.change.{$line}_added", $names);
        } elseif ($changed) {
            $this->changes[] = __("zimam.panel_restore.change.{$line}_updated", $names);
        }
    }

    /**
     * The settings named in $keys that hold something, as the destination
     * form saves them.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function filled(array $settings, array $keys): array
    {
        return array_filter(array_intersect_key($settings, array_flip($keys)), fn ($v): bool => $v !== '' && $v !== null);
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    private static function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    /**
     * backup.plans' lists, checked for what the reconcile relies on: ids,
     * types, and plans that name a listed destination.
     *
     * @param  array<string, mixed>  $reply
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     *
     * @throws AgentException
     */
    private static function lists(array $reply): array
    {
        $destinations = $reply['destinations'] ?? null;
        $plans = $reply['plans'] ?? null;
        $ok = is_array($destinations) && array_is_list($destinations) && is_array($plans) && array_is_list($plans);
        foreach ($ok ? $destinations : [] as $d) {
            $ok = $ok && is_array($d) && is_string($d['id'] ?? null) && preg_match(BackupDestination::KEY_PATTERN, $d['id']) === 1
                && in_array($d['type'] ?? null, BackupDestination::TYPES, true)
                && is_array($d[$d['type']] ?? null);
        }
        $ids = $ok ? array_column($destinations, 'id') : [];
        foreach ($ok ? $plans : [] as $p) {
            $ok = $ok && is_array($p) && is_string($p['id'] ?? null) && preg_match(BackupDestination::KEY_PATTERN, $p['id']) === 1
                && in_array($p['destination'] ?? null, $ids, true) && is_string($p['schedule'] ?? null)
                && is_int($p['retention']['keep_last'] ?? null);
        }
        if (! $ok) {
            throw new AgentException('The backup plans list is not complete.');
        }

        return [$destinations, $plans];
    }
}
