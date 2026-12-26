<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\SiteSecuritySetting;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's Security tab: the settings, and the protected users by name only. */
final class GetSiteSecurity extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.get_site_security.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $settings = $site->securitySettings ?? new SiteSecuritySetting;

        return [
            'force_https' => $settings->force_https,
            'hsts_max_age' => $settings->hsts_max_age,
            'hsts_include_subdomains' => $settings->hsts_include_subdomains,
            'headers_preset' => $settings->headers_preset,
            'block_risky_functions' => $settings->block_risky_functions,
            'restrict_to_site_folder' => $settings->restrict_to_site_folder,
            'ip_allow' => $settings->ip_allow,
            'ip_deny' => $settings->ip_deny,
            'password_protection' => $settings->password_protection,
            'users' => $site->basicAuthUsers()->orderBy('username')->pluck('username')->all(),
        ];
    }
}
