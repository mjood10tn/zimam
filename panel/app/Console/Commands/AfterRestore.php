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
use App\Support\RestoreConnection;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;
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
 * exit says so. Which code an AI tool chose and the owner never read (D7)
 * is carried over from the database of just before, by the site's name.
 *
 * Then the sites, which must succeed. The existing syncs follow; one
 * that can't read its part leaves it as restored, and its page or the
 * minute's sync reads it again later. The restore is then recorded for the
 * banner (D7) and as the job's own row, which the restored copy never had.
 *
 * With --by-hand the owner runs it, from the recovery guide, after putting a
 * database in place themselves while the panel is down. It then does the two
 * AI steps on that database and nothing else: no job, and nothing is asked of
 * the agent.
 */
final class AfterRestore extends Command
{
    protected $signature = 'zimam:after-restore
        {job? : the panel.restore job\'s id; none with --by-hand}
        {--backup= : the backup restored; none for an undo}
        {--kept= : the file the database from before is kept in}
        {--by-hand : only disconnect the AI tools and mark the code they chose}';

    protected $description = 'Bring a restored panel database in line with the server';

    /** @var list<string> what the syncs left as restored: said after what failed, as the agent shows the first line only */
    private array $left = [];

    /** The agent's names for kept databases: before-<UTC time>[-n].sqlite. */
    private const KEPT_PATTERN = '/^before-[0-9]{8}T[0-9]{6}Z(-[0-9]+)?\.sqlite\z/';

    public function handle(ReconcileSites $sites, PanelSettings $settings, AiAccess $ai): int
    {
        $this->left = [];
        $job = (string) $this->argument('job');
        $backup = (string) $this->option('backup');
        $kept = (string) $this->option('kept');
        if ($this->option('by-hand')) {
            return $this->byHand($ai, $kept);
        }
        if (! preg_match(FileJobLogReader::JOB_ID, $job) || ($backup !== '' && ! preg_match(BackupRun::ID_PATTERN, $backup)) || ! preg_match(self::KEPT_PATTERN, $kept)) {
            $this->line('The job, backup or kept file is not valid.');

            return self::FAILURE;
        }
        // Read before the cut-off, which ends every site's setup, and before the reconcile, which makes rows.
        $inSetup = [];
        $rows = [];
        $failed = [];
        $this->aiStep($failed, 'AI tools could not be disconnected', function () use ($ai, &$inSetup, &$rows): void {
            $inSetup = Site::whereNotNull('ai_setup_connection_id')->pluck('id')->all();
            $rows = SiteRepository::pluck('id')->all();
            $ai->cutOffAll();
        });
        try {
            $changes = $sites->run($backup === '' ? null : self::keptPath($kept));
        } catch (Throwable $e) {
            return $this->failure('The sites could not be taken from the server: '.FirstLine::of($e), $failed);
        }
        // After the reconcile, which can make the repository's row.
        $this->aiStep($failed, 'AI code notes could not be set', fn () => self::markUnread(self::keptPath($kept), $inSetup, $rows));
        // A sync that can't reach its part is left for later (attempt());
        // anything else is a fault, and the exit says so, so the agent puts
        // the database from before back.
        try {
            $changes = [...$changes, ...$this->syncs()];
        } catch (Throwable $e) {
            return $this->failure('The panel could not be brought in line with the server: '.FirstLine::of($e), $failed);
        }

        // The agent then puts the database from before back: better that than a tool which keeps its access.
        if ($failed !== []) {
            return $this->failure(array_shift($failed), $failed);
        }

        $now = now()->utc();
        // An undo's file is the one the restore it undoes began in, so that restore's own row
        // is there as running, and prepare-restore has failed it as lost. It is the newest one, and it did finish.
        if ($backup === '') {
            $undone = AgentJob::where('command', PanelRestore::NAME)->where('agent_job_id', '!=', $job)->orderByDesc('id')->first();
            if ($undone !== null && (! $undone->isFinished() || $undone->error_message === __('zimam.panel_restore.lost_job'))) {
                $undone->update(['status' => AgentJob::SUCCEEDED, 'error_code' => null, 'error_message' => null, 'finished_at' => $now]);
            }
        }
        AgentJob::updateOrCreate(['agent_job_id' => $job], [
            'command' => PanelRestore::NAME,
            'subject' => PanelRestore::SUBJECT,
            'status' => AgentJob::SUCCEEDED,
            'error_code' => null,
            'error_message' => null,
            'params' => $backup === '' ? ['undo' => true] : ['backup' => $backup],
            'result' => ($backup === '' ? [] : ['backup' => $backup]) + ['kept' => $kept],
            'finished_at' => $now,
        ]);
        // Restored on another server, AI access can be on without keys. Last, and reported: the agent drops the
        // output of a restore that succeeds, and nothing else makes the keys until AI access is turned on again.
        try {
            if ($ai->enabled()) {
                SigningKeys::ensure();
            }
        } catch (Throwable $e) {
            report($e);
            $changes[] = __('zimam.panel_restore.change.ai_keys');
        }
        $settings->setPanelRestore([
            'job' => $job,
            'backup' => $backup === '' ? null : $backup,
            'undo' => $backup === '',
            'date' => $now->toIso8601String(),
            'changes' => $changes,
            'kept' => $kept,
        ]);
        $this->sayLeft();
        $this->line('Reconciled: '.count($changes).' changes.');

        return self::SUCCESS;
    }

    /** The AI steps alone, for a database the owner put in place (--by-hand). */
    private function byHand(AiAccess $ai, string $kept): int
    {
        if (! preg_match(self::KEPT_PATTERN, $kept)) {
            $this->line('The kept file is not valid.');

            return self::FAILURE;
        }
        $inSetup = [];
        $failed = [];
        $this->aiStep($failed, 'AI tools could not be disconnected', function () use ($ai, &$inSetup): void {
            $inSetup = Site::whereNotNull('ai_setup_connection_id')->pluck('id')->all();
            $ai->cutOffAll();
        });
        // No reconcile made any row here, so every repository is looked at.
        $this->aiStep($failed, 'AI code notes could not be set', fn () => self::markUnread(self::keptPath($kept), $inSetup, []));
        if ($failed !== []) {
            return $this->failure(array_shift($failed), $failed);
        }
        $this->line('Every AI tool is disconnected.');

        return self::SUCCESS;
    }

    /**
     * Runs one AI step. One that fails skips nothing that comes after it, and
     * is told at the end: the agent shows the first line only.
     *
     * @param  list<string>  $failed
     */
    private function aiStep(array &$failed, string $what, Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $failed[] = "{$what}: ".FirstLine::of($e);
        }
    }

