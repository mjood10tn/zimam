<?php

namespace App\Mcp\Tools\Concerns;

use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\SiteCronJob;
use App\Models\SiteWorker;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Workers and cron jobs go to the server as one list, rows it didn't take
 * included, so saving or deleting one sends those again. The owner is told.
 */
trait SendsWholeLists
{
    /** @var Collection<int, SiteWorker|SiteCronJob>|null */
    private ?Collection $rows = null;

    /**
     * The site's rows, read once: check() empties $rows first, and what is
     * shown is then what is sent.
     *
     * @return Collection<int, SiteWorker|SiteCronJob>
     */
    private function rows(HasMany $relation): Collection
    {
        return $this->rows ??= $relation->orderBy('id')->get();
    }

    /**
     * A row the server didn't take shows stored values as "now", though it may
     * not have them: the line says so.
     *
     * @return list<Change> none for a new row, or one that was saved
     */
    private function lastSave(SiteWorker|SiteCronJob|null $old): array
    {
        return $old === null || $old->status === 'active' ? [] : [
            new Change(new Words('zimam.ai.row_state'), new Words("zimam.ai.sent_again_was.{$old->status}"), new Words('zimam.ai.saved_again')),
        ];
    }

    /**
     * @param  Collection<int, SiteWorker|SiteCronJob>  $others  the rows that go with the one being saved or deleted
     * @param  string  $id  the column that names a row
     * @return list<Change>
     */
    private function sentAgain(Collection $others, string $id): array
    {
        return $others->where('status', '!=', 'active')->map(fn (SiteWorker|SiteCronJob $row): Change => new Change(
            new Words('zimam.ai.sent_again'),
            new Words("zimam.ai.sent_again_was.{$row->status}"),
            collect($row->spec())->except('id')->map(fn (mixed $value, string $key): string => "{$key}: ".(is_array($value) ? implode(', ', $value) : (is_bool($value) ? json_encode($value) : $value)))->implode("\n"),
            $row->{$id},
        ))->values()->all();
    }
}
