<?php

namespace App\Mcp\Tools;

use App\Actions\ManagePhp;
use App\Actions\SyncPhpVersions;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\PhpVersion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The PHP versions page's Make default. */
final class SetDefaultPhp extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['version' => $schema->string()->required()->description(__('zimam.ai.tools.set_default_php.version'))];
    }

    protected function rules(): array
    {
        return ['version' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        if (! PhpVersion::changing()) {
            app(SyncPhpVersions::class)->run();
        }
        $row = PhpVersion::where('version', $input['version'])->where('status', PhpVersion::INSTALLED)->first()
            ?? $this->refuse('version', 'php_not_installed', ['version' => $input['version']]);
        if ($row->is_default) {
            $this->refuse('version', 'same_default');
        }

        return ['version' => $row->version];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        return [new Change($this->text('changes.default'), PhpVersion::where('is_default', true)->value('version'), $arguments['version'])];
    }

    public function notes(array $arguments): array
    {
        return [new Words('zimam.php.set_default.description')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(ManagePhp::class)->setDefault(PhpVersion::where('version', $arguments['version'])->firstOrFail());
    }
}
