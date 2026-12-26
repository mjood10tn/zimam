<?php

namespace App\Mcp\Tools;

use App\Actions\CreateSite as Create;
use App\Agent\ServerStatus;
use App\Models\AiConnection;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The New site form. The site is then in setup for this tool (D7). */
final class CreateSite extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.create_site.{$input}");

        return [
            'name' => $schema->string()->required()->description($text('name')),
            'domain' => $schema->string()->required()->description($text('domain')),
            'type' => $schema->string()->enum(Site::TYPES)->required()->description($text('type')),
            'php_version' => $schema->string()->description($text('php_version')),
            'www' => $schema->boolean()->description($text('www')),
        ];
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string'],
            'domain' => ['required', 'string'],
            'type' => ['required', 'string', 'in:'.implode(',', Site::TYPES)],
            'php_version' => ['string'],
            'www' => ['boolean:strict'],
        ];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        if ($input['type'] === Site::STATIC && isset($input['php_version'])) {
            $this->refuse('php_version', 'php_for_static');
        }
        $this->needsAgent();
        // The form starts on the server's default version.
        if ($input['type'] !== Site::STATIC && ! isset($input['php_version'])) {
            $input['php_version'] = ServerStatus::current()?->data['php']['default'] ?? null;
        }
        if (($errors = Site::errors($input)) !== []) {
            throw ValidationException::withMessages($errors);
        }
        $site = app(Create::class)->run($input);

        return $this->started($site->jobs()->latest('id')->firstOrFail());
    }
}
