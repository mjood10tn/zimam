<?php

namespace App\Filament\Pages;

use App\Filament\Actions\ConfirmsPassword;
use App\Filament\NavigationGroup;
use App\Http\Controllers\Ai\RegisterController;
use App\Mcp\Access;
use App\Mcp\AiAccess as AiSwitch;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AiConnection;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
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

    public static function getNavigationLabel(): string
    {
        return __('zimam.ai.page.title');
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
        foreach ($tools as $tool) {
            // Only for a tool new to the page: what the owner has ticked stays.
            $this->boxes[$tool->id] ??= self::ticked($tool);
        }

        return [
            'on' => $access->enabled(),
            'blocker' => $access->blocker(),
            'url' => $access->url(),
            'tools' => $tools,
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
            ->action(function () use ($access): void {
                $access->turnOff();
                $this->boxes = [];
            });
    }

    /** Saves a tool's boxes: at once when nothing is added, else after the password. */
    public function save(mixed $id): void
    {
        if ($this->store($id, confirmed: false) === false) {
            $this->mountAction('addAccess', ['connection' => (int) $id]);
        }
    }

    public function addAccessAction(): Action
    {
        return ConfirmsPassword::apply(Action::make('addAccess'))
            ->modalHeading(__('zimam.ai.page.add_access'))
            ->modalDescription(fn (array $arguments): string => $this->added($arguments['connection'] ?? null))
            ->modalSubmitActionLabel(__('zimam.ai.page.add_access'))
            ->action(fn (array $arguments) => $this->store($arguments['connection'] ?? null, confirmed: true));
    }

    public function renameAction(): Action
    {
        return Action::make('rename')
            ->label(__('zimam.ai.page.rename'))
            ->color('gray')
            ->modalHeading(__('zimam.ai.page.rename'))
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
            ->action(function (array $arguments): void {
                $tool = self::tool($arguments['connection'] ?? null);
                if ($tool === null) {
                    $this->gone();

                    return;
                }
                app(AiSwitch::class)->disconnect($tool);
                unset($this->boxes[$tool->id]);
                Notification::make()->title(__('zimam.ai.page.disconnected'))->success()->send();
            });
    }

    /**
     * Whether the change adds access is decided here, against the boxes stored
     * now and in the transaction that saves: never against what the page
     * showed, which may be old. False means it needs the password first.
     */
    private function store(mixed $id, bool $confirmed): bool
    {
        return DB::transaction(function () use ($id, $confirmed): bool {
            $tool = self::tool($id);
            if ($tool === null || ! is_array($this->boxes[$tool->id] ?? null)) {
                $this->gone();

                return true;
            }
            $new = Permissions::fromForm($this->boxes[$tool->id]);
            if (! $confirmed && $new->adds(Permissions::fromArray($tool->permissions))) {
                return false;
            }
            app(AiSwitch::class)->setPermissions($tool, $new);
            $this->boxes[$tool->id] = self::ticked($tool);
            Notification::make()->title(__('zimam.ai.page.saved'))->success()->send();

            return true;
        });
    }

    /** What the password is asked for: each box that the tool doesn't have now. */
    private function added(mixed $id): string
    {
        $tool = self::tool($id);
        if ($tool === null) {
            return __('zimam.ai.page.gone');
        }
        $new = Permissions::fromForm((array) ($this->boxes[$tool->id] ?? []));
        $has = Permissions::fromArray($tool->permissions);
        $added = [];
        foreach (Row::cases() as $row) {
            foreach (Access::cases() as $access) {
                if ($new->allows($row, $access) && ! $has->allows($row, $access)) {
                    $added[] = __('zimam.ai.connect.box', ['access' => __("zimam.ai.connect.{$access->value}"), 'row' => $row->label()]);
                }
            }
        }

        return __('zimam.ai.page.adds', ['boxes' => implode('; ', $added)]);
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

    /** @return array<string, array<string, bool>> */
    private static function ticked(AiConnection $tool): array
    {
        $has = Permissions::fromArray($tool->permissions);
        $boxes = [];
        foreach (Row::cases() as $row) {
            foreach (Access::cases() as $access) {
                $boxes[$row->value][$access->value] = $has->allows($row, $access);
            }
        }

        return $boxes;
    }
}
