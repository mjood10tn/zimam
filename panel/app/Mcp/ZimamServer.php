<?php

namespace App\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\Discover;
use Laravel\Mcp\Server\Methods\Initialize;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Methods\Ping;

/**
 * What answers at /mcp (D3, D4). Only tools: the package's prompts,
 * resources, completions and its one streaming method are off. The tools are
 * the catalogue's, and each decides by its row's box whether it is offered.
 */
final class ZimamServer extends Server
{
    protected string $name = 'Zimam';

    /** Of the tools, not of the release: the panel would have to ask the agent for that. */
    protected string $version = '1.0.0';

    protected array $capabilities = [self::CAPABILITY_TOOLS => ['listChanged' => false]];

    protected array $methods = [
        'initialize' => Initialize::class,
        'server/discover' => Discover::class,
        'ping' => Ping::class,
        'tools/list' => ListTools::class,
        'tools/call' => CallTool::class,
    ];

    /** All 79 tools on one page: an AI app may read only the first. */
    public int $maxPaginationLength = 100;

    public int $defaultPaginationLength = 100;

    protected function boot(): void
    {
        $this->instructions = __('zimam.ai.instructions');
        $names = array_unique([...array_keys(ToolCatalog::TOOLS), ...ToolCatalog::ALWAYS]);
        $this->tools = array_values(array_filter(array_map(ToolCatalog::className(...), $names), class_exists(...)));
    }
}
