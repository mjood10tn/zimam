<?php

namespace App\Agent;

/** Lines read from a job's log, and the byte offset to read from next. */
final class JobLogChunk
{
    /**
     * @param  list<string>  $lines  without their newlines
     * @param  bool  $more  whether the log goes on although $offset could not move: a line that is
     *                      longer than one read, or still being written
     */
    public function __construct(
        public readonly array $lines,
        public readonly int $offset,
        public readonly bool $more = false,
    ) {}
}
