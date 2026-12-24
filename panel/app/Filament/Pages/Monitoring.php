<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\LiveMetrics;
use App\Filament\Widgets\MetricChart;
use App\Filament\Widgets\ServiceStates;
use BackedEnum;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Live values refreshed every 5 seconds with the warnings they raise, the
 * service states, then charts for 1 hour, 24 hours or 7 days (§7.3, §7.5).
 */
class Monitoring extends BaseDashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'monitoring';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 0;

    public static function getNavigationLabel(): string
    {
        return __('zimam.monitoring.title');
    }

    public function getTitle(): string
    {
        return __('zimam.monitoring.title');
    }

    /** The opening holds the page's name, so Filament's heading goes. */
    public function getHeading(): ?string
    {
        return null;
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-overview', 'zimam-monitoring'];
    }

    public function getWidgets(): array
    {
        return [
            LiveMetrics::class,
            ServiceStates::class,
        ];
    }

    /** The live widgets, then the charts under the one control for their range. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make($this->getColumns())->schema(fn (): array => [
                ...$this->getWidgetsSchemaComponents($this->getWidgets()),
                Group::make([
                    $this->getFiltersFormContentComponent(),
                    Grid::make(['default' => 1, 'md' => 2])->schema(fn (): array => $this->getWidgetsSchemaComponents(
                        array_map(fn (string $metric) => MetricChart::make(['metric' => $metric]), MetricChart::METRICS),
                    )),
                ])->extraAttributes(['class' => 'zimam-area-charts']),
            ]),
        ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'md' => 1, 'xl' => 1, '2xl' => 1])->components([
            ToggleButtons::make('range')
                ->label(__('zimam.monitoring.charts.range'))
                ->options(array_map(fn (string $range): string => __("zimam.monitoring.charts.ranges.{$range}"), array_combine(array_keys(MetricChart::RANGES), array_keys(MetricChart::RANGES))))
                ->default('hour')
                ->required()
                ->markAsRequired(false)
                ->grouped(),
        ]);
    }
}
