<?php

namespace App\Mcp\Tools;

use App\Actions\RollbackSite as Rollback;
use App\Agent\AgentClient;
use App\Agent\Commands\SiteReleases;
use App\Mcp\Change;
use App\Models\AgentJob;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Deployments tab's Roll back. */
final class RollbackSite extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'release' => $schema->string()->required()->description(__('zimam.ai.tools.rollback_site.release'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'release' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        if (! ($site->repository?->isConnected() ?? false)) {
            $this->refuse('site', 'needs_repository');
        }
        $this->needsIdle($site);
        $this->needsAgent();
        $releases = app(AgentClient::class)->call(new SiteReleases($site->name))->data;
        if (! in_array($input['release'], Rollback::targets($releases), true)) {
            throw ValidationException::withMessages(['release' => __('zimam.deployments.rollback.gone', ['release' => $input['release']])]);
        }
        // Kept for the page, so that changes() asks the server nothing: check() reads it anew each time.
        $live = collect($releases['releases'])->firstWhere('active', true)['id'] ?? null;

        return ['site' => $site->name, 'release' => $input['release'], 'live' => $live];
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $changes = [
            $this->siteChange($arguments['site']),
            new Change($this->text('changes.release'), $arguments['live'] ?? null, $arguments['release']),
        ];
        if ($this->site($arguments['site'])->workers()->exists()) {
            $changes[] = new Change($this->text('changes.workers'), $this->text('changes.workers_now'), $this->text('changes.workers_after'));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.code'), $this->text('notes.shared'), $this->text('notes.next')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(Rollback::class)->run($this->site($arguments['site']), $arguments['release']);
    }
}
