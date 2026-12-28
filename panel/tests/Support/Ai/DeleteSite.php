<?php

namespace Tests\Support\Ai;

use App\Mcp\Change;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Site;
use Closure;

/** Stands in for the real one, in what a test gives it: each closure takes the arguments. */
final class DeleteSite extends ApprovalTool
{
    public function __construct(
        private readonly ?Closure $changes = null,
        private readonly ?Closure $notes = null,
        private readonly ?Closure $typed = null,
        private readonly ?Closure $target = null,
        private readonly ?Closure $perform = null,
    ) {}

    public function check(array $input): array
    {
        return $input;
    }

    public function target(array $arguments): ?Site
    {
        return $this->target === null ? Site::where('name', $arguments['site'])->first() : ($this->target)($arguments);
    }

    public function changes(array $arguments): array
    {
        return $this->changes === null ? [new Change(new Words('zimam.ai.request.site'), $arguments['site'], null)] : ($this->changes)($arguments);
    }

    public function notes(array $arguments): array
    {
        return $this->notes === null ? [] : ($this->notes)($arguments);
    }

    public function typed(array $arguments): array
    {
        return $this->typed === null ? [] : ($this->typed)($arguments);
    }

    public function perform(array $arguments, array $typed = []): ?AgentJob
    {
        return $this->perform === null ? null : ($this->perform)($arguments);
    }
}
