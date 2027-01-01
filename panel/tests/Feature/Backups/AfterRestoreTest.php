<?php

namespace Tests\Feature\Backups;

use App\Actions\SyncPhpVersions;
use App\Agent\Exceptions\AgentException;
use App\Github\RepositoryAccess;
use App\Mcp\AiAccess;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Certificate;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\GithubConnection;
use App\Models\NotificationState;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use App\Models\User;
use App\Settings\PanelSettings;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\GithubSites;

/** zimam:after-restore brings a restored panel database in line with the server (D9 step 7, D10). */
final class AfterRestoreTest extends BackupsTestCase
{
    use GithubSites;

    private const JOB = '01JBX7Q3A1B2C3D4E5F6G7H8J9';

    private const BACKUP = '20261215T020000Z';

    private const KEPT = 'before-20261222T100100Z.sqlite';

    /** The panel's shared folder: the live database, and restore/ beside it. */
    private string $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shared = sys_get_temp_dir().'/zimam-after-restore-'.bin2hex(random_bytes(4));
        mkdir("{$this->shared}/restore", recursive: true);
        touch("{$this->shared}/database.sqlite");
        // Only the path: the test's own connection is open already.
        config(['database.connections.sqlite.database' => "{$this->shared}/database.sqlite"]);
        $this->keep();
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...glob("{$this->shared}/restore/*"), "{$this->shared}/database.sqlite"]);
        rmdir("{$this->shared}/restore");
        rmdir($this->shared);
        parent::tearDown();
    }

    private function kept(): string
    {
        return "{$this->shared}/restore/".self::KEPT;
    }

    /**
     * Keeps the panel's sites as they are now, as the agent does just before
     * a restore; what the test changes afterwards is what the backup had. The
     * kept sites get other ids, as a site's can differ between the two. The
     * tables are copied by hand: VACUUM INTO can't run in a test's transaction.
     */
    private function keep(): void
    {
        if (is_file($this->kept())) {
            unlink($this->kept());
        }
        $pdo = new PDO('sqlite:'.$this->kept());
        foreach (['sites' => 'id', 'site_repositories' => 'site_id', 'site_basic_auth_users' => 'site_id', 'github_connections' => 'id'] as $table => $id) {
            $pdo->exec(DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql'));
            foreach (DB::table($table)->get() as $row) {
                $row->{$id} += 100;
                $values = array_values((array) $row);
                $pdo->prepare("INSERT INTO {$table} VALUES (".implode(', ', array_fill(0, count($values), '?')).')')->execute($values);
            }
        }
    }

    private static function hash(string $password): string
    {
        return str_pad('$2y$12$'.$password, 60, '.');
    }

    /**
     * Gives the site a repository with new hook credentials and these
     * password users, in place of what it had.
     *
     * @param  array<string, string>  $users  passwords by username
     * @return array{secret: string, token: string}
     */
    private function secrets(Site $site, array $users, string $repository = 'octo/shop'): array
    {
        $site->repository()->delete();
        $site->basicAuthUsers()->delete();
        $site->securitySettings()->update(['password_protection' => true]);
        foreach ($users as $username => $password) {
            $site->basicAuthUsers()->create(['username' => $username, 'password_hash' => self::hash($password)]);
        }
        $row = SiteRepository::createFor($site, $repository, 'main');
        $row->update(['deploy_key_fingerprint' => 'SHA256:key']);

        return ['secret' => $row->webhook_secret, 'token' => $row->revealedDeployToken];
    }

    /** @param array{secret: string, token: string} $credentials */
    private function assertHooks(array $credentials, Site $site): void
    {
        $repository = $site->repository()->sole();
        $this->assertSame($credentials['secret'], $repository->webhook_secret);
        $this->assertTrue($repository->matchesDeployToken($credentials['token']));
    }

    /** @param array<string, string> $users passwords by username */
    private function assertUsers(array $users, Site $site): void
    {
        $this->assertSame(array_map(self::hash(...), $users), $site->basicAuthUsers()->orderBy('username')->pluck('password_hash', 'username')->all());
    }

    /** The site on the server, password protected, with a repository. */
    private function onServer(string $name, string $repository = 'octo/shop'): void
    {
        $this->agent->connectRepository($name, $repository, 'main')
            ->siteOnServer($name, ['domain' => "{$name}.example.com", 'type' => 'laravel', 'security' => ['password_protection' => true] + self::SECURITY]);
    }

    private const SECURITY = [
        'force_https' => false, 'hsts' => ['max_age' => null, 'include_subdomains' => false], 'headers_preset' => true,
        'block_risky_functions' => false, 'restrict_to_site_folder' => false, 'ip_allow' => [], 'ip_deny' => [], 'password_protection' => false,
    ];

    private function afterRestore(?string $backup = self::BACKUP): PendingCommand
    {
        return $this->artisan('zimam:after-restore', ['job' => self::JOB, '--kept' => self::KEPT] + ($backup === null ? [] : ['--backup' => $backup]));
    }

    /** @return list<string> */
    private function changes(): array
    {
        return app(PanelSettings::class)->panelRestore()['changes'] ?? [];
    }

    /** No job of any kind went to the agent: the reconcile only reads. */
    private function assertNothingSubmitted(): void
    {
        $this->assertSame([], array_values(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit')));
    }

    public function testSiteOnServerOnlyIsImported(): void
    {
        $this->agent->installMysql()->database('blog', 's_blog_main', 2048)->connectRepository('blog', 'octo/blog', 'release')->certify('blog')
            ->workers('blog', [
                ['id' => 'queue', 'kind' => 'laravel-queue', 'processes' => 2, 'memory_mb' => 256, 'queues' => ['high', 'low'], 'tries' => 3],
                ['id' => 'horizon', 'kind' => 'custom', 'processes' => 1, 'command' => 'php artisan horizon'],
                ['id' => 'lost', 'kind' => 'custom', 'processes' => 1, 'command' => ''],
            ])
            ->siteOnServer('blog', [
                'domain' => 'blog.com', 'aliases' => ['blog.net', 'www.blog.com'], 'redirect_aliases' => false, 'type' => 'laravel',
                'security' => [
                    'force_https' => true, 'hsts' => ['max_age' => 31536000, 'include_subdomains' => true], 'headers_preset' => false,
                    'block_risky_functions' => true, 'restrict_to_site_folder' => true, 'ip_allow' => ['192.0.2.0/24'], 'ip_deny' => [], 'password_protection' => true,
                ],
                'db_user' => true,
                'cron' => ['scheduler' => true, 'jobs' => [
                    ['id' => 'report', 'schedule' => '@daily', 'command' => 'php artisan report', 'enabled' => true],
                    ['id' => 'paused', 'schedule' => '@hourly', 'command' => '', 'enabled' => false],
                ]],
            ]);

        $this->afterRestore()->assertSuccessful();

        $site = Site::where('name', 'blog')->sole();
        $this->assertSame([Site::LARAVEL, '8.5', Site::ACTIVE, false, true], [$site->type, $site->php_version, $site->status, $site->redirect_aliases, $site->scheduler_enabled]);
        $this->assertSame('blog.com', $site->primaryDomain->hostname);
        $this->assertSame(['blog.net', 'www.blog.com'], $site->aliasNames());
        $security = $site->securitySettings;
        $this->assertSame([true, 31536000, true, false, true, true, ['192.0.2.0/24'], [], true], [
            $security->force_https, $security->hsts_max_age, $security->hsts_include_subdomains, $security->headers_preset,
            $security->block_risky_functions, $security->restrict_to_site_folder, $security->ip_allow, $security->ip_deny, $security->password_protection,
        ]);
        $this->assertSame(Certificate::ISSUED, $site->certificate->status);
        $this->assertSame(['s_blog_main'], $site->databases()->pluck('name')->all());
        // SyncMysql runs after the sites and reads the size.
        $this->assertSame(2048, $site->databases()->value('size_bytes'));
        $this->assertSame('s_blog', $site->credentials()->where('kind', SiteCredential::MYSQL)->value('username'));
        $repository = $site->repository;
        $this->assertSame(['octo/blog', 'release'], [$repository->repository, $repository->branch]);
        $this->assertSame(64, strlen($repository->webhook_secret));
        $this->assertSame(0, $site->deployments()->count());
        // The new repository's own line says what to do about its key.
        $this->assertNotContains(__('zimam.panel_restore.change.deploy_key_unknown', ['site' => 'blog']), $this->changes());
        $this->assertSame(['horizon', 'queue'], $site->workers()->orderBy('worker_id')->pluck('worker_id')->all());
        $queue = $site->workers()->where('worker_id', 'queue')->sole();
        $this->assertSame([SiteWorker::LARAVEL_QUEUE, 2, 256, ['high', 'low'], 3, null], [$queue->kind, $queue->processes, $queue->memory_mb, $queue->queues, $queue->tries, $queue->command]);
        $this->assertSame([SiteWorker::DEFAULT_MEMORY_MB, 'php artisan horizon'], [$site->workers()->where('worker_id', 'horizon')->value('memory_mb'), $site->workers()->where('worker_id', 'horizon')->value('command')]);
        $this->assertSame(['report'], $site->cronJobs()->pluck('job_id')->all());
        $this->assertSame([
            __('zimam.panel_restore.change.site_added', ['site' => 'blog']),
            __('zimam.panel_restore.change.password_users', ['site' => 'blog']),
            __('zimam.panel_restore.change.webhook_new', ['site' => 'blog']),
            __('zimam.panel_restore.change.worker_unread', ['site' => 'blog', 'worker' => 'lost']),
            __('zimam.panel_restore.change.cron_unread', ['site' => 'blog', 'job' => 'paused']),
        ], array_slice($this->changes(), 0, 5));
        $this->assertNothingSubmitted();
    }

    public function testSiteInPanelOnlyIsRemovedWithoutAgentCommand(): void
    {
        $site = $this->site();
        $this->database($site);
        $site->workers()->create(['worker_id' => 'queue', 'kind' => SiteWorker::LARAVEL_QUEUE, 'processes' => 1, 'memory_mb' => 512, 'status' => SiteWorker::ACTIVE]);
        SiteRepository::createFor($site, 'octo/shop', 'main');

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(0, Site::count());
        $this->assertSame([0, 0, 0, 0, 0], [Domain::count(), Database::count(), SiteWorker::count(), SiteRepository::count(), SiteCredential::count()]);
        $this->assertSame([], $this->submitted('site.destroy'));
        $this->assertNothingSubmitted();
        $this->assertContains(__('zimam.panel_restore.change.site_removed', ['site' => 'shop']), $this->changes());
    }

    public function testServerValuesWin(): void
    {
        $site = $this->site('shop', Site::PHP);
        $site->update(['php_version' => '8.4']);
        $site->domains()->create(['hostname' => 'old.example.com']);
        $site->workers()->create(['worker_id' => 'gone', 'kind' => SiteWorker::LARAVEL_QUEUE, 'processes' => 1, 'memory_mb' => 512, 'status' => SiteWorker::ACTIVE]);
        $site->cronJobs()->create(['job_id' => 'paused', 'schedule' => '@daily', 'command' => 'php tidy.php', 'enabled' => false, 'status' => SiteCronJob::ACTIVE]);
        $site->workers()->create(['worker_id' => 'custom', 'kind' => SiteWorker::CUSTOM, 'processes' => 1, 'memory_mb' => 512, 'command' => 'php worker.php', 'status' => SiteWorker::APPLYING]);
        $repository = SiteRepository::createFor($site, 'octo/shop', 'main');
        $secret = $repository->webhook_secret;
        $job = AgentJob::create(['command' => 'site.deploy', 'subject' => 'site:shop', 'status' => AgentJob::SUCCEEDED, 'params' => []]);
        Deployment::create(['site_id' => $site->id, 'agent_job_id' => $job->id, 'trigger' => 'manual', 'status' => Deployment::SUCCEEDED]);
        $this->agent->connectRepository('shop', 'octo/shop', 'stable')
            ->workers('shop', [['id' => 'custom', 'kind' => 'custom', 'processes' => 3, 'memory_mb' => 1024, 'command' => '']])
            ->siteOnServer('shop', ['domain' => 'shop.example.com', 'aliases' => ['www.shop.example.com'], 'redirect_aliases' => true, 'php_version' => '8.5', 'cron' => [
                'scheduler' => false, 'jobs' => [['id' => 'paused', 'schedule' => '@hourly', 'command' => '', 'enabled' => false]],
            ]]);

        $this->afterRestore()->assertSuccessful();

        $site->refresh();
        $this->assertSame('8.5', $site->php_version);
        $this->assertSame(['www.shop.example.com'], $site->aliasNames());
        $this->assertSame('stable', $site->repository->branch);
        $this->assertSame($secret, $site->repository->webhook_secret);
        $this->assertSame(1, $site->deployments()->count());
        // A command the server couldn't read keeps the restored one.
        $custom = $site->workers()->sole();
        $this->assertSame(['custom', 3, 1024, 'php worker.php', SiteWorker::ACTIVE], [$custom->worker_id, $custom->processes, $custom->memory_mb, $custom->command, $custom->status]);
        $paused = $site->cronJobs()->sole();
        $this->assertSame(['@hourly', 'php tidy.php', false], [$paused->schedule, $paused->command, $paused->enabled]);
        $this->assertSame(__('zimam.panel_restore.change.site_updated', ['site' => 'shop']), $this->changes()[0]);
        $this->assertNothingSubmitted();
    }

    /**
     * A webhook secret, deploy URL or password user replaced or removed after
     * the backup stays so: the ones from just before the restore win, found
     * by the site's name. The banner names the sites, never a secret, and the
     * kept database is only read.
     */
    public function testSecretsReplacedSinceTheBackupStayReplaced(): void
    {
        $shop = $this->site();
        $blog = $this->site('blog');
        $wiki = $this->site('wiki');
        array_map($this->onServer(...), ['shop', 'blog', 'wiki']);
        $current = $this->secrets($shop, ['alice' => 'new']);
        $same = $this->secrets($blog, ['bob' => 'same']);
        $token = $this->secrets($wiki, ['carol' => 'same']);
        $this->keep();
        $old = $this->secrets($shop, ['alice' => 'old', 'mallory' => 'gone']);
        $wiki->repository->regenerateDeployToken();
        $kept = hash_file('sha256', $this->kept());

        $this->afterRestore()->assertSuccessful();

        $this->assertHooks($current, $shop);
        $this->assertUsers(['alice' => 'new'], $shop);
        $this->assertHooks($same, $blog);
        $this->assertUsers(['bob' => 'same'], $blog);
        $this->assertHooks($token, $wiki);
        $this->assertSame([
            __('zimam.panel_restore.change.password_users_kept', ['site' => 'shop']),
            __('zimam.panel_restore.change.hooks_kept', ['site' => 'shop']),
            __('zimam.panel_restore.change.hooks_kept', ['site' => 'wiki']),
            __('zimam.panel_restore.change.php_added', ['version' => '8.5']),
        ], $this->changes());
        $stored = json_encode(app(PanelSettings::class)->panelRestore());
        foreach ([...$current, ...$old, '$2y$', 'alice', 'mallory'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertSame($kept, hash_file('sha256', $this->kept()));
        $this->assertSame([self::KEPT], array_values(array_diff(scandir("{$this->shared}/restore"), ['.', '..'])));
        $this->assertNothingSubmitted();
    }

    /** A site made after the backup keeps its password users too, so its Security tab can be saved as it is. */
    public function testPasswordUsersOfASiteMadeSinceTheBackupStay(): void
    {
        $this->secrets($blog = $this->site('blog'), ['bob' => 'secret']);
        $this->keep();
        $blog->delete();
        $this->onServer('blog');

        $this->afterRestore()->assertSuccessful();

        $this->assertUsers(['bob' => 'secret'], Site::sole());
        $this->assertNotContains(__('zimam.panel_restore.change.password_users', ['site' => 'blog']), $this->changes());
    }

    /**
     * A site made, or first connected to its repository, after the backup has
     * no repository row in it: the kept one is copied, so GitHub's webhook,
     * the deploy URL and the deploy settings stay as they were.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRepositoryConnectedSinceTheBackupKeepsTheKeptRow(bool $siteInBackup): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $current = $this->secrets($shop, ['alice' => 'new']);
        $settings = [
            'deploy_key_public' => 'ssh-ed25519 AAAA zimam', 'deploy_key_fingerprint' => 'SHA256:abc',
            'auto_deploy' => true, 'deploy_script' => 'php artisan queue:restart', 'run_composer' => false, 'keep_releases' => 9,
        ];
        $shop->repository()->sole()->update($settings);
        $this->keep();
        $siteInBackup ? $shop->repository()->delete() : $shop->delete();

        $this->afterRestore()->assertSuccessful();

        $site = Site::sole();
        $this->assertHooks($current, $site);
        $this->assertSame($settings, $site->repository()->sole()->only(array_keys($settings)));
        $this->assertContains(__('zimam.panel_restore.change.hooks_kept', ['site' => 'shop']), $this->changes());
        $this->assertNotContains(__('zimam.panel_restore.change.webhook_new', ['site' => 'shop']), $this->changes());
    }

    /** The kept row is for another repository than the server's: it isn't copied. */
    public function testKeptRowOfAnotherRepositoryIsNotCopied(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $other = $this->secrets($shop, ['alice' => 'new'], 'octo/other');
        $this->keep();
        $shop->repository()->delete();

        $this->afterRestore()->assertSuccessful();

        $repository = $shop->repository()->sole();
        $this->assertSame('octo/shop', $repository->repository);
        $this->assertNotSame($other['secret'], $repository->webhook_secret);
        $this->assertFalse($repository->matchesDeployToken($other['token']));
        $this->assertContains(__('zimam.panel_restore.change.webhook_new', ['site' => 'shop']), $this->changes());
    }

    /**
     * The site's repository was changed after the backup. That leaves its
     * hook credentials alone, so GitHub uses the ones from just before the
     * restore, and they stay, also where the backup had the same ones.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRepositoryChangedSinceTheBackupKeepsItsHookCredentials(bool $replaced): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $current = $this->secrets($shop, ['alice' => 'new']);
        $this->keep();
        if ($replaced) {
            $this->secrets($shop, ['alice' => 'new'], 'octo/old-shop');
        } else {
            $shop->repository()->update(['repository' => 'octo/old-shop']);
        }

        $this->afterRestore()->assertSuccessful();

        $this->assertSame('octo/shop', $shop->repository()->value('repository'));
        $this->assertHooks($current, $shop);
        $this->assertSame([
            __('zimam.panel_restore.change.site_updated', ['site' => 'shop']),
            __('zimam.panel_restore.change.hooks_kept', ['site' => 'shop']),
        ], array_slice($this->changes(), 0, 2));
    }

    /**
     * Another repository on the server than in the backup, and no kept row
     * with the server's: the restored credentials may be an earlier site's,
     * so new ones are made. An undo compares with nothing.
     */
    #[TestWith([null, 'octo/shop'])]
    #[TestWith([self::BACKUP, 'octo/third-shop'])]
    public function testUnknownRepositoryGetsNewHookCredentials(?string $backup, string $kept): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $current = $this->secrets($shop, ['alice' => 'new'], $kept);
        $this->keep();
        $old = $this->secrets($shop, ['alice' => 'new'], 'octo/old-shop');

        $this->afterRestore($backup)->assertSuccessful();

        $repository = $shop->repository()->sole();
        $this->assertSame('octo/shop', $repository->repository);
        $this->assertNotContains($repository->webhook_secret, [$old['secret'], $current['secret']]);
        $this->assertFalse($repository->matchesDeployToken($old['token']));
        $this->assertFalse($repository->matchesDeployToken($current['token']));
        $this->assertSame([
            __('zimam.panel_restore.change.site_updated', ['site' => 'shop']),
            __('zimam.panel_restore.change.webhook_changed', ['site' => 'shop']),
        ], array_slice($this->changes(), 0, 2));
    }

    /** Without the database from before, the restored secrets are the best there is, and the banner says so. */
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['not a database, but longer than the header of one, which SQLite reads first to tell what the file is.'])]
    public function testUnreadableKeptDatabaseLeavesTheRestoredSecrets(?string $contents): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, ['alice' => 'new']);
        unlink($this->kept());
        if ($contents !== null) {
            file_put_contents($this->kept(), $contents);
        }
        $old = $this->secrets($shop, ['alice' => 'old']);

        $this->afterRestore()->assertSuccessful();

        $this->assertHooks($old, $shop);
        $this->assertUsers(['alice' => 'old'], $shop);
        $this->assertSame(__('zimam.panel_restore.change.not_compared'), $this->changes()[0]);
        $this->assertSame($contents !== null, is_file($this->kept()));
    }

    /** The note that a site's code came from an AI tool and was never read (D7), as the database from before had it. */
    private function unread(string $name): bool
    {
        return Site::where('name', $name)->sole()->repository()->sole()->ai_changed_at !== null;
    }

    public function testAnUndoKeepsTheUnreadMark(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, []);
        $shop->repository()->update(['ai_changed_at' => now()]);
        $this->keep();
        // The database put back has neither.
        $shop->delete();

        $this->afterRestore(null)->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
    }

    public function testASiteMadeAgainUnderItsNameTakesTheUnreadMark(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, []);
        $shop->repository()->update(['ai_changed_at' => now()]);
        $this->keep();
        $shop->repository()->update(['ai_changed_at' => null]);

        $this->afterRestore()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
    }

    public function testASiteInSetupBeforeTheRestoreIsMarked(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $shop->update(['ai_setup_connection_id' => 7]);
        $this->keep();
        $shop->update(['ai_setup_connection_id' => null]);

        $this->afterRestore()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
    }

    /** As after a connect nobody heard the end of: the server has what no database names. */
    public function testARepositoryOtherThanTheKeptOneIsMarked(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, [], 'octo/other');
        $this->keep();
        $shop->repository()->delete();

        $this->afterRestore()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
    }

    public function testAnUnreadableKeptDatabaseMarksTheRepositoriesMadeNew(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $blog = $this->site(name: 'blog');
        $this->onServer('blog');
        $this->secrets($blog, []);
        file_put_contents($this->kept(), str_repeat('not a database ', 100));

        $this->afterRestore()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
        $this->assertFalse($this->unread('blog'));
    }

    /** As v1.0.0 keeps one. */
    public function testAKeptDatabaseWithoutTheColumnsMarksNothing(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, [], 'octo/other');
        $this->keep();
        $pdo = new PDO('sqlite:'.$this->kept());
        $pdo->exec('ALTER TABLE sites DROP COLUMN ai_setup_connection_id');
        $pdo->exec('ALTER TABLE site_repositories DROP COLUMN ai_changed_at');
        unset($pdo);
        $shop->repository()->delete();

        $this->afterRestore()->assertSuccessful();

        $this->assertFalse($this->unread('shop'));
    }

    public function testASiteWithoutAiHistoryGetsNoMark(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, []);
        $this->keep();

        $this->afterRestore()->assertSuccessful();

        $this->assertFalse($this->unread('shop'));
    }

    /** Four accounts: in both databases, connected since the backup, connected again since with another app, and disconnected since. */
    public function testGithubConnectionsAreTheOnesFromJustBeforeTheRestore(): void
    {
        $both = $this->githubConnection(['checked_at' => '2026-12-22 10:00:00']);
        $late = $this->githubConnection(['app_id' => 1002, 'account_id' => 2003, 'account_login' => 'late', 'private_key' => 'late-key', 'webhook_secret' => 'late-secret']);
        $again = $this->githubConnection(['app_id' => 1003, 'account_id' => 2004, 'account_login' => 'again']);
        $this->keep();
        $kept = array_map(fn (GithubConnection $c): array => $c->fresh()->getAttributes(), [$both, $late, $again]);
        // The backup: an older state of one, not yet the second, an earlier app of the third, and one disconnected since.
        $both->update(['installation_id' => null, 'checked_at' => '2026-12-15 02:00:00']);
        $late->delete();
        $again->update(['app_id' => 999]);
        $this->githubConnection(['app_id' => 1005, 'account_id' => 2005, 'account_login' => 'gone']);

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(['acme', 'again', 'late'], GithubConnection::orderBy('account_login')->pluck('account_login')->all());
        foreach ($kept as $row) {
            // keep() gives other ids.
            $this->assertEquals(['id' => $row['id'] + 100] + $row, GithubConnection::where('app_id', $row['app_id'])->sole()->getAttributes());
        }
        $this->assertSame('late-key', GithubConnection::where('account_login', 'late')->sole()->private_key);
        $this->assertSame([
            __('zimam.panel_restore.change.github_kept', ['account' => 'again']),
            __('zimam.panel_restore.change.github_kept', ['account' => 'late']),
            __('zimam.panel_restore.change.github_removed', ['account' => 'gone']),
        ], array_slice($this->changes(), 0, 3));
        $this->assertStringNotContainsString('late-', json_encode($this->changes()));
        Http::assertNothingSent();
    }

    /** Its site deploys nothing until the account is connected again, and still says which one it needs. */
    public function testAnAccountDisconnectedSinceTheBackupIsNotBroughtBack(): void
    {
        $connection = $this->githubConnection();
        $shop = $this->site();
        $this->onServer('shop');
        $this->onGithub($shop);
        $connection->delete();
        $this->keep();
        $this->githubConnection();

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(0, GithubConnection::count());
        $repository = $shop->repository()->sole();
        $this->assertSame([true, 2002], [$repository->usesGithub(), $repository->github_account_id]);
        $this->assertSame(__('zimam.github.access.disconnected', ['account' => 'acme']), RepositoryAccess::problem($repository, null));
    }

    /** One secret that another key sealed makes the kept database unreadable. The backup's rows are then the best there is. */
    public function testUnreadableKeptDatabaseLeavesTheBackupsConnectionsUnchecked(): void
    {
        $this->githubConnection(['checked_at' => now()]);
        $shop = $this->site();
        $this->onServer('shop');
        $this->onGithub($shop, ['deploy_key_public' => 'ssh-ed25519 AAAA old', 'deploy_key_fingerprint' => 'SHA256:old']);
        $this->keep();
        (new PDO('sqlite:'.$this->kept()))->prepare('UPDATE github_connections SET webhook_secret = ?')->execute([(new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('x')]);

        $this->afterRestore()->assertSuccessful();

        $connection = GithubConnection::sole();
        $this->assertSame([3003, null, 'hook-secret-value'], [$connection->installation_id, $connection->checked_at, $connection->webhook_secret]);
        $this->assertSame([
            __('zimam.panel_restore.change.not_compared'),
            __('zimam.panel_restore.change.github_unchecked', ['account' => 'acme']),
        ], array_slice($this->changes(), 0, 2));
        // Whether the server still has the old key isn't known.
        $repository = $shop->repository()->sole();
        $this->assertSame([true, null, null], [$repository->usesGithub(), $repository->deploy_key_public, $repository->deploy_key_fingerprint]);
    }

    public function testAnUndoLeavesGithubAsItsDatabaseHasIt(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->keep();
        $this->githubConnection(['checked_at' => '2026-12-22 10:00:00']);
        $key = ['deploy_key_public' => 'ssh-ed25519 AAAA zimam', 'deploy_key_fingerprint' => 'SHA256:abc'];
        // Renamed on GitHub: a deploy of another site told the panel, and the server has the old name for this one.
        $this->onGithub($shop, $key + ['access_lost_at' => '2026-12-22 09:00:00', 'repository' => 'acme/store']);

        $this->afterRestore(backup: null)->assertSuccessful();

        $this->assertSame('2026-12-22 10:00:00', GithubConnection::sole()->checked_at->toDateTimeString());
        $repository = $shop->repository()->sole();
        // Whether the server still has that key isn't known.
        $this->assertSame(['deploy_key_public' => null, 'deploy_key_fingerprint' => null, 'repository' => 'acme/store'], $repository->only([...array_keys($key), 'repository']));
        $this->assertNotNull($repository->access_lost_at);
        $this->assertStringNotContainsString('GitHub', implode("\n", $this->changes()));
    }

    /**
     * Its key is on the server until the first deploy that succeeds, so what
     * the panel had of it just before the restore counts, not the backup.
     *
     * @param  ?string  $key  the fingerprint just before the restore; null once the server deleted the key
     */
    #[TestWith(['SHA256:abc'])]
    #[TestWith([null])]
    public function testASiteMovedToGithubSinceTheBackupStaysThere(?string $key): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $row = $this->onGithub($shop, ['deploy_key_public' => $key === null ? null : 'ssh-ed25519 AAAA zimam', 'deploy_key_fingerprint' => $key, 'access_lost_at' => '2026-12-22 09:00:00']);
        $this->keep();
        $row->update([
            'source' => SiteRepository::SOURCE_DEPLOY_KEY, 'github_account_id' => null, 'github_repository_id' => null, 'access_lost_at' => null,
            'deploy_key_public' => 'ssh-ed25519 AAAA zimam', 'deploy_key_fingerprint' => 'SHA256:abc',
        ]);

        $this->afterRestore()->assertSuccessful();

        $after = $shop->repository()->sole();
        $this->assertSame(
            [SiteRepository::SOURCE_GITHUB_APP, 2002, self::REPOSITORY_ID, $key, $row->webhook_secret],
            [$after->source, $after->github_account_id, $after->github_repository_id, $after->deploy_key_fingerprint, $after->webhook_secret],
        );
        $this->assertSame('2026-12-22 09:00:00', $after->access_lost_at->toDateTimeString());
        $this->assertSame(__('zimam.panel_restore.change.site_updated', ['site' => 'shop']), $this->changes()[0]);
    }

    public function testASiteBackOnItsKeySinceTheBackupShowsTheCurrentKey(): void
    {
        $shop = $this->site();
        $this->onServer('shop', 'acme/shop');
        $current = $this->secrets($shop, [], 'acme/shop');
        $key = ['deploy_key_public' => 'ssh-ed25519 AAAA new', 'deploy_key_fingerprint' => 'SHA256:new'];
        $shop->repository()->update($key);
        $this->keep();
        $shop->repository()->update([
            'source' => SiteRepository::SOURCE_GITHUB_APP, 'github_account_id' => 2002, 'github_repository_id' => self::REPOSITORY_ID,
            'deploy_key_public' => 'ssh-ed25519 AAAA old', 'deploy_key_fingerprint' => 'SHA256:old', 'access_lost_at' => now(),
        ]);

        $this->afterRestore()->assertSuccessful();

        $repository = $shop->repository()->sole();
        $this->assertHooks($current, $shop);
        $this->assertSame($key + ['source' => SiteRepository::SOURCE_DEPLOY_KEY, 'github_account_id' => null, 'github_repository_id' => null, 'access_lost_at' => null],
            $repository->only([...array_keys($key), 'source', 'github_account_id', 'github_repository_id', 'access_lost_at']));
    }

    /**
     * The repository was renamed after the backup. A deploy of one site gave
     * both rows the new name, and the server only that site's.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTwoSitesOfARenamedRepositoryKeepTheirHooks(bool $inBackup): void
    {
        $rows = [];
        foreach (['blog', 'shop'] as $name) {
            $this->onServer($name);
            $rows[$name] = $this->onGithub($this->site($name));
        }
        $this->agent->connectRepository('shop', 'acme/store', 'main', ['account_id' => 2002, 'repository_id' => self::REPOSITORY_ID]);
        SiteRepository::query()->update(['repository' => 'acme/store']);
        $this->keep();
        if ($inBackup) {
            SiteRepository::query()->update(['repository' => 'acme/shop']);
        } else {
            SiteRepository::query()->delete();
        }

        $this->afterRestore()->assertSuccessful();

        foreach ($rows as $name => $row) {
            $after = Site::where('name', $name)->sole()->repository;
            $this->assertSame(['acme/store', $row->webhook_secret, $row->deploy_token_hash], [$after->repository, $after->webhook_secret, $after->deploy_token_hash]);
            $this->assertFalse($this->unread($name));
            $this->assertNotContains(__('zimam.panel_restore.change.github_site_changed', ['site' => $name]), $this->changes());
        }
    }

    /** GitHub doesn't mind the case of a name, and the owner may have typed it another way. */
    public function testTheCaseOfARepositorysNameMakesNoOtherRepository(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $current = $this->secrets($shop, [], 'Octo/Shop');
        $this->keep();
        $shop->repository()->delete();

        $this->afterRestore()->assertSuccessful();

        $this->assertHooks($current, $shop);
        $this->assertFalse($this->unread('shop'));
    }

    /** As after a later release's migration and a rollback. */
    public function testColumnsThatThisReleaseDoesNotKnowAreLeftOut(): void
    {
        $this->githubConnection();
        $shop = $this->site();
        $this->onServer('shop');
        $current = $this->secrets($shop, []);
        $this->keep();
        foreach (['github_connections', 'site_repositories'] as $table) {
            (new PDO('sqlite:'.$this->kept()))->exec("ALTER TABLE {$table} ADD COLUMN later TEXT DEFAULT 'x'");
        }
        $shop->repository()->delete();

        $this->afterRestore()->assertSuccessful();

        $this->assertSame('acme', GithubConnection::sole()->account_login);
        $this->assertHooks($current, $shop);
    }

    /** Someone else's repository under the old name is another one: the ids say so. */
    public function testAnotherRepositoryUnderTheSameNameGetsNewHooks(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $old = $this->onGithub($shop, ['github_repository_id' => 5005]);
        $this->keep();

        $this->afterRestore()->assertSuccessful();

        $repository = $shop->repository()->sole();
        $this->assertSame(self::REPOSITORY_ID, $repository->github_repository_id);
        $this->assertNotSame($old->deploy_token_hash, $repository->deploy_token_hash);
        $this->assertContains(__('zimam.panel_restore.change.github_site_changed', ['site' => 'shop']), $this->changes());
    }

    /** No database knows the site's repository: it is on GitHub all the same, and needs no key and no webhook. */
    public function testASiteOnGithubThatOnlyTheServerKnows(): void
    {
        $this->onServer('shop');
        $this->agent->connectRepository('shop', 'acme/shop', 'main', ['account_id' => 2002, 'repository_id' => self::REPOSITORY_ID]);

        $this->afterRestore()->assertSuccessful();

        $repository = Site::sole()->repository;
        $this->assertSame([true, true, 2002], [$repository->usesGithub(), $repository->isConnected(), $repository->github_account_id]);
        $this->assertContains(__('zimam.panel_restore.change.github_site_new', ['site' => 'shop']), $this->changes());
    }

    /** The server is on a deploy key and the row has no copy of it: the owner learns how the panel gets it back. */
    #[TestWith([null])]
    #[TestWith([self::BACKUP])]
    public function testADeployKeyThatThePanelDoesNotKnowIsSaid(?string $backup): void
    {
        $shop = $this->site();
        $this->onGithub($shop);
        $this->onServer('shop', 'acme/shop');
        // Kept, but of no use: an undo doesn't read it, and the restore can't.
        file_put_contents($this->kept(), 'not a database, but longer than the header of one, which SQLite reads first to tell what the file is.');

        $this->afterRestore($backup)->assertSuccessful();

        $this->assertFalse($shop->repository()->sole()->isConnected());
        $this->assertContains(__('zimam.panel_restore.change.deploy_key_unknown', ['site' => 'shop']), $this->changes());
    }

    /** The row was on GitHub and the server is on a deploy key: its copy stays, and may be an earlier key. */
    #[TestWith([null])]
    #[TestWith([self::BACKUP])]
    public function testADeployKeyThatMayBeOldIsSaid(?string $backup): void
    {
        $shop = $this->site();
        $this->onGithub($shop, ['deploy_key_public' => 'ssh-ed25519 AAAA old', 'deploy_key_fingerprint' => 'SHA256:old']);
        $this->onServer('shop', 'acme/shop');
        // Kept, but of no use: an undo doesn't read it, and the restore can't.
        file_put_contents($this->kept(), 'not a database, but longer than the header of one, which SQLite reads first to tell what the file is.');

        $this->afterRestore($backup)->assertSuccessful();

        $repository = $shop->repository()->sole();
        $this->assertSame([true, 'SHA256:old'], [$repository->isConnected(), $repository->deploy_key_fingerprint]);
        $this->assertContains(__('zimam.panel_restore.change.deploy_key_old', ['site' => 'shop']), $this->changes());
        $this->assertNotContains(__('zimam.panel_restore.change.deploy_key_unknown', ['site' => 'shop']), $this->changes());
    }

    /** An undo puts a whole database back, with its own secrets. */
    public function testUndoComparesWithNothing(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, ['alice' => 'new']);
        $this->keep();
        $old = $this->secrets($shop, ['alice' => 'old']);

        $this->afterRestore(backup: null)->assertSuccessful();

        $this->assertHooks($old, $shop);
        $this->assertUsers(['alice' => 'old'], $shop);
        $this->assertSame([__('zimam.panel_restore.change.php_added', ['version' => '8.5'])], $this->changes());
    }

    /** The command's output goes to the job's log, so an error writing the users never shows a hash. */
    public function testFailedWriteShowsNoPasswordHash(): void
    {
        $shop = $this->site();
        $this->onServer('shop');
        $this->secrets($shop, ['alice' => 'new']);
        $this->keep();
        $this->secrets($shop, ['alice' => 'old']);
        DB::statement("CREATE TRIGGER full BEFORE INSERT ON site_basic_auth_users BEGIN SELECT RAISE(ABORT, 'database or disk is full'); END");

        $this->afterRestore()->expectsOutputToContain('database or disk is full')->doesntExpectOutputToContain('$2y$')->assertFailed();
    }

    /** With no command from the server or the restored row, the row goes, as the change line says. */
    public function testUnreadableCommandWithoutRestoredOneDropsTheRow(): void
    {
        $site = $this->site('shop', Site::PHP);
        $site->workers()->create(['worker_id' => 'lost', 'kind' => SiteWorker::LARAVEL_QUEUE, 'processes' => 1, 'memory_mb' => 512, 'status' => SiteWorker::APPLYING]);
        $site->cronJobs()->create(['job_id' => 'paused', 'schedule' => '@daily', 'command' => '', 'enabled' => false, 'status' => SiteCronJob::APPLYING]);
        $this->agent->workers('shop', [['id' => 'lost', 'kind' => 'custom', 'processes' => 1, 'command' => '']])
            ->siteOnServer('shop', ['domain' => 'shop.example.com', 'cron' => [
                'scheduler' => false, 'jobs' => [['id' => 'paused', 'schedule' => '@daily', 'command' => '', 'enabled' => false]],
            ]]);

        $this->afterRestore()->assertSuccessful();

        $this->assertSame([0, 0], [$site->workers()->count(), $site->cronJobs()->count()]);
        $this->assertSame([
            __('zimam.panel_restore.change.site_updated', ['site' => 'shop']),
            __('zimam.panel_restore.change.worker_unread', ['site' => 'shop', 'worker' => 'lost']),
            __('zimam.panel_restore.change.cron_unread', ['site' => 'shop', 'job' => 'paused']),
        ], array_slice($this->changes(), 0, 3));
    }

    public function testDeletingSiteTakesServerState(): void
    {
        $this->site('shop')->update(['status' => Site::DELETING]);
        $this->site('gone')->update(['status' => Site::DELETING]);
        $this->agent->siteOnServer('shop', ['domain' => 'shop.example.com', 'type' => 'laravel']);

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(['shop' => Site::ACTIVE], Site::pluck('status', 'name')->all());
        $this->assertNothingSubmitted();
    }

    public function testRunsExistingSyncsInOrder(): void
    {
        $this->agent->installMysql()->installValkey();
        $this->plan($this->destination());
        // A run made after the backup: the panel that ran then told the owner already.
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => now()->utc()->subHour()->format('Ymd\\THis\\Z')]);

        $this->afterRestore()->assertSuccessful();

        $read = array_column(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'call'), 'command');
        $this->assertSame(['site.list', 'system.status', 'system.status', 'db.list', 'system.status', 'backup.plans', 'backup.runs', 'backup.runs', 'backup.list'], $read);
        // The panel had no PHP rows, MySQL or Valkey: the server has them.
        $this->assertSame([
            __('zimam.panel_restore.change.php_added', ['version' => '8.5']),
            __('zimam.panel_restore.change.service_added', ['service' => 'MySQL']),
            __('zimam.panel_restore.change.service_added', ['service' => 'Valkey']),
            __('zimam.panel_restore.change.backup_runs', ['count' => 1]),
        ], $this->changes());
        $this->assertNotNull(BackupRun::sole()->notified_at);
        $this->assertSame(0, NotificationState::count());
    }

    /**
     * Destinations and plans follow the server (D10): one made after the
     * backup is added, one deleted since is removed, and a plan's settings,
     * sites and databases are the server's. No job goes to the agent.
     */
    public function testBackupDestinationsAndPlansFollowTheServer(): void
    {
        $this->agent->installMysql()->database('shop', 's_shop_main')->siteOnServer('shop', ['domain' => 'shop.example.com']);
        $kept = $this->destination('offsite');
        $this->plan($kept, 'nightly');
        // Deleted on the server after the backup: only the restored rows have them.
        $gone = BackupDestination::create(['key' => 'old', 'type' => BackupDestination::S3, 'settings' => self::S3, 'status' => BackupDestination::ACTIVE]);
        BackupPlan::create(['key' => 'weekly', 'backup_destination_id' => $gone->id, 'schedule' => 'hourly', 'retention' => ['keep_last' => 1], 'status' => BackupPlan::ACTIVE]);
        // Made on the server after the backup, and an edit of nightly.
        $this->agent->backupDestination('box', BackupDestination::SFTP)
            ->backupPlan('hourly', ['destination' => 'box', 'sites' => ['shop'], 'databases' => ['s_shop_main'], 'panel' => true, 'schedule' => 'hourly', 'retention' => ['keep_last' => 24, 'keep_daily' => 7]])
            ->backupPlan('nightly', ['destination' => 'offsite', 'sites' => ['shop'], 'schedule' => 'daily 03:00', 'retention' => ['keep_last' => 7]]);

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(['box', 'offsite'], BackupDestination::orderBy('key')->pluck('key')->all());
        $box = BackupDestination::where('key', 'box')->sole();
        $this->assertSame([BackupDestination::SFTP, ['host' => 'backup.example.com', 'port' => 22, 'user' => 'zimam'], BackupDestination::ACTIVE], [$box->type, $box->settings, $box->status]);
        $this->assertStringStartsWith('ssh-ed25519 ', $box->public_key);
        $this->assertSame(['hourly', 'nightly'], BackupPlan::orderBy('key')->pluck('key')->all());
        $hourly = BackupPlan::where('key', 'hourly')->sole();
        $this->assertSame(['box', 'hourly', ['keep_last' => 24, 'keep_daily' => 7, 'keep_weekly' => 0, 'keep_monthly' => 0], true, BackupPlan::ACTIVE, ['shop'], ['s_shop_main']], [
            $hourly->destination->key, $hourly->schedule, $hourly->retention, $hourly->include_panel, $hourly->status,
            $hourly->sites()->pluck('name')->all(), $hourly->databases()->pluck('name')->all(),
        ]);
        $nightly = BackupPlan::where('key', 'nightly')->sole();
        $this->assertSame(['daily 03:00', ['shop']], [$nightly->schedule, $nightly->sites()->pluck('name')->all()]);
        $this->assertSame([
            __('zimam.panel_restore.change.backup_plan_removed', ['plan' => 'weekly']),
            __('zimam.panel_restore.change.backup_destination_added', ['destination' => 'box']),
            __('zimam.panel_restore.change.backup_plan_updated', ['plan' => 'nightly']),
            __('zimam.panel_restore.change.backup_plan_added', ['plan' => 'hourly']),
            __('zimam.panel_restore.change.backup_destination_removed', ['destination' => 'old']),
        ], array_values(array_filter($this->changes(), fn (string $c): bool => str_contains($c, 'Backup '))));
        $this->assertNothingSubmitted();
    }

    /** A backup list the agent can't give leaves the rows as restored; the restore still goes on. */
    public function testUnreadableBackupPlansAreLeftAsRestored(): void
    {
        $this->plan($this->destination());
        $this->agent->respond('backup.plans', new AgentException('reading plans.json: permission denied'));

        $this->afterRestore()->assertSuccessful();

        $this->assertSame([1, 1], [BackupDestination::count(), BackupPlan::count()]);
    }

    /** The agent shows the first line only, so a sync's note must not come before what failed the restore. */
    public function testWhatFailedIsSaidBeforeWhatWasLeftAsRestored(): void
    {
        $this->plan($this->destination());
        $this->agent->respond('backup.plans', new AgentException('reading plans.json: permission denied'));
        $access = Mockery::mock(AiAccess::class, [app(PanelSettings::class)])->makePartial();
        $access->shouldReceive('cutOffAll')->andThrow(new RuntimeException('disk full'));
        $this->app->instance(AiAccess::class, $access);

        $this->withoutMockingConsoleOutput();
        $this->assertSame(1, $this->artisan('zimam:after-restore', ['job' => self::JOB, '--kept' => self::KEPT, '--backup' => self::BACKUP]));
        $said = Artisan::output();

        $this->assertStringStartsWith('AI tools could not be disconnected: disk full', $said);
        $this->assertStringContainsString('Left as restored: backup destinations and plans', $said);
    }

    public function testNoChangesStillRecordsRestore(): void
    {
        app(SyncPhpVersions::class)->run();

        $this->afterRestore()->assertSuccessful();

        $restore = app(PanelSettings::class)->panelRestore();
        $this->assertSame([self::JOB, self::BACKUP, false, [], self::KEPT], [$restore['job'], $restore['backup'], $restore['undo'], $restore['changes'], $restore['kept']]);
        $this->assertNotNull($restore['date']);
        $job = AgentJob::where('agent_job_id', self::JOB)->sole();
        $this->assertSame(['panel.restore', 'panel', AgentJob::SUCCEEDED, ['backup' => self::BACKUP], ['backup' => self::BACKUP, 'kept' => self::KEPT]], [$job->command, $job->subject, $job->status, $job->params, $job->result]);
        $this->assertNotNull($job->finished_at);
    }

    /** The row of the restore being undone is still running in the file the undo puts back. */
    public function testUndoFinishesTheEarlierRestoresRow(): void
    {
        AgentJob::forceCreate(['agent_job_id' => '01JBX7Q3A1B2C3D4E5F6G7H8JA', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::FAILED, 'error_message' => __('zimam.panel_restore.lost_job'), 'error_code' => AgentJob::LOST, 'params' => []]);

        $this->afterRestore(backup: null)->assertSuccessful();

        $this->assertSame(AgentJob::SUCCEEDED, AgentJob::where('agent_job_id', '01JBX7Q3A1B2C3D4E5F6G7H8JA')->value('status'));
        $this->assertNull(AgentJob::where('agent_job_id', '01JBX7Q3A1B2C3D4E5F6G7H8JA')->value('error_code'));
    }

    /** Only the newest restore row is the one being undone; an older lost one stays failed. */
    public function testUndoLeavesAnOlderLostRestoreRowFailed(): void
    {
        $lost = ['command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::FAILED, 'error_message' => __('zimam.panel_restore.lost_job'), 'params' => []];
        AgentJob::forceCreate(['agent_job_id' => '01JBX7Q3A1B2C3D4E5F6G7H8JB'] + $lost);
        AgentJob::forceCreate(['agent_job_id' => '01JBX7Q3A1B2C3D4E5F6G7H8JA'] + $lost);

        $this->afterRestore(backup: null)->assertSuccessful();

        $this->assertSame([AgentJob::FAILED, AgentJob::SUCCEEDED], AgentJob::where('command', 'panel.restore')->where('agent_job_id', '!=', self::JOB)->orderBy('id')->pluck('status')->all());
    }

    /** A normal restore keeps the lost row as failed: only an undo knows the row is the restore it undoes. */
    public function testRestoreLeavesALostPanelRestoreRowFailed(): void
    {
        AgentJob::forceCreate(['agent_job_id' => '01JBX7Q3A1B2C3D4E5F6G7H8JA', 'command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::FAILED, 'error_message' => __('zimam.panel_restore.lost_job'), 'params' => []]);

        $this->afterRestore()->assertSuccessful();

        $this->assertSame(AgentJob::FAILED, AgentJob::where('agent_job_id', '01JBX7Q3A1B2C3D4E5F6G7H8JA')->value('status'));
    }

    public function testUndoRecordsNoBackup(): void
    {
        $this->afterRestore(backup: null)->assertSuccessful();

        $restore = app(PanelSettings::class)->panelRestore();
        $this->assertSame([null, true, self::KEPT], [$restore['backup'], $restore['undo'], $restore['kept']]);
        $this->assertSame(['undo' => true], AgentJob::where('agent_job_id', self::JOB)->value('params'));
    }

    /** A site list the agent can't give fails the command, so the agent puts the database from before back. */
    public function testUnreadableSiteListFailsAndChangesNothing(): void
    {
        $this->site();
        $this->agent->respond('site.list', new AgentException('reading site shop: permission denied'));

        $this->afterRestore()->assertFailed();

        $this->assertSame(1, Site::count());
        $this->assertNull(app(PanelSettings::class)->panelRestore());
        $this->assertSame(0, AgentJob::where('agent_job_id', self::JOB)->count());
    }

    /** The by-hand steps of the recovery guide: no agent job, the panel is down (D3). */
    private function byHand(): PendingCommand
    {
        return $this->artisan('zimam:after-restore', ['--by-hand' => true, '--kept' => self::KEPT]);
    }

    public function testByHandCutsAiToolsOffAndDoesNothingElse(): void
    {
        $shop = $this->site();
        $this->secrets($shop, []);
        $userId = User::factory()->create()->id;
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
        $tool = AiConnection::create([
            'oauth_client_id' => $client->getKey(), 'user_id' => $userId, 'name' => 'Claude',
            'return_host' => 'claude.ai', 'permissions' => [], 'approved_at' => now(),
        ]);
        Passport::token()->forceFill(['id' => 'token', 'user_id' => $userId, 'client_id' => $client->getKey(), 'revoked' => false, 'expires_at' => now()->addHour()])->save();
        $request = $tool->requests()->create(['tool' => 'delete_site', 'arguments' => [], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()]);
        $shop->update(['ai_setup_connection_id' => $tool->id]);
        $this->githubConnection(['checked_at' => now()]);
        app(PanelSettings::class)->setAiPrivateRepositories(true);

        $this->byHand()->assertSuccessful();

        $this->assertNotNull($tool->fresh()->disconnected_at);
        $this->assertSame(0, Passport::token()->newQuery()->where('revoked', false)->count());
        $this->assertSame(AiRequest::ENDED, $request->fresh()->status);
        $this->assertFalse(app(PanelSettings::class)->aiPrivateRepositories());
        $this->assertNull($shop->fresh()->ai_setup_connection_id);
        // In setup in the chosen database, though the kept one doesn't say so (D7).
        $this->assertTrue($this->unread('shop'));
        $this->assertSame(0, AgentJob::count());
        $this->assertNull(app(PanelSettings::class)->panelRestore());
        $this->assertSame([], $this->agent->calls());
        // The recovery guide says that the connected GitHub accounts stay.
        $this->assertNotNull(GithubConnection::sole()->checked_at);
    }

    public function testByHandCarriesTheKeptDatabasesNotesOver(): void
    {
        $shop = $this->site();
        $this->secrets($shop, []);
        $shop->repository()->update(['ai_changed_at' => now()]);
        $blog = $this->site(name: 'blog');
        $this->secrets($blog, [], 'octo/other');
        $docs = $this->site(name: 'docs');
        $this->secrets($docs, []);
        $this->keep();
        // The chosen database: no mark, and another repository for blog.
        $shop->repository()->update(['ai_changed_at' => null]);
        $this->secrets($blog, []);

        $this->byHand()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
        $this->assertTrue($this->unread('blog'));
        $this->assertFalse($this->unread('docs'));
    }

    /** An empty file opens as a database with nothing in it, not as one from before AI access. */
    #[TestWith([''])]
    #[TestWith(['not a database, but longer than the header of one, which SQLite reads first to tell what the file is.'])]
    public function testByHandWithAnUnreadableKeptDatabaseMarksEveryRepository(string $contents): void
    {
        $this->secrets($this->site(), []);
        file_put_contents($this->kept(), $contents);

        $this->byHand()->assertSuccessful();

        $this->assertTrue($this->unread('shop'));
    }

    public function testByHandThatCannotCutOffFailsAndStillSetsTheNotes(): void
    {
        $shop = $this->site();
        $this->secrets($shop, []);
        $shop->update(['ai_setup_connection_id' => 7]);
        $access = Mockery::mock(AiAccess::class, [app(PanelSettings::class)])->makePartial();
        $access->shouldReceive('cutOffAll')->andThrow(new RuntimeException('disk full'));
        $this->app->instance(AiAccess::class, $access);

        $this->byHand()->expectsOutputToContain('disk full')->assertFailed();

        $this->assertTrue($this->unread('shop'));
    }

    public function testTheAgentsCallStillNeedsAJob(): void
    {
        $this->artisan('zimam:after-restore', ['--kept' => self::KEPT])->assertFailed();
        $this->artisan('zimam:after-restore', ['--by-hand' => true, '--kept' => '../database.sqlite'])->assertFailed();
        $this->assertSame([], $this->agent->calls());
    }

    public function testInvalidArgumentsFail(): void
    {
        $this->artisan('zimam:after-restore', ['job' => 'nope', '--kept' => self::KEPT])->assertFailed();
        $this->artisan('zimam:after-restore', ['job' => self::JOB, '--kept' => '../database.sqlite'])->assertFailed();
        $this->artisan('zimam:after-restore', ['job' => self::JOB, '--kept' => self::KEPT, '--backup' => 'x'])->assertFailed();
        $this->assertSame([], $this->agent->calls());
    }
}
