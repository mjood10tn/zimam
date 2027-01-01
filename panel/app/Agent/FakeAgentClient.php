<?php

namespace App\Agent;

use App\Agent\Commands\JobCancel;
use App\Agent\Commands\JobFollow;
use App\Agent\Commands\JobStatus;
use App\Agent\Commands\PanelRestore;
use App\Agent\Commands\ZimamAutoPatch;
use App\Agent\Commands\ZimamChannel;
use App\Agent\Commands\ZimamUpgrade;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentJobFailed;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnknownCommand;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\SiteBasicAuthUser;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use App\Models\ZimamUpgrade as ZimamUpgradeModel;
use App\Support\CronSchedule;
use App\Support\IpEntry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * Stands in for the agent in tests and under Herd (design §6, §14.6). It
 * answers from memory as the agent would, and keeps the agent's rules for
 * job ids, busy subjects and the cap of two unfinished jobs (§5.7).
 *
 * A job is queued when submitted. Each status() call moves it one state on,
 * through running to succeeded unless scriptJob() set other states, so a job
 * ends without ever being followed, as TrackAgentJob needs; follow() streams
 * its log and ends it at once. respond() scripts answers per command.
 */
final class FakeAgentClient implements AgentClient
{
    private const JOB_ID = '/^[0-9A-HJKMNP-TV-Z]{26}\z/';

    private const SITE_NAME = '/^[a-z][a-z0-9-]{0,22}[a-z0-9]\z/';

    private const RESERVED_NAMES = ['zimam', 'panel', 'default', 'acme'];

