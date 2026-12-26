<?php

namespace App\Mcp\Tools;

use App\Actions\SaveDeploySettings;
use App\Mcp\Change;
use App\Mcp\CurrentConnection;
use App\Mcp\LogText;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The deploy script, kept in the panel and sent with each deploy, so the panel's row is what will run. */
final class SetDeployScript extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->siteSchema($schema),
            'script' => $schema->string()->required()->description(__('zimam.ai.tools.set_deploy_script.script', ['max' => SiteRepository::MAX_SCRIPT_BYTES])),
        ];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'script' => ['present', 'string']];
    }

    protected function mayBeBlank(): array
    {
        return ['script'];
    }

    public function check(array $input): array
    {
        if (($error = SiteRepository::scriptError($input['script'])) !== null) {
            throw ValidationException::withMessages(['script' => $error]);
        }
        $site = $this->site($input['site']);
        if ($site->repository === null) {
            $this->refuse('site', 'needs_repository');
        }

        return ['site' => $site->name, 'script' => $input['script']];
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        return [
            $this->siteChange($arguments['site']),
            new Change($this->text('changes.script'), (string) $this->site($arguments['site'])->repository?->deploy_script, $arguments['script']),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.code'), $this->text('notes.later')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        // One transaction, which holds SQLite's write lock from its start: the
        // owner may save a script of their own at this moment, and it stays.
        DB::transaction(function () use ($arguments): void {
            $site = $this->site($arguments['site']);
            if ($this->unasked() && ! SiteSetup::covers($site, app(CurrentConnection::class)->get())) {
                $this->refuse('site', 'setup_over');
            }
            $repository = $site->repository ?? $this->refuse('site', 'needs_repository');
            app(SaveDeploySettings::class)->run($repository, ['deploy_script' => $arguments['script']]);
            if ($this->unasked()) {
                $repository->update(['ai_changed_at' => now()]);
            }
        });

        return null;
    }

    protected function answer(array $arguments, ?AgentJob $job): array
    {
        $repository = $this->site($arguments['site'])->repository;

        // A script may call a deploy URL, as get_repository says.
        return $repository->only(['auto_deploy', 'run_composer', 'keep_releases']) + ['deploy_script' => LogText::mask((string) $repository->deploy_script)];
    }
}
