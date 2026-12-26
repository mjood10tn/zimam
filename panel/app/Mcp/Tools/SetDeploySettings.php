<?php

namespace App\Mcp\Tools;

use App\Actions\SaveDeploySettings;
use App\Models\AiConnection;
use App\Models\SiteRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The deploy settings but the script, which needs the owner (D4). Nothing goes to the server until the next deploy. */
final class SetDeploySettings extends ZimamTool
{
    private const SETTINGS = ['auto_deploy', 'run_composer', 'keep_releases'];

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.set_deploy_settings.{$input}");

        return [
            ...$this->siteSchema($schema),
            'auto_deploy' => $schema->boolean()->description($text('auto_deploy')),
            'run_composer' => $schema->boolean()->description($text('run_composer')),
            'keep_releases' => $schema->integer()->min(SiteRepository::MIN_KEEP_RELEASES)->max(SiteRepository::MAX_KEEP_RELEASES)->description($text('keep_releases')),
        ];
    }

    protected function rules(): array
    {
        return [
            ...$this->siteRules(),
            'auto_deploy' => ['boolean:strict'],
            'run_composer' => ['boolean:strict'],
            'keep_releases' => ['integer', 'between:'.SiteRepository::MIN_KEEP_RELEASES.','.SiteRepository::MAX_KEEP_RELEASES],
        ];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $repository = $site->repository ?? $this->refuse('site', 'needs_repository');
        // SaveDeploySettings would store it as off.
        if (($input['run_composer'] ?? false) && ! $site->runsPhp()) {
            $this->refuse('run_composer', 'no_php');
        }
        $changes = array_intersect_key($input, array_flip(self::SETTINGS));
        if ($changes === []) {
            $this->refuse('settings', 'no_setting');
        }
        app(SaveDeploySettings::class)->run($repository, $changes);

        return $repository->only(self::SETTINGS);
    }
}
