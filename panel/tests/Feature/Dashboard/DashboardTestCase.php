<?php

namespace Tests\Feature\Dashboard;

use App\Agent\AgentClient;
use App\Agent\Commands\SystemStatus;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Models\Certificate;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** A signed-in admin on 1 November 2026, 03:41:20 UTC, with a healthy fake agent. */
abstract class DashboardTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-01 03:41:20', 'UTC'));
        $this->useAgent(new FakeAgentClient);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    protected function useAgent(FakeAgentClient $agent): void
    {
        $this->agent = $agent;
        $this->app->instance(AgentClient::class, $agent);
    }

    /** @param array<string, mixed> $changes */
    protected function statusWith(array $changes): array
    {
        return array_replace((new FakeAgentClient)->call(new SystemStatus)->data, $changes);
    }

    protected function agentDown(): void
    {
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));
        $this->agent->respond('system.status', new AgentUnavailable('connect: no such file'));
        $this->travel(11)->seconds();
        $this->app->forgetScopedInstances();
    }

    /** An active PHP 8.4 site at <name>.example.com, its certificate good for $certificateDays unless null. */
    protected function site(string $name, ?int $certificateDays = 48, array $with = []): Site
    {
        $site = Site::create($with + ['name' => $name, 'type' => Site::PHP, 'php_version' => '8.4', 'status' => Site::ACTIVE]);
        $site->domains()->create(['hostname' => "{$name}.example.com", 'is_primary' => true]);
        if ($certificateDays !== null) {
            $site->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->addDays($certificateDays)]);
        }

        return $site;
    }
}
