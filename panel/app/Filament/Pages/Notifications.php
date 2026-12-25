<?php

namespace App\Filament\Pages;

use App\Filament\NavigationGroup;
use App\Models\NotificationChannel;
use App\Notifications\PanelEvent;
use App\Settings\PanelSettings;
use App\Support\SmtpHost;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use SensitiveParameter;
use Throwable;
use UnitEnum;

/**
 * Notifications (R05-D11): the SMTP server email goes through, and the
 * channels (email, Telegram, Slack, Discord) with the events each gets and
 * a test button. Tokens and webhook URLs are encrypted at rest and never
 * shown again; an edit replaces one, or keeps it when the field is empty.
 */
class Notifications extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Panel;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.notifications';

    public static function getNavigationLabel(): string
    {
        return __('zimam.notify.title');
    }

    public function getTitle(): string
    {
        return __('zimam.notify.title');
    }

    public function getSubheading(): string
    {
        return __('zimam.notify.lede');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $host = app(PanelSettings::class)->smtp()['host'] ?? '';

        return [
            'host' => $host,
            'emailStuck' => $host === '' && NotificationChannel::query()->where('type', NotificationChannel::EMAIL)->where('enabled', true)->exists(),
        ];
    }

    /** @return array<string, string> */
    private static function eventOptions(): array
    {
        return array_combine(NotificationChannel::EVENTS, array_map(fn (string $e): string => __("zimam.notify.event_names.{$e}"), NotificationChannel::EVENTS));
    }

    /** Trimmed, like the webhook URL: the regex rule skips a value of only spaces, which would replace a saved secret. */
    private static function botTokenField(): TextInput
    {
        return TextInput::make('bot_token')->label(__('zimam.notify.fields.bot_token'))
            ->password()->revealable()->autocomplete('off')->trim()
            ->regex(NotificationChannel::TELEGRAM_TOKEN_PATTERN)
            ->validationMessages(['regex' => __('zimam.notify.validation.bot_token')]);
    }

    /** @param  Closure|string  $pattern  the provider's own address */
    private static function webhookUrlField(Closure|string $pattern): TextInput
    {
        return TextInput::make('webhook_url')->label(__('zimam.notify.fields.webhook_url'))
            ->password()->revealable()->autocomplete('off')->trim()->maxLength(512)
            ->regex($pattern)
            ->validationMessages(['regex' => __('zimam.notify.validation.webhook_url')]);
    }

    public function addAction(): Action
    {
        $is = fn (string ...$types): Closure => fn (Get $get): bool => in_array($get('type'), $types, true);

        return Action::make('add')
            ->label(__('zimam.notify.add.label'))
            // The page's one primary button, until there is a channel.
            ->color(fn (): string => NotificationChannel::query()->exists() ? 'gray' : 'primary')
            ->modalHeading(__('zimam.notify.add.label'))
            ->modalSubmitActionLabel(__('zimam.notify.add.submit'))
            ->fillForm(['type' => NotificationChannel::EMAIL, 'events' => NotificationChannel::EVENTS, 'enabled' => true])
            ->schema([
                TextInput::make('name')->label(__('zimam.notify.fields.name'))->required()->maxLength(64),
                Select::make('type')->label(__('zimam.notify.fields.type'))
                    ->options(array_combine(NotificationChannel::TYPES, array_map(fn (string $t): string => __("zimam.notify.types.{$t}"), NotificationChannel::TYPES)))
                    ->required()->in(NotificationChannel::TYPES)->live(),
                TextInput::make('to')->label(__('zimam.notify.fields.to'))
                    ->visible($is(NotificationChannel::EMAIL))->required($is(NotificationChannel::EMAIL))->email()->maxLength(254),
                self::botTokenField()
                    ->visible($is(NotificationChannel::TELEGRAM))->required($is(NotificationChannel::TELEGRAM)),
                TextInput::make('chat_id')->label(__('zimam.notify.fields.chat_id'))
                    ->helperText(__('zimam.notify.fields.chat_id_help'))
                    ->visible($is(NotificationChannel::TELEGRAM))->required($is(NotificationChannel::TELEGRAM))
                    ->regex(NotificationChannel::TELEGRAM_CHAT_PATTERN)
                    ->validationMessages(['regex' => __('zimam.notify.validation.chat_id')]),
                self::webhookUrlField(fn (Get $get): string => $get('type') === NotificationChannel::SLACK ? NotificationChannel::SLACK_URL_PATTERN : NotificationChannel::DISCORD_URL_PATTERN)
                    ->helperText(fn (Get $get): ?string => in_array($get('type'), [NotificationChannel::SLACK, NotificationChannel::DISCORD], true) ? __("zimam.notify.fields.webhook_help_{$get('type')}") : null)
                    ->visible($is(NotificationChannel::SLACK, NotificationChannel::DISCORD))
                    ->required($is(NotificationChannel::SLACK, NotificationChannel::DISCORD)),
                CheckboxList::make('events')->label(__('zimam.notify.fields.events'))->options(self::eventOptions())->in(NotificationChannel::EVENTS)->columns(2),
                Toggle::make('enabled')->label(__('zimam.notify.fields.enabled')),
            ])
            ->action(fn (array $data) => $this->add($data));
    }

    public function smtpAction(): Action
    {
        return Action::make('smtp')
            ->label(__('zimam.notify.smtp.label'))
            ->color('gray')
            ->modalHeading(__('zimam.notify.smtp.heading'))
            ->modalDescription(__('zimam.notify.smtp.description'))
            ->fillForm(fn (): array => array_diff_key(app(PanelSettings::class)->smtp(), ['password' => true]) + ['security' => 'starttls', 'port' => 587])
            ->schema([
                TextInput::make('host')->label(__('zimam.notify.smtp.host'))->required()->maxLength(253)
                    ->regex('/^([A-Za-z0-9.-]+|\[?[0-9A-Fa-f:.]+\]?)\z/')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && ($refusal = app(SmtpHost::class)->refusal($value)) !== null) {
                            $fail($refusal);
                        }
                    }),
                TextInput::make('port')->label(__('zimam.notify.smtp.port'))->required()->integer()->minValue(1)->maxValue(65535),
                Select::make('security')->label(__('zimam.notify.smtp.security'))
                    ->options(['starttls' => __('zimam.notify.smtp.starttls'), 'tls' => __('zimam.notify.smtp.tls'), 'none' => __('zimam.notify.smtp.no_tls')])
                    ->required()->in(['starttls', 'tls', 'none'])
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if ($value === 'none' && ($refusal = app(SmtpHost::class)->noTlsRefusal((string) $get('host'), (string) $get('username'), (string) $get('password'))) !== null) {
                            $fail($refusal);
                        }
                    }),
                TextInput::make('username')->label(__('zimam.notify.smtp.username'))->maxLength(254)->autocomplete('off'),
                TextInput::make('password')->label(__('zimam.notify.smtp.password'))
                    ->helperText(__('zimam.notify.smtp.password_help'))
                    ->required(fn (Get $get): bool => (string) $get('username') !== '' && $get('security') !== 'none' && self::leavesSavedServer((string) $get('host'), (int) $get('port')))
                    ->validationMessages(['required' => __('zimam.notify.smtp.password_moved')])
                    ->password()->revealable()->maxLength(254)->autocomplete('new-password'),
                TextInput::make('from')->label(__('zimam.notify.smtp.from'))->required()->email()->maxLength(254),
            ])
            ->action(function (#[SensitiveParameter] array $data): void {
                $settings = app(PanelSettings::class);
                // Without TLS there is no login, so a saved password goes too. It never follows to another server.
                $saved = $data['security'] === 'none' || self::leavesSavedServer($data['host'], (int) $data['port']) ? '' : ($settings->smtp()['password'] ?? '');
                $settings->setSmtp([
                    'host' => $data['host'],
                    'port' => (int) $data['port'],
                    'security' => $data['security'],
                    'username' => (string) ($data['username'] ?? ''),
                    'password' => ($data['password'] ?? '') !== '' ? $data['password'] : $saved,
                    'from' => $data['from'],
                ]);
                Notification::make()->title(__('zimam.notify.smtp.saved'))->success()->send();
            });
    }

    /** Whether a password is saved and $host and $port aren't the server it was typed for. */
    private static function leavesSavedServer(string $host, int $port): bool
    {
        $smtp = app(PanelSettings::class)->smtp();

        return ($smtp['password'] ?? '') !== '' && [$smtp['host'], (int) $smtp['port']] !== [$host, $port];
    }

    /** @param array<string, mixed> $data */
    private function add(#[SensitiveParameter] array $data): void
    {
        NotificationChannel::create([
            'type' => $data['type'],
            'name' => $data['name'],
            'settings' => match ($data['type']) {
                NotificationChannel::EMAIL => ['to' => $data['to']],
                NotificationChannel::TELEGRAM => ['bot_token' => $data['bot_token'], 'chat_id' => $data['chat_id']],
                default => ['webhook_url' => $data['webhook_url']],
            },
            'events' => array_values($data['events'] ?? []),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ]);
        Notification::make()->title(__('zimam.notify.add.saved', ['name' => $data['name']]))->success()->send();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(NotificationChannel::query())
            ->defaultSort('name')
            ->paginated(false)
            ->stackedOnMobile()
            ->emptyStateHeading(__('zimam.notify.empty'))
            ->emptyStateDescription(__('zimam.notify.empty_help'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('zimam.notify.fields.name'))
                    ->weight('bold')
                    ->description(fn (NotificationChannel $record): string => __("zimam.notify.types.{$record->type}")),
                TextColumn::make('events')
                    ->label(__('zimam.notify.fields.events'))
                    ->state(fn (NotificationChannel $record): string => array_diff(NotificationChannel::EVENTS, $record->events) === []
                        ? __('zimam.notify.every_event')
                        : implode(', ', array_map(fn (string $e): string => __("zimam.notify.event_names.{$e}"), $record->events)))
                    ->placeholder(__('zimam.notify.no_event'))
                    ->wrap(),
                TextColumn::make('enabled')
                    ->label(__('zimam.notify.fields.state'))
                    ->formatStateUsing(fn (bool $state): string => $state ? __('zimam.notify.on') : __('zimam.notify.off'))
                    ->description(fn (NotificationChannel $record): ?HtmlString => $record->last_error === null
                        ? null
                        : new HtmlString('<span class="zimam-word-critical">'.e(__('zimam.notify.last_error', ['error' => $record->last_error])).'</span>'))
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('test')
                    ->label(__('zimam.notify.test.label'))
                    ->color('gray')
                    ->action(fn (NotificationChannel $record) => $this->sendTest($record)),
                Action::make('edit')
                    ->label(__('zimam.notify.edit'))
                    ->color('gray')
                    ->fillForm(fn (NotificationChannel $record): array => $record->only(['name', 'events', 'enabled']))
                    ->schema(function (NotificationChannel $record): array {
                        $secret = match ($record->type) {
                            NotificationChannel::TELEGRAM => self::botTokenField(),
                            NotificationChannel::SLACK, NotificationChannel::DISCORD => self::webhookUrlField($record->type === NotificationChannel::SLACK ? NotificationChannel::SLACK_URL_PATTERN : NotificationChannel::DISCORD_URL_PATTERN),
                            default => null,
                        };

                        return [
                            TextInput::make('name')->label(__('zimam.notify.fields.name'))->required()->maxLength(64),
                            ...($secret ? [$secret->helperText(__('zimam.notify.fields.secret_help'))] : []),
                            CheckboxList::make('events')->label(__('zimam.notify.fields.events'))->options(self::eventOptions())->in(NotificationChannel::EVENTS)->columns(2),
                            Toggle::make('enabled')->label(__('zimam.notify.fields.enabled')),
                        ];
                    })
                    ->action(fn (NotificationChannel $record, #[SensitiveParameter] array $data) => $record->update([
                        'name' => $data['name'],
                        // An empty secret keeps the saved one.
                        'settings' => array_filter(Arr::only($data, ['bot_token', 'webhook_url'])) + $record->settings,
                        'events' => array_values($data['events'] ?? []),
                        'enabled' => (bool) $data['enabled'],
                    ])),
                Action::make('delete')
                    ->label(__('zimam.notify.delete'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (NotificationChannel $record) => $record->delete()),
            ]);
    }

    /** Sends a test now, not queued, so the owner sees the provider's answer. */
    private function sendTest(NotificationChannel $channel): void
    {
        try {
            $channel->notifyNow(new PanelEvent('test', __('zimam.notify.test.title'), __('zimam.notify.test.body')));
        } catch (Throwable $e) {
            $reason = PanelEvent::reason($e);
            $channel->update(['last_error' => mb_substr($reason, 0, 1000)]);
            Notification::make()->title(__('zimam.notify.test.failed'))->body($reason)->danger()->send();

            return;
        }
        Notification::make()->title(__('zimam.notify.test.sent'))->success()->send();
    }
}
