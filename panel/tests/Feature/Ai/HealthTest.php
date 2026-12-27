<?php

namespace Tests\Feature\Ai;

use App\Agent\Exceptions\AgentUnavailable;
use App\Mcp\Health;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Certificate;
use App\Models\SecurityFinding;
use App\Models\Site;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

/** "Is anything wrong?", from what the panel already knows (D5). */
final class HealthTest extends AiTestCase
{
    public function testAllWell(): void
    {
        $this->site();
        $this->job(AgentJob::SUCCEEDED, 1);
        $this->backup(BackupRun::SUCCEEDED);
        $this->finding('firewall_active', SecurityFinding::PASS);

        $this->assertSame(['ok' => true, 'problems' => [], 'not_checked' => []], Health::for(Permissions::defaults()));
        $this->callTool('get_health', as: $this->connection(Permissions::defaults()->toArray()))
            ->assertJsonPath('result.structuredContent', ['ok' => true, 'problems' => [], 'not_checked' => []]);
    }

    /** @return array<string, array{Closure(self): mixed, Row, string, string, ?string}> what is wrong, its row, then the problem's severity, title and page */
    public static function problems(): array
    {
        $metrics = fn (string $key, mixed $value): Closure => fn (self $t) => $t->agent->changeMetrics(fn (array $m): array => array_replace($m, [$key => $value]));
        $server = fn (string $key, mixed $value): Closure => fn (self $t) => $t->agent->changeServer(fn (array $s): array => array_replace($s, [$key => $value]));
        $site = fn (self $t): Site => $t->site();

        return [
            'a service' => [$metrics('services', [['unit' => 'nginx.service', 'active_state' => 'failed', 'unit_file_state' => 'enabled']]), Row::Status, 'critical', 'nginx.service is failed', null],
            'a disk' => [$metrics('disks', [['mount' => '/srv', 'used_bytes' => 9, 'available_bytes' => 1]]), Row::Status, 'warning', '/srv', '/admin/logs'],
            'a worker' => [fn (self $t) => $t->site() && $metrics('workers', [['site' => 'shop', 'worker' => 'mail', 'restarts' => 9, 'failing' => true, 'failed' => true]])($t), Row::Workers, 'critical', 'shop', '/admin/sites/1'],
            'a failed site' => [fn (self $t) => $site($t)->update(['status' => Site::FAILED, 'last_error' => "No room.\nMore."]), Row::Sites, 'critical', 'shop', '/admin/sites/1'],
            'a certificate' => [fn (self $t) => $site($t)->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->subDay()]), Row::Domains, 'critical', 'shop', '/admin/sites/1'],
            'a reboot' => [$server('reboot_required', true), Row::OsUpdates, 'warning', 'eboot', '#updates'],
            'security updates' => [$server('updates', ['total' => 3, 'security' => 2, 'checked_at' => '2026-11-01T00:00:00Z']), Row::OsUpdates, 'warning', 'security', '#updates'],
            'a Zimam update' => [$server('update_available', ['newest' => '9.9.9', 'newest_patch' => null]), Row::ZimamUpdates, 'warning', '9.9.9', '/admin/updates'],
            'the agent' => [fn (self $t) => $t->agent->respond('agent.version', new AgentUnavailable('gone')), Row::Status, 'critical', 'agent', null],
            'the agent, half' => [fn (self $t) => $t->agent->respond('system.status', new AgentUnavailable('gone')), Row::Status, 'critical', 'agent', null],
            'a job' => [fn (self $t) => $t->job(AgentJob::FAILED, 2), Row::Jobs, 'warning', 'Deploy', '/admin/agent-jobs/1'],
            'a backup' => [fn (self $t) => $t->backup(BackupRun::SUCCEEDED, BackupRun::FAILED), Row::Backups, 'critical', 'nightly', '/admin/backups'],
            'a failing check' => [fn (self $t) => $t->finding('firewall_active', SecurityFinding::FAIL), Row::Checks, 'critical', 'irewall', '#firewall'],
            'a site\'s check' => [fn (self $t) => $t->finding('dotfiles_blocked', SecurityFinding::WARN, $t->site()), Row::Checks, 'warning', 'shop', '/admin/sites/1'],
        ];
    }

    /** Each source alone. Without its box the problem isn't told, and the row is named instead. */
    #[DataProvider('problems')]
    public function testEachSource(Closure $wrong, Row $row, string $severity, string $title, ?string $url): void
    {
        $wrong($this);

        $health = Health::for(Permissions::defaults());
        $this->assertFalse($health['ok']);
        $this->assertCount(1, $health['problems'], json_encode($health));
        [$problem] = $health['problems'];
        $this->assertSame(['severity', 'title', 'detail', 'url'], array_keys($problem));
        $this->assertSame($severity, $problem['severity']);
        $this->assertStringContainsString($title, $problem['title']);
        $this->assertNotSame('', $problem['detail']);
        $this->assertStringNotContainsString("\n", $problem['detail']);
        $url === null ? $this->assertNull($problem['url']) : $this->assertStringEndsWith($url, $problem['url']);
        $this->assertSame([], $health['not_checked']);

        $without = Health::for(Permissions::fromArray(array_diff_key(Permissions::defaults()->toArray(), [$row->value => 1])));
        $this->assertSame(['ok' => true, 'problems' => [], 'not_checked' => [$row->label()]], $without);
    }

    public function testAnOlderFailedJobNeedsMoreHours(): void
    {
        $this->job(AgentJob::FAILED, 72);

        $this->assertTrue(Health::for(Permissions::defaults())['ok']);
        $this->assertFalse(Health::for(Permissions::defaults(), 168)['ok']);
        $tool = $this->connection(Permissions::defaults()->toArray());
        $this->callTool('get_health', ['hours' => 168], $tool)->assertJsonPath('result.structuredContent.ok', false);
        foreach ([0, 169] as $hours) {
            $this->assertStringStartsWith('hours: ', $this->toolError($this->callTool('get_health', ['hours' => $hours], $tool)));
        }
    }

    public function testOnlyThePlansNewestRunCounts(): void
    {
        $this->backup(BackupRun::FAILED, BackupRun::SUCCEEDED);

        $this->assertTrue(Health::for(Permissions::defaults())['ok']);
    }

    /** The first ones, and how many more: one broken thing can fail a job every minute. */
    public function testManyFailedJobs(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->job(AgentJob::FAILED, 1);
        }

        $problems = Health::for(Permissions::defaults())['problems'];
        $this->assertCount(21, $problems);
        $this->assertStringContainsString('5', end($problems)['title']);
    }

    /** What the dashboard tells from live values isn't told again from last night's checks, when it may be over. */
    public function testChecksThatAreLiveValuesAreLeftOut(): void
    {
        $this->finding('reboot_required', SecurityFinding::WARN);
        $this->finding('security_updates_pending', SecurityFinding::WARN);
        $this->finding('fail2ban_active', SecurityFinding::INCONCLUSIVE);

        $this->assertTrue(Health::for(Permissions::defaults())['ok']);
    }

    /** @return array<string, array{string, ?array{int, int, 2?: string}, list<string>}> the check's detail, the certificate's days left, hours since its change and status, then the problems' titles */
    public static function certificates(): array
    {
        $check = 'shop: Certificate valid';
        $missing = 'HTTPS is forced, but the site has no certificate.';
        $expired = 'The certificate expired on 2026-12-20.';
        $expiring = 'The certificate expires on 2026-12-30, and renewal hasn\'t replaced it.';

        return [
            'none, though HTTPS is forced' => [$missing, null, [$check]],
            'its file is gone, but the panel thinks all is well' => [$missing, [80, 0], [$check]],
            'its file is gone, and the panel has it ending' => [$missing, [5, 0], [$check, 'ends']],
            'told by the warning already' => [$expiring, [5, 30], ['ends']],
            'ended, told by the warning already' => [$expired, [-1, 30], ['ended']],
            'renewed since the check' => [$expired, [80, 0], []],
            'the panel\'s copy is older than the check' => [$expired, [80, 30], [$check]],
            'the panel has none' => [$expired, null, [$check]],
            'asked for again, and failed' => [$expired, [80, 0, Certificate::FAILED], [$check]],
            'other words' => ['Something new.', [80, 0], [$check]],
        ];
    }

    /**
     * A certificate's check runs once a night. It is left out only when the
     * warning says the same, or when the certificate was renewed since.
     *
     * @param  ?array{int, int, 2?: string}  $certificate
     * @param  list<string>  $told
     */
    #[DataProvider('certificates')]
    public function testCertificateChecks(string $detail, ?array $certificate, array $told): void
    {
        $site = $this->site();
        if ($certificate !== null) {
            [$days, $hours, $status] = $certificate + [2 => Certificate::ISSUED];
            $this->travel(-$hours)->hours();
            $site->certificate()->create(['status' => $status, 'expires_at' => now()->addHours($hours)->addDays($days)]);
            $this->travelBack();
        }
        $this->finding('certificate_valid', SecurityFinding::FAIL, $site, $detail);
        SecurityFinding::query()->update(['checked_at' => now()->subHours(8)]);

        $titles = array_column(Health::for(Permissions::defaults())['problems'], 'title');

        $words = array_map(fn (string $title): string => match (true) {
            str_contains($title, __('zimam.checks.names.certificate_valid')) => 'shop: Certificate valid',
            str_contains($title, 'expired') => 'ended',
            default => 'ends',
        }, $titles);
        $this->assertEqualsCanonicalizing($told, $words, json_encode($titles));
    }

    /** The warning only stands in for the check when this tool may see it, also when the certificate changed since. */
    public function testACertificatesCheckWithoutTheDomainsBox(): void
    {
        $site = $this->site();
        $site->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->subDay()]);
        $this->finding('certificate_valid', SecurityFinding::FAIL, $site, 'The certificate expired on 2026-12-20.');
        SecurityFinding::query()->update(['checked_at' => now()->subHours(8)]);

        $this->assertCount(1, Health::for(Permissions::fromArray(['checks' => 'read']))['problems']);
    }

    /** @return array<string, array{bool}> */
    public static function answeredBefore(): array
    {
        return ['never answered' => [false], 'answered an hour ago' => [true]];
    }

    /** Each unanswered question can hold the slot for 37 seconds. */
    #[DataProvider('answeredBefore')]
    public function testAFailingAgentIsAskedOnce(bool $before): void
    {
        $this->finding('firewall_active', SecurityFinding::FAIL);
        if ($before) {
            Health::for(Permissions::defaults());
            $this->travel(1)->hours();
        }
        $this->agent->respond('system.status', new AgentUnavailable('gone'));
        $this->agent->respond('system.metrics', new AgentUnavailable('gone'));
        $already = count($this->agent->calls());

        $this->callTool('get_health')->assertJsonPath('result.structuredContent.problems.0.title', __('zimam.ai.health.agent_in_part'));

        $asked = array_column(array_slice($this->agent->calls(), $already), 'command');
        sort($asked);
        $this->assertSame(['agent.version', 'system.metrics', 'system.status'], $asked);
    }

    /** It answers, only not with everything: the text must not say that it can't be reached. */
    public function testAnAgentThatAnswersInPart(): void
    {
        $this->agent->respond('system.metrics', new AgentUnavailable('gone'));

        [$problem] = Health::for(Permissions::defaults())['problems'];

        $this->assertSame([__('zimam.ai.health.agent_in_part'), 'critical'], [$problem['title'], $problem['severity']]);
    }

    public function testCriticalComesFirst(): void
    {
        $this->agent->changeServer(fn (array $s): array => ['reboot_required' => true] + $s);
        $this->finding('firewall_active', SecurityFinding::FAIL);

        $this->assertSame(['critical', 'warning'], array_column(Health::for(Permissions::defaults())['problems'], 'severity'));
    }

    /** With no answer ever, the panel still knows its own sites. */
    public function testWithoutTheAgentTheSitesAreStillChecked(): void
    {
        $this->agent->respond('agent.version', new AgentUnavailable('gone'));
        $this->site()->update(['status' => Site::FAILED, 'last_error' => 'No room.']);

        $problems = Health::for(Permissions::defaults())['problems'];

        $this->assertCount(2, $problems);
        // Before the site's: both are critical, and what the panel knows may be old.
        $this->assertSame(__('zimam.agent.banner.heading'), $problems[0]['title']);
    }

    private function job(string $status, int $hoursAgo): AgentJob
    {
        return AgentJob::create([
            'command' => 'site.deploy', 'subject' => 'site:shop', 'status' => $status, 'runtime_max_seconds' => 60, 'params' => [],
            'error_message' => $status === AgentJob::FAILED ? "Composer failed.\nSee the log." : null,
            'finished_at' => now()->subHours($hoursAgo),
        ]);
    }

    /** A plan with these runs, the oldest first. */
    private function backup(string ...$runs): void
    {
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => BackupDestination::S3, 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        $plan = BackupPlan::create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => BackupPlan::ACTIVE]);
        foreach ($runs as $i => $status) {
            $plan->runs()->create(['backup_id' => "2026110{$i}T020000Z", 'trigger' => BackupRun::TIMER, 'status' => $status, 'parts' => [], 'error' => $status === BackupRun::FAILED ? 'No connection.' : null, 'started_at' => "2026-11-0{$i} 02:00"]);
        }
    }

    private function finding(string $check, string $status, ?Site $site = null, string $detail = 'What it found.'): void
    {
        SecurityFinding::create(['scope' => $site === null ? 'server' : 'site', 'site_id' => $site?->id, 'check' => $check, 'status' => $status, 'detail' => $detail, 'checked_at' => now()]);
    }
}