    /** @param  list<string>  $also */
    private function failure(string $first, array $also): int
    {
        foreach ([$first, ...$also] as $line) {
            $this->line($line);
        }
        $this->sayLeft();

        return self::FAILURE;
    }

    private function sayLeft(): void
    {
        foreach ($this->left as $line) {
            $this->line($line);
        }
    }

    /**
     * Marks as unread the code of each site that an AI tool may have chosen
     * since the backup (D7): those in setup, then or now, those the database
     * of just before had marked, and a repository that the reconcile had to
     * make (with --by-hand, any repository) although that database knew the
     * site with another one. When that database can't be read, every
     * repository made new: a wrong note costs one click, a missing one can
     * cost the secrets. Never clears a mark.
     *
     * @param  list<int>  $inSetup  the sites in setup in the restored data
     * @param  list<int>  $rows  the repository rows it had; none with --by-hand
     */
    private static function markUnread(string $path, array $inSetup, array $rows): void
    {
        $before = self::codeHistory($path);
        $names = [];
        foreach ($before ?? [] as $site) {
            if (($site->ai_changed_at ?? $site->ai_setup_connection_id ?? null) !== null) {
                $names[] = $site->name;
            }
        }
        $made = [];
        foreach (SiteRepository::whereNotIn('id', $rows)->with('site')->get() as $row) {
            $keptSite = $before[$row->site->name] ?? null;
            if ($before === null || $keptSite?->repository !== null && ! $row->isFor($keptSite->repository, $keptSite->github_repository_id ?? null)) {
                $made[] = $row->id;
            }
        }
        SiteRepository::whereNull('ai_changed_at')
            ->where(fn ($query) => $query->whereIn('site_id', [...$inSetup, ...Site::whereIn('name', $names)->pluck('id')->all()])->orWhereIn('id', $made))
            ->update(['ai_changed_at' => now()]);
    }

    /**
     * What the database of just before says of each site's code, by name: its
     * repository, with GitHub's id if it has one, and the two AI marks. Empty
     * for one from before AI access, null when it can't be read, as when it
     * has no repository table at all: an empty file opens without an error.
     *
     * @return array<string, stdClass>|null
     */
    private static function codeHistory(string $path): ?array
    {
        try {
            $db = RestoreConnection::open($path, readOnly: true);
            $schema = Schema::connection($db);
            if (! $schema->hasColumn('site_repositories', 'ai_changed_at')) {
                return $schema->hasTable('site_repositories') ? [] : null;
            }
            // One from before v1.2.0 has no ids.
            $githubColumns = $schema->hasColumn('site_repositories', 'github_repository_id') ? ['site_repositories.github_repository_id'] : [];

            return DB::connection($db)->table('sites')
                ->leftJoin('site_repositories', 'site_repositories.site_id', '=', 'sites.id')
                ->get(['sites.name', 'sites.ai_setup_connection_id', 'site_repositories.repository', 'site_repositories.ai_changed_at', ...$githubColumns])
                ->keyBy('name')->all();
        } catch (Throwable) {
            return null;
        } finally {
            DB::purge(RestoreConnection::NAME);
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
                $this->left[] = "Left as restored, the agent couldn't read them: {$what}.";
            }
        } catch (AgentException $e) {
            $this->left[] = "Left as restored: {$what}: ".$e->getMessage();
        }
    }
}
