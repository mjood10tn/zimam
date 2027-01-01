<?php

namespace App\Filament\Pages;

use App\Actions\DisconnectGithub;
use App\Actions\RefreshGithubConnection;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\NavigationGroup;
use App\Github\Feature;
use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\ManifestFlow;
use App\Github\Repositories;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Support\DisplayTime;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * The connected GitHub accounts (v1.2.0). The page draws at once from what is
 * stored; load() then asks GitHub, and nothing polls it. An action can be
 * called by hand with any id, so each one looks the connection up again.
 */
class Github extends Page
{
    /** After this long, load() asks about no further account. */
    private const LOAD_SECONDS = 25;

    private const CHOICE_PERSONAL = 'personal';

    private const CHOICE_ORGANIZATION = 'organization';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracketSquare;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Panel;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'github';

    protected string $view = 'filament.pages.github';

    /**
     * What GitHub said since the page opened: connection id => the number of
     * allowed repositories, whether it refused the app's key, and why there
     * was no answer.
     *
     * @var array<int, array{count: ?int, refused: bool, error: ?string}>
     */
    #[Locked]
    public array $live = [];

    public static function canAccess(): bool
    {
        return Feature::available();
    }

    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        if (Feature::available()) {
            parent::routes($panel, $configuration);
        }
    }

    public static function getNavigationLabel(): string
    {
        return __('zimam.github.title');
    }

    public function getTitle(): string
    {
        return __('zimam.github.title');
    }

    public function getSubheading(): string
    {
        return __('zimam.github.lede');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $connections = GithubConnection::orderBy('account_login')->orderBy('id')->get();

        return [
            'connections' => $connections,
            'blocker' => app(ManifestFlow::class)->blocker(),
            // The one whose button is the page's next step.
            'next' => $connections->first(fn (GithubConnection $c): bool => $c->awaitsInstallation())?->id,
        ];
    }

    /** Asks GitHub about every account. Once it doesn't answer, the others aren't asked: each would wait as long. */
    public function load(): void
    {
        $this->live = [];
        $until = now()->addSeconds(self::LOAD_SECONDS);
        $silent = false;
        foreach (GithubConnection::orderBy('id')->get() as $connection) {
            $count = $error = null;
            $refused = false;
            try {
                if ($silent || now()->greaterThan($until)) {
                    throw new GithubError(GithubErrorKind::Unreachable);
                }
                app(RefreshGithubConnection::class)->run($connection);
                if ($connection->status() === GithubConnection::CONNECTED) {
                    $count = app(Repositories::class)->count($connection);
                }
            } catch (GithubError $e) {
                $silent = $silent || $e->kind === GithubErrorKind::Unreachable;
                $refused = $e->kind === GithubErrorKind::Unauthorized;
                $error = match (true) {
                    $refused => null,
                    $e->kind === GithubErrorKind::RateLimited => __('zimam.github.error.wait', ['time' => DisplayTime::format($e->retryAt, 'H:i')]),
                    $e->mayRetry() => __('zimam.github.error.unreachable'),
                    default => __('zimam.github.error.unexpected'),
                };
            }
            $this->live[$connection->id] = ['count' => $count, 'refused' => $refused, 'error' => $error];
        }
    }

    public function connectAction(): Action
    {
        $flow = app(ManifestFlow::class);

        return ConfirmsPassword::apply(Action::make('connect'), [
            Radio::make('account')
                ->label(__('zimam.github.connect.account'))
                ->options([
                    self::CHOICE_PERSONAL => __('zimam.github.connect.personal'),
                    self::CHOICE_ORGANIZATION => __('zimam.github.connect.organization'),
                ])
                ->required()
                ->live(),
            TextInput::make('organization')
                ->label(__('zimam.github.connect.name'))
                ->helperText(__('zimam.github.connect.name_help'))
                ->visible(fn (Get $get): bool => $get('account') === self::CHOICE_ORGANIZATION)
                ->required()
                ->autocomplete(false)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! GithubConnection::isValidLogin($value)) {
                        $fail(__('zimam.github.connect.name_invalid'));
                    }
                }),
        ])
            ->label(fn (array $arguments): string => __(isset($arguments['connection']) ? 'zimam.github.connect.again' : 'zimam.github.connect.button'))
            ->color(fn (): ?string => GithubConnection::exists() ? 'gray' : null)
            ->extraAttributes(fn (array $arguments): array => isset($arguments['connection']) ? self::label(__('zimam.github.connect.again_label', ['account' => self::connection($arguments)?->account_login])) : [])
            ->disabled(fn (): bool => $flow->blocker() !== null)
            ->modalHeading(__('zimam.github.connect.button'))
            ->modalDescription(__('zimam.github.connect.next'))
            ->modalSubmitActionLabel(__('zimam.github.connect.submit'))
            ->fillForm(function (array $arguments): array {
                $old = self::connection($arguments);

                return $old?->account_type === GithubConnection::ORGANIZATION
                    ? ['account' => self::CHOICE_ORGANIZATION, 'organization' => $old->account_login]
                    : ['account' => self::CHOICE_PERSONAL];
            })
            // The page's own form takes the browser to GitHub with it.
            ->action(fn (array $data) => $this->dispatch('github-manifest', ...$flow->start($data['account'] === self::CHOICE_ORGANIZATION ? $data['organization'] : null)));
    }

    public function disconnectAction(): Action
    {
        return ConfirmsPassword::apply(Action::make('disconnect'))
            ->label(fn (array $arguments): string => self::disconnectText('button', $arguments))
            ->color('danger')
            ->extraAttributes(fn (array $arguments): array => self::label(self::disconnectText('label', $arguments)))
            ->modalHeading(fn (array $arguments): string => self::disconnectText('heading', $arguments))
            ->modalDescription(function (array $arguments): string {
                $sites = self::connection($arguments)?->sites() ?? collect();

                return self::disconnectText('what', $arguments).' '.trans_choice('zimam.github.disconnect.sites', $sites->count(), [
                    'count' => $sites->count(),
                    'sites' => $sites->map(fn (Site $site): string => $site->name)->join(', '),
                ]);
            })
            ->modalSubmitActionLabel(fn (array $arguments): string => self::disconnectText('button', $arguments))
            ->action(function (array $arguments): void {
                $connection = self::connection($arguments);
                if ($connection === null) {
                    Notification::make()->title(__('zimam.github.disconnect.gone'))->danger()->send();

                    return;
                }
                $uninstalled = app(DisconnectGithub::class)->run($connection);
                Notification::make()
                    ->title(__('zimam.github.disconnect.'.($uninstalled ? 'done' : 'half'), ['account' => $connection->account_login]))
                    ->body(__('zimam.github.disconnect.'.($uninstalled ? 'left' : 'half_body')))
                    ->status($uninstalled ? 'success' : 'warning')
                    ->persistent()
                    ->actions([Action::make('open')->label(__('zimam.github.failed.open'))->url($connection->appUrl(), shouldOpenInNewTab: true)])
                    ->send();
            });
    }

    /**
     * The words for taking an installed app off its account, or for clearing away one that isn't installed.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function disconnectText(string $key, array $arguments): string
    {
        $connection = self::connection($arguments);

        return __('zimam.github.disconnect.'.($connection?->isInstalled() ? 'installed' : 'not_installed').".{$key}", ['account' => $connection?->account_login]);
    }

    /**
     * The connection an action is for, or null: its id comes from the browser.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function connection(array $arguments): ?GithubConnection
    {
        $id = $arguments['connection'] ?? null;

        return is_int($id) ? GithubConnection::find($id) : null;
    }

    /**
     * A button's accessible name, with the account's. Filament prints an action's extra attributes unescaped.
     *
     * @return array<string, string>
     */
    private static function label(string $text): array
    {
        return ['aria-label' => e($text)];
    }
}
