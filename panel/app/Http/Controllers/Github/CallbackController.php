<?php

namespace App\Http\Controllers\Github;

use App\Filament\Pages\Github;
use App\Github\ConnectFailed;
use App\Github\ManifestFlow;
use App\Http\Middleware\TakeGithubCode;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Where GitHub sends the owner after making the app. The answer is always a redirect. */
final class CallbackController
{
    public function __invoke(Request $request, ManifestFlow $flow): RedirectResponse
    {
        [$code, $state] = $request->attributes->get(TakeGithubCode::ATTRIBUTE);
        try {
            $connection = $flow->finish($code, $state);
        } catch (ConnectFailed $e) {
            Notification::make()
                ->title(__('zimam.github.failed.title'))
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->actions($e->link === null ? [] : [Action::make('open')->label(__('zimam.github.failed.open'))->url($e->link, shouldOpenInNewTab: true)])
                ->send();

            return redirect()->to(Github::getUrl());
        }

        // Next, the owner chooses the repositories on GitHub.
        return redirect()->away($connection->installUrl());
    }
}