    private const DOMAIN = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])\z/';

    private const MAX_UNFINISHED = 2;

    /** The newest bans fail2ban.status lists for a jail. */
    private const MAX_BANS = 500;

    /** @var array<string, string> the Node majors the agent allowlists, with their end of life (OQ5) */
    private const NODE_MAJORS = ['24' => '2028-04-30', '26' => '2029-04-30'];

    /** @var list<array{method: string, command: string, params: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, list<array<string, mixed>|AgentException|Closure>> */
    private array $answers = [];

    /** @var array<string, array{states: list<string>, log: list<string>, result: mixed, error_code: ?string, message: string}> */
    private array $scripts = [];

    /** @var array<string, array<string, mixed>> */
    private array $jobs = [];

    /** @var array<string, mixed> */
    private array $systemStatus;

    /** @var array<string, string> the PHP version of each site's pool, by site name, as succeeded jobs left them */
    private array $pools = [];

    /** How many times system.metrics was answered: its counters move on with each answer. */
    private int $metricsCalls = 0;

    /** @var list<Closure(array<string, mixed>): array<string, mixed>> */
    private array $metricsChanges = [];

    /** @var array<string, true> the sites with a certificate, by name, as succeeded cert.issue jobs left them */
    private array $certified = [];

    /** @var array<string, array{repository: string, branch: string, github?: array{account_id: int, repository_id: int}}> each site's repository, as succeeded site.repo jobs left it */
    private array $repositories = [];

    /** @var array<string, ?array{public_key: string, fingerprint: string}> each site's deploy key, or null once a deploy through the GitHub connection deleted it */
    private array $deployKeys = [];

    /** @var array<string, list<array{id: string, commit: string, created: string, active: bool}>> each site's kept releases, newest first */
    private array $releases = [];

    /** @var array<string, string> each site's ~/site/shared/.env, as env() or succeeded site.env.write jobs left it */
    private array $envs = [];

    /** @var array<string, array{site: string, size_bytes: int}> each database on the fake's MySQL, by name, as succeeded db.create jobs left them */
    private array $databases = [];

    /** @var array<string, true> the sites with a MySQL user, as succeeded db.user jobs left them */
    private array $dbUsers = [];

    /** @var array<string, true> the sites with a Valkey user, as succeeded cache.user jobs left them */
    private array $cacheUsers = [];

    /** @var array<string, list<array<string, mixed>>> each site's workers (WorkerSpecs), as succeeded site.workers jobs left them */
    private array $workers = [];

    /** @var array<string, array{scheduler: bool, jobs: list<array<string, mixed>>}> each site's cron setup, as succeeded site.cron jobs left them */
    private array $crons = [];

    /** @var array<string, array<string, mixed>> each site's state on the fake's server (site.list's SiteSummary without its databases, repository, workers and cron), as succeeded site.* jobs or siteOnServer() left it */
    private array $sites = [];

    /** How many deploys took the branch's head: each gets its own commit. */
    private int $heads = 0;

    /** @var array<string, array{type: string, password: string, salt: string, fingerprint: ?string, server?: ?string, settings: array<string, mixed>}> each backup destination, its settings without the S3 credentials or the fingerprint, as succeeded backup.destination jobs left it */
    private array $destinations = [];

    /** @var array<string, array<string, mixed>> each backup plan's params, as succeeded backup.plan jobs left them */
    private array $plans = [];

    /** @var list<array<string, mixed>> the run records, oldest first, as backup.runs answers them */
    private array $backupRuns = [];

    /** @var array{active: bool, rules: list<array<string, mixed>>, locked: list<array<string, mixed>>, external: list<array<string, mixed>>} UFW as firewall.status answers it */
    private array $firewall = [
        'active' => true,
        'rules' => [],
        'locked' => [
            ['id' => 'ssh-22', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 22, 'port_to' => 22, 'from' => []],
            ['id' => 'http', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 80, 'port_to' => 80, 'from' => []],
            ['id' => 'https', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 443, 'port_to' => 443, 'from' => []],
        ],
        'external' => [],
    ];

    /** @var array<string, array{command: string, deadline: CarbonImmutable, rules: list<array<string, mixed>>, restrict: bool, ssh: array<string, mixed>}> guarded changes waiting for Keep, with the rules, origin restriction and SSH settings a revert puts back */
    private array $changes = [];

    /** @var array{password_auth: bool, root_login: string, ports: list<int>, max_auth_tries: int, login_grace_seconds: int, match_files: list<string>, socket_files: list<string>} sshd's settings as ssh.status answers them */
    private array $ssh = ['password_auth' => true, 'root_login' => 'prohibit-password', 'ports' => [22], 'max_auth_tries' => 6, 'login_grace_seconds' => 120, 'match_files' => [], 'socket_files' => []];

    /** @var array{installed: bool, running: bool, jails: list<array{name: string, banned: list<array{address: string, until: string}>}>} fail2ban with every ban, the newest first */
    private array $fail2ban = ['installed' => false, 'running' => false, 'jails' => []];

    /** @var array{enabled: bool, restrict_origin: bool} Cloudflare mode on the fake's server */
    private array $cloudflare = ['enabled' => false, 'restrict_origin' => false];

    /** @var array<string, mixed> Zimam's own releases as zimam.updates answers them (R07-D6) */
    private array $zimam = [
        'installed' => '0.7.0', 'previous' => null, 'rollback_offered' => false, 'floor' => '0.7.0', 'channel' => 'stable',
        'available' => [], 'update_available' => null, 'checked_at' => null,
        'auto_patch' => ['enabled' => false, 'window_start' => '03:00', 'window_hours' => 2], 'last_auto_patch' => null,
    ];

    public function __construct()
    {
        $this->systemStatus = self::serverStatus(demo: false);
    }

    /** A fake with a server worth looking at under Herd: several PHP versions, pending updates, a reboot due. */
    public static function demo(): self
    {
        $fake = new self;
        $fake->systemStatus = self::serverStatus(demo: true);

        return $fake;
    }

    /**
     * Scripts what the agent answers $command: the answers in order, the last
     * one repeating. An array is the result's data (for a job command, the
     * accepted job's {"job": id}), an exception is thrown, and a closure gets
     * the command and returns or throws one of those.
     */
    public function respond(string $command, array|AgentException|Closure ...$answers): static
    {
        $this->answers[$command] = array_values($answers);

        return $this;
    }

    /**
     * Scripts the jobs $command submits from now on: each status() call
     * reports the next of $states, and the last one stays.
     *
     * @param  list<string>  $states
     * @param  list<string>  $log  the job's log messages, without timestamps
     */
    public function scriptJob(string $command, array $states, array $log = [], mixed $result = null, ?string $errorCode = null, string $message = ''): static
    {
        $this->scripts[$command] = ['states' => $states, 'log' => $log, 'result' => $result, 'error_code' => $errorCode, 'message' => $message];

        return $this;
    }

    /**
     * Changes the server the fake reports in system.status, and checks the
     * PHP commands against: $change gets system.status's data and returns it.
     *
     * @param  Closure(array<string, mixed> $status): array<string, mixed>  $change
     */
    public function changeServer(Closure $change): static
    {
        $this->systemStatus = $change($this->systemStatus);

        return $this;
    }

    /**
     * Sets Zimam's own release on the fake's server: the installed version,
     * the newer ones the signed channel lists, the one kept for a rollback,
     * an automatic patch maintenance started (a zimam.upgrade job of its own),
     * and the finished runs over SSH. system.status then reports the newest as update_available.
     *
     * @param  list<string>  $available
     * @param  array{from: string, to: string}|null  $lastAutoPatch
     * @param  list<array<string, string>>|null  $cliRuns  null leaves them as they are: an agent before v1.1.2 answers none
     */
    public function zimamRelease(string $installed, array $available = [], ?string $previous = null, bool $rollbackOffered = false, ?array $lastAutoPatch = null, ?array $cliRuns = null): static
    {
        $this->zimam = array_replace($this->zimam, [
            'installed' => $installed, 'floor' => $installed, 'previous' => $previous, 'rollback_offered' => $rollbackOffered,
            'available' => array_map(fn (string $v): array => ['version' => $v, 'notes_url' => "https://github.com/mjood10tn/zimam/releases/tag/v{$v}"], $available),
            'checked_at' => self::goTime(CarbonImmutable::now('UTC')),
        ]);
        $this->zimamAvailable();
        if ($lastAutoPatch !== null) {
            $command = new ZimamUpgrade($lastAutoPatch['to']);
            $this->zimam['last_auto_patch'] = $lastAutoPatch + [
                'started_at' => self::goTime(CarbonImmutable::now('UTC')),
                'job' => $this->queue($command, self::subject($command)),
                'status' => 'queued',
            ];
        }
        if ($cliRuns !== null) {
            $this->zimam['cli_runs'] = $cliRuns;
        }

        return $this;
    }

    /** update_available from the available list, as the agent works it out. */
    private function zimamAvailable(): void
    {
        $versions = array_column($this->zimam['available'], 'version');
        $minor = implode('.', array_slice(explode('.', $this->zimam['installed']), 0, 2)).'.';
        $patches = array_values(array_filter($versions, fn (string $v): bool => str_starts_with($v, $minor)));
        $this->zimam['update_available'] = $versions === [] ? null : ['newest' => end($versions), 'newest_patch' => $patches === [] ? null : end($patches)];
        $this->systemStatus['update_available'] = $this->zimam['update_available'];
        if ($this->systemStatus['update_available'] === null) {
            unset($this->systemStatus['update_available']);
        }
    }

    /** Gives a site a certificate on the fake's server, as a succeeded cert.issue would. */
    public function certify(string $site): static
    {
        $this->certified[$site] = true;

        return $this;
    }

    /**
     * Puts a site on the fake's server as site.list reports it, as a
     * succeeded site.provision would; $summary overrides SiteSummary's
     * fields. The databases, repository, workers and cron come from the
     * fake's own records unless $summary names them.
     *
     * @param  array<string, mixed>  $summary
     */
    public function siteOnServer(string $name, array $summary = []): static
    {
        $this->sites[$name] = array_replace($this->sites[$name] ?? [
            'name' => $name, 'domain' => "{$name}.example.com", 'aliases' => [], 'redirect_aliases' => false,
            'type' => 'php', 'php_version' => '8.5',
            'security' => [
                'force_https' => false, 'hsts' => ['max_age' => null, 'include_subdomains' => false], 'headers_preset' => true,
                'block_risky_functions' => false, 'restrict_to_site_folder' => false, 'ip_allow' => [], 'ip_deny' => [], 'password_protection' => false,
            ],
        ], $summary);
        if ($this->sites[$name]['type'] === 'static' || ($this->sites[$name]['php_version'] ?? null) === null) {
            unset($this->sites[$name]['php_version']);
        }

        return $this;
    }

    /**
     * site.list's data: every site on the fake's server, sorted by name,
     * with what the fake's other records hold of it.
     *
     * @return array{sites: list<array<string, mixed>>}
     */
    private function siteList(): array
    {
        ksort($this->sites, SORT_STRING);
        $list = [];
        foreach ($this->sites as $name => $site) {
            $name = (string) $name;
            $repository = $this->repositories[$name] ?? null;
            $cron = $this->crons[$name] ?? null;
            $list[] = $site + [
                'https' => isset($this->certified[$name]),
                'databases' => array_keys(array_filter($this->databases, fn (array $d): bool => $d['site'] === $name)),
                'db_user' => isset($this->dbUsers[$name]),
                'workers' => $this->workers[$name] ?? [],
            ] + ($repository === null ? [] : $repository)
              + ($cron === null ? [] : ['cron' => $cron]);
        }

        return ['sites' => $list];
    }

    /**
     * Connects a site to a repository on the fake's server, as a succeeded site.repo would.
     *
     * @param  ?array{account_id: int, repository_id: int}  $github  for one read through the GitHub connection
     */
    public function connectRepository(string $site, string $repository = 'octo/shop', string $branch = 'main', ?array $github = null): static
    {
        $this->repositories[$site] = ['repository' => $repository, 'branch' => $branch] + ($github === null ? [] : ['github' => $github]);
        if ($github === null) {
            $this->deployKeys[$site] ??= self::deployKey($site);
        }

        return $this;
    }

    /** Installs MySQL on the fake's server, as a succeeded mysql.install would. */
    public function installMysql(string $version = '8.4.13'): static
    {
        $this->systemStatus['services']['mysql'] = ['installed' => true, 'version' => $version, 'active' => true];

        return $this;
    }

    /** Installs Valkey on the fake's server, as a succeeded valkey.install would. */
    public function installValkey(string $version = '9.0.4'): static
    {
        $this->systemStatus['services']['valkey'] = ['installed' => true, 'version' => $version, 'active' => true];

        return $this;
    }

    /** Gives a site a Valkey user on the fake's server, as a succeeded cache.user would. */
    public function cacheUser(string $site): static
    {
        $this->cacheUsers[$site] = true;

        return $this;
    }

    /** The sites that have a Valkey user on the fake's server. */
    public function cacheUserNames(): array
    {
        return array_keys($this->cacheUsers);
    }

    /** Puts a database on the fake's MySQL, as a succeeded db.create would. */
    public function database(string $site, string $name, int $sizeBytes = 0): static
    {
        $this->databases[$name] = ['site' => $site, 'size_bytes' => $sizeBytes];

        return $this;
    }

    /** The names of the databases on the fake's MySQL. */
    public function databaseNames(): array
    {
        return array_keys($this->databases);
    }

    /**
     * Puts a backup destination on the fake's server, as a succeeded
     * backup.destination would; $settings are its s3 or sftp fields without
     * credentials.
     *
     * @param  array<string, mixed>|null  $settings
     */
    public function backupDestination(string $id, string $type = 's3', ?string $password = null, ?string $salt = null, ?array $settings = null): static
    {
        $this->destinations[$id] = ['type' => $type, 'password' => $password ?? str_repeat('p', 43), 'salt' => $salt ?? str_repeat('s', 43), 'fingerprint' => null,
            'settings' => $settings ?? ($type === 's3'
                ? ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'zimam-backups', 'prefix' => 'one']
                : ['host' => 'backup.example.com', 'port' => 22, 'user' => 'zimam'])];

        return $this;
    }

    /**
     * Puts a backup plan on the fake's server, as a succeeded backup.plan would.
     *
     * @param  array<string, mixed>  $params  backup.plan's params
     */
    public function backupPlan(string $id, array $params = []): static
    {
        $this->plans[$id] = $params + ['id' => $id, 'destination' => array_key_first($this->destinations) ?? 'offsite', 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 7]];

        return $this;
    }

    /**
     * The backup plans on the fake's server, by id, with their params.
     *
     * @return array<string, array<string, mixed>>
     */
    public function backupPlans(): array
    {
        return $this->plans;
    }

    /**
     * Adds or replaces (by plan and backup) a run record, as a run from the
     * plan's timer or the panel writes it (R05-D9).
     *
     * @param  array<string, mixed>  $record  BackupRunRecord's fields; plan and backup at least
     */
    /**
     * UFW's rules on the fake's server: the owner's Zimam rules and rules
     * Zimam didn't make.
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  list<array<string, mixed>>  $external
     */
    public function firewall(array $rules, array $external = []): static
    {
        $this->firewall['rules'] = $rules;
        $this->firewall['external'] = $external;

        return $this;
    }

    /** @param array<string, mixed> $settings sshd's settings on the fake's server, over the ones it has */
    public function ssh(array $settings): static
    {
        $this->ssh = $settings + $this->ssh;

        return $this;
    }

    /** @return array<string, mixed> sshd's settings; busy while an SSH change waits, as the agent is */
    private function sshStatus(): array
    {
        if (in_array('ssh.settings', array_column($this->changes, 'command'), true)) {
            throw new AgentBusy('A change is waiting for confirmation, so these settings may still change back.');
        }

        return $this->ssh;
    }

    /** When system.reboot reboots: 15 s on for "now", else the next HH:MM (the fake's server runs on UTC). */
    private static function rebootAt(string $at): CarbonImmutable
    {
        if ($at === 'now') {
            return CarbonImmutable::now('UTC')->addSeconds(15);
        }
        $next = CarbonImmutable::parse($at, 'UTC');

        return $next->isPast() ? $next->addDay() : $next;
    }

    /** fail2ban is installed and running on the fake's server, with $address banned in $jail for an hour. */
    public function fail2banBan(string $jail, string $address): static
    {
        $this->fail2ban['installed'] = $this->fail2ban['running'] = true;
        $until = self::goTime(CarbonImmutable::now('UTC')->addHour());
        foreach ($this->fail2ban['jails'] as &$j) {
            if ($j['name'] === $jail) {
                array_unshift($j['banned'], ['address' => $address, 'until' => $until]);

                return $this;
            }
        }
        unset($j);
        $this->fail2ban['jails'][] = ['name' => $jail, 'banned' => [['address' => $address, 'until' => $until]]];

        return $this;
    }

    /**
     * fail2ban.status, as the agent answers it: a jail's newest 500 bans and
     * how many it has.
     *
     * @return array<string, mixed>
     */
    private function fail2banStatus(): array
    {
        return ['jails' => array_map(
            fn (array $j): array => ['name' => $j['name'], 'banned' => array_slice($j['banned'], 0, self::MAX_BANS)] + ($j['banned'] === [] ? [] : ['total' => count($j['banned'])]),
            $this->fail2ban['jails'],
        )] + $this->fail2ban;
    }

    /**
     * fail2ban once fail2ban.config applied: installed, running the enabled
     * jails. The bans given stay; its result, as the agent's, has none.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, list<array{address: string, until: string}>>  $banned  by jail
     * @return array<string, mixed>
     */
    private static function fail2banAfter(array $params, array $banned = []): array
    {
        $jails = [];
        foreach ($params['jails'] as $jail) {
            if ($jail['enabled']) {
                $jails[] = ['name' => $jail['name'], 'banned' => $banned[$jail['name']] ?? []];
            }
        }

        return ['installed' => true, 'running' => true, 'jails' => $jails];
    }

    /** @return array{change: string, deadline: string} a guarded change, recorded with the rules a revert puts back */
    private function beginChange(string $command, int $seconds): array
    {
        $id = strtoupper((string) Str::ulid());
        $deadline = CarbonImmutable::now('UTC')->addSeconds($seconds);
        $this->changes[$id] = ['command' => $command, 'deadline' => $deadline, 'rules' => $this->firewall['rules'], 'restrict' => $this->cloudflare['restrict_origin'], 'ssh' => $this->ssh];

        return ['change' => $id, 'deadline' => self::goTime($deadline)];
    }

    /**
     * change.confirm and change.revert: a change kept or reverted is
     * not_found, as the agent says. So is a Keep past the deadline, though
     * the change stays in force until its revert: the fake has no timer.
     *
     * @return array{change: string}
     */
    private function endChange(string $id, bool $revert): array
    {
        if (! isset($this->changes[$id]) || (! $revert && $this->changes[$id]['deadline']->isPast())) {
            throw new AgentNotFound('This change was already reverted or kept.');
        }
        if ($revert) {
            $this->firewall['rules'] = $this->changes[$id]['rules'];
            $this->cloudflare['restrict_origin'] = $this->changes[$id]['restrict'];
            if ($this->changes[$id]['command'] === 'ssh.settings') {
                $this->ssh = $this->changes[$id]['ssh'];
            }
        }
        unset($this->changes[$id]);

        return ['change' => $id];
    }

    public function backupRunRecord(array $record): static
    {
        $record += ['trigger' => 'timer', 'status' => 'succeeded', 'parts' => [], 'started_at' => self::goTime(CarbonImmutable::createFromFormat('Ymd\THis\Z', $record['backup'], 'UTC'))];
        if ($record['status'] !== 'running') {
            $record['finished_at'] ??= $record['started_at'];
        }
        $this->backupRuns = array_values(array_filter($this->backupRuns, fn (array $r): bool => [$r['plan'], $r['backup']] !== [$record['plan'], $record['backup']]));
        $this->backupRuns[] = $record;
        usort($this->backupRuns, fn (array $a, array $b): int => strcmp($a['backup'], $b['backup']));

        return $this;
    }

    /** Gives a site a .env on the fake's server, as a succeeded site.env.write would. */
    public function env(string $site, string $content): static
    {
        $this->envs[$site] = $content;

        return $this;
    }

    /** A site's .env on the fake's server; null when it has none. */
    public function envOf(string $site): ?string
    {
        return $this->envs[$site] ?? null;
    }

    /**
     * Gives a site workers on the fake's server, as a succeeded site.workers would.
     *
     * @param  list<array<string, mixed>>  $workers  WorkerSpecs
     */
    public function workers(string $site, array $workers): static
    {
        $this->workers[$site] = $workers;

        return $this;
    }

    /** Gives a site a kept release, newest first; an active one becomes the live one. */
    public function release(string $site, string $id, string $commit, bool $active = false, ?CarbonImmutable $created = null): static
    {
        $releases = $this->releases[$site] ?? [];
        if ($active) {
            $releases = array_map(fn (array $r): array => array_merge($r, ['active' => false]), $releases);
        }
        array_unshift($releases, ['id' => $id, 'commit' => $commit, 'created' => self::goTime($created ?? CarbonImmutable::now('UTC')), 'active' => $active]);
        $this->releases[$site] = $releases;

        return $this;
    }

    /**
     * Changes what system.metrics answers from now on: $change gets the data
     * the fake would answer, counters already moved on, and returns it.
     *
     * @param  Closure(array<string, mixed> $metrics): array<string, mixed>  $change
     */
    public function changeMetrics(Closure $change): static
    {
        $this->metricsChanges[] = $change;

        return $this;
    }

    /**
     * A job's log lines as far as it has run, "[<time>] <message>" as the
     * agent writes them; none for a job the fake doesn't know.
     *
     * @return list<string>
     */
    public function logLines(string $jobId): array
    {
        $job = $this->jobs[$jobId] ?? null;

        return $job === null || $job['status'] === 'queued' ? [] : $job['log'];
    }

    /** @return list<array{method: string, command: string, params: array<string, mixed>}> */
    public function calls(): array
    {
        return $this->calls;
    }

    public function call(AgentCommand $command): AgentResult
    {
        $this->record('call', $command);
        if (($answer = $this->answer($command)) !== null) {
            return new AgentResult($answer);
        }

        return new AgentResult(match (true) {
            $command->name() === 'agent.version' => ['version' => '1.2.0', 'protocols' => [1], 'build' => 'release'],
            $command->name() === 'system.status' => $this->systemStatus,
            $command->name() === 'system.metrics' => $this->metrics(),
            $command->name() === 'logs.list' => $this->logsList($command->params()),
            $command->name() === 'logs.read' => $this->logsRead($command->params()),
            $command->name() === 'site.releases' => $this->siteReleases($command->params()['name']),
            $command->name() === 'site.env.read' => $this->siteEnvRead($command->params()['name']),
            $command->name() === 'db.list' => $this->dbList($command->params()),
            $command->name() === 'site.list' => $this->siteList(),
            $command->name() === 'site.workers.status' => $this->siteWorkersStatus($command->params()['name']),
            $command->name() === 'backup.destination.keys' => $this->backupKeys($command->params()['id']),
            $command->name() === 'backup.list' => $this->backupList($command->params()['plan']),
            $command->name() === 'backup.plans' => $this->backupPlansList(),
            $command->name() === 'firewall.status' => $this->firewall,
            $command->name() === 'fail2ban.status' => $this->fail2banStatus(),
            $command->name() === 'ssh.status' => $this->sshStatus(),
            $command->name() === 'zimam.updates' => $this->zimam,
            $command->name() === 'change.confirm' => $this->endChange($command->params()['change'], revert: false),
            $command->name() === 'change.revert' => $this->endChange($command->params()['change'], revert: true),
            $command->name() === 'backup.runs' => ['runs' => array_values(array_filter(
                $this->backupRuns,
                fn (array $r): bool => (! isset($command->params()['plan']) || $r['plan'] === $command->params()['plan'])
                    && (! isset($command->params()['since']) || strcmp($r['backup'], $command->params()['since']) > 0),
            ))],
            $command instanceof JobStatus => $this->advance($command->job),
            $command instanceof JobCancel => $this->cancel($command->job),
            $command instanceof JobFollow => throw new LogicException('job.follow streams: use follow()'),
            default => throw new AgentUnknownCommand("Unknown command \"{$command->name()}\""),
        });
    }

    public function submit(AgentCommand $command): AgentJob
    {
        $this->record('submit', $command);
        if (($answer = $this->answer($command)) !== null) {
            return new AgentJob($answer['job']);
        }
        if ($command->kind() !== AgentCommandKind::Job) {
            throw new LogicException("{$command->name()} isn't a job");
        }
        $this->validate($command);
        $subject = self::subject($command);
        $unfinished = array_filter($this->jobs, fn (array $job): bool => ! in_array($job['status'], AgentJobStatus::FINISHED, true));
        // A panel restore runs alone (D9 step 1), as the agent's panelAlone has it.
        if (in_array(PanelRestore::SUBJECT, array_column($unfinished, 'subject'), true)) {
            throw new AgentBusy('The panel’s database is being restored');
        }
        if ($subject === PanelRestore::SUBJECT && $unfinished !== []) {
            $first = reset($unfinished);
            throw new AgentBusy("Wait for {$first['command']} on {$first['subject']} to finish");
        }
        if (in_array($subject, array_column($unfinished, 'subject'), true)) {
            throw new AgentBusy("{$subject} already has a job running");
        }
        if (count($unfinished) >= self::MAX_UNFINISHED) {
            throw new AgentBusy('Two jobs are already running');
        }
        $this->precheck($command);

        return new AgentJob($this->queue($command, $subject));
    }

    /**
     * The agent's prechecks for the PHP commands (§8.3–§8.5) and for the
     * version site.php moves to (§9.5), against the fake's own server.
     */
    private function precheck(AgentCommand $command): void
    {
        if ($command->name() === 'site.workers.restart' && isset($command->params()['worker'])) {
            $name = $command->params()['name'];
            if (! in_array($command->params()['worker'], array_column($this->workers[$name] ?? [], 'id'), true)) {
                throw new AgentNotFound("Site {$name} has no worker {$command->params()['worker']}.");
            }

            return;
        }
        if ($command->name() === 'site.destroy') {
            $name = $command->params()['name'];
            if (! ($command->params()['drop_databases'] ?? false) && in_array($name, array_column($this->databases, 'site'), true)) {
                throw new AgentConflict("Site {$name} still has databases. Delete them first, or delete the site with its databases.");
            }
        }
        if (str_starts_with($command->name(), 'cache.') && ! $this->systemStatus['services']['valkey']['installed']) {
            throw new AgentConflict("Valkey isn't installed on this server. Install it first.");
        }
        if (str_starts_with($command->name(), 'db.')) {
            $this->precheckDatabase($command);

            return;
        }
        if (in_array($command->name(), ['site.deploy', 'site.rollback'], true)) {
            $name = $command->params()['name'];
            if (! isset($this->repositories[$name])) {
                throw new AgentConflict("Site {$name} has no repository. Connect one first.");
            }
            if ($command->name() === 'site.deploy') {
                $this->precheckAccess($name, $command->params()['access'] ?? null);
            }
            if ($command->name() === 'site.rollback' && ! in_array($command->params()['release'], array_column($this->releases[$name] ?? [], 'id'), true)) {
                throw new AgentNotFound("Site {$name} has no kept release {$command->params()['release']}.");
            }

            return;
        }
        if ($command->name() === 'site.security' && $command->params()['force_https'] && ! isset($this->certified[$command->params()['name']])) {
            throw new AgentConflict("Site {$command->params()['name']} has no certificate yet, so HTTPS can't be forced. Issue one first.");
        }
        if ($command->name() === 'site.php') {
            $version = $command->params()['php_version'];
            $available = array_column($this->systemStatus['php']['available'], null, 'version');
            match (true) {
                ! in_array($version, array_column($this->systemStatus['php']['installed'], 'version'), true) => throw new AgentNotFound("PHP {$version} isn't installed."),
                ! $available[$version]['supported'] => throw new AgentValidationFailed('Invalid parameters', [
                    'php_version' => "PHP {$version}'s security support ended on {$available[$version]['security_end']}, so sites can't move to it",
                ]),
                ($this->pools[$command->params()['name']] ?? null) === $version => throw new AgentConflict("Site {$command->params()['name']} already runs PHP {$version}."),
                default => null,
            };

            return;
        }
        if (str_starts_with($command->name(), 'backup.')) {
            $this->precheckBackup($command);

            return;
        }
        if ($command->name() === 'fail2ban.unban' && ! $this->fail2ban['installed']) {
            throw new AgentNotFound("fail2ban isn't installed.");
        }
        if ($command->name() === 'node.uninstall' && ! ($this->systemStatus['node']['installed'] ?? false)) {
            throw new AgentNotFound("Node.js isn't installed.");
        }
        if (! str_starts_with($command->name(), 'php.')) {
            return;
        }
        $php = $this->systemStatus['php'];
        $version = $command->params()['version'];
        $installed = array_column($php['installed'], null, 'version');
        $available = array_column($php['available'], null, 'version');
        match (true) {
            $command->name() === 'php.install' && ! $available[$version]['supported'] => throw new AgentValidationFailed('Invalid parameters', [
                'version' => "PHP {$version}'s security support ended on {$available[$version]['security_end']}, so it can't be installed",
            ]),
            $command->name() === 'php.install' && isset($installed[$version]) => throw new AgentConflict("PHP {$version} is already installed."),
            $command->name() !== 'php.install' && ! isset($installed[$version]) => throw new AgentNotFound("PHP {$version} isn't installed."),
            $command->name() === 'php.uninstall' && $version === $php['panel'] => throw new AgentConflict("The panel runs on PHP {$version}, so it can't be uninstalled."),
            $command->name() === 'php.uninstall' && $version === $php['default'] => throw new AgentConflict("PHP {$version} is the default version. Make another version the default first."),
            $command->name() === 'php.uninstall' && $installed[$version]['in_use'] => throw new AgentConflict("Sites still run on PHP {$version}. Move them to another version or delete them first."),
            default => null,
        };
    }

    /** @param ?array<string, mixed> $access site.deploy's: only a site on the GitHub connection takes a token, and needs one */
    private function precheckAccess(string $name, #[SensitiveParameter] ?array $access): void
    {
        $id = $this->repositories[$name]['github']['repository_id'] ?? null;
        match (true) {
            $id !== null && $access === null => throw new AgentConflict("Site {$name} deploys through the GitHub connection, so it needs an access token."),
            $id === null && $access !== null => throw new AgentConflict("Site {$name} deploys with its deploy key, so it takes no access token."),
            $access !== null && $access['repository_id'] !== $id => throw new AgentConflict("Site {$name} is connected to GitHub repository {$id}, but the access token is for {$access['repository_id']}. Connect the repository again."),
            default => null,
        };
    }

    /**
     * What a job command answers when it succeeds, as the agent's result types are (§5.3).
     *
     * @return array<string, mixed>
     */
    private function defaultResult(AgentCommand $command): array
    {
        $params = $command->params();

        return match ($command->name()) {
            'site.repo' => [
                'name' => $params['name'],
                'repository' => $params['repository'],
                'branch' => $params['branch'],
                ...(isset($params['github'])
                    ? ['public_key' => '', 'fingerprint' => $this->deployKeys[$params['name']]['fingerprint'] ?? '', 'github' => $params['github']]
                    : $this->keyFor($params['name'], $params['rotate_key'] ?? false)),
            ],
            'site.deploy' => $this->deployResult($params),
            'site.rollback' => ['name' => $params['name'], 'release' => $params['release']],
            'php.install', 'php.uninstall', 'php.default' => ['version' => $params['version']],
            'site.provision' => ['name' => $params['name'], 'template_version' => 1],
            'site.php' => ['name' => $params['name'], 'php_version' => $params['php_version']],
            'site.domains' => ['name' => $params['name'], 'aliases' => $params['aliases'], 'redirect' => $params['aliases'] !== [] && $params['redirect']],
            'site.destroy', 'site.security', 'site.env.write', 'site.workers', 'site.workers.restart', 'site.cron' => ['name' => $params['name']],
            'mysql.install' => ['version' => '8.4.13'],
            'node.install' => ['major' => $params['major'], 'version' => $params['major'].'.1.0'],
            'node.uninstall' => [],
            'db.create', 'db.drop' => ['site' => $params['site'], 'database' => $params['database']],
            'db.user', 'cache.user' => ['site' => $params['site']],
            'valkey.install' => ['version' => '9.0.4'],
            'backup.destination' => ['id' => $params['id']] + ($params['type'] === 'sftp' && ! isset($this->destinations[$params['id']]) ? ['public_key' => self::deployKey('backup/'.$params['id'])['public_key'].' zimam-backup-'.$params['id']] : []),
            'backup.destination.delete' => ['id' => $params['id']],
            'backup.destination.test' => ['id' => $params['id']] + ($this->destinations[$params['id']]['type'] === 'sftp' ? ['host_key_fingerprint' => $this->destinations[$params['id']]['fingerprint'] ?? self::deployKey('host/'.$params['id'])['fingerprint']] : []),
            'backup.plan' => ['id' => $params['id']],
            'backup.plan.delete' => ['id' => $params['plan']],
            'backup.run' => ['plan' => $params['plan'], 'backup' => CarbonImmutable::now('UTC')->format('Ymd\THis\Z'), 'parts' => $this->backupParts($this->plans[$params['plan']])],
            'backup.restore' => $this->restoreResult($params),
            PanelRestore::NAME => (isset($params['backup']) ? ['backup' => $params['backup']] : []) + ['kept' => 'before-'.CarbonImmutable::now('UTC')->format('Ymd\THis\Z').'.sqlite'],
            // Guarded changes (R06-D1, OQ2): 120 s for the firewall, 300 s for SSH.
            'firewall.rules' => $this->beginChange('firewall.rules', 120),
            'ssh.settings' => $this->beginChange('ssh.settings', 300),
            // Only a change to the origin restriction is guarded (R06-D9).
            'cloudflare.mode' => $params + ($params['restrict_origin'] !== $this->cloudflare['restrict_origin'] ? $this->beginChange('cloudflare.mode', 120) : []),
            'fail2ban.config' => self::fail2banAfter($params),
            'updates.auto' => ['enabled' => $params['enabled'], 'auto_reboot' => $params['auto_reboot']] + ($params['auto_reboot'] ? ['reboot_time' => $params['reboot_time']] : []),
            'updates.install' => [
                'scope' => $params['scope'],
                'upgraded' => [['package' => 'gzip', 'from' => '1.14-1', 'to' => '1.14-1.1']],
                'restarted' => ['nginx.service'],
                'reboot_required' => (bool) $this->systemStatus['reboot_required'],
                'security_pending_after' => 0,
            ],
            'system.reboot' => ['at' => $params['at'], 'scheduled_at' => self::goTime(self::rebootAt($params['at']))],
            'system.reboot.cancel' => ['cancelled' => isset($this->systemStatus['reboot_scheduled'])],
            'fail2ban.unban' => $params + ['unbanned' => in_array($params['address'], array_column(array_column($this->fail2ban['jails'], 'banned', 'name')[$params['jail']] ?? [], 'address'), true)],
            'security.check' => self::securityFindings($params),
            'logs.policy' => $params,
            // Only zimam.updates answers the runs over SSH.
            'zimam.refresh_updates' => ['checked_at' => self::goTime(CarbonImmutable::now('UTC'))] + Arr::except($this->zimam, 'cli_runs'),
            'zimam.auto_patch' => $params,
            'zimam.channel' => ['checked_at' => self::goTime(CarbonImmutable::now('UTC'))] + $params + Arr::except($this->zimam, 'cli_runs'),
            'zimam.upgrade' => ['from' => $this->zimam['installed'], 'to' => $params['version']],
            'zimam.rollback' => ['from' => $this->zimam['installed'], 'to' => $this->zimam['previous'] ?? $this->zimam['installed']],
            // Let's Encrypt's certificates last 90 days.
            'cert.issue' => ['expires_at' => self::goTime(CarbonImmutable::now('UTC')->addDays(90))],
            default => [],
        };
    }

    /** @return array{public_key: string, fingerprint: string} the key the site has, or a new one */
    private function keyFor(string $site, bool $rotate): array
    {
        $deleted = array_key_exists($site, $this->deployKeys) && $this->deployKeys[$site] === null;

        return $rotate || $deleted ? self::deployKey($site.'/'.Str::random(8)) : $this->deployKeys[$site] ?? self::deployKey($site);
    }

    /**
     * An Ed25519 public key as site.repo reports it, without a comment, and
     * its fingerprint as ssh-keygen -l prints it; made from $seed, so the
     * same site keeps the same key.
     *
     * @return array{public_key: string, fingerprint: string}
     */
    private static function deployKey(string $seed): array
    {
        $blob = pack('N', 11).'ssh-ed25519'.pack('N', 32).hash('sha256', $seed, true);

        return [
            'public_key' => 'ssh-ed25519 '.base64_encode($blob),
            'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '='),
        ];
    }

    /**
     * site.deploy's result: the release named from now and the commit (the
     * given one, or a new head), and the live release before it, left out
     * when there was none, as after provisioning. A site that moved to the
     * GitHub connection loses the key it no longer uses.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function deployResult(array $params): array
    {
        $commit = $params['commit'] ?? sha1($params['name'].'/head/'.(++$this->heads));
        $result = ['name' => $params['name'], 'release' => CarbonImmutable::now('UTC')->format('YmdHis').'-'.substr($commit, 0, 7), 'commit' => $commit];
        foreach ($this->releases[$params['name']] ?? [] as $release) {
            if ($release['active']) {
                $result['previous_release'] = $release['id'];
            }
        }
        if (isset($this->repositories[$params['name']]['github'], $this->deployKeys[$params['name']])) {
            $result['deploy_key_removed'] = true;
        }

        return $result;
    }

    /** @return array<string, mixed> site.releases's data: a site without a repository has none */
    private function siteReleases(string $name): array
    {
        if (! preg_match(self::SITE_NAME, $name) || in_array($name, self::RESERVED_NAMES, true)) {
            throw new AgentValidationFailed('Invalid parameters', ['name' => 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen']);
        }

        return ['name' => $name, 'releases' => $this->releases[$name] ?? [], 'missing' => [], 'unlisted' => []];
    }

    /** The agent's checks of a db.* job against the fake's MySQL. */
    private function precheckDatabase(AgentCommand $command): void
    {
        $params = $command->params();
        if (! $this->systemStatus['services']['mysql']['installed']) {
            throw new AgentConflict("MySQL isn't installed. Install it first.");
        }
        $database = $params['database'] ?? null;
        match (true) {
            $command->name() === 'db.create' && isset($this->databases[$database]) => throw new AgentConflict("Database {$database} already exists."),
            $command->name() === 'db.drop' && ($this->databases[$database]['site'] ?? null) !== $params['site'] => throw new AgentNotFound("Site {$params['site']} has no database {$database}."),
            default => null,
        };
    }

    /**
     * db.list's data: every database, or the site's, as the agent reads them
     * from MySQL. A site without a state file, such as one whose setup failed,
     * is not_found; without MySQL the list is empty.
     *
     * @param  array<string, mixed>  $params
     * @return array{databases: list<array{name: string, site: string, size_bytes: int}>}
     */
    private function dbList(array $params): array
    {
        if (isset($params['site']) && ! isset($this->sites[$params['site']]) && ! in_array($params['site'], array_column($this->databases, 'site'), true)) {
            throw new AgentNotFound("Site {$params['site']} doesn't exist.");
        }
        $list = [];
        if (! $this->systemStatus['services']['mysql']['installed']) {
            return ['databases' => $list];
        }
        foreach ($this->databases as $name => $database) {
            if (! isset($params['site']) || $params['site'] === $database['site']) {
                $list[] = ['name' => $name, 'site' => $database['site'], 'size_bytes' => $database['size_bytes']];
            }
        }

        return ['databases' => $list];
    }

    /** @return array{content: string} site.env.read's data: not_found for a site without a .env (R02-D10) */
    private function siteEnvRead(string $name): array
    {
        $this->validateSiteName($name);
        if (! isset($this->envs[$name])) {
            throw new AgentNotFound("Site {$name} has no .env (~/site/shared/.env).");
        }

        return ['content' => $this->envs[$name]];
    }

    private function validateSiteName(string $name): void
    {
        if (! preg_match(self::SITE_NAME, $name) || in_array($name, self::RESERVED_NAMES, true)) {
            throw new AgentValidationFailed('Invalid parameters', ['name' => 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen']);
        }
    }

    /**
     * What a succeeded job changed on the fake's server, so system.status
     * reports it: PHP versions, and the version a PHP site's pool now uses;
     * a site's repository and releases.
     *
     * @param  array<string, mixed>  $params
     */
    private function applyEffect(string $command, array $params, mixed $result = null): void
    {
        $this->applyDeployEffect($command, $params, is_array($result) ? $result : []);
        $php = &$this->systemStatus['php'];
        $moved = null;
        if (in_array($command, ['site.provision', 'site.php'], true) && isset($params['php_version'])) {
            $moved = $this->pools[$params['name']] ?? null;
            $this->pools[$params['name']] = $params['php_version'];
        }
        if ($command === 'site.destroy') {
            $moved = $this->pools[$params['name']] ?? null;
            unset($this->pools[$params['name']], $this->certified[$params['name']]);
        }
        if ($command === 'cert.issue') {
            $this->certified[$params['name']] = true;
        }
        // In force at once; a revert puts beginChange's copy back.
        if ($command === 'firewall.rules') {
            $this->firewall['rules'] = $params['rules'];
        }
        if ($command === 'ssh.settings') {
            $this->ssh($params);
        }
        if ($command === 'updates.auto' && is_array($result)) {
            $this->systemStatus['auto_updates'] = $result;
        }
        // An install counts again at once: nothing is pending after it (R06-D13).
        if ($command === 'updates.install') {
            $this->systemStatus['updates'] = ['total' => 0, 'security' => 0, 'checked_at' => self::goTime(CarbonImmutable::now('UTC'))];
        }
        if ($command === 'system.reboot' && is_array($result) && $params['at'] !== 'now') {
            $this->systemStatus['reboot_scheduled'] = $result['scheduled_at'];
        }
        if ($command === 'zimam.auto_patch') {
            $this->zimam['auto_patch'] = $params;
        }
        if ($command === 'zimam.channel') {
            $this->zimam['channel'] = $params['channel'];
        }
        // The new release is installed with the old one kept (R07-D7); a
        // rollback goes back to it and keeps nothing (R07-D9).
        if ($command === 'zimam.upgrade') {
            $minor = fn (string $v): string => implode('.', array_slice(explode('.', $v), 0, 2));
            $from = $this->zimam['installed'];
            $this->zimam = array_replace($this->zimam, [
                'installed' => $params['version'], 'floor' => $params['version'], 'previous' => $from,
                'rollback_offered' => $minor($from) === $minor($params['version']),
                'available' => array_values(array_filter($this->zimam['available'], fn (array $r): bool => version_compare($r['version'], $params['version'], '>'))),
            ]);
            $this->zimamAvailable();
        }
        if ($command === 'zimam.rollback' && $this->zimam['previous'] !== null) {
            $this->zimam = array_replace($this->zimam, ['installed' => $this->zimam['previous'], 'previous' => null, 'rollback_offered' => false]);
        }
        if ($command === 'system.reboot.cancel') {
            unset($this->systemStatus['reboot_scheduled']);
        }
        if ($command === 'cloudflare.mode') {
            $this->cloudflare = ['enabled' => $params['enabled'], 'restrict_origin' => $params['restrict_origin']];
        }
        if ($command === 'fail2ban.config') {
            $this->fail2ban = self::fail2banAfter($params, array_column($this->fail2ban['jails'], 'banned', 'name'));
        }
        if ($command === 'fail2ban.unban') {
            foreach ($this->fail2ban['jails'] as &$jail) {
                if ($jail['name'] === $params['jail']) {
                    $jail['banned'] = array_values(array_filter($jail['banned'], fn (array $b): bool => $b['address'] !== $params['address']));
                }
            }
            unset($jail);
        }
        match ($command) {
            'php.install' => $php['installed'][] = ['version' => $params['version'], 'fpm_active' => false, 'in_use' => false],
            'php.uninstall' => $php['installed'] = array_values(array_filter($php['installed'], fn (array $v): bool => $v['version'] !== $params['version'])),
            'php.default' => $php['default'] = $params['version'],
            // The new version runs the site's pool; the one it left is in use
            // while the panel or another site still has a pool on it.
            'site.provision', 'site.php', 'site.destroy' => $php['installed'] = array_map(
                fn (array $v): array => match ($v['version']) {
                    $params['php_version'] ?? null => ['version' => $v['version'], 'fpm_active' => true, 'in_use' => true],
                    $moved => ['version' => $v['version'], 'fpm_active' => $v['version'] === $php['panel'] || in_array($moved, $this->pools, true), 'in_use' => $v['version'] === $php['panel'] || in_array($moved, $this->pools, true)],
                    default => $v,
                },
                $php['installed'],
            ),
            default => null,
        };
        usort($php['installed'], fn (array $a, array $b): int => version_compare($a['version'], $b['version']));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $result
     */
    private function applyDeployEffect(string $command, array $params, array $result): void
    {
        $name = $params['name'] ?? '';
        if ($command === 'site.repo' && ! isset($params['github'])) {
            $this->deployKeys[$name] = isset($result['public_key'], $result['fingerprint']) ? ['public_key' => $result['public_key'], 'fingerprint' => $result['fingerprint']] : null;
        }
        if ($command === 'site.deploy' && ($result['deploy_key_removed'] ?? false)) {
            $this->deployKeys[$name] = null;
        }
        match ($command) {
            'site.repo' => $this->connectRepository($name, $params['repository'], $params['branch'], $params['github'] ?? null),
            'site.deploy' => $this->keepReleases($name, $result, $params['keep_releases'] ?? 5),
            'site.rollback' => $this->releases[$name] = array_map(
                fn (array $r): array => array_merge($r, ['active' => $r['id'] === $params['release']]),
                $this->releases[$name] ?? [],
            ),
            'site.env.write' => $this->envs[$name] = $params['content'],
            'site.workers' => $this->workers[$name] = $params['workers'],
            'site.cron' => $this->crons[$name] = ['scheduler' => $params['scheduler'], 'jobs' => $params['jobs']],
            'site.provision' => $this->siteOnServer($name, [
                'domain' => $params['domain'], 'aliases' => $params['aliases'] ?? [], 'redirect_aliases' => $params['redirect_aliases'] ?? false,
                'type' => $params['type'], 'php_version' => $params['php_version'] ?? null,
            ]),
            'site.php' => $this->siteOnServer($name, ['php_version' => $params['php_version']]),
            'site.domains' => $this->siteOnServer($name, ['aliases' => $params['aliases'], 'redirect_aliases' => $result['redirect'] ?? false]),
            'site.security' => $this->siteOnServer($name, ['security' => ['password_protection' => $params['password_protection']['enabled']] + array_diff_key($params, array_flip(['name', 'password_protection']))]),
            'site.destroy' => $this->forget($name),
            'mysql.install' => $this->installMysql($result['version'] ?? '8.4.13'),
            'db.create' => $this->database($params['site'], $params['database']),
            'db.drop' => $this->databases = array_diff_key($this->databases, [$params['database'] => true]),
            'db.user' => $this->dbUsers[$params['site']] = true,
            'valkey.install' => $this->installValkey($result['version'] ?? '9.0.4'),
            'node.install' => $this->systemStatus['node'] = ['installed' => true, 'major' => $params['major'], 'version' => $result['version'] ?? $params['major'].'.1.0'] + $this->systemStatus['node'],
            'node.uninstall' => $this->systemStatus['node'] = ['installed' => false, 'available' => $this->systemStatus['node']['available']],
            'cache.user' => $this->cacheUser($params['site']),
            'backup.destination' => $this->saveDestination($params),
            'backup.destination.delete' => $this->destinations = array_diff_key($this->destinations, [$params['id'] => true]),
            'backup.destination.test' => $this->destinations[$params['id']]['fingerprint'] = $result['host_key_fingerprint'] ?? null,
            'backup.plan' => $this->plans[$params['id']] = $params,
            'backup.plan.delete' => $this->plans = array_diff_key($this->plans, [$params['plan'] => true]),
            'backup.run' => $this->backupRunRecord(['plan' => $params['plan'], 'backup' => $result['backup'], 'trigger' => 'panel', 'parts' => $result['parts']]),
            'backup.restore' => isset($params['database']) && ! ($params['overwrite'] ?? false) ? $this->database($params['site'], $params['database']) : null,
            default => null,
        };
        // db.drop takes the database out of every plan (R05-D13; site.destroy in forget()).
        if ($command === 'db.drop') {
            $this->plans = array_map(fn (array $p): array => array_merge($p, ['databases' => array_values(array_diff($p['databases'] ?? [], [$params['database']]))]), $this->plans);
        }
    }

    /**
     * The agent's checks of a backup.* job against the fake's destinations
     * and plans: what each needs must exist, a destination a plan uses
     * stays, and a new destination brings its keys (R05-D3).
     */
    private function precheckBackup(AgentCommand $command): void
    {
        $params = $command->params();
        $id = $params['id'] ?? null;
        match ($command->name()) {
            'backup.destination' => match (true) {
                ! isset($this->destinations[$id]) && ! isset($params['encryption_password']) => throw new AgentValidationFailed('Invalid parameters', ['encryption_password' => 'is required for a new destination']),
                isset($this->destinations[$id], $params['encryption_password']) && $params['encryption_password'] !== $this->destinations[$id]['password'] => throw new AgentConflict("Destination {$id} keeps its own encryption keys."),
                default => null,
            },
            'backup.destination.delete', 'backup.destination.test' => match (true) {
                ! isset($this->destinations[$id]) => throw new AgentNotFound("No backup destination {$id}."),
                $command->name() === 'backup.destination.delete' && in_array($id, array_column($this->plans, 'destination'), true) => throw new AgentConflict("Plans still use destination {$id}."),
                default => null,
            },
            'backup.plan' => isset($this->destinations[$params['destination']]) ? null : throw new AgentNotFound("No backup destination {$params['destination']}."),
            'backup.plan.delete', 'backup.run', 'backup.restore' => isset($this->plans[$params['plan']]) ? null : throw new AgentNotFound("No backup plan {$params['plan']}."),
            default => null,
        };
    }

    /**
     * An edit keeps the keys it has. Its pinned fingerprint stays while the
     * host and port are unchanged and the edit names none or the same one, as
     * the agent's SetDestination does; otherwise it takes the one given.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function saveDestination(array $params): array
    {
        $old = $this->destinations[$params['id']] ?? null;
        $sftp = $params['sftp'] ?? null;
        $server = $sftp ? $sftp['host'].':'.$sftp['port'] : null;
        $given = ($sftp['host_key_fingerprint'] ?? '') ?: null;
        $keeps = $old !== null && $server !== null && ($old['server'] ?? null) === $server && ($given === null || $given === $old['fingerprint']);

        $settings = array_diff_key($params[$params['type']] ?? [], array_flip(['access_key_id', 'secret_access_key', 'host_key_fingerprint']));

        return $this->destinations[$params['id']] = ['fingerprint' => $keeps ? $old['fingerprint'] : $given, 'server' => $server, 'settings' => $settings]
            + ($old ?? ['type' => $params['type'], 'password' => $params['encryption_password'], 'salt' => $params['encryption_salt']]);
    }

    /**
     * backup.plans' data: the destinations without their secrets, an SFTP
     * one with its fingerprint and public key, and the plans.
     *
     * @return array{destinations: list<array<string, mixed>>, plans: list<array<string, mixed>>}
     */
    private function backupPlansList(): array
    {
        $destinations = [];
        foreach ($this->destinations as $id => $d) {
            $id = (string) $id;
            $destinations[] = ['id' => $id, 'type' => $d['type']] + ($d['type'] === 's3'
                ? ['s3' => $d['settings']]
                : ['sftp' => $d['settings'] + array_filter(['host_key_fingerprint' => $d['fingerprint']]), 'public_key' => self::deployKey('backup/'.$id)['public_key'].' zimam-backup-'.$id]);
        }

        return ['destinations' => $destinations, 'plans' => array_values($this->plans)];
    }

    /** @return array{id: string, encryption_password: string, encryption_salt: string} backup.destination.keys' data */
    private function backupKeys(string $id): array
    {
        if (! isset($this->destinations[$id])) {
            throw new AgentNotFound("No backup destination {$id}.");
        }

        return ['id' => $id, 'encryption_password' => $this->destinations[$id]['password'], 'encryption_salt' => $this->destinations[$id]['salt']];
    }

    /** @return array{backups: list<array<string, mixed>>} backup.list's data: the plan's succeeded runs, and the failed ones that kept parts */
    private function backupList(string $plan): array
    {
        if (! isset($this->plans[$plan])) {
            throw new AgentNotFound("No backup plan {$plan}.");
        }
        $backups = [];
        foreach ($this->backupRuns as $run) {
            if ($run['plan'] === $plan && ($run['status'] === 'succeeded' || ($run['status'] === 'failed' && $run['parts'] !== []))) {
                $backups[] = ['backup' => $run['backup'], 'started_at' => $run['started_at'], 'finished_at' => $run['finished_at'], 'parts' => $run['parts']];
            }
        }

        return ['backups' => $backups];
    }

    /**
     * A run's parts: each site's files, each database, the panel last.
     *
     * @param  array<string, mixed>  $plan
     * @return list<array{part: string, bytes: int, sha256: string}>
     */
    private function backupParts(array $plan): array
    {
        $parts = [...array_map(fn (string $s): string => "files-{$s}", $plan['sites'] ?? []), ...array_map(fn (string $d): string => "db-{$d}", $plan['databases'] ?? [])];
        if ($plan['panel'] ?? false) {
            $parts[] = 'panel';
        }

        return array_map(fn (string $part): array => ['part' => $part, 'bytes' => 4096, 'sha256' => hash('sha256', $part)], $parts);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> backup.restore's data
     */
    private function restoreResult(array $params): array
    {
        $result = ['site' => $params['site'], 'part' => $params['part']];

        return isset($params['database'])
            ? $result + ['database' => $params['database']]
            : $result + ['folder' => "/home/s_{$params['site']}/restores/{$params['backup']}"];
    }

    /**
     * A deploy's release becomes the live one; the newest $keep stay, with
     * the one live before it (R02-D5 step 11).
     *
     * @param  array<string, mixed>  $result
     */
    private function keepReleases(string $name, array $result, int $keep): void
    {
        if (! isset($result['release'], $result['commit'])) {
            return;
        }
        $this->release($name, $result['release'], $result['commit'], active: true);
        $previous = $result['previous_release'] ?? null;
        $this->releases[$name] = array_values(array_filter(
            $this->releases[$name],
            fn (array $r, int $i): bool => $i < $keep || $r['id'] === $previous,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    private function forget(string $name): void
    {
        unset($this->sites[$name], $this->repositories[$name], $this->deployKeys[$name], $this->releases[$name], $this->envs[$name], $this->dbUsers[$name], $this->cacheUsers[$name], $this->workers[$name], $this->crons[$name]);
        $this->databases = array_filter($this->databases, fn (array $database): bool => $database['site'] !== $name);
        $this->plans = array_map(fn (array $p): array => array_merge($p, ['sites' => array_values(array_diff($p['sites'] ?? [], [$name]))]), $this->plans);
    }

    public function status(string $jobId): AgentJobStatus
    {
        $command = new JobStatus($jobId);
        $this->record('status', $command);

        return AgentJobStatus::fromArray($this->answer($command) ?? $this->advance($jobId));
    }

    /** @param Closure(string $line, int $offset): void $onLine */
    public function follow(string $jobId, int $fromOffset, Closure $onLine): AgentJobStatus
    {
        $command = new JobFollow($jobId, $fromOffset);
        $this->record('follow', $command);
        if (($answer = $this->answer($command)) !== null) {
            return AgentJobStatus::fromArray($answer);
        }
        if ($fromOffset < 0) {
            throw new AgentValidationFailed('Invalid parameters', ['from_offset' => 'must be 0 or more']);
        }
        $this->find($jobId);
        if (! in_array($this->jobs[$jobId]['status'], AgentJobStatus::FINISHED, true)) {
            $this->moveTo($jobId, end($this->jobs[$jobId]['states']));
        }
        $offset = 0;
        foreach ($this->jobs[$jobId]['log'] as $line) {
            if ($offset >= $fromOffset) {
                $onLine($line, $offset);
            }
            $offset += strlen($line) + 1;
        }
        $data = $this->statusData($jobId);
        if ($data['status'] === 'failed') {
            throw new AgentJobFailed($data['message']);
        }

        return AgentJobStatus::fromArray($data);
    }

    private function record(string $method, AgentCommand $command): void
    {
        $this->calls[] = ['method' => $method, 'command' => $command->name(), 'params' => $command->params()];
    }

    /** @return array<string, mixed>|null the scripted answer's data, or null when nothing is scripted */
    private function answer(AgentCommand $command): ?array
    {
        $answers = $this->answers[$command->name()] ?? [];
        if ($answers === []) {
            return null;
        }
        $answer = count($answers) > 1 ? array_shift($this->answers[$command->name()]) : $answers[0];
        if ($answer instanceof Closure) {
            $answer = $answer($command);
        }
        if ($answer instanceof AgentException) {
            throw $answer;
        }

        return $answer;
    }

    /** The agent's own checks for the commands it knows (§5.4). */
    private function validate(AgentCommand $command): void
    {
        $params = $command->params();
        if (str_starts_with($command->name(), 'php.')) {
            if (! in_array($params['version'], array_column($this->systemStatus['php']['available'], 'version'), true)) {
                throw new AgentValidationFailed('Invalid parameters', ['version' => 'is not a supported PHP version']);
            }

            return;
        }
        if ($command->name() === 'node.install') {
            $node = array_column($this->systemStatus['node']['available'], null, 'major')[$params['major']] ?? null;
            if ($node === null || ! $node['supported']) {
                throw new AgentValidationFailed('Invalid parameters', ['major' => $node === null ? 'is not a supported Node major version' : "Node {$params['major']}'s support ended on {$node['end_of_life']}, so it can't be installed"]);
            }

            return;
        }
        if ($command->name() === 'site.provision') {
            $this->validateProvision($params);

            return;
        }
        if ($command->name() === 'site.security') {
            $this->validateSecurity($params);

            return;
        }
        if ($command->name() === 'site.domains') {
            $this->validateAliases($params['name'], $params['aliases']);

            return;
        }
        if (in_array($command->name(), ['site.repo', 'site.deploy', 'site.rollback'], true)) {
            $this->validateDeploy($command->name(), $params);

            return;
        }
        if ($command->name() === 'site.env.write') {
            $this->validateSiteName($params['name']);
            // checkTextFile's order and messages; the cap is in bytes.
            $error = match (true) {
                strlen($params['content']) > 65536 => 'must be at most 65536 bytes',
                ! mb_check_encoding($params['content'], 'UTF-8') => 'must be valid UTF-8',
                str_contains($params['content'], "\0") => 'must not contain a NUL character',
                default => null,
            };
            if ($error !== null) {
                throw new AgentValidationFailed('Invalid parameters', ['content' => $error]);
            }

            return;
        }
        if (in_array($command->name(), ['site.workers', 'site.workers.restart'], true)) {
            $this->validateWorkers($command->name(), $params);

            return;
        }
        if ($command->name() === 'site.cron') {
            $this->validateCron($params);

            return;
        }
        if (in_array($command->name(), ['db.create', 'db.drop', 'db.user', 'cache.user'], true)) {
            $this->validateDatabase($command->name(), $params);

            return;
        }
        if ($command->name() === 'firewall.rules') {
            foreach ($params['rules'] as $i => $rule) {
                if (in_array($rule['id'], ['http', 'https'], true) || str_starts_with($rule['id'], 'ssh-')) {
                    throw new AgentValidationFailed('Invalid parameters', ["rules.{$i}.id" => 'is kept by the agent']);
                }
            }

            return;
        }
        if ($command->name() === 'zimam.upgrade' && (strlen($params['version']) > 64 || ! preg_match(ZimamUpgradeModel::VERSION_PATTERN, $params['version']))) {
            throw new AgentValidationFailed('Invalid parameters', ['version' => 'must be a SemVer version such as 0.7.1']);
        }
        if ($command->name() === 'zimam.auto_patch') {
            $errors = array_filter([
                'window_start' => preg_match(ZimamAutoPatch::TIME_PATTERN, $params['window_start']) ? null : 'must be HH:MM, 00:00 to 23:59',
                'window_hours' => $params['window_hours'] >= ZimamAutoPatch::MIN_HOURS && $params['window_hours'] <= ZimamAutoPatch::MAX_HOURS ? null : 'must be 1–12 hours',
            ]);
            if ($errors !== []) {
                throw new AgentValidationFailed('Invalid parameters', $errors);
            }
        }
        if ($command->name() === 'zimam.channel' && ! in_array($params['channel'], ZimamChannel::CHANNELS, true)) {
            throw new AgentValidationFailed('Invalid parameters', ['channel' => 'must be stable or pre-release']);
        }
        $time = '/^([01][0-9]|2[0-3]):[0-5][0-9]\z/';
        if ($command->name() === 'updates.auto' && $params['auto_reboot'] && ! preg_match($time, $params['reboot_time'] ?? '')) {
            throw new AgentValidationFailed('Invalid parameters', ['reboot_time' => 'is required with auto_reboot']);
        }
        if ($command->name() === 'updates.install' && ! in_array($params['scope'], ['security', 'all'], true)) {
            throw new AgentValidationFailed('Invalid parameters', ['scope' => 'must be security or all']);
        }
        if ($command->name() === 'system.reboot' && $params['at'] !== 'now' && ! preg_match($time, $params['at'])) {
            throw new AgentValidationFailed('Invalid parameters', ['at' => 'must be "now" or HH:MM']);
        }
        if ($command->name() === 'cloudflare.mode') {
            if ($params['restrict_origin'] && ! $params['enabled']) {
                throw new AgentValidationFailed('Invalid parameters', ['restrict_origin' => 'needs Cloudflare mode on']);
            }

            return;
        }
        if ($command->name() === 'fail2ban.config') {
            $fields = [];
            if (array_column($params['jails'], 'name') !== ['sshd', 'zimam-panel', 'zimam-site-auth']) {
                $fields['jails'] = 'must list sshd, zimam-panel and zimam-site-auth once each';
            }
            foreach ($params['ignore'] as $i => $entry) {
                if (IpEntry::error($entry) !== null) {
                    $fields['ignore'] ??= 'entry '.($i + 1).' '.IpEntry::error($entry);
                }
            }
            if ($fields !== []) {
                throw new AgentValidationFailed('Invalid parameters', $fields);
            }

            return;
        }
        if ($command->name() === 'ssh.settings') {
            if (! in_array($params['root_login'], ['no', 'prohibit-password'], true)) {
                throw new AgentValidationFailed('Invalid parameters', ['root_login' => 'must be no or prohibit-password']);
            }

            return;
        }
        if ($command->name() === 'logs.policy') {
            $fields = [];
            if ($params['retention_days'] < 1 || $params['retention_days'] > 365) {
                $fields['retention_days'] = 'must be between 1 and 365';
            }
            if ($params['audit_retention_days'] < 1 || $params['audit_retention_days'] > 3650) {
                $fields['audit_retention_days'] = 'must be between 1 and 3650';
            }
            if ($params['site_cap_bytes'] < 1024 ** 3 || $params['site_cap_bytes'] > 100 * 1024 ** 3) {
                $fields['site_cap_bytes'] = 'must be between 1073741824 and 107374182400 bytes';
            }
            if ($fields !== []) {
                throw new AgentValidationFailed('Invalid parameters', $fields);
            }

            return;
        }
        if ($command->name() === 'security.check') {
            $site = $params['scope'] === 'site';
            if (! in_array($params['scope'], ['server', 'site'], true) || $site !== isset($params['name']) || ($site && ! preg_match(self::SITE_NAME, $params['name']))) {
                throw new AgentValidationFailed('Invalid parameters', ['scope' => 'must be server, or site with a site name']);
            }

            return;
        }
        if (in_array($command->name(), ['site.php', 'site.destroy', 'cert.issue'], true)) {
            $fields = [];
            if (! preg_match(self::SITE_NAME, $params['name']) || in_array($params['name'], self::RESERVED_NAMES, true)) {
                $fields['name'] = 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen';
            }
            if ($command->name() === 'site.php' && ! in_array($params['php_version'], array_column($this->systemStatus['php']['available'], 'version'), true)) {
                $fields['php_version'] = 'is not a supported PHP version';
            }
            if ($fields !== []) {
                throw new AgentValidationFailed('Invalid parameters', $fields);
            }

            return;
        }
        if ($command->name() !== 'e2e.sleep') {
            return;
        }
        $fields = [];
        if (! is_int($params['seconds']) || $params['seconds'] < 1 || $params['seconds'] > 120) {
            $fields['seconds'] = 'must be between 1 and 120';
        }
        if (! preg_match(self::SITE_NAME, $params['subject']) || in_array($params['subject'], self::RESERVED_NAMES, true)) {
            $fields['subject'] = 'must be 2 to 24 lowercase letters, digits and hyphens, starting with a letter';
        }
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
    }

    /**
     * The agent's checks of site.workers and site.workers.restart
     * (WorkerList, WorkerSpec), in its order: the message names the worker,
     * as the agent's does.
     *
     * @param  array<string, mixed>  $params
     */
    private function validateWorkers(string $command, array $params): void
    {
        $this->validateSiteName($params['name']);
        $id = '/^[a-z][a-z0-9-]{0,15}\z/';
        if ($command === 'site.workers.restart') {
            if (isset($params['worker']) && ! preg_match($id, $params['worker'])) {
                throw new AgentValidationFailed('Invalid parameters', ['worker' => 'must be 1–16 lowercase letters, digits or hyphens and start with a letter']);
            }

            return;
        }
        $error = count($params['workers']) > 10 ? 'must have at most 10 workers' : null;
        $seen = [];
        foreach ($error === null ? $params['workers'] : [] as $w) {
            $custom = ($w['kind'] ?? null) === 'custom';
            $out = fn (string $k, int $lo, int $hi): bool => isset($w[$k]) && (! is_int($w[$k]) || $w[$k] < $lo || $w[$k] > $hi);
            $line = $w['command'] ?? null;
            $problem = match (true) {
                ! preg_match($id, (string) ($w['id'] ?? '')) => 'id must be 1–16 lowercase letters, digits or hyphens and start with a letter',
                ! in_array($w['kind'] ?? null, ['laravel-queue', 'custom'], true) => 'kind must be laravel-queue or custom',
                ! isset($w['processes']) || $out('processes', 1, 10) => 'processes must be between 1 and 10',
                $out('memory_mb', 64, 4096) => 'memory_mb must be between 64 and 4096',
                isset($w['connection']) && ! preg_match('/^[a-z0-9_-]{1,32}\z/', $w['connection']) => 'connection must be 1–32 lowercase letters, digits, underscores or hyphens',
                count($w['queues'] ?? []) > 10 => 'queues must have at most 10 queues',
                array_filter($w['queues'] ?? [], fn (mixed $q): bool => ! is_string($q) || ! preg_match('/^[A-Za-z0-9_.:-]{1,64}\z/', $q)) !== [] => 'queues must be 1–64 letters, digits, dots, colons, underscores or hyphens',
                $out('tries', 1, 100) => 'tries must be between 1 and 100',
                $out('timeout', 0, 86400) => 'timeout must be between 0 and 86400',
                $out('sleep', 0, 60) => 'sleep must be between 0 and 60',
                $out('max_time', 0, 86400) || (isset($w['max_time']) && $w['max_time'] >= 1 && $w['max_time'] < 60) => 'max_time must be 0 or between 60 and 86400',
                $out('backoff', 0, 3600) => 'backoff must be between 0 and 3600',
                ! $custom && $line !== null => 'command is only for a custom worker',
                $custom && ! is_string($line) => 'command must not be empty',
                $custom && SiteWorker::commandError($line) !== null => 'command must be one line of valid UTF-8, 1 to 4096 bytes, without NUL characters',
                $custom && array_intersect_key($w, array_flip(['connection', 'queues', 'tries', 'timeout', 'sleep', 'max_time', 'backoff'])) !== [] => 'kind a custom worker takes no connection, queues or queue options',
                default => null,
            };
            if ($problem !== null) {
                $error = 'worker "'.($w['id'] ?? '').'": '.$problem;
                break;
            }
            if (isset($seen[$w['id']])) {
                $error = "worker \"{$w['id']}\" is listed twice";
                break;
            }
            $seen[$w['id']] = true;
        }
        if ($error !== null) {
            throw new AgentValidationFailed('Invalid parameters', ['workers' => $error]);
        }
    }

    /**
     * The agent's checks of site.cron (CronJobList, CronJobSpec), in its
     * order: the message names the job, as the agent's does. A static site's
     * scheduler is the agent's conflict, which the fake can't tell.
     *
     * @param  array<string, mixed>  $params
     */
    private function validateCron(array $params): void
    {
        $this->validateSiteName($params['name']);
        $error = count($params['jobs']) > 50 ? 'must have at most 50 jobs' : null;
        $seen = [];
        foreach ($error === null ? $params['jobs'] : [] as $job) {
            $command = $job['command'] ?? null;
            $problem = match (true) {
                ! preg_match('/^[a-z][a-z0-9-]{0,15}\z/', (string) ($job['id'] ?? '')) => 'id must be 1–16 lowercase letters, digits or hyphens and start with a letter',
                $job['id'] === 'scheduler' => 'id is reserved for the Laravel scheduler',
                ! is_string($job['schedule'] ?? null) || CronSchedule::error($job['schedule']) !== null => 'schedule is not a cron schedule',
                ! is_string($command) || SiteWorker::commandError($command) !== null => 'command must be one line of valid UTF-8, 1 to 4096 bytes, without NUL characters',
                default => null,
            };
            if ($problem !== null) {
                $error = 'job "'.($job['id'] ?? '').'": '.$problem;
                break;
            }
            if (isset($seen[$job['id']])) {
                $error = "job \"{$job['id']}\" is listed twice";
                break;
            }
            $seen[$job['id']] = true;
        }
        if ($error !== null) {
            throw new AgentValidationFailed('Invalid parameters', ['jobs' => $error]);
        }
    }

    /**
     * site.workers.status's data: every process of each worker on the
     * fake's server, running since now, in id order.
     *
     * @return array<string, mixed>
     */
    private function siteWorkersStatus(string $name): array
    {
        $this->validateSiteName($name);
        $since = self::goTime(CarbonImmutable::now('UTC'));
        $workers = $this->workers[$name] ?? [];
        usort($workers, fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return ['name' => $name, 'workers' => array_map(fn (array $w): array => [
            'id' => $w['id'],
            'instances' => array_map(fn (int $n): array => ['instance' => $n, 'active' => 'active', 'sub' => 'running', 'restarts' => 0, 'since' => $since, 'failing' => false], range(1, $w['processes'])),
        ], $workers)];
    }

    /**
     * The agent's checks of the db.* and cache.user params: the site, the password's
     * alphabet, and a database name with its site's prefix, within
     * MySQL's limit on a grant's database name.
     *
     * @param  array<string, mixed>  $params
     */
    private function validateDatabase(string $command, array $params): void
    {
        $fields = [];
        if (! is_string($params['site'] ?? null) || ! preg_match(self::SITE_NAME, $params['site']) || in_array($params['site'], self::RESERVED_NAMES, true)) {
            $fields['site'] = 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen';
        }
        if (in_array($command, ['db.user', 'cache.user'], true) && ! preg_match('/^[A-Za-z0-9_-]{24,64}\z/', (string) ($params['password'] ?? ''))) {
            $fields['password'] = 'must be 24–64 letters, digits, underscores or hyphens';
        }
        if (! in_array($command, ['db.user', 'cache.user'], true)) {
            $name = (string) ($params['database'] ?? '');
            $prefix = 's_'.str_replace('-', '_', (string) ($params['site'] ?? '')).'_';
            if (! preg_match('/^[a-z][a-z0-9_]{0,63}\z/', $name)) {
                $fields['database'] = 'must be 1–64 lowercase letters, digits or underscores and start with a letter';
            } elseif (in_array($name, ['mysql', 'sys', 'information_schema', 'performance_schema', 'zimam'], true)) {
                $fields['database'] = 'is reserved';
            } elseif (! isset($fields['site']) && (! str_starts_with($name, $prefix) || $name === $prefix)) {
                $fields['database'] = "must start with {$prefix} and have at least one more character";
            } elseif (strlen($name) + substr_count($name, '_') > 64) {
                $fields['database'] = 'is too long: each underscore counts twice, and the length with them may be at most 64';
            }
        }
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
    }

    /**
     * security.check's result when every check passes (§9.7).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function securityFindings(array $params): array
    {
        $checks = ($params['scope'] ?? 'server') === 'site' ? SecurityFinding::SITE_CHECKS : SecurityFinding::SERVER_CHECKS;
        $result = ['scope' => $params['scope']];
        if (isset($params['name'])) {
            $result['name'] = $params['name'];
        }
        $result['findings'] = array_map(fn (string $check): array => [
            'check' => $check,
            'status' => 'pass',
            'detail' => 'Fine.',
            'expires_at' => null,
        ], $checks);

        return $result;
    }

    /** @param array<string, mixed> $params site.security's (§5.4, §9.6) */
    private function validateSecurity(array $params): void
    {
        $fields = [];
        if (! preg_match(self::SITE_NAME, $params['name']) || in_array($params['name'], self::RESERVED_NAMES, true)) {
            $fields['name'] = 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen';
        }
        if ($params['hsts']['max_age'] !== null && ! in_array($params['hsts']['max_age'], [86400, 2592000, 31536000], true)) {
            $fields['hsts.max_age'] = 'must be 86400, 2592000 or 31536000';
        }
        foreach (['ip_allow', 'ip_deny'] as $list) {
            if (count($params[$list]) > IpEntry::MAX_ENTRIES) {
                $fields[$list] = 'must have at most 100 entries';
            }
            foreach ($params[$list] as $i => $entry) {
                if (IpEntry::error($entry) !== null) {
                    $fields[$list] ??= 'entry '.($i + 1).' '.IpEntry::error($entry);
                }
            }
        }
        $users = $params['password_protection']['users'];
        $names = array_column($users, 'username');
        foreach ($users as $i => $user) {
            match (true) {
                ! preg_match(SiteBasicAuthUser::USERNAME_PATTERN, $user['username']) => $fields['password_protection.users'] ??= 'user '.($i + 1).': username must be 1–32 letters, digits, dots, underscores or hyphens',
                ! preg_match('/^\$2y\$1[0-4]\$[.\/A-Za-z0-9]{53}\z/', $user['password_hash']) => $fields['password_protection.users'] ??= 'user '.($i + 1).': password hash must be bcrypt ($2y$, cost 10–14)',
                default => null,
            };
        }
        if (count($users) > SiteBasicAuthUser::MAX_USERS || count(array_unique($names)) !== count($names)) {
            $fields['password_protection.users'] ??= 'must have at most 20 users, each username once';
        }
        if ($params['password_protection']['enabled'] && $users === []) {
            $fields['password_protection.users'] = 'needs at least one user while password protection is on';
        }
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
    }

    /** @param array<string, mixed> $params site.repo's, site.deploy's or site.rollback's (agent/contract/deploy.go) */
    private function validateDeploy(string $command, array $params): void
    {
        $fields = [];
        if (! preg_match(self::SITE_NAME, $params['name']) || in_array($params['name'], self::RESERVED_NAMES, true)) {
            $fields['name'] = 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen';
        }
        if ($command === 'site.repo') {
            if (! SiteRepository::isValidRepository($params['repository'])) {
                $fields['repository'] = 'must be owner/name: an owner of 1–39 letters, digits or hyphens, not starting with a hyphen, and a name of 1–100 letters, digits, dots, underscores or hyphens, not ending in .git';
            }
            if (! SiteRepository::isValidBranch($params['branch'])) {
                $fields['branch'] = 'must be 1–200 letters, digits, dots, underscores, hyphens or slashes, as git allows in a branch name';
            }
            foreach ($params['github'] ?? [] as $field => $id) {
                if ($id < 1) {
                    $fields["github.{$field}"] = 'must be a positive number';
                }
            }
            if (isset($params['github']) && ($params['rotate_key'] ?? false)) {
                $fields['rotate_key'] = 'is only for a site with a deploy key';
            }
        }
        if ($command === 'site.deploy') {
            if (isset($params['access']) && ! preg_match('/^[!-~]{1,4096}\z/', $params['access']['token'])) {
                $fields['access.token'] = 'must be 1–4096 printable ASCII characters without spaces';
            }
            if (isset($params['commit']) && ! preg_match('/^[0-9a-f]{40}\z/', $params['commit'])) {
                $fields['commit'] = 'must be 40 lowercase hex digits';
            }
            if (isset($params['script']) && SiteRepository::scriptError($params['script']) !== null) {
                $fields['script'] = 'must be UTF-8 without NUL, at most 65536 bytes';
            }
            if (! in_array($params['trigger'], ['manual', 'webhook', 'url'], true)) {
                $fields['trigger'] = 'must be manual, webhook or url';
            }
            if (isset($params['keep_releases']) && ($params['keep_releases'] < 1 || $params['keep_releases'] > 20)) {
                $fields['keep_releases'] = 'must be between 1 and 20';
            }
        }
        if ($command === 'site.rollback' && ! preg_match('/^[0-9]{14}-[0-9a-f]{7}\z/', $params['release'])) {
            $fields['release'] = 'must be a release id: 14 digits, a hyphen and 7 lowercase hex digits';
        }
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
    }

    /** @param array<string, mixed> $params site.provision's (§5.3, §5.4) */
    private function validateProvision(array $params): void
    {
        $fields = [];
        if (! preg_match(self::SITE_NAME, $params['name']) || in_array($params['name'], self::RESERVED_NAMES, true)) {
            $fields['name'] = 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen';
        }
        if (strlen($params['domain']) > 253 || ! preg_match(self::DOMAIN, $params['domain'])) {
            $fields['domain'] = 'must be lowercase ASCII labels of letters, digits and inner hyphens';
        }
        $php = $params['php_version'] ?? null;
        match (true) {
            ! in_array($params['type'], ['static', 'php', 'laravel'], true) => $fields['type'] = 'must be static, php or laravel',
            $params['type'] !== 'static' && $php === null => $fields['php_version'] = 'is required for a PHP or Laravel site',
            $params['type'] !== 'static' && ! in_array($php, array_column($this->systemStatus['php']['available'], 'version'), true) => $fields['php_version'] = 'is not a supported PHP version',
            $params['type'] === 'static' && $php !== null => $fields['php_version'] = 'must be left out for a static site',
            default => null,
        };
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
        if (isset($params['aliases'])) {
            $this->validateAliases($params['name'], $params['aliases'], $params['domain']);
        }
    }

    /**
     * The extra names site.domains and site.provision take (v0.9.0, D2):
     * valid, sorted, no repeats, at most 20, and not the main domain.
     *
     * @param  list<string>  $aliases
     */
    private function validateAliases(string $name, array $aliases, ?string $main = null): void
    {
        $sorted = array_values(array_unique($aliases));
        sort($sorted, SORT_STRING);
        $error = match (true) {
            ! preg_match(self::SITE_NAME, $name) => ['name' => 'must be 2–24 lowercase letters, digits or hyphens, start with a letter and not end with a hyphen'],
            count($aliases) > Site::MAX_ALIASES => ['aliases' => 'must have at most '.Site::MAX_ALIASES.' names'],
            array_filter($aliases, fn (string $a): bool => strlen($a) > 253 || ! preg_match(self::DOMAIN, $a)) !== [] => ['aliases' => 'must be lowercase ASCII labels of letters, digits and inner hyphens'],
            $aliases !== $sorted => ['aliases' => 'must be sorted, without repeats'],
            $main !== null && in_array($main, $aliases, true) => ['aliases' => 'must not repeat the main domain'],
            default => null,
        };
        if ($error !== null) {
            throw new AgentValidationFailed('Invalid parameters', $error);
        }
    }

    private static function subject(AgentCommand $command): string
    {
        $params = $command->params();

        return match (true) {
            $command->name() === 'e2e.sleep' => 'e2e:'.$params['subject'],
            $command->name() === 'security.check' => isset($params['name']) ? 'site:'.$params['name'] : 'server',
            $command->name() === PanelRestore::NAME => PanelRestore::SUBJECT,
            str_starts_with($command->name(), 'site.') || $command->name() === 'cert.issue' => 'site:'.($params['name'] ?? ''),
            in_array($command->name(), ['db.create', 'db.drop', 'db.user', 'backup.restore'], true) => 'site:'.($params['site'] ?? ''),
            $command->name() === 'backup.run' => 'backup:'.$params['plan'],
            in_array($command->name(), ['zimam.upgrade', 'zimam.rollback'], true) => 'upgrade',
            str_starts_with($command->name(), 'php.') && $command->name() !== 'php.default' => 'php:'.($params['version'] ?? ''),
            default => 'server',
        };
    }

    private function queue(AgentCommand $command, string $subject): string
    {
        $id = strtoupper((string) Str::ulid());
        $script = $this->scripts[$command->name()] ?? null;
        $now = CarbonImmutable::now('UTC');
        $log = $script['log'] ?? [$command->name() === 'e2e.sleep' ? "Sleeping {$command->params()['seconds']} seconds" : "Running {$command->name()}"];
        $this->jobs[$id] = [
            'job' => $id,
            'command' => $command->name(),
            'params' => $command->params(),
            'subject' => $subject,
            'status' => 'queued',
            'states' => $script['states'] ?? ['running', 'succeeded'],
            'step' => 0,
            'log' => array_map(fn (string $message): string => '['.self::goTime($now).'] '.$message, $log),
            'result' => $script === null ? $this->defaultResult($command) : $script['result'],
            'error_code' => $script['error_code'] ?? null,
            'message' => $script['message'] ?? '',
            'started_at' => null,
            'finished_at' => null,
        ];

        return $id;
    }

    /** @return array<string, mixed> job.status's data, after moving the job one state on */
    private function advance(string $jobId): array
    {
        $this->find($jobId);
        $job = $this->jobs[$jobId];
        if (! in_array($job['status'], AgentJobStatus::FINISHED, true)) {
            $this->moveTo($jobId, $job['states'][min($job['step'], count($job['states']) - 1)]);
            $this->jobs[$jobId]['step']++;
        }

        return $this->statusData($jobId);
    }

    /** @return array{status: string} */
    private function cancel(string $jobId): array
    {
        $this->find($jobId);
        if (in_array($this->jobs[$jobId]['status'], AgentJobStatus::FINISHED, true)) {
            throw new AgentConflict('The job has already ended');
        }
        $this->jobs[$jobId]['log'][] = '['.self::goTime(CarbonImmutable::now('UTC')).'] Stopped';
        $this->moveTo($jobId, 'cancelled');

        return ['status' => 'cancelled'];
    }

    private function find(string $jobId): void
    {
        if (! preg_match(self::JOB_ID, $jobId)) {
            throw new AgentValidationFailed('Invalid parameters', ['job' => 'must be a ULID']);
        }
        if (! isset($this->jobs[$jobId])) {
            throw new AgentNotFound("No job {$jobId}");
        }
    }

    private function moveTo(string $jobId, string $status): void
    {
        $now = CarbonImmutable::now('UTC');
        $job = &$this->jobs[$jobId];
        $job['status'] = $status;
        if ($status !== 'queued' && $status !== 'cancelled') {
            $job['started_at'] ??= $now;
        }
        if (in_array($status, AgentJobStatus::FINISHED, true)) {
            $job['finished_at'] = $now;
        }
        if ($status === 'succeeded') {
            $this->applyEffect($job['command'], $job['params'], $job['result']);
        }
    }

    /** @return array<string, mixed> */
    private function statusData(string $jobId): array
    {
        $job = $this->jobs[$jobId];
        $failed = $job['status'] === 'failed';

        return [
            'job' => $job['job'],
            'command' => $job['command'],
            'subject' => $job['subject'],
            'status' => $job['status'],
            'error_code' => $failed ? ($job['error_code'] ?? 'internal') : null,
            'message' => $failed ? $job['message'] : '',
            // A failed job keeps the result the agent stored with it (a failure that
            // landed part of its work); only a scripted one has any.
            'result' => in_array($job['status'], ['succeeded', 'failed'], true) ? $job['result'] : null,
            'started_at' => $job['started_at'] ? self::goTime($job['started_at']) : null,
            'finished_at' => $job['finished_at'] ? self::goTime($job['finished_at']) : null,
            'log_size' => $job['status'] === 'queued' ? 0 : array_sum(array_map(fn (string $line): int => strlen($line) + 1, $job['log'])),
        ];
    }

    /**
     * system.metrics's data (§7.5): a healthy two-CPU server whose counters
     * move on by five seconds' worth with each answer, about 15% busy and
     * 50 kB/s in, with FPM monitored for each version in use.
     *
     * @return array<string, mixed>
     */
    private function metrics(): array
    {
        $n = $this->metricsCalls++;
        $gib = 1024 ** 3;
        $services = [['unit' => 'nginx.service', 'active_state' => 'active', 'unit_file_state' => 'enabled']];
        foreach ($this->systemStatus['php']['installed'] as $php) {
            if ($php['in_use']) {
                $services[] = ['unit' => "php{$php['version']}-fpm.service", 'active_state' => 'active', 'unit_file_state' => 'enabled'];
            }
        }
        // MySQL is monitored once it is installed, and not before.
        if ($this->systemStatus['services']['mysql']['installed']) {
            $services[] = ['unit' => 'mysql.service', 'active_state' => 'active', 'unit_file_state' => 'enabled'];
        }
        if ($this->systemStatus['services']['valkey']['installed']) {
            $services[] = ['unit' => 'valkey-server.service', 'active_state' => 'active', 'unit_file_state' => 'enabled'];
        }
        foreach (['zimam-agent.socket', 'zimam-panel-queue.service', 'zimam-panel-scheduler.timer', 'zimam-maintenance.timer', 'certbot.timer', 'ssh.socket'] as $unit) {
            $services[] = ['unit' => $unit, 'active_state' => 'active', 'unit_file_state' => 'enabled'];
        }
        $metrics = [
            'uptime_seconds' => 1021453.67 + 5 * $n,
            'load' => ['load1' => 0.42, 'load5' => 0.31, 'load15' => 0.27],
            'cpu' => [
                'user' => 1254871 + 110 * $n,
                'nice' => 3021,
                'system' => 402987 + 40 * $n,
                'idle' => 98412377 + 840 * $n,
                'iowait' => 51234 + 10 * $n,
                'irq' => 0,
                'softirq' => 18765,
                'steal' => 2210,
            ],
            'memory' => ['total_bytes' => 4 * $gib, 'available_bytes' => (int) (2.75 * $gib), 'swap_total_bytes' => 2 * $gib, 'swap_free_bytes' => (int) (1.9 * $gib)],
            'disks' => [
                ['mount' => '/', 'fs_type' => 'ext4', 'total_bytes' => 40 * $gib, 'used_bytes' => 16 * $gib, 'available_bytes' => 22 * $gib, 'inodes_total' => 2621440, 'inodes_free' => 2401234],
                ['mount' => '/boot/efi', 'fs_type' => 'vfat', 'total_bytes' => 104857600, 'used_bytes' => 6291456, 'available_bytes' => 98566144, 'inodes_total' => 0, 'inodes_free' => 0],
            ],
            'network' => ['rx_bytes' => 52311086811 + 250000 * $n, 'tx_bytes' => 9814555121 + 60000 * $n],
            'services' => $services,
        ];
        // Left out on a server without workers, as the agent's omitempty does.
        foreach ($this->workers as $site => $workers) {
            foreach ($workers as $w) {
                $metrics['workers'][] = ['site' => $site, 'worker' => $w['id'], 'restarts' => 0, 'failing' => false, 'failed' => false];
            }
        }
        foreach ($this->metricsChanges as $change) {
            $metrics = $change($metrics);
        }

        return $metrics;
    }

    /** @var array<string, list<string>> each log's lines, by source (and site), once asked for */
    private array $logs = [];

    /**
     * Sets a log's lines: a file source's lines, or a journal source's
     * messages; by default each has 300 numbered lines.
     *
     * @param  list<string>  $lines
     */
    public function setLog(string $source, array $lines, ?string $site = null): static
    {
        $this->logs[$source.'/'.$site] = $lines;

        return $this;
    }

    /** @return list<string> */
    private function sourceLines(array $params): array
    {
        $key = $params['source'].'/'.($params['name'] ?? '');
        $this->logs[$key] ??= array_map(fn (int $i): string => "{$params['source']} line {$i}", range(1, 300));

        return $this->logs[$key];
    }

    private function validateLogs(array $params): void
    {
        $site = str_starts_with($params['source'], 'site.');
        $journal = self::journalSource($params['source']);
        $fields = [];
        if ($site !== isset($params['name'])) {
            $fields['name'] = $site ? 'is required for a site\'s log' : 'must be left out for a server log';
        }
        if (isset($params['archive']) && ($journal || ! preg_match('/^[a-z0-9-]+\.log-[0-9]{8}-[0-9]+\.gz\z/', $params['archive']))) {
            $fields['archive'] = 'is not a log archive name';
        }
        if (isset($params['priority']) && (! $journal || $params['priority'] < 0 || $params['priority'] > 7)) {
            $fields['priority'] = 'is only for journal logs, 0 to 7';
        }
        if (isset($params['limit']) && ($params['limit'] < 0 || $params['limit'] > 1000)) {
            $fields['limit'] = 'must be between 1 and 1000';
        }
        if ($fields !== []) {
            throw new AgentValidationFailed('Invalid parameters', $fields);
        }
    }

    /** Whether a log source is a journal one, as the agent's LogSource.IsJournal says. */
    private static function journalSource(string $source): bool
    {
        return str_starts_with($source, 'journal.') || $source === 'site.workers';
    }

    /** @return array<string, mixed> logs.list's data: a file source's current file and one archive */
    private function logsList(array $params): array
    {
        $this->validateLogs($params);
        if (self::journalSource($params['source'])) {
            return ['source' => $params['source'], 'current' => null, 'archives' => []];
        }
        $size = array_sum(array_map(fn (string $l): int => strlen($l) + 1, $this->sourceLines($params)));
        $base = match ($params['source']) {
            'site.nginx-access' => 'access.log',
            'site.nginx-error' => 'error.log',
            'site.php-error' => 'php-error.log',
            'file.zimam-audit' => 'audit.log',
            default => basename(str_replace('.', '/', $params['source'])).'.log',
        };
        $now = self::goTime(CarbonImmutable::now('UTC'));

        return ['source' => $params['source'], 'current' => ['name' => $base, 'size' => $size, 'modified' => $now], 'archives' => [
            ['name' => "{$base}-20261101-1761955200.gz", 'size' => 2048, 'modified' => $now],
        ]];
    }

    /** @return array<string, mixed> logs.read's data, from the fake's own lines, as the agent pages them */
    private function logsRead(array $params): array
    {
        $this->validateLogs($params);
        $journal = self::journalSource($params['source']);
        $all = [];
        $offset = 0;
        foreach ($this->sourceLines($params) as $i => $text) {
            $all[] = ['offset' => $offset, 'text' => $text, 'cursor' => 's=fake;i='.($i + 1), 'priority' => $i % 8];
            $offset += strlen($text) + 1;
        }
        $end = $offset;
        if ($journal && isset($params['priority'])) {
            $all = array_values(array_filter($all, fn (array $l): bool => $l['priority'] <= $params['priority']));
        }
        $limit = $params['limit'] ?? 200;
        $index = fn (array $l): int => (int) substr($l['cursor'], strlen('s=fake;i='));
        if (isset($params['search'])) {
            $from = $journal ? (isset($params['cursor']) ? (int) substr($params['cursor'], strlen('s=fake;i=')) : 0) : ($params['offset'] ?? 0);
            $picked = array_values(array_filter($all, fn (array $l): bool => ($journal ? $index($l) > $from : $l['offset'] >= $from) && mb_stripos($l['text'], $params['search']) !== false));
            $stopped = count($picked) >= 2000 ? 'matches' : 'end';
            $picked = array_slice($picked, 0, 2000);
        } elseif ($params['direction'] === 'forward') {
            $from = $journal ? (int) substr($params['cursor'], strlen('s=fake;i=')) : $params['offset'];
            $picked = array_slice(array_values(array_filter($all, fn (array $l): bool => $journal ? $index($l) > $from : $l['offset'] >= $from)), 0, $limit);
            $stopped = '';
        } else {
            $before = $journal ? (isset($params['cursor']) ? (int) substr($params['cursor'], strlen('s=fake;i=')) : PHP_INT_MAX) : ($params['offset'] ?? $end);
            $picked = array_slice(array_values(array_filter($all, fn (array $l): bool => $journal ? $index($l) < $before : $l['offset'] < $before)), -$limit);
            $stopped = '';
        }
        $first = $picked[0] ?? null;
        $last = $picked === [] ? null : $picked[count($picked) - 1];
        if ($journal) {
            $time = self::goTime(CarbonImmutable::now('UTC'));

            return [
                'lines' => [],
                'entries' => array_map(fn (array $l): array => ['cursor' => $l['cursor'], 'time' => $time, 'priority' => $l['priority'], 'unit' => 'fake.service', 'message' => $l['text']], $picked),
                'back_offset' => null,
                'forward_offset' => null,
                'back_cursor' => $first['cursor'] ?? null,
                'forward_cursor' => $last['cursor'] ?? ($params['cursor'] ?? null),
                'search_stopped' => $stopped,
            ];
        }

        return [
            'lines' => array_map(fn (array $l): array => ['offset' => $l['offset'], 'text' => $l['text'], 'cut' => false], $picked),
            'entries' => [],
            'back_offset' => $first !== null && $first['offset'] > 0 ? $first['offset'] : null,
            'forward_offset' => $last === null ? ($params['offset'] ?? $end) : $last['offset'] + strlen($last['text']) + 1,
            'back_cursor' => null,
            'forward_cursor' => null,
            'search_stopped' => $stopped,
        ];
    }

    /** RFC 3339 in UTC, as Go writes a time: fractional digits only when needed. */
    private static function goTime(CarbonImmutable $time): string
    {
        $fraction = rtrim($time->format('u'), '0');

        return $time->format('Y-m-d\TH:i:s').($fraction === '' ? '' : '.'.$fraction).'Z';
    }

    /** @return array<string, mixed> system.status's data (§7.5) */
    private static function serverStatus(bool $demo): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $available = [];
        foreach (['8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'] as $version => $end) {
            $available[] = ['version' => $version, 'security_end' => $end, 'supported' => $today->lte(CarbonImmutable::parse($end, 'UTC'))];
        }

        return [
            'agent_version' => '0.1.0',
            'protocols' => [1],
            'nginx_version' => '1.28.3',
            'php' => [
                'installed' => $demo
                    ? [
                        ['version' => '8.3', 'fpm_active' => false, 'in_use' => false],
                        ['version' => '8.4', 'fpm_active' => true, 'in_use' => true],
                        ['version' => '8.5', 'fpm_active' => true, 'in_use' => true],
                    ]
                    // The panel's pool puts its version in use.
                    : [['version' => '8.5', 'fpm_active' => true, 'in_use' => true]],
                'default' => $demo ? '8.4' : '8.5',
                'panel' => '8.5',
                'available' => $available,
            ],
            'reboot_required' => $demo,
            'updates' => [
                'total' => $demo ? 12 : 0,
                'security' => $demo ? 3 : 0,
                'checked_at' => self::goTime(CarbonImmutable::now('UTC')->subMinutes($demo ? 25 : 10)),
            ],
            'panel_domain' => 'panel.example.com',
            'acme_directory' => 'https://acme-v02.api.letsencrypt.org/directory',
            // Neither optional service is installed until a command installs it.
            'services' => [
                'mysql' => ['installed' => false, 'version' => '', 'active' => false],
                'valkey' => ['installed' => false, 'version' => '', 'active' => false],
            ],
            // The zone cron runs in (ruling R7); a test sets another through changeServer().
            'timezone' => 'UTC',
            // Ubuntu's cloud image ships automatic security updates on (spike).
            'auto_updates' => ['enabled' => true, 'auto_reboot' => false],
            // R04-D6: Node isn't installed until node.install runs; the allowlist is the agent's (OQ5).
            'node' => [
                'installed' => false,
                'available' => array_map(fn (string $major): array => [
                    'major' => $major,
                    'end_of_life' => self::NODE_MAJORS[$major],
                    'supported' => $today->lte(CarbonImmutable::parse(self::NODE_MAJORS[$major], 'UTC')),
                    'recommended' => $major === '26',
                ], array_keys(self::NODE_MAJORS)),
            ],
        ];
    }
}
