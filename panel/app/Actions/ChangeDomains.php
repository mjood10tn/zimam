<?php

namespace App\Actions;

use App\Agent\Commands\SiteDomains;
use App\Agent\Exceptions\AgentConflict;
use App\Models\AgentJob;
use App\Models\Domain;
use App\Models\Site;

/**
 * Submits $aliases as the site's whole list of extra domains (D1). Nothing is
 * stored yet: the outcome writes what the agent says the site now answers on
 * (D4). Null $redirect keeps what the site does now.
 */
final class ChangeDomains
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param list<string> $aliases */
    public function run(Site $site, array $aliases, ?bool $redirect = null): AgentJob
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        // Normalised first, so two spellings of one name are one; a blank is no name (idn_to_ascii('') throws on PHP 8.4).
        $aliases = array_filter(array_map('trim', $aliases), fn (string $alias): bool => $alias !== '');
        $aliases = array_values(array_unique(array_map(Domain::normalize(...), $aliases)));
        sort($aliases, SORT_STRING);
        $job = $this->submit->run(new SiteDomains($site->name, $aliases, $redirect ?? $site->redirect_aliases), $site);
        $site->update(['last_error' => null]);

        return $job;
    }
}
