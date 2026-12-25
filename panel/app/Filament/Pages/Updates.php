<?php

namespace App\Filament\Pages;

use App\Actions\SubmitAgentCommand;
use App\Agent\AgentClient;
use App\Agent\AgentCommand;
use App\Agent\AgentHealth;
use App\Agent\Commands\ZimamAutoPatch;
use App\Agent\Commands\ZimamChannel;
use App\Agent\Commands\ZimamRefreshUpdates;
use App\Agent\Commands\ZimamRollback;
use App\Agent\Commands\ZimamUpdates;
use App\Agent\Commands\ZimamUpgrade as ZimamUpgradeCommand;
use App\Agent\Exceptions\AgentException;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\NavigationGroup;
use App\Filament\Pages\Backups\DestinationsTable;
use App\Models\ZimamUpgrade;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Updates (R07-D6..D10): the installed release and the newer ones the signed
 * channel lists, with their notes; Upgrade and Roll back (both with the
 * password); the release channel it follows (R10-D9); automatic patch
 * updates and their window; the history. While
 * an upgrade runs, its progress follows the job across the restart
 * (UpgradeProgress).
 *
 * @property-read Schema $form
 */
class Updates extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Panel;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.updates';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed>|null zimam.updates, read once per request */
    private ?array $updates = null;

    public static function getNavigationLabel(): string
    {
        return __('zimam.upgrades.title');
    }

    public function getTitle(): string
    {
        return __('zimam.upgrades.title');
    }

    public function mount(): void
    {
        $auto = $this->updates()['auto_patch'] ?? [];
        $this->form->fill([
            'enabled' => (bool) ($auto['enabled'] ?? false),
            'window_start' => $auto['window_start'] ?? '03:00',
            'window_hours' => $auto['window_hours'] ?? 2,
        ]);
    }

    /** @return array<string, mixed> zimam.updates, or nothing while the agent doesn't answer */
    public function updates(): array
    {
        if ($this->updates === null) {
            try {
                $this->updates = app(AgentHealth::class)->isReachable() ? app(AgentClient::class)->call(new ZimamUpdates)->data : [];
            } catch (AgentException) {
                $this->updates = [];
            }
        }

        return $this->updates;
    }

    /** @return array<string, string> the releases newer than the installed one, which the agent lists */
    public function versionOptions(): array
    {
        $versions = array_column($this->updates()['available'] ?? [], 'version');

        return array_combine($versions, $versions);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            Toggle::make('enabled')->label(__('zimam.upgrades.auto.enabled'))->columnSpanFull(),
            TextInput::make('window_start')
                ->label(__('zimam.upgrades.auto.window_start'))
                ->helperText(__('zimam.upgrades.auto.window_start_help'))
                ->required()
                ->regex(ZimamAutoPatch::TIME_PATTERN)
                ->validationMessages(['regex' => __('zimam.upgrades.auto.time')]),
            TextInput::make('window_hours')
                ->label(__('zimam.upgrades.auto.window_hours'))
                ->suffix(__('zimam.upgrades.auto.hours'))
                ->required()->integer()->minValue(ZimamAutoPatch::MIN_HOURS)->maxValue(ZimamAutoPatch::MAX_HOURS),
        ]);
    }

    public function saveAutoPatch(): void
    {
        $data = $this->form->getState();
        $this->submit(new ZimamAutoPatch((bool) $data['enabled'], $data['window_start'], (int) $data['window_hours']), __('zimam.upgrades.auto.submitted'));
    }

    public function refreshAction(): Action
    {
        return AgentHealth::guard(
            Action::make('refresh')
                ->label(__('zimam.upgrades.refresh.label'))
                ->color('gray')
                ->action(fn () => $this->submit(new ZimamRefreshUpdates, __('zimam.upgrades.refresh.submitted'))),
        );
    }

    /** The release channel this server follows; an agent that names none is on stable. */
    public function channel(): string
    {
        return $this->updates()['channel'] ?? ZimamChannel::STABLE;
    }

    public function channelAction(): Action
    {
        $texts = fn (string $key): array => array_combine(ZimamChannel::CHANNELS, array_map(fn (string $c): string => __("zimam.upgrades.channel.{$key}.{$c}"), ZimamChannel::CHANNELS));

        return AgentHealth::guard(
            Action::make('channel')
                ->label(__('zimam.upgrades.channel.label'))
                ->color('gray')
                ->modalHeading(__('zimam.upgrades.channel.heading'))
                ->modalSubmitActionLabel(__('zimam.upgrades.channel.submit'))
                ->fillForm(fn (): array => ['channel' => $this->channel()])
                ->schema([
                    Radio::make('channel')
                        ->label(__('zimam.upgrades.channel.field'))
                        ->options($texts('options'))
                        ->descriptions($texts('help'))
                        ->required(),
                ])
                ->action(fn (array $data) => $this->submit(new ZimamChannel($data['channel']), __('zimam.upgrades.channel.submitted'))),
        );
    }

    public function upgradeAction(): Action
    {
        return AgentHealth::guard(
            ConfirmsPassword::apply(
                Action::make('upgrade')
                    ->label(__('zimam.upgrades.upgrade.label'))
                    ->visible(fn (): bool => $this->versionOptions() !== [])
                    ->modalHeading(__('zimam.upgrades.upgrade.heading'))
                    ->modalDescription(__('zimam.upgrades.upgrade.description'))
                    ->modalSubmitActionLabel(__('zimam.upgrades.upgrade.label'))
                    ->fillForm(fn (): array => ['version' => array_key_first($this->versionOptions())])
                    ->action(fn (array $data) => $this->start(new ZimamUpgradeCommand($data['version']), $data['version'], __('zimam.upgrades.upgrade.submitted', ['version' => $data['version']]))),
                [
                    Select::make('version')
                        ->label(__('zimam.upgrades.upgrade.version'))
                        ->options(fn (): array => $this->versionOptions())
                        ->in(fn (): array => array_keys($this->versionOptions()))
                        ->validationMessages(['in' => __('zimam.upgrades.upgrade.not_offered')])
                        ->required(),
                ],
            ),
            fn (): ?string => ZimamUpgrade::running() !== null ? __('zimam.upgrades.upgrade.running') : null,
        );
    }

    public function rollbackAction(): Action
    {
        $previous = fn (): string => (string) ($this->updates()['previous'] ?? '');

        return AgentHealth::guard(
            ConfirmsPassword::apply(
                Action::make('rollback')
                    ->label(fn (): string => __('zimam.upgrades.rollback.label', ['version' => $previous()]))
                    ->color('gray')
                    ->visible(fn (): bool => (bool) ($this->updates()['rollback_offered'] ?? false))
                    ->modalHeading(__('zimam.upgrades.rollback.heading'))
                    ->modalDescription(fn (): string => __('zimam.upgrades.rollback.description', ['version' => $previous()]))
                    ->modalSubmitActionLabel(__('zimam.upgrades.rollback.submit'))
                    ->action(fn () => $this->start(new ZimamRollback, $previous(), __('zimam.upgrades.rollback.submitted', ['version' => $previous()]))),
            ),
            fn (): ?string => ZimamUpgrade::running() !== null ? __('zimam.upgrades.upgrade.running') : null,
        );
    }

    /** Records the upgrade or rollback in the history, then submits its job. */
    private function start(AgentCommand $command, string $to, string $submitted): void
    {
        $upgrade = ZimamUpgrade::create([
            'from_version' => (string) ($this->updates()['installed'] ?? ''), 'to_version' => $to,
            'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::RUNNING, 'started_at' => now(),
        ]);
        try {
            $job = app(SubmitAgentCommand::class)->run($command, $upgrade);
        } catch (Halt $e) {
            $upgrade->delete();

            throw $e;
        } catch (AgentException $e) {
            $upgrade->delete();
            Notification::make()->title(DestinationsTable::reason($e))->danger()->send();

            return;
        }
        $upgrade->update(['agent_job_id' => $job->id]);
        Notification::make()->title($submitted)->success()->send();
    }

    private function submit(AgentCommand $command, string $submitted): void
    {
        try {
            app(SubmitAgentCommand::class)->run($command);
        } catch (Halt $e) {
            throw $e;
        } catch (AgentException $e) {
            Notification::make()->title(DestinationsTable::reason($e))->danger()->send();

            return;
        }
        Notification::make()->title($submitted)->success()->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return [
            'updates' => $this->updates(),
            'running' => ZimamUpgrade::running(),
            'history' => ZimamUpgrade::query()->latest('id')->limit(10)->get(),
        ];
    }
}
