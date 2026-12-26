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
use SensitiveParameter;

/** The Domains tab's Remove. */
final class RemoveDomain extends ApprovalTool
{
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
        if (! in_array($domain, $site->aliasNames(), true)) {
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
        $domains = $site->domains()->orderByDesc('is_primary')->orderBy('hostname')->pluck('hostname');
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

        return app(ChangeDomains::class)->run($site, array_values(array_diff($site->aliasNames(), [$arguments['domain']])));
    }
}
