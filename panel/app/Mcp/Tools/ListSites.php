<?php

namespace App\Mcp\Tools;

use App\Mcp\SiteSetup;
use App\Models\AiConnection;
use App\Models\Certificate;
use App\Models\Site;

/** The Sites page's list. */
final class ListSites extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $sites = Site::query()->with(['primaryDomain', 'certificate'])->orderBy('name')->get();

        return ['sites' => $sites->map(fn (Site $site): array => self::summary($site, $connection))->all()];
    }

    /** @return array<string, mixed> what list_sites and get_site both say of a site */
    public static function summary(Site $site, AiConnection $connection): array
    {
        $certificate = $site->certificate;

        return [
            'name' => $site->name,
            'domain' => $site->primaryDomain?->hostname,
            'type' => $site->type,
            'php' => $site->php_version,
            'status' => $site->status,
            'https' => $certificate?->status === Certificate::ISSUED && $certificate->daysLeft() > 0,
            // Whether this tool may still set the site up without asking (D7).
            'setup' => SiteSetup::covers($site, $connection),
        ];
    }
}
