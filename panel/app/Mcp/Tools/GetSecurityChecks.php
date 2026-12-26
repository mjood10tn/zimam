<?php

namespace App\Mcp\Tools;

use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;

/** The latest results of the security checks (§9.7), in the order the Security checks page lists them. */
final class GetSecurityChecks extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->description(__('zimam.ai.tools.get_security_checks.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = isset($input['site']) ? $this->site($input['site']) : null;
        $rows = fn (Collection $findings, array $checks, ?string $name): array => SecurityFinding::inOrder($findings, $checks)
            ->map(fn (SecurityFinding $finding): array => [
                'site' => $name,
                'check' => $finding->check,
                'name' => __("zimam.checks.names.{$finding->check}"),
                'status' => $finding->status,
                'detail' => $finding->detail === null ? null : LogText::mask($finding->detail),
                'checked_at' => self::time($finding->checked_at),
            ])->all();
        if ($site !== null) {
            return ['checks' => $rows($site->securityFindings, SecurityFinding::SITE_CHECKS, $site->name)];
        }

        $checks = $rows(SecurityFinding::query()->where('scope', 'server')->get(), SecurityFinding::SERVER_CHECKS, null);
        foreach (Site::query()->with('securityFindings')->orderBy('name')->get() as $each) {
            array_push($checks, ...$rows($each->securityFindings, SecurityFinding::SITE_CHECKS, $each->name));
        }

        return ['checks' => $checks];
    }
}
