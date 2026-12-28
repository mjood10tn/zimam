<?php

namespace App\Filament\Pages;

use App\Actions\InstallService;
use App\Actions\SyncValkey;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Agent\ServerStatus;
use App\Filament\Concerns\StatesService;
use App\Filament\NavigationGroup;
use App\Models\ServerService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Valkey: install it, and see how the install went. Each site's own Valkey
 * user is on the site's Cache tab. The row is synced with the agent on every
 * load, and the agent's answer is the truth.
 */
class Cache extends Page
{
    use StatesService;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Server;

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('zimam.cache.title');
    }

    public function getTitle(): string
    {
        return __('zimam.cache.title');
    }

    public function mount(): void
    {
        if (app(AgentHealth::class)->isReachable()) {
            app(SyncValkey::class)->run();
        }
    }

    /** Whether Valkey is on the server, as the agent last said. */
    public function valkeyInstalled(): bool
    {
        return ServerService::isInstalled(ServerService::VALKEY);
    }

    /** Whether the agent couldn't say if Valkey is installed, and the panel has no row that does. */
    public function valkeyUnknown(): bool
    {
        return ServerStatus::current()?->serviceUnknown(ServerService::VALKEY) === true && ! $this->valkeyInstalled();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->serviceSheet(ServerService::VALKEY, 6379, 'cache')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            AgentHealth::guard(
                Action::make('install')
                    ->label(__('zimam.cache.install.label'))
                    ->visible(fn (): bool => ! $this->valkeyInstalled() && ! $this->valkeyUnknown() && ServerService::named(ServerService::VALKEY)?->status !== ServerService::INSTALLING)
                    ->requiresConfirmation()
                    ->modalHeading(__('zimam.cache.install.heading'))
                    ->modalDescription(__('zimam.cache.install.description'))
                    ->modalSubmitActionLabel(__('zimam.cache.install.submit'))
                    ->action(fn () => $this->install()),
            ),
        ];
    }

    /**
     * A refusal shows the agent's words; an unreachable agent halts, after
     * SubmitAgentCommand has told the user. InstallService undoes the row.
     */
    private function install(): void
    {
        try {
            app(InstallService::class)->run(ServerService::VALKEY);
        } catch (AgentException $e) {
            Notification::make()
                ->title($e instanceof AgentValidationFailed && $e->fields() !== [] ? implode(' ', $e->fields()) : $e->getMessage())
                ->danger()
                ->send();

            return;
        }
        Notification::make()->title(__('zimam.cache.install.submitted'))->body(__('zimam.databases.submitted_body'))->success()->send();
    }
}
