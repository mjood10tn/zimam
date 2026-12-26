<?php

namespace App\Mcp\Tools;

use App\Actions\ChangeDomains;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use SensitiveParameter;

/** The Domains tab's Remove. */
final class RemoveDomain extends ApprovalTool
{
    /** @var Collection<int, Domain>|null the site's names, read once: what is shown is what is sent */
    private ?Collection $names = null;

    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'domain' => $schema->string()->required()->description(__('zimam.ai.tools.remove_domain.domain'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'domain' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $domain = Domain::normalize($input['domain']);
        $this->names = null;
        if (! in_array($domain, $this->aliases($site), true)) {
            $this->refuse('domain', 'not_alias');
        }

        return ['site' => $site->name, 'domain' => $domain];
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $domains = $this->names($site)->pluck('hostname');
        $changes = [
            $this->siteChange($site->name),
            new Change($this->text('changes.removed'), $arguments['domain'], null),
            new Change($this->text('changes.domains'), $domains->implode("\n"), $domains->reject(fn (string $name): bool => $name === $arguments['domain'])->implode("\n")),
        ];
        if ($site->certificate?->status === Certificate::ISSUED) {
            $changes[] = new Change($this->text('changes.certificate'), $this->text('changes.certificate_now'), $this->text('changes.certificate_after'));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [
            new Words('zimam.domains.remove.description'),
            ...($this->site($arguments['site'])->certificate?->status === Certificate::ISSUED ? [new Words('zimam.domains.reissue_warning')] : []),
        ];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);

        return app(ChangeDomains::class)->run($site, array_values(array_diff($this->aliases($site), [$arguments['domain']])));
    }

    /** @return Collection<int, Domain> the primary one first */
    private function names(Site $site): Collection
    {
        return $this->names ??= $site->domains()->orderByDesc('is_primary')->orderBy('hostname')->get();
    }

    /** @return list<string> */
    private function aliases(Site $site): array
    {
        return $this->names($site)->where('is_primary', false)->pluck('hostname')->values()->all();
    }
}
