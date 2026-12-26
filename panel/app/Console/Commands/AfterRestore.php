<?php

namespace App\Console\Commands;

use App\Actions\ReconcileBackupPlans;
use App\Actions\ReconcileSites;
use App\Actions\SyncBackupList;
use App\Actions\SyncBackupRuns;
use App\Actions\SyncMysql;
use App\Actions\SyncPhpVersions;
use App\Actions\SyncValkey;
use App\Agent\Commands\PanelRestore;
use App\Agent\Exceptions\AgentException;
use App\Agent\FileJobLogReader;
use App\Mcp\AiAccess;
use App\Mcp\OAuth\SigningKeys;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\PhpVersion;
use App\Models\ServerService;
use App\Models\Site;
use App\Models\SiteRepository;
use App\Settings\PanelSettings;
use App\Support\FirstLine;
use Closure;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings a restored panel database in line with the server (D9 step 7,
 * D10). The agent runs it right after the swap, while the panel is down and
 * its queue and scheduler are stopped, so nothing else writes the database,
 * and while its panel.restore job holds every other job off, so only reads
 * reach the agent. A non-zero exit makes the agent put the database from
 * before back.
 *
 * First no AI tool keeps its access (D3): what was disconnected since the
 * backup must not come back. When that fails, the rest still runs and the
 * exit says so.
 *
 * Then the sites, which must succeed. The existing syncs follow; one
 * that can't read its part leaves it as restored, and its page or the
 * minute's sync reads it again later. The restore is then recorded for the
 * banner (D7) and as the job's own row, which the restored copy never had.
 */
