<?php

namespace App\Mcp\Tools;

use App\Actions\RunSecurityChecks as Checks;
use App\Models\AiConnection;

/** The Security checks page's button. */
final class RunSecurityChecks extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $this->needsAgent();

        return $this->started(app(Checks::class)->run());
    }
}
