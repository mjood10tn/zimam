<?php

namespace App\Mcp\Tools;

use App\Actions\SwitchSitePhp;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The site's Switch PHP version: to an installed, supported version it doesn't run yet. */
final class SwitchPhp extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'version' => $schema->string()->required()->description(__('zimam.ai.tools.switch_php.version'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'version' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        if (! $site->runsPhp()) {
            $this->refuse('site', 'no_php');
        }
        $this->needsIdle($site);
        $this->needsAgent();
        if ($input['version'] === $site->php_version) {
            $this->refuse('version', 'same_php');
        }
        $options = $site->switchPhpOptions();
        if (! isset($options[$input['version']])) {
            $this->refuse('version', 'php_not_installed', ['versions' => implode(', ', array_keys($options)) ?: '-']);
        }

        return $this->started(app(SwitchSitePhp::class)->run($site, $input['version']));
    }
}
