<?php

namespace App\Console\Commands;

use App\Agent\Commands\PanelRestore;
use App\Models\AgentJob;
use App\Models\SetupToken;
use App\Support\FirstLine;
use App\Support\RestoreConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Brings a checked copy of the panel's database up to date and cleans it
 * (spec D9 step 4). Only the copy is touched. Work and state of the past is
 * emptied so that, for example, an old queued SubmitAgentJob can never send a
 * past command such as a destroy.
 */
final class PrepareRestore extends Command
{
    protected $signature = 'zimam:prepare-restore {path : absolute path of the copy}';

    protected $description = 'Migrate a copy of the panel database and clear its past work';

    private const EMPTIED = ['jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks', 'sessions'];

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->line('The copy does not exist.');

            return self::FAILURE;
        }
        try {
            $db = RestoreConnection::open($path);
            if (! RestoreConnection::onlyTablesAndIndexes($db)) {
                $this->line('The copy holds more than tables and indexes.');

                return self::FAILURE;
            }
            $output = new BufferedOutput;
            if (Artisan::call('migrate', ['--force' => true, '--database' => $db], $output) !== 0) {
                $this->line('The migration failed: '.trim($output->fetch()));

                return self::FAILURE;
            }
            if (! RestoreConnection::schemaWithinLive($db)) {
                $this->line('The copy has a foreign key or generated column the panel does not.');

                return self::FAILURE;
            }
            $this->clean($db);
        } catch (Throwable $e) {
            $this->line(FirstLine::of($e));

            return self::FAILURE;
        } finally {
            DB::purge(RestoreConnection::NAME);
        }
        $this->line('Prepared.');

        return self::SUCCESS;
    }

    private function clean(string $db): void
    {
        $schema = Schema::connection($db);
        $connection = DB::connection($db);
        $connection->transaction(function () use ($schema, $connection): void {
            foreach (self::EMPTIED as $table) {
                if ($schema->hasTable($table)) {
                    $connection->table($table)->delete();
                }
            }
            // A job that was waiting for the agent never was sent, and now never will be.
            // A panel.restore row is the exception: on the file an undo keeps, it is the
            // restore that put it there, which afterRestore marks itself.
            $connection->table((new AgentJob)->getTable())
                ->whereIn('status', [AgentJob::WAITING, AgentJob::QUEUED, AgentJob::RUNNING])
                ->where('command', '!=', PanelRestore::NAME)
                ->update([
                    'status' => AgentJob::FAILED,
                    'error_message' => __('zimam.panel_restore.lost_job'),
                    'finished_at' => now(),
                ]);
            $connection->table((new SetupToken)->getTable())->whereNull('used_at')->delete();
        });
    }
}
