<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Database;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;

/** What the tools that create and edit a backup plan check alike. */
trait ChecksPlanFields
{
    /** The form hides these fields for such a plan, so a tool's value would be dropped unsaid. */
    private function needsFieldsOfFrequency(array $input, string $frequency): void
    {
        if (isset($input['day']) && in_array($frequency, ['hourly', 'daily'], true)) {
            $this->refuse('day', 'day_without_weekly');
        }
        if (isset($input['time']) && $frequency === 'hourly') {
            $this->refuse('time', 'time_with_hourly');
        }
    }

    /**
     * @param  Builder<Site>|Builder<Database>  $active
     * @param  list<string>  $names
     * @return list<int>
     */
    private function ids(string $field, Builder $active, array $names): array
    {
        $ids = $active->whereIn('name', $names)->pluck('id', 'name')->all();
        $unknown = array_diff($names, array_keys($ids));
        if ($unknown !== []) {
            $this->refuse($field, "unknown_{$field}", ['names' => implode(', ', $unknown)]);
        }

        return array_values($ids);
    }
}
