<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Site;

/** For a tool whose request is about the site named by "site". */
trait TargetsSite
{
    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }
}
