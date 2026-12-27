<?php

namespace App\Console\Commands;

use App\Models\AgentJob;
use App\Models\SetupToken;
use App\Models\User;
use App\Support\FirstLine;
use App\Support\RestoreConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
            // Nothing sends a job from this copy any more, and nobody will hear how one ended. Any of them, one
            // waiting for the agent too, may have run after the backup, which the lost code says (AgentJob::unheard()).
            $connection->table((new AgentJob)->getTable())
                ->whereIn('status', [AgentJob::WAITING, AgentJob::QUEUED, AgentJob::RUNNING])
                ->update([
                    'status' => AgentJob::FAILED,
                    'error_code' => AgentJob::LOST,
                    'error_message' => __('zimam.panel_restore.lost_job'),
                    'finished_at' => now(),
                ]);
            $connection->table((new SetupToken)->getTable())->whereNull('used_at')->delete();
            // Ends the logins "Remember me" keeps too, as emptying the sessions ends the others.
            $connection->table((new User)->getTable())->update(['remember_token' => Str::random(60)]);
        });
    }
}
