<?php

namespace App\Livewire;

use App\Models\ZimamUpgrade;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * An upgrade's or rollback's progress (R07-D7): its status and live log
 * (JobLog reads the log file, which survives the agent's restart). While
 * the panel itself restarts its requests fail; the page then polls /up and
 * reloads once the new panel answers, finding the upgrade again by its row.
 */
class UpgradeProgress extends Component
{
    public ZimamUpgrade $upgrade;

    public function render(): View
    {
        $this->upgrade->refresh();

        return view('livewire.upgrade-progress');
    }
}
