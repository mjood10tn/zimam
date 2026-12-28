<?php

namespace App\Actions;

use App\Agent\Commands\DbDrop;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\Database;
use Filament\Support\Exceptions\Halt;

/** Submits db.drop, the row marked dropping until the outcome; a refusal marks it active again. */
final class DropDatabase
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Database $row): AgentJob
    {
        $row->update(['status' => Database::DROPPING, 'last_error' => null]);
        try {
            return $this->submit->run(new DbDrop($row->site->name, $row->name), $row);
        } catch (AgentException|Halt $e) {
            $row->update(['status' => Database::ACTIVE]);

            throw $e;
        }
    }
}
