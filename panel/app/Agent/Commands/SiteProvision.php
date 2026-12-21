<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Creates a site, or continues one whose provisioning failed (§9.2). A static site sends no php_version. */
final class SiteProvision extends AgentCommand
{
    /** @param list<string> $aliases extra domains, sorted; left out of the params when empty */
    public function __construct(
        public readonly string $siteName,
        public readonly string $domain,
        public readonly string $type,
        public readonly ?string $phpVersion = null,
        public readonly array $aliases = [],
        public readonly bool $redirectAliases = true,
    ) {}

    public function name(): string
    {
        return 'site.provision';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        $params = ['name' => $this->siteName, 'domain' => $this->domain, 'type' => $this->type];
        if ($this->phpVersion !== null) {
            $params['php_version'] = $this->phpVersion;
        }

        if ($this->aliases !== []) {
            $params['aliases'] = array_values($this->aliases);
            $params['redirect_aliases'] = $this->redirectAliases;
        }

        return $params;
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 300;
    }
}
