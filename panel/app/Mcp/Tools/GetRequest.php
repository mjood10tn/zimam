<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\AiRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** How a request that waits for the owner went (D6). A tool sees only its own. */
final class GetRequest extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['request' => $schema->string()->required()->description(__('zimam.ai.tools.get_request.request'))];
    }

    protected function rules(): array
    {
        return ['request' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $request = $connection->requests()->where('public_id', $input['request'])->first()
            ?? throw ValidationException::withMessages(['request' => __('zimam.ai.unknown_request')]);

        return [
            // Nothing marks it when its hour ends.
            'status' => $request->status === AiRequest::OPEN && $request->expires_at->isPast() ? AiRequest::EXPIRED : $request->status,
            'error' => $request->error,
            'job' => $request->agent_job_id,
        ];
    }
}
