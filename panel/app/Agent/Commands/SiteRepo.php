<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Connects a site to a GitHub repository and branch (R02-D4). The agent
 * makes the site's deploy key as the site user, or keeps the one it has
 * unless rotate_key is set, and answers with the public half only. With
 * $github the site reads the repository through the GitHub connection
 * instead, and no key is made.
 */
final class SiteRepo extends AgentCommand
{
    /**
     * GitHub's ids, which stay when a name changes. Not promoted, for its
     * default: a command that v1.1 queued unserializes without it.
     *
     * @var ?array{account_id: int, repository_id: int}
     */
    public ?array $github = null;

    public function __construct(
        public readonly string $site,
        public readonly string $repository,
        public readonly string $branch,
        public readonly bool $rotateKey = false,
        ?array $github = null,
    ) {
        $this->github = $github;
    }

    public function name(): string
    {
        return 'site.repo';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        $params = ['name' => $this->site, 'repository' => $this->repository, 'branch' => $this->branch];
        if ($this->rotateKey) {
            $params['rotate_key'] = true;
        }
        if ($this->github !== null) {
            $params['github'] = $this->github;
        }

        return $params;
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 600;
    }
}
