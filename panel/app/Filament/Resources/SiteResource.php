<?php

namespace App\Filament\Resources;

use App\Agent\AgentHealth;
use App\Filament\NavigationGroup;
use App\Filament\Resources\SiteResource\Pages\BackupsTab;
use App\Filament\Resources\SiteResource\Pages\CacheTab;
use App\Filament\Resources\SiteResource\Pages\CreateSite;
use App\Filament\Resources\SiteResource\Pages\DatabaseTab;
use App\Filament\Resources\SiteResource\Pages\DeploymentsTab;
use App\Filament\Resources\SiteResource\Pages\DomainsTab;
use App\Filament\Resources\SiteResource\Pages\EnvironmentTab;
use App\Filament\Resources\SiteResource\Pages\ListSites;
use App\Filament\Resources\SiteResource\Pages\ScheduleTab;
use App\Filament\Resources\SiteResource\Pages\SecurityTab;
use App\Filament\Resources\SiteResource\Pages\ViewSite;
use App\Filament\Resources\SiteResource\Pages\WorkersTab;
use App\Livewire\SiteJobs;
use App\Livewire\SiteLogs;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Site;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/** Sites: the list, the create form and each site's page with its tabs (§7.3, §9). */
class SiteResource extends Resource
{
    protected static ?string $model = Site::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Sites;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('zimam.sites.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('zimam.sites.title');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->schema([
                TextInput::make('name')
                    ->label(__('zimam.sites.fields.name'))
                    ->helperText(__('zimam.sites.fields.name_help'))
                    ->required()
                    ->maxLength(24)
                    ->regex(Site::NAME_PATTERN)
                    ->notIn(Site::RESERVED_NAMES)
                    ->unique(Site::class, 'name')
                    ->validationMessages([
                        'regex' => __('zimam.sites.validation.name'),
                        'not_in' => __('zimam.sites.validation.reserved'),
                        'unique' => __('zimam.sites.validation.name_taken'),
                    ]),
                TextInput::make('domain')
                    ->label(__('zimam.sites.fields.domain'))
                    ->helperText(__('zimam.sites.fields.domain_help'))
                    ->required()
                    ->maxLength(253)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $hostname = Domain::normalize((string) $value);
                        if (! Domain::isValid($hostname)) {
                            $fail(__('zimam.sites.validation.domain'));
                        } elseif (Domain::where('hostname', $hostname)->exists()) {
                            $fail(__('zimam.sites.validation.domain_taken'));
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state): string => Domain::normalize((string) $state))
                    ->live(onBlur: true)
                    // Offered by default for a name like shop.com, not for blog.shop.com.
                    ->afterStateUpdated(fn (Set $set, ?string $state) => $set('www', self::offersWww((string) $state))),
                Checkbox::make('www')
                    ->label(fn (Get $get): string => __('zimam.sites.fields.www', ['domain' => filled($get('domain')) ? Domain::normalize((string) $get('domain')) : __('zimam.sites.fields.www_blank')]))
                    ->helperText(__('zimam.sites.fields.www_help'))
                    ->default(false)
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $hostname = Domain::normalize((string) $get('domain'));
                        if (! $value || ! Domain::isValid($hostname)) {
                            return; // the domain field says what is wrong
                        }
                        if (! Domain::isValid(Domain::wwwOf($hostname))) {
                            $fail(__('zimam.sites.validation.domain'));
                        } elseif (Domain::where('hostname', Domain::wwwOf($hostname))->exists()) {
                            $fail(__('zimam.sites.validation.www_taken', ['domain' => $hostname]));
                        }
                    }),
                ToggleButtons::make('type')
                    ->label(__('zimam.sites.fields.type'))
                    ->options([Site::PHP => __('zimam.sites.types.php'), Site::LARAVEL => __('zimam.sites.types.laravel'), Site::STATIC => __('zimam.sites.types.static')])
                    ->default(Site::PHP)
                    ->inline()
                    ->live()
                    ->required()
                    ->in(Site::TYPES),
                Select::make('php_version')
                    ->label(__('zimam.sites.fields.php_version'))
                    ->options(fn (CreateSite $livewire): array => $livewire->phpVersionOptions())
                    ->default(fn (CreateSite $livewire): ?string => $livewire->defaultPhpVersion())
                    ->noOptionsMessage(__('zimam.sites.fields.php_none'))
                    ->visible(fn (Get $get): bool => in_array($get('type'), [Site::PHP, Site::LARAVEL], true))
                    ->required(fn (Get $get): bool => in_array($get('type'), [Site::PHP, Site::LARAVEL], true))
                    ->selectablePlaceholder(false),
            ]),
        ]);
    }

    /**
     * The tabs, in groups (OQ8). They are vertical for the keyboard and for
     * screen readers; where the theme lays them in a row, the left and right
     * arrows do what up and down do.
     */
    public static function infolist(Schema $schema): Schema
    {
        $arrow = fn (string $key): string => "if (\$event.target.role === 'tab') { \$event.preventDefault(); \$event.target.dispatchEvent(new KeyboardEvent('keydown', { key: '{$key}', bubbles: true })) }";

        return $schema->columns(1)->components([
            Tabs::make(__('zimam.sites.tabs.label'))
                ->vertical()
                ->scrollable()
                ->contained(false)
                ->extraAttributes(['class' => 'zimam-tabs'])
                ->extraAlpineAttributes(['x-on:keydown.left' => $arrow('ArrowUp'), 'x-on:keydown.right' => $arrow('ArrowDown')])
                ->tabs([
                    ...self::group('site', [
                        Tab::make(__('zimam.sites.tabs.overview'))->schema([
                            View::make('filament.sites.overview')->viewData(fn (ViewSite $livewire): array => $livewire->bulletin()),
                        ]),
                        Tab::make(__('zimam.sites.tabs.domains'))->schema([
                            Livewire::make(DomainsTab::class, fn (Site $record): array => ['site' => $record])->key('site-domains'),
                        ]),
                        Tab::make(__('zimam.sites.tabs.security'))->schema([
                            Livewire::make(SecurityTab::class, fn (Site $record): array => ['site' => $record])->key('site-security'),
                        ]),
                    ]),
                    ...self::group('code', [
                        Tab::make(__('zimam.sites.tabs.deployments'))->schema([
                            Livewire::make(DeploymentsTab::class, fn (Site $record): array => ['site' => $record])->key('site-deployments'),
                        ]),
                        Tab::make(__('zimam.sites.tabs.environment'))->schema([
                            Livewire::make(EnvironmentTab::class, fn (Site $record): array => ['site' => $record])->key('site-environment'),
                        ]),
                        // A static site has no PHP to run workers (the agent refuses it with conflict).
                        Tab::make(__('zimam.sites.tabs.workers'))
                            ->visible(fn (Site $record): bool => $record->runsPhp())
                            ->schema([
                                Livewire::make(WorkersTab::class, fn (Site $record): array => ['site' => $record])->key('site-workers')->lazy(),
                            ]),
                        // A static site gets cron jobs, but not the Laravel scheduler (the tab says so).
                        Tab::make(__('zimam.sites.tabs.schedule'))->schema([
                            Livewire::make(ScheduleTab::class, fn (Site $record): array => ['site' => $record])->key('site-schedule')->lazy(),
                        ]),
                    ]),
                    ...self::group('data', [
                        Tab::make(__('zimam.sites.tabs.database'))->schema([
                            Livewire::make(DatabaseTab::class, fn (Site $record): array => ['site' => $record])->key('site-database')->lazy(),
                        ]),
                        Tab::make(__('zimam.sites.tabs.cache'))->schema([
                            Livewire::make(CacheTab::class, fn (Site $record): array => ['site' => $record])->key('site-cache')->lazy(),
                        ]),
                        Tab::make(__('zimam.sites.tabs.backups'))->schema([
                            Livewire::make(BackupsTab::class, fn (Site $record): array => ['site' => $record])->key('site-backups')->lazy(),
                        ]),
                    ]),
                    ...self::group('activity', [
                        Tab::make(__('zimam.sites.tabs.jobs'))->schema([
                            Livewire::make(SiteJobs::class, fn (Site $record): array => ['site' => $record])->key('site-jobs'),
                        ]),
                        Tab::make(__('zimam.sites.tabs.logs'))->schema([
                            Livewire::make(SiteLogs::class, fn (Site $record): array => ['site' => $record])->key('site-logs'),
                        ]),
                    ]),
                ]),
        ]);
    }

    /**
     * The first tab of a group carries the group's name, which the theme writes above it.
     *
     * @param  non-empty-list<Tab>  $tabs
     * @return list<Tab>
     */
    private static function group(string $name, array $tabs): array
    {
        $tabs[0]->extraAttributes(['data-group' => __("zimam.sites.groups.{$name}")]);

        return $tabs;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->stackedOnMobile()
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['primaryDomain', 'certificate'])
                ->withCount('aliases')
                ->withMax(['deployments as deployed_at' => fn (Builder $query) => $query->where('status', Deployment::SUCCEEDED)], 'finished_at'))
            ->emptyStateHeading(fn (): string => Site::query()->exists() ? __('zimam.sites.no_match') : __('zimam.dashboard.sites.empty.heading'))
            ->emptyStateDescription(fn (): ?string => Site::query()->exists() ? null : __('zimam.dashboard.sites.empty.text'))
            ->emptyStateActions([
                AgentHealth::guard(CreateAction::make('createFirst')->visible(fn (): bool => ! Site::query()->exists())),
            ])
            ->columns([
                TextColumn::make('name')
                    ->label(__('zimam.sites.fields.name'))
                    ->weight('bold')
                    ->searchable(fn (): bool => Site::query()->exists()),
                TextColumn::make('primaryDomain.hostname')
                    ->label(__('zimam.sites.fields.domain'))
                    ->formatStateUsing(fn (string $state, Site $record): string => Domain::short($state, 40).($record->aliases_count > 0 ? ' '.__('zimam.sites.fields.more_domains', ['count' => $record->aliases_count]) : ''))
                    ->extraAttributes(fn (?string $state): array => ['title' => (string) $state]),
                TextColumn::make('status')
                    ->label(__('zimam.sites.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("zimam.sites.status.{$state}"))
                    ->color(fn (string $state): string => self::statusColor($state)),
                TextColumn::make('https')
                    ->label(__('zimam.sites.fields.https'))
                    ->state(fn (Site $record): string => self::httpsWords($record->certificate))
                    ->extraAttributes(fn (Site $record): array => ['class' => match ($record->certificate?->severity()) {
                        null => '',
                        default => 'zimam-word-'.$record->certificate->severity(),
                    }]),
                TextColumn::make('type')
                    ->label(__('zimam.sites.fields.type'))
                    ->formatStateUsing(fn (string $state): string => __("zimam.sites.types.{$state}"))
                    ->visibleFrom('sm'),
                TextColumn::make('php_version')
                    ->label(__('zimam.sites.fields.php_version'))
                    ->placeholder('—')
                    ->visibleFrom('sm'),
                TextColumn::make('deployed_at')
                    ->label(__('zimam.sites.fields.last_deploy'))
                    ->formatStateUsing(fn (string $state): string => CarbonImmutable::parse($state)->diffForHumans())
                    ->placeholder(__('zimam.sites.never')),
            ]);
    }

    /** Whether the site answers over HTTPS, and how its certificate stands. */
    private static function httpsWords(?Certificate $certificate): string
    {
        return match ($certificate?->status) {
            Certificate::ISSUED => $certificate->daysLeft() === 0
                ? __('zimam.sites.https.expired')
                : trans_choice('zimam.sites.https.on', $certificate->daysLeft(), ['days' => $certificate->daysLeft()]),
            Certificate::ISSUING => __('zimam.sites.https.issuing'),
            Certificate::FAILED => __('zimam.sites.https.failed'),
            default => __('zimam.sites.https.none'),
        };
    }

    /** Whether www.<domain> is offered by default: only a name with exactly two labels. */
    public static function offersWww(string $domain): bool
    {
        $hostname = Domain::normalize($domain);

        return Domain::isValid($hostname) && ! Str::startsWith($hostname, 'www.') && substr_count($hostname, '.') === 1;
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            Site::ACTIVE => 'success',
            Site::FAILED => 'danger',
            default => 'warning',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSites::route('/'),
            'create' => CreateSite::route('/create'),
            'view' => ViewSite::route('/{record}'),
        ];
    }
}
