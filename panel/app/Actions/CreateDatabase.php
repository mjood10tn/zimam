<?php

namespace App\Actions;

use App\Agent\Commands\DbCreate;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;

/**
 * Submits db.create for the site's database $suffix, its row marked creating
 * until the outcome. A refusal removes the row. Database::newNameError() and
 * Database::SUFFIX_PATTERN check the name first.
 */
final class CreateDatabase
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Site $site, string $suffix): AgentJob
    {
        $name = Database::prefixFor($site->name).$suffix;
        // A failed create left a row behind: trying again takes it over.
        $row = Database::firstOrNew(['name' => $name]);
        $row->fill(['site_id' => $site->id, 'size_bytes' => 0, 'status' => Database::CREATING, 'last_error' => null])->save();
        try {
            return $this->submit->run(new DbCreate($site->name, $name), $row);
        } catch (AgentException|Halt $e) {
            $row->delete();

            throw $e;
        }
    }
}