final class AfterRestore extends Command
{
    protected $signature = 'zimam:after-restore
        {job : the panel.restore job\'s id}
        {--backup= : the backup restored; none for an undo}
        {--kept= : the file the database from before is kept in}';

    protected $description = 'Bring a restored panel database in line with the server';

    /** The agent's names for kept databases: before-<UTC time>[-n].sqlite. */
    private const KEPT_PATTERN = '/^before-[0-9]{8}T[0-9]{6}Z(-[0-9]+)?\.sqlite\z/';

    public function handle(ReconcileSites $sites, PanelSettings $settings, AiAccess $ai): int
    {
        $job = (string) $this->argument('job');
        $backup = (string) $this->option('backup');
        $kept = (string) $this->option('kept');
        if (! preg_match(FileJobLogReader::JOB_ID, $job) || ($backup !== '' && ! preg_match(BackupRun::ID_PATTERN, $backup)) || ! preg_match(self::KEPT_PATTERN, $kept)) {
            $this->line('The job, backup or kept file is not valid.');

            return self::FAILURE;
        }
        // Read before the cut-off, which ends every site's setup.
        $inSetup = [];
        $cutOff = $this->aiStep('AI tools could not be disconnected', function () use ($ai, &$inSetup): void {
            $inSetup = Site::whereNotNull('ai_setup_connection_id')->pluck('id')->all();
            $ai->cutOffAll();
        });
        // Restored on another server, AI access can be on without keys.
        $this->aiStep('AI signing keys could not be made', function () use ($ai): void {
            if ($ai->enabled()) {
                SigningKeys::ensure();
            }
        });
        try {
            $changes = $sites->run($backup === '' ? null : self::keptPath($kept));
        } catch (Throwable $e) {
            $this->line('The sites could not be taken from the server: '.FirstLine::of($e));

            return self::FAILURE;
        }
        // A sync that can't reach its part is left for later (attempt());
        // anything else is a fault, and the exit says so, so the agent puts
        // the database from before back.
        // A site in setup took changes from its tool unasked, maybe after the
        // backup, so its code counts as unread (D7). After the reconcile,
        // which can make the repository's row.
        $cutOff = $this->aiStep('AI code notes could not be set', fn () => SiteRepository::whereIn('site_id', $inSetup)->whereNull('ai_changed_at')->update(['ai_changed_at' => now()])) && $cutOff;
        try {
            $changes = [...$changes, ...$this->syncs()];
        } catch (Throwable $e) {
            $this->line('The panel could not be brought in line with the server: '.FirstLine::of($e));

            return self::FAILURE;
        }

        // The agent then puts the database from before back: better that than a tool which keeps its access.
        if (! $cutOff) {
            return self::FAILURE;
        }

        $now = now()->utc();
        // An undo's file is the one the restore it undoes began in, so that restore's own row
        // is there as running, and prepare-restore has failed it as lost. It is the newest one, and it did finish.
        if ($backup === '') {
            $undone = AgentJob::where('command', PanelRestore::NAME)->where('agent_job_id', '!=', $job)->orderByDesc('id')->first();
            if ($undone !== null && (! $undone->isFinished() || $undone->error_message === __('zimam.panel_restore.lost_job'))) {
                $undone->update(['status' => AgentJob::SUCCEEDED, 'error_message' => null, 'finished_at' => $now]);
            }
        }
        AgentJob::updateOrCreate(['agent_job_id' => $job], [
            'command' => PanelRestore::NAME,
            'subject' => PanelRestore::SUBJECT,
            'status' => AgentJob::SUCCEEDED,
            'params' => $backup === '' ? ['undo' => true] : ['backup' => $backup],
            'result' => ($backup === '' ? [] : ['backup' => $backup]) + ['kept' => $kept],
            'finished_at' => $now,
        ]);
        $settings->setPanelRestore([
            'job' => $job,
            'backup' => $backup === '' ? null : $backup,
            'undo' => $backup === '',
            'date' => $now->toIso8601String(),
            'changes' => $changes,
            'kept' => $kept,
        ]);
        $this->line('Reconciled: '.count($changes).' changes.');

        return self::SUCCESS;
    }

    /** Runs one AI step. One that fails is told, and skips nothing that comes after it. */
    private function aiStep(string $failed, Closure $step): bool
    {
        try {
            $step();

            return true;
        } catch (Throwable $e) {
            $this->line("{$failed}: ".FirstLine::of($e));

            return false;
        }
    }

    /** The kept database: the agent keeps it in restore/ beside the live one, which a release has only a link to. */
    private static function keptPath(string $kept): string
    {
        return dirname((string) realpath(config('database.connections.sqlite.database'))).'/restore/'.$kept;
    }

    /**
     * The existing syncs in D10's order, with what each changed. The backup
     * destinations and plans come before the backup runs, and the runs
     * before the backup lists, since each keys on what comes before it.
     *
     * @return list<string>
     */
    private function syncs(): array
    {
        $php = fn (): array => PhpVersion::where('status', PhpVersion::INSTALLED)->orderBy('version')->pluck('version')->all();
        $services = fn (): array => ServerService::where('status', ServerService::INSTALLED)->pluck('name')->all();
        $runs = fn (): array => BackupRun::pluck('id')->all();
        [$phpBefore, $servicesBefore, $runsBefore] = [$php(), $services(), $runs()];

        $this->attempt('PHP versions', fn () => app(SyncPhpVersions::class)->run());
        $this->attempt('MySQL', fn () => app(SyncMysql::class)->run());
        $this->attempt('Valkey', fn () => app(SyncValkey::class)->run());
        $backups = [];
        $this->attempt('backup destinations and plans', function () use (&$backups): void {
            $backups = app(ReconcileBackupPlans::class)->run();
        });
        $this->attempt('backup runs', fn () => app(SyncBackupRuns::class)->run(quiet: true));
        foreach (BackupPlan::whereIn('status', [BackupPlan::ACTIVE, BackupPlan::FAILED])->orderBy('id')->get() as $plan) {
            $this->attempt("backup plan {$plan->key}", fn () => app(SyncBackupList::class)->run($plan));
        }

        $changes = [];
        [$phpAfter, $servicesAfter] = [$php(), $services()];
        foreach (array_diff($phpAfter, $phpBefore) as $version) {
            $changes[] = __('zimam.panel_restore.change.php_added', ['version' => $version]);
        }
        foreach (array_diff($phpBefore, $phpAfter) as $version) {
            $changes[] = __('zimam.panel_restore.change.php_removed', ['version' => $version]);
        }
        foreach ([ServerService::MYSQL, ServerService::VALKEY] as $name) {
            $was = in_array($name, $servicesBefore, true);
            if ($was !== in_array($name, $servicesAfter, true)) {
                $changes[] = __('zimam.panel_restore.change.service_'.($was ? 'removed' : 'added'), ['service' => __("zimam.server.{$name}")]);
            }
        }
        array_push($changes, ...$backups);
        if (($added = count(array_diff($runs(), $runsBefore))) > 0) {
            $changes[] = __('zimam.panel_restore.change.backup_runs', ['count' => $added]);
        }

        return $changes;
    }

    /** Runs one sync; one that can't read its part is left for later. */
    private function attempt(string $what, Closure $sync): void
    {
        try {
            if ($sync() === false) {
                $this->line("Left as restored, the agent couldn't read them: {$what}.");
            }
        } catch (AgentException $e) {
            $this->line("Left as restored: {$what}: ".$e->getMessage());
        }
    }
}
