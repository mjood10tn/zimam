<?php

namespace App\Actions;

use App\Agent\Exceptions\AgentException;
use App\Mcp\CurrentConnection;
use App\Models\Domain;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;

/**
 * Creates a site's rows, then submits site.provision. A refusal removes the
 * rows again and is rethrown. Site::errors() checks $data first.
 */
final class CreateSite
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param array<string, mixed> $data name, type, domain, php_version, www */
    public function run(array $data): Site
    {
        $site = DB::transaction(function () use ($data): Site {
            $hostname = Domain::normalize($data['domain']);
            $site = Site::create([
                'name' => $data['name'],
                'type' => $data['type'],
                'php_version' => $data['type'] !== Site::STATIC ? $data['php_version'] ?? null : null,
                'status' => Site::PROVISIONING,
                // Made by an AI tool, so in setup for that tool (D7); null for the owner's.
                'ai_setup_connection_id' => app(CurrentConnection::class)->id(),
            ]);
            $site->domains()->create(['hostname' => $hostname, 'is_primary' => true]);
            // The www name starts as a redirecting extra name, one provision job (D1).
            if ($data['www'] ?? false) {
                $site->domains()->create(['hostname' => Domain::wwwOf($hostname), 'is_primary' => false]);
            }
            $site->securitySettings()->create();

            return $site;
        });

        try {
            $this->submit->run($site->provisionCommand(), $site);
        } catch (AgentException|Halt $e) {
            $site->delete();

            throw $e;
        }

        return $site;
    }
}
