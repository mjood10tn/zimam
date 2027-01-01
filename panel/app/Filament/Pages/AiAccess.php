<?php

namespace App\Filament\Pages;

use App\Filament\Actions\ConfirmsPassword;
use App\Filament\NavigationGroup;
use App\Github\Feature;
use App\Http\Controllers\Ai\RegisterController;
use App\Mcp\Access;
use App\Mcp\AiAccess as AiSwitch;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AiConnection;
use App\Models\AiRequest;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * AI access (v1.1.0, D1, D2): the switch, the address an AI tool is given,
 * and the connected tools with their boxes. A Livewire method or action can
 * be called by hand with any id, so each one looks the tool up again.
 */
class AiAccess extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Panel;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'ai-access';

    protected string $view = 'filament.pages.ai-access';

    /**
     * What the boxes on screen say: tool id => row => ['read' => bool, 'write' => bool].
     *
     * @var array<int, mixed>
     */
    public array $boxes = [];

    /**
     * Which approval each tool's ticks belong to: tool id => approved_at. A
     * tool that was approved again starts from its new boxes.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $approved = [];

    /**
     * What the password window was opened for: the tool, its approval and
     * stored boxes then, and the boxes the password saves. Locked, so the
     * browser can't swap them for others than the window named.
     *
     * @var array{id: int, approved: int, stored: array<string, string>, proposed: array<string, string>}|null
     */
    #[Locked]
    public ?array $asked = null;

    public static function getNavigationLabel(): string
    {
        return __('zimam.ai.page.title');
    }

    /** How many requests wait for the owner, on every page's menu. */
    public static function getNavigationBadge(): ?string
    {
        $count = self::waiting()->count();

        return $count === 0 ? null : (string) $count;
    }

    public function getTitle(): string
    {
        return __('zimam.ai.page.title');
    }

    public function getSubheading(): string
    {
        return __('zimam.ai.page.lede');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $access = app(AiSwitch::class);
        $tools = AiConnection::connected()->orderBy('name')->orderBy('id')->get();
        $connected = array_flip($tools->modelKeys());
        $this->boxes = array_intersect_key($this->boxes, $connected);
        $this->approved = array_intersect_key($this->approved, $connected);
        foreach ($tools as $tool) {
            // Only for a tool or an approval new to the page: what the owner has ticked stays.
            if (($this->approved[$tool->id] ?? null) !== self::stamp($tool)) {
                $this->show($tool);
            }
        }

        return [
            'on' => $access->enabled(),
            // null while there is no GitHub connection to have the option for.
            'privateUnasked' => Feature::available() ? $access->connectsPrivateUnasked() : null,
            'blocker' => $access->blocker(),
            'url' => $access->url(),
            'tools' => $tools,
            'waiting' => self::waiting()->with(['aiConnection', 'target'])->orderBy('expires_at')->orderBy('id')->get(),
        ];
    }

    public function turnOnAction(): Action
    {
        $access = app(AiSwitch::class);

        return ConfirmsPassword::apply(Action::make('turnOn'))
            ->label(__('zimam.ai.page.turn_on'))
            ->modalHeading(__('zimam.ai.page.turn_on'))
            ->modalSubmitActionLabel(__('zimam.ai.page.turn_on'))
            ->visible(fn (): bool => ! $access->enabled())
            ->disabled(fn (): bool => $access->blocker() !== null)
            ->action(fn () => $access->turnOn());
    }

    public function turnOffAction(): Action
    {
        $access = app(AiSwitch::class);

        return Action::make('turnOff')
            ->label(__('zimam.ai.page.turn_off'))
            ->color('danger')
            ->visible(fn (): bool => $access->enabled())
            ->requiresConfirmation()
            ->modalHeading(__('zimam.ai.page.turn_off'))
            ->modalDescription(function (): string {
                $count = AiConnection::connected()->count();

                return trans_choice('zimam.ai.page.off_confirm', $count, ['count' => $count]);
            })
            ->modalSubmitActionLabel(__('zimam.ai.page.turn_off'))
            ->action(fn () => $access->turnOff());
    }

    public function allowPrivateAction(): Action
    {
        $access = app(AiSwitch::class);

        return ConfirmsPassword::apply(Action::make('allowPrivate'))
            ->label(__('zimam.ai.page.private.turn_on'))
            ->color('gray')
            ->extraAttributes(['aria-label' => __('zimam.ai.page.private.turn_on_label')])
            ->modalHeading(__('zimam.ai.page.private.heading'))
            ->modalDescription(__('zimam.ai.page.private.warning'))
            ->modalSubmitActionLabel(__('zimam.ai.page.private.turn_on'))
            ->visible(fn (): bool => Feature::available() && $access->enabled() && ! $access->connectsPrivateUnasked())
            ->action(fn () => $access->setConnectsPrivateUnasked(true));
    }

    /** At once, with no password: it takes something away. */
    public function askPrivateAction(): Action
    {
        $access = app(AiSwitch::class);

        return Action::make('askPrivate')
            ->label(__('zimam.ai.page.private.turn_off'))
            ->color('gray')
            ->extraAttributes(['aria-label' => __('zimam.ai.page.private.turn_off_label')])
            ->visible(fn (): bool => $access->connectsPrivateUnasked())
            ->action(fn () => $access->setConnectsPrivateUnasked(false));
    }

    /**
     * Saves a tool's boxes: at once when nothing is added, else after the
     * password. Whether it adds is decided here, against the boxes stored now
     * and in the transaction that saves: never against what the page showed,
     * which may be old.
     */
    public function save(mixed $id): void
    {
        $this->asked = null;
        DB::transaction(function () use ($id): void {
            $tool = self::tool($id);
            if ($tool === null || ! is_array($this->boxes[$tool->id] ?? null)) {
                $this->gone();

                return;
            }
            if (($this->approved[$tool->id] ?? null) !== self::stamp($tool)) {
                $this->changed($tool);

                return;
            }
            $new = Permissions::fromForm($this->boxes[$tool->id]);
            if ($new->adds(Permissions::fromArray($tool->permissions))) {
                $this->asked = self::asking($tool, $new);

                return;
            }
            $this->write($tool, $new);
        });
        if ($this->asked !== null) {
            $this->mountAction('addAccess');
        }
    }

    public function addAccessAction(): Action
    {
        return ConfirmsPassword::apply(Action::make('addAccess'))
            // Mounted by hand there may be no tool to name: then no window opens. Asked here and not in
            // visible(), so that a tool which goes while the window is open is still told at the password.
            ->mountUsing(function (Action $action, ?Schema $schema): void {
                if (self::tool($this->asked['id'] ?? null) === null) {
                    $action->cancel();
                }
                $schema?->fill();
            })
            ->modalHeading(fn (): HtmlString => self::naming('zimam.ai.page.add_access_heading', $this->asked['id'] ?? null))
            ->modalDescription(fn (): string => $this->added())
            ->modalSubmitActionLabel(__('zimam.ai.page.add_access'))
            ->action(fn (Action $action) => $this->confirm($action));
    }

    /**
     * The password was right for what the window named, so that is all it
     * saves, and only over the approval and the boxes it was compared with.
     * The window takes no arguments: whatever a call brings is ignored.
     */
    private function confirm(Action $action): void
    {
        $asked = $this->asked;
        if ($asked === null) {
            return;
        }
        $this->asked = DB::transaction(function () use ($asked): ?array {
            $tool = self::tool($asked['id']);
            if ($tool === null) {
                $this->gone();

                return null;
            }
            $proposed = Permissions::fromArray($asked['proposed']);
            if (self::stamp($tool) === $asked['approved'] && self::stored($tool) === $asked['stored']) {
                $this->write($tool, $proposed);

                return null;
            }
            $this->changed($tool);

            // Approved anew meanwhile: the ticks were for the approval before, so they aren't proposed again.
            return self::stamp($tool) === $asked['approved'] && $proposed->adds(Permissions::fromArray($tool->permissions)) ? self::asking($tool, $proposed) : null;
        });
        if ($this->asked !== null) {
            // A new window with the new list, and an empty password field.
            $this->boxes[$this->asked['id']] = self::ticks(Permissions::fromArray($this->asked['proposed']));
            $this->replaceMountedAction('addAccess');
            // Without this, the call that is still running would close the new window.
            $action->halt();
        }
    }

    public function renameAction(): Action
    {
        return Action::make('rename')
            ->label(__('zimam.ai.page.rename'))
            ->color('gray')
            ->extraAttributes(fn (array $arguments): array => self::label('zimam.ai.page.rename_heading', $arguments['connection'] ?? null))
            ->modalHeading(fn (array $arguments): HtmlString => self::naming('zimam.ai.page.rename_heading', $arguments['connection'] ?? null))
            ->modalSubmitActionLabel(__('zimam.ai.page.save_name'))
            ->fillForm(fn (array $arguments): array => ['name' => self::tool($arguments['connection'] ?? null)?->name])
            ->schema([
                TextInput::make('name')
                    ->label(__('zimam.ai.page.name'))
                    ->required()
                    ->maxLength(RegisterController::MAX_NAME_LENGTH)
                    ->autocomplete('off')
                    // The same clean-up as a name an app registers: nothing blank or direction-changing.
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (RegisterController::cleanName($value) === '') {
                            $fail(__('zimam.ai.page.name_blank'));
                        }
                    }),
            ])
            ->action(function (array $data, array $arguments): void {
                $tool = self::tool($arguments['connection'] ?? null);
                if ($tool === null) {
                    $this->gone();

                    return;
                }
                $tool->update(['name' => RegisterController::cleanName($data['name'])]);
            });
    }

    /** At once, with no password (D2). */
    public function disconnectAction(): Action
    {
        return Action::make('disconnect')
            ->label(__('zimam.ai.page.disconnect'))
            ->color('danger')
            ->extraAttributes(fn (array $arguments): array => self::label('zimam.ai.page.disconnect_label', $arguments['connection'] ?? null))
            ->action(function (array $arguments): void {
                $tool = self::tool($arguments['connection'] ?? null);
                if ($tool === null) {
                    $this->gone();

                    return;
                }
                app(AiSwitch::class)->disconnect($tool);
                Notification::make()->title(__('zimam.ai.page.disconnected'))->success()->send();
            });
    }

    /** @return Builder<AiRequest> what the owner can still approve; a tool that is gone can't have it run */
    private static function waiting(): Builder
    {
        return AiRequest::query()->waiting()->whereHas('aiConnection', fn (Builder $tool) => $tool->connected());
    }

    private function write(AiConnection $tool, Permissions $new): void
    {
        app(AiSwitch::class)->setPermissions($tool, $new);
        $this->show($tool);
        Notification::make()->title(__('zimam.ai.page.saved'))->success()->send();
    }

    /** Nothing was saved, and the page shows what the tool has now. */
    private function changed(AiConnection $tool): void
    {
        $this->show($tool);
        Notification::make()->title(__('zimam.ai.page.changed'))->warning()->send();
    }

    private function show(AiConnection $tool): void
    {
        $this->boxes[$tool->id] = self::ticks(Permissions::fromArray($tool->permissions));
        $this->approved[$tool->id] = self::stamp($tool);
    }

    /** What the password is asked for: each box the window's save gives that the tool didn't have. */
    private function added(): string
    {
        if ($this->asked === null) {
            return '';
        }
        $new = Permissions::fromArray($this->asked['proposed']);
        $has = Permissions::fromArray($this->asked['stored']);
        $added = [];
        foreach (Row::cases() as $row) {
            foreach (Access::cases() as $access) {
                if ($new->allows($row, $access) && ! $has->allows($row, $access)) {
                    $added[] = __('zimam.ai.connect.box', ['access' => __("zimam.ai.connect.{$access->value}"), 'row' => $row->label()]);
                }
            }
        }
        $text = __('zimam.ai.page.adds', ['boxes' => implode('; ', $added)]);

        return $has->adds($new) ? $text.' '.__('zimam.ai.page.nothing_yet') : $text;
    }

    private function gone(): void
    {
        Notification::make()->title(__('zimam.ai.page.gone'))->danger()->send();
    }

    /** The connected tool with this id, or null: the id comes from the browser. */
    private static function tool(mixed $id): ?AiConnection
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? AiConnection::connected()->find($id) : null;
    }

    /** A window's heading with the tool's name, which the app chose, apart from the text around it. */
    private static function naming(string $key, mixed $id): HtmlString
    {
        return new HtmlString(__($key, ['name' => '<bdi>'.e(self::tool($id)?->name).'</bdi>']));
    }

    /**
     * A button's accessible name, with the tool's. Filament prints an action's extra attributes unescaped.
     *
     * @return array<string, string>
     */
    private static function label(string $key, mixed $id): array
    {
        return ['aria-label' => e(__($key, ['name' => self::tool($id)?->name ?? '']))];
    }

    /** @return array{id: int, approved: int, stored: array<string, string>, proposed: array<string, string>} */
    private static function asking(AiConnection $tool, Permissions $proposed): array
    {
        return ['id' => $tool->id, 'approved' => self::stamp($tool), 'stored' => self::stored($tool), 'proposed' => $proposed->toArray()];
    }

    /** @return array<string, string> the tool's stored boxes, always in the same order */
    private static function stored(AiConnection $tool): array
    {
        return Permissions::fromArray($tool->permissions)->toArray();
    }

    private static function stamp(AiConnection $tool): int
    {
        return (int) $tool->approved_at?->getTimestamp();
    }

    /** @return array<string, array<string, bool>> */
    private static function ticks(Permissions $has): array
    {
        $boxes = [];
        foreach (Row::shown() as $row) {
            foreach (Access::cases() as $access) {
                $boxes[$row->value][$access->value] = $has->allows($row, $access);
            }
        }

        return $boxes;
    }
}
