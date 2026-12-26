<?php

namespace App\Actions;

use App\Agent\Commands\MysqlInstall;
use App\Agent\Commands\ValkeyInstall;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\ServerService;
use Filament\Support\Exceptions\Halt;

/**
 * Submits the install of MySQL or Valkey, the service's row marked installing
 * until the outcome; a refusal puts the row back as it was.
 */
final class InstallService
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param string $name ServerService::MYSQL or ServerService::VALKEY */
    public function run(string $name): AgentJob
    {
        $command = match ($name) {
            ServerService::MYSQL => new MysqlInstall,
            ServerService::VALKEY => new ValkeyInstall,
        };
        $row = ServerService::firstOrNew(['name' => $name]);
        $previous = $row->exists ? $row->only(['status', 'last_error']) : null;
        $row->fill(['status' => ServerService::INSTALLING, 'last_error' => null])->save();
        try {
            return $this->submit->run($command, $row);
        } catch (AgentException|Halt $e) {
            $previous === null ? $row->delete() : $row->update($previous);

            throw $e;
        }
    }
}
