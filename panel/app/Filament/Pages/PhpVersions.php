<?php

namespace App\Filament\Pages;

use App\Actions\ManagePhp;
use App\Actions\SyncPhpVersions;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\NavigationGroup;
use App\Models\PhpVersion;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The installed PHP versions with their end dates, the default and the
 * panel's version; install, uninstall and set default (§7.3, §8). The rows
 * are synced with system.status on every load.
 */
class PhpVersions extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracket;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Server;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('zimam.php.title');
    }

    public function getTitle(): string
    {
        return __('zimam.php.title');
    }

    public function mount(): void
    {
        if (app(AgentHealth::class)->isReachable()) {
            app(SyncPhpVersions::class)->run();
        }
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // Not the table's own poll(): that goes on while the uninstall dialog's password is being typed.
            Group::make([EmbeddedTable::make()])->extraAttributes(['wire:poll.10s' => 'mountedActions.length || $refresh()']),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(PhpVersion::query())
            ->defaultSort('version', 'desc')
            ->paginated(false)
            ->stackedOnMobile()
            ->emptyStateHeading(__('zimam.php.empty'))
            ->columns([
                TextColumn::make('version')
                    ->label(__('zimam.php.columns.version'))
                    ->weight('bold'),
                TextColumn::make('roles')
                    ->label(__('zimam.php.columns.roles'))
                    ->state(fn (PhpVersion $record): array => array_values(array_filter([
                        $record->is_default ? __('zimam.php.badges.default') : null,
                        $record->is_panel ? __('zimam.php.badges.panel') : null,
                    ])))
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('zimam.php.columns.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("zimam.php.status.{$state}"))
                    ->color(fn (string $state): string => match ($state) {
                        PhpVersion::FAILED => 'danger',
                        PhpVersion::INSTALLED => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('eol_date')
                    ->label(__('zimam.php.columns.eol'))
                    ->date('j M Y', timezone: 'UTC')
                    ->description(fn (PhpVersion $record): ?string => $record->eol_date?->isPast() ? __('zimam.php.ended') : null)
                    ->color(fn (PhpVersion $record): ?string => $record->eol_date?->isPast() ? 'danger' : null),
            ])
            ->recordActions([
                AgentHealth::guard(
                    Action::make('setDefault')
                        ->label(__('zimam.php.set_default.label'))
                        ->visible(fn (PhpVersion $record): bool => ! $record->is_default && $record->status === PhpVersion::INSTALLED)
                        ->requiresConfirmation()
                        ->modalHeading(fn (PhpVersion $record): string => __('zimam.php.set_default.heading', ['version' => $record->version]))
                        ->modalDescription(__('zimam.php.set_default.description'))
                        ->action(fn (PhpVersion $record) => $this->submit(fn () => app(ManagePhp::class)->setDefault($record), $record->version, 'set_default')),
                ),
                AgentHealth::guard(
                    ConfirmsPassword::apply(
                        Action::make('uninstall')
                            ->label(__('zimam.php.uninstall.label'))
                            ->color('danger')
                            ->modalHeading(fn (PhpVersion $record): string => __('zimam.php.uninstall.heading', ['version' => $record->version]))
                            ->modalDescription(__('zimam.php.uninstall.description'))
                            ->modalSubmitActionLabel(__('zimam.php.uninstall.label'))
                            ->action(fn (PhpVersion $record) => $this->submit(fn () => app(ManagePhp::class)->uninstall($record), $record->version, 'uninstall')),
                    ),
                    fn (PhpVersion $record): ?string => $record->uninstallBlocker(),
                ),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            AgentHealth::guard(
                Action::make('install')
                    ->label(__('zimam.php.install.label'))
                    ->schema([
                        Select::make('version')
                            ->label(__('zimam.php.install.version'))
                            ->options(fn (): array => $this->installableVersions())
                            ->noOptionsMessage(__('zimam.php.install.none'))
                            ->required(),
                    ])
                    ->modalSubmitActionLabel(__('zimam.php.install.submit'))
                    ->action(fn (array $data) => $this->install($data['version'])),
            ),
        ];
    }

    /**
     * The install form's options.
     *
     * @return array<string, string> version => label
     */
    public function installableVersions(): array
    {
        $versions = [];
        foreach (PhpVersion::installable() as $version => $end) {
            $versions[$version] = __('zimam.php.install.option', [
                'version' => $version,
                'end' => CarbonImmutable::parse($end)->translatedFormat('j M Y'),
            ]);
        }

        return $versions;
    }

    private function install(string $version): void
    {
        $this->submit(fn () => app(ManagePhp::class)->install($version), $version, 'install');
    }

    /**
     * Runs a ManagePhp step. A refusal says why; an unreachable agent halts,
     * after SubmitAgentCommand has told the user. ManagePhp has already put
     * the row back.
     */
    private function submit(Closure $run, string $version, string $action): void
    {
        try {
            $run();
        } catch (AgentException $e) {
            Notification::make()
                ->title($e instanceof AgentValidationFailed && $e->fields() !== [] ? implode(' ', $e->fields()) : $e->getMessage())
                ->danger()
                ->send();

            return;
        }
        Notification::make()
            ->title(__("zimam.php.{$action}.submitted", ['version' => $version]))
            ->body(__('zimam.php.submitted_body'))
            ->success()
            ->send();
    }
}
