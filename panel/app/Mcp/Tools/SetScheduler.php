<?php

namespace App\Mcp\Tools;

use App\Actions\SaveCronJobs;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The Schedule tab's scheduler switch: the site's cron jobs go with it, as stored. */
final class SetScheduler extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'enabled' => $schema->boolean()->required()->description(__('zimam.ai.tools.set_scheduler.enabled'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'enabled' => ['required', 'boolean:strict']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $id = $this->site($input['site'])->id;

        return $this->alone("site:{$id}", function () use ($input): array {
            $site = $this->site($input['site']);
            if (! $site->runsPhp()) {
                $this->refuse('site', 'no_php');
            }
            $this->needsIdle($site);
            if ($input['enabled'] === $site->scheduler_enabled) {
                $this->refuse('enabled', $input['enabled'] ? 'scheduler_already_on' : 'scheduler_already_off');
            }
            $this->needsAgent();

            return $this->started(app(SaveCronJobs::class)->run($site, $site->cronJobs()->orderBy('id')->get(), $input['enabled']));
        });
    }
}
