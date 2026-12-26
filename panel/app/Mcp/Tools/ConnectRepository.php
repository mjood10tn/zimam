<?php

namespace App\Mcp\Tools;

use App\Actions\ConnectRepository as Connect;
use App\Agent\AgentClient;
use App\Agent\Commands\SiteList;
use App\Mcp\Change;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Deployments tab's repository form, without a new key. The webhook secret and the deploy URL stay in the panel. */
final class ConnectRepository extends ApprovalTool
{
    /** @var array<string, array{string|null, string|null}> each site's repository and branch on the server, read once with the check */
    private array $now = [];

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->siteSchema($schema),
            'repository' => $schema->string()->required()->description(__('zimam.ai.tools.connect_repository.repository')),
            'branch' => $schema->string()->default('main')->description(__('zimam.ai.tools.connect_repository.branch')),
        ];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'repository' => ['required', 'string'], 'branch' => ['string']];
    }

    public function check(array $input): array
    {
        $arguments = ['site' => $input['site'], 'repository' => $input['repository'], 'branch' => $input['branch'] ?? 'main'];
        if (! SiteRepository::isValidRepository($arguments['repository'])) {
            throw ValidationException::withMessages(['repository' => __('zimam.deployments.validation.repository')]);
        }
        if (! SiteRepository::isValidBranch($arguments['branch'])) {
            throw ValidationException::withMessages(['branch' => __('zimam.deployments.validation.branch')]);
        }
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->now[$site->name] = $this->onServer($site->name);

        return $arguments;
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        [$repository, $branch] = $this->now[$arguments['site']] ??= $this->onServer($arguments['site']);

        return [
            $this->siteChange($arguments['site']),
            new Change($this->text('changes.repository'), $repository, $arguments['repository']),
            new Change($this->text('changes.branch'), $branch, $arguments['branch']),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.code'), $this->text('notes.key')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);
        $marked = fn () => $this->unasked() && SiteRepository::where('site_id', $site->id)->update(['ai_changed_at' => now()]);
        try {
            // A job that waits for the agent could change the repository after the setup has ended.
            $result = app(Connect::class)->run($site, $arguments['repository'], $arguments['branch'], waitWhenBusy: ! $this->unasked());
        } catch (Halt $e) {
            $marked(); // no answer, but the server may have it

            throw $e;
        }
        $marked();

        return $result['job'];
    }

    protected function answer(array $arguments, ?AgentJob $job): array
    {
        return parent::answer($arguments, $job) + [
            'key_page' => "https://github.com/{$arguments['repository']}/settings/keys/new",
            'next' => __('zimam.ai.tools.connect_repository.next'),
        ];
    }

    /** @return array{string|null, string|null} */
    private function onServer(string $name): array
    {
        $sites = array_column(app(AgentClient::class)->call(new SiteList)->data['sites'] ?? [], null, 'name');

        return [$sites[$name]['repository'] ?? null, $sites[$name]['branch'] ?? null];
    }
}
