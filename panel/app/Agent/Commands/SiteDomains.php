<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/** Sets a site's whole list of extra domains, and whether they redirect to the main one (v0.9.0). */
final class SiteDomains extends AgentCommand
{
    /** @param list<string> $aliases the full new list, sorted, ASCII and lowercase; may be empty */
    public function __construct(
        public readonly string $siteName,
        public readonly array $aliases,
        public readonly bool $redirect,
    ) {}

    public function name(): string
    {
        return 'site.domains';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return ['name' => $this->siteName, 'aliases' => array_values($this->aliases), 'redirect' => $this->redirect];
    }

    /** Like cert.issue: every name is checked and put on the certificate. */
    public function runtimeMaxSeconds(): ?int
    {
        return 300;
    }
}
