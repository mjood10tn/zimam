<?php

namespace App\Filament\Resources;

use App\Filament\NavigationGroup;
use App\Filament\Resources\AgentJobResource\Pages\ListAgentJobs;
use App\Filament\Resources\AgentJobResource\Pages\ViewAgentJob;
use App\Livewire\JobLog;
use App\Models\AgentJob;
use App\Models\Site;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Every job the panel submitted: the list with filters, and each job's page with its live log (§7.3). */
class AgentJobResource extends Resource
{
    protected static ?string $model = AgentJob::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Sites;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('zimam.jobs.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('zimam.jobs.title');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('aiConnection'))
            ->poll('5s')
            ->stackedOnMobile()
            ->emptyStateHeading(fn (Table $table): string => __($table->isFiltered() ? 'zimam.jobs.none_match' : 'zimam.jobs.empty'))
            ->recordUrl(fn (AgentJob $record): string => self::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('command')
                    ->label(__('zimam.jobs.fields.job'))
                    ->weight('bold')
                    ->formatStateUsing(fn (string $state): string => self::nameOf($state))
                    ->description(fn (AgentJob $record): HtmlString => new HtmlString('<code>'.e($record->command).'</code>'.self::by($record))),
                TextColumn::make('subject')
                    ->label(__('zimam.jobs.fields.subject'))
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('zimam.jobs.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("zimam.jobs.status.{$state}"))
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->description(fn (AgentJob $record): ?HtmlString => $record->elapsed() === null
                        ? null
                        : new HtmlString(view('components.job-bar', ['elapsed' => $record->elapsed(), 'limit' => $record->runtime_max_seconds, 'words' => true])->render())),
                TextColumn::make('created_at')
                    ->label(__('zimam.jobs.fields.created_at'))
                    ->since()
                    ->dateTimeTooltip(),
                TextColumn::make('finished_at')
                    ->label(__('zimam.jobs.fields.finished_at'))
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder('—')
                    ->alignEnd(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('zimam.jobs.fields.status'))
                    ->options(collect([AgentJob::WAITING, AgentJob::QUEUED, AgentJob::RUNNING, ...AgentJob::FINISHED])
                        ->mapWithKeys(fn (string $status): array => [$status => __("zimam.jobs.status.{$status}")])
                        ->all()),
                SelectFilter::make('command')
                    ->label(__('zimam.jobs.fields.job'))
                    ->options(fn (): array => AgentJob::query()->distinct()->orderBy('command')->pluck('command', 'command')->map(self::nameOf(...))->all()),
            ])
            ->filtersLayout(fn (): FiltersLayout => AgentJob::query()->exists() ? FiltersLayout::AboveContent : FiltersLayout::Hidden)
            ->filtersFormColumns(['sm' => 2])
            ->deferFilters(false);
    }

    /** Who started it, when an AI tool did. The tool chose its name, so it stands apart from the text around it. */
    private static function by(AgentJob $record): string
    {
        return $record->aiConnection === null ? '' : ' <span>'.__('zimam.ai.by', ['name' => '<bdi>'.e($record->aiConnection->name).'</bdi>']).'</span>';
    }

    /** What the job does, in words; a command without any keeps its name. */
    public static function nameOf(string $command): string
    {
        return __('zimam.jobs.names')[$command] ?? $command;
    }

    /** What went wrong, then the log, then the details; the page's opening has the job's name and how it went. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('zimam.jobs.fields.error'))
                ->visible(fn (AgentJob $record): bool => $record->status === AgentJob::FAILED && filled($record->error_message))
                ->schema([
                    Html::make(fn (AgentJob $record): HtmlString => new HtmlString('<p class="zimam-error">'.e($record->error_message).'</p>')),
                ]),
            Section::make(__('zimam.jobs.log.heading'))->schema([
                Livewire::make(JobLog::class, fn (AgentJob $record): array => ['agentJob' => $record])->key('job-log'),
            ]),
            Section::make(__('zimam.jobs.details'))->columns(3)->schema([
                TextEntry::make('command')
                    ->label(__('zimam.jobs.fields.command'))
                    ->fontFamily('mono'),
                TextEntry::make('subject')
                    ->label(__('zimam.jobs.fields.subject'))
                    ->placeholder('—'),
                TextEntry::make('related')
                    ->label(__('zimam.jobs.fields.related'))
                    ->state(fn (AgentJob $record): ?string => $record->related instanceof Site ? $record->related->name : null)
                    ->url(fn (AgentJob $record): ?string => $record->related instanceof Site ? SiteResource::getUrl('view', ['record' => $record->related]) : null)
                    ->placeholder('—'),
                TextEntry::make('created_at')->label(__('zimam.jobs.fields.created_at'))->dateTime('j M Y, H:i:s'),
                TextEntry::make('started_at')->label(__('zimam.jobs.fields.started_at'))->dateTime('j M Y, H:i:s')->placeholder('—'),
                TextEntry::make('finished_at')->label(__('zimam.jobs.fields.finished_at'))->dateTime('j M Y, H:i:s')->placeholder('—'),
                TextEntry::make('agent_job_id')->label(__('zimam.jobs.fields.agent_job_id'))->fontFamily('mono')->placeholder('—')->copyable(),
            ]),
        ]);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            AgentJob::SUCCEEDED => 'success',
            AgentJob::FAILED => 'danger',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgentJobs::route('/'),
            'view' => ViewAgentJob::route('/{record}'),
        ];
    }
}
