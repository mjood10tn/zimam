<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteEnvRead;
use App\Models\AiConnection;
use App\Support\EnvFile;
use App\Support\MalformedEnvFile;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The names a site's .env sets, never a value. */
final class ListEnvKeys extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.list_env_keys.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $content = app(AgentClient::class)->call(new SiteEnvRead($site->name))->data['content'];
        try {
            return ['keys' => EnvFile::parse($content)->keys()];
        } catch (MalformedEnvFile $e) {
            // The line's number only: its text, and the exception's key, may be part of a value.
            throw ValidationException::withMessages(['site' => __('zimam.ai.env_malformed', ['line' => $e->envLine])]);
        }
    }
}
