<?php

namespace App\Actions;

use App\Agent\Commands\PhpDefault;
use App\Agent\Commands\PhpInstall;
use App\Agent\Commands\PhpUninstall;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\PhpVersion;
use Filament\Support\Exceptions\Halt;

/**
 * Submits the php.* jobs, the version's row marked until the outcome; a
 * refusal puts the row back. The caller says which versions may be installed
 * and checks PhpVersion::uninstallBlocker().
 */
final class ManagePhp
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function install(string $version): AgentJob
    {
        $row = PhpVersion::firstOrNew(['version' => $version]);
        $previous = $row->exists ? $row->status : null;
        $row->fill(['status' => PhpVersion::INSTALLING])->save();
        try {
            return $this->submit->run(new PhpInstall($version), $row);
        } catch (AgentException|Halt $e) {
            $previous === null ? $row->delete() : $row->update(['status' => $previous]);

            throw $e;
        }
    }

    public function uninstall(PhpVersion $row): AgentJob
    {
        $row->update(['status' => PhpVersion::UNINSTALLING]);
        try {
            return $this->submit->run(new PhpUninstall($row->version), $row);
        } catch (AgentException|Halt $e) {
            $row->update(['status' => PhpVersion::INSTALLED]);

            throw $e;
        }
    }

    public function setDefault(PhpVersion $row): AgentJob
    {
        return $this->submit->run(new PhpDefault($row->version), $row);
    }
}
