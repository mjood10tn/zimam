<?php

namespace App\Filament\Concerns;

use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentValidationFailed;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * What the site tabs that submit a whole list as one job share (v0.4.0,
 * R04-D3): the Workers and Schedule tabs. The using component has a
 * `$site` property.
 */
trait SubmitsSiteJobs
{
    /** Disabled while the agent is down or the site can't take a job, with why; $blocker adds a reason. */
    private function guarded(Action $action, ?Closure $blocker = null): Action
    {
        return AgentHealth::guard($action, fn (Action $action): ?string => $this->site->jobBlocker() ?? ($blocker === null ? null : $action->evaluate($blocker)));
    }

    /**
     * Submits a job of the site's through $send; false after saying why it
     * wasn't taken.
     */
    private function submit(Closure $send, string $refused): bool
    {
        if (! app(AgentHealth::class)->isReachable()) {
            Notification::make()->title(__('zimam.agent.paused'))->warning()->send();

            return false;
        }
        if (($blocker = $this->site->jobBlocker()) !== null) {
            Notification::make()->title($blocker)->warning()->send();

            return false;
        }
        try {
            $send();
        } catch (Halt) {
            return false;
        } catch (AgentValidationFailed $e) {
            $fields = [];
            foreach ($e->fields() as $field => $message) {
                $fields[] = "{$field}: {$message}";
            }
            Notification::make()->title($refused)->body(implode("\n", $fields))->danger()->send();

            return false;
        } catch (AgentException $e) {
            Notification::make()->title($refused)->body($e->getMessage())->danger()->send();

            return false;
        }

        return true;
    }
}
