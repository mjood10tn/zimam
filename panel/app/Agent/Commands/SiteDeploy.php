<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Builds a release from the site's branch and makes it live (R02-D5). The
 * script is the owner's, run by the site user's bash (R02-D2); it is not a
 * secret. keep_releases is always sent, so the agent prunes by the panel's
 * setting. An empty script and no commit are left out.
 *
 * A site that deploys through the GitHub connection needs an access token.
 * SendAgentCommand adds it to a copy right before each send, so the command
 * that waits in the queue never has one.
 */
final class SiteDeploy extends AgentCommand
{
    /**
     * PHP refuses to serialize this value, and hides it in dumps and traces.
     * The default stays: a deploy that v1.1 queued unserializes without it.
     */
    private ?SensitiveParameterValue $access = null;

    public function __construct(
        public readonly string $site,
        public readonly string $trigger,
        public readonly bool $composer,
        public readonly int $keepReleases,
        public readonly string $script = '',
        public readonly ?string $commit = null,
    ) {}

    /** @param  array{repository_id: int, repository: string, token: string}  $access */
    public function withAccess(#[SensitiveParameter] array $access): self
    {
        $command = clone $this;
        $command->access = new SensitiveParameterValue($access);

        return $command;
    }

    public function name(): string
    {
        return 'site.deploy';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        $params = ['name' => $this->site, 'composer' => $this->composer, 'trigger' => $this->trigger, 'keep_releases' => $this->keepReleases];
        if ($this->script !== '') {
            $params['script'] = $this->script;
        }
        if ($this->commit !== null) {
            $params['commit'] = $this->commit;
        }
        if ($this->access !== null) {
            $params['access'] = $this->access->getValue();
        }

        return $params;
    }

    public function secretFields(): array
    {
        return ['access.token'];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 1800;
    }
}
