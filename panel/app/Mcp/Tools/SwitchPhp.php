<?php

namespace App\Mcp\Tools;

use App\Actions\SwitchSitePhp;
use App\Agent\ServerStatus;
use App\Models\AiConnection;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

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
        return $this->onSite($input['site'], function (Site $site) use ($input): array {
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
                $installed = array_column(ServerStatus::current()?->data['php']['installed'] ?? [], 'version');
                throw ValidationException::withMessages(['version' => __('zimam.ai.'.(in_array($input['version'], $installed, true) ? 'php_unsupported' : 'php_not_installed'), ['version' => $input['version']])
                    .' '.($options === [] ? __('zimam.ai.php_no_other') : __('zimam.ai.php_options', ['versions' => implode(', ', array_keys($options))]))]);
            }

            return $this->started(app(SwitchSitePhp::class)->run($site, $input['version']));
        });
    }
}
