<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\SecurityFinding;
use App\Settings\PanelSettings;

/** What Server security shows of Cloudflare mode. No credentials are involved. */
final class GetCloudflare extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $cloudflare = app(PanelSettings::class)->cloudflare();

        return [
            'enabled' => $cloudflare['enabled'],
            'restrict_origin' => $cloudflare['restrict_origin'],
            'ranges' => SecurityFinding::cloudflareRanges(),
        ];
    }
}
