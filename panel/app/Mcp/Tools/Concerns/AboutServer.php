<?php

namespace App\Mcp\Tools\Concerns;

/** For a tool about the server itself: it has no row, so there is none to compare. */
trait AboutServer
{
    public function target(array $arguments): null
    {
        return null;
    }

    public function aboutServer(): bool
    {
        return true;
    }
}
