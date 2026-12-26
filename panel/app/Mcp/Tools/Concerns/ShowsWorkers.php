<?php

namespace App\Mcp\Tools\Concerns;

use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\SiteWorker;

/** A worker's settings, one line for each field of the Workers tab's form. */
trait ShowsWorkers
{
    use SendsWholeLists;

    /** @return list<Change> $old becoming $new; null is no worker */
    private function workerChanges(?SiteWorker $old, ?SiteWorker $new): array
    {
        $now = $old === null ? [] : self::fields($old);
        $after = $new === null ? [] : self::fields($new);

        return array_map(
            fn (string $field): Change => new Change(new Words("zimam.workers.fields.{$field}"), $now[$field] ?? null, $after[$field] ?? null),
            array_keys($now + $after),
        );
    }

    /** @return array<string, string|Words> */
    private static function fields(SiteWorker $worker): array
    {
        $fields = [
            'kind' => new Words("zimam.workers.fields.kinds.{$worker->kind}"),
            'processes' => (string) $worker->processes,
            'memory_mb' => (string) $worker->memory_mb,
        ];
        if ($worker->kind === SiteWorker::CUSTOM) {
            return $fields + ['command' => (string) $worker->command];
        }
        $fields += [
            'connection' => $worker->getAttribute('connection') ?? new Words('zimam.ai.workers.connection_default'),
            'queues' => ($worker->queues ?? []) === [] ? new Words('zimam.ai.workers.queue_default') : implode(', ', $worker->queues),
        ];
        foreach (array_keys(SiteWorker::OPTIONS) as $option) {
            $fields[$option] = $worker->{$option} === null ? new Words('zimam.ai.workers.option_default') : (string) $worker->{$option};
        }

        return $fields;
    }
}
