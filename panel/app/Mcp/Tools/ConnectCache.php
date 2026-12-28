<?php

namespace App\Mcp\Tools;

use App\Actions\ConnectService;
use App\Mcp\Tools\Concerns\ConnectsAService;
use App\Models\AgentJob;
use App\Models\ServerService;
use App\Models\SiteCredential;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Cache tab's new password and Write to .env, in one. */
final class ConnectCache extends ApprovalTool
{
    use ConnectsAService;

    private static function kind(): string
    {
        return SiteCredential::VALKEY;
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    protected function rules(): array
    {
        return $this->siteRules();
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        if (! ServerService::isInstalled(ServerService::VALKEY)) {
            $this->refuse('site', 'needs_valkey');
        }
        $this->needsWritableEnv($site);

        return ['site' => $site->name];
    }

    public function changes(array $arguments): array
    {
        return [$this->siteChange($arguments['site']), ...$this->connectionChanges($arguments['site'])];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(ConnectService::class)->run($this->site($arguments['site']), self::kind());
    }
}
