<?php

namespace App\Mcp\Tools;

use App\Actions\ConnectRepository as Connect;
use App\Agent\AgentClient;
use App\Agent\Commands\SiteList;
use App\Github\Feature;
use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\Repositories;
use App\Github\RepositoryAccess;
use App\Mcp\AiAccess;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\TargetsSite;
use App\Models\AgentJob;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The Deployments tab's repository forms, without a new key. The webhook secret
 * and the deploy URL stay in the panel. A new site gets its repository through
 * the GitHub connection when that may read it, else with a deploy key. A
 * connected site keeps the way it has: moving it is the owner's choice.
 */
final class ConnectRepository extends ApprovalTool
{
    use TargetsSite;

    /** @var array<string, array{repository: string|null, branch: string|null, github: array{account_id: int, repository_id: int}|null}> each site's repository on the server, read once with the check */
    private array $now = [];

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->siteSchema($schema),
            'repository' => $schema->string()->required()->description(__('zimam.ai.tools.connect_repository.repository')),
            'branch' => $schema->string()->default('main')->description(__('zimam.ai.tools.connect_repository.branch')),
        ];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'repository' => ['required', 'string'], 'branch' => ['string']];
    }

    /**
     * "github" is what the name stood for: GitHub's ids, or null for a deploy
     * key. It is stored with the request, so the owner can't approve another
     * repository that has the name by then. It is no input, and in no answer.
     */
    public function check(array $input): array
    {
        $arguments = ['site' => $input['site'], 'repository' => $input['repository'], 'branch' => $input['branch'] ?? 'main'];
        if (! SiteRepository::isValidRepository($arguments['repository'])) {
            throw ValidationException::withMessages(['repository' => __('zimam.deployments.validation.repository')]);
        }
        if (! SiteRepository::isValidBranch($arguments['branch'])) {
            throw ValidationException::withMessages(['branch' => __('zimam.deployments.validation.branch')]);
        }
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->now[$site->name] = $this->onServer($site->name);

        $source = $this->source($site);
        $connection = $this->connectionFor($site, $source, $arguments['repository']);
        $found = $connection === null ? null : $this->find($connection, $arguments['repository']);
        if ($found === null && $source === SiteRepository::SOURCE_GITHUB_APP) {
            throw ValidationException::withMessages(['repository' => __('zimam.ai.tools.connect_repository.out_of_reach', ['account' => $connection->account_login])]);
        }
        $github = $found === null ? null : ['account_id' => $connection->account_id, 'repository_id' => $found['id'], 'private' => $found['private']];
        if (array_key_exists('github', $input) && self::ids($input['github']) !== self::ids($github)) {
            throw ValidationException::withMessages(['repository' => __('zimam.ai.tools.connect_repository.another')]);
        }

        // GitHub takes a name in any case, and its own is the one to show and store.
        $arguments['repository'] = $found['name'] ?? $arguments['repository'];

        return $arguments + ['github' => $github];
    }

    public function changes(array $arguments): array
    {
        $now = $this->now[$arguments['site']] ??= $this->onServer($arguments['site']);
        $changes = [
            $this->siteChange($arguments['site']),
            new Change($this->text('changes.repository'), $now['repository'], $arguments['repository']),
            new Change($this->text('changes.branch'), $now['branch'], $arguments['branch']),
        ];
        if (isset($arguments['github'])) {
            $changes[] = new Change($this->text('changes.account'), $now['github'] === null ? null : self::owner($now['repository']), self::owner($arguments['repository']));
            $changes[] = Change::fact($this->text('changes.visibility'), $this->text($arguments['github']['private'] ? 'changes.private' : 'changes.public'));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        if (isset($arguments['github'])) {
            return [$this->text('notes.code'), $this->text('notes.github'), ...$arguments['github']['private'] ? [$this->text('notes.private')] : []];
        }
        // Without a repository there is no key yet, and no old one to take it from.
        $now = $this->now[$arguments['site']] ??= $this->onServer($arguments['site']);

        return [$this->text('notes.code'), $this->text($now['repository'] === null ? 'notes.first_key' : 'notes.key')];
    }

    /** With the GitHub connection nobody has to add a key, so nothing else would stop the code of a private repository from going live. */
    protected function alwaysAsks(array $arguments): bool
    {
        return ($arguments['github']['private'] ?? false) && ! app(AiAccess::class)->connectsPrivateUnasked();
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);
        $github = $arguments['github'] ?? null;
        if ($github === null) {
            return app(Connect::class)->run($site, $arguments['repository'], $arguments['branch'], unasked: $this->unasked())['job'];
        }
        // Once more, right before it runs: public when it was checked, it may be private by now.
        if ($this->unasked() && ! app(AiAccess::class)->connectsPrivateUnasked()) {
            $connection = GithubConnection::firstWhere('account_id', $github['account_id']);
            $found = $connection === null ? null : $this->find($connection, $arguments['repository']);
            if ($found === null || $found['private'] || $found['id'] !== $github['repository_id']) {
                throw ValidationException::withMessages(['repository' => __('zimam.ai.tools.connect_repository.changed')]);
            }
        }

        return app(Connect::class)->fromGithub($site, $github['account_id'], $github['repository_id'], $arguments['repository'], $arguments['branch'], unasked: $this->unasked())['job'];
    }

    protected function answer(array $arguments, ?AgentJob $job): array
    {
        return parent::answer($arguments, $job) + (isset($arguments['github']) ? [
            'source' => SiteRepository::SOURCE_GITHUB_APP,
            'github_account' => self::owner($arguments['repository']),
            'next' => __('zimam.ai.tools.connect_repository.next_github'),
        ] : [
            'source' => SiteRepository::SOURCE_DEPLOY_KEY,
            'key_page' => "https://github.com/{$arguments['repository']}/settings/keys/new",
            'next' => __('zimam.ai.tools.connect_repository.next'),
        ]);
    }

    /**
     * How a connected site gets its repository, or null for one that isn't
     * connected. The server's word counts: it can have a repository that the
     * panel never heard of. Where the two disagree, any change would move the
     * site, and that is the owner's choice.
     */
    private function source(Site $site): ?string
    {
        $now = $this->now[$site->name];
        $row = $site->repository?->isConnected() ? $site->repository->source : null;
        if ($now['repository'] === null) {
            return $row;
        }
        $source = $now['github'] === null ? SiteRepository::SOURCE_DEPLOY_KEY : SiteRepository::SOURCE_GITHUB_APP;

        return $row === null || $row === $source ? $source : $this->refuse('site', 'tools.connect_repository.other_source');
    }

    /**
     * The GitHub connection to look for the repository in, or null for a
     * deploy key: a connected site keeps its own, and for a new one the name
     * decides.
     */
    private function connectionFor(Site $site, ?string $source, string $repository): ?GithubConnection
    {
        if ($source === SiteRepository::SOURCE_GITHUB_APP) {
            if (! Feature::available()) {
                throw ValidationException::withMessages(['site' => __('zimam.deployments.repository.uses_github')]);
            }
            $connected = $site->repository?->isConnected() ? $site->repository : null;

            return GithubConnection::firstWhere('account_id', $this->now[$site->name]['github']['account_id'] ?? $connected?->github_account_id)
                ?? throw ValidationException::withMessages(['site' => $connected === null
                    ? __('zimam.ai.tools.connect_repository.other_source')
                    : RepositoryAccess::problem($connected, null)]);
        }
        if ($source !== null || ! Feature::available()) {
            return null;
        }
        $connection = GithubConnection::whereRaw('lower(account_login) = ?', [strtolower(self::owner($repository))])->first()
            // An account renamed on GitHub has its old name here, and the new one in the names of its repositories.
            ?? GithubConnection::all()->first(fn (GithubConnection $connection): bool => collect(app(Repositories::class)->cached($connection))
                ->contains(fn (array $known): bool => strcasecmp($known['name'], $repository) === 0));

        // One that was never finished isn't connected. One that was lost is asked for, and GitHub's refusal is told.
        return $connection?->awaitsInstallation() ? null : $connection;
    }

    /**
     * What the connection may read under this name, or null. The name's owner
     * isn't compared: a GitHub account can be renamed. What GitHub doesn't
     * answer, or refuses the connection itself, is an error: quietly taking a
     * key instead would leave the owner wondering.
     *
     * @return array{id: int, name: string, private: bool, default_branch: string, usable: bool}|null
     */
    private function find(GithubConnection $connection, string $repository): ?array
    {
        try {
            $found = app(Repositories::class)->find($connection, $repository);

            return $found !== null && app(RepositoryAccess::class)->allows($connection, $found['id']) ? $found : null;
        } catch (GithubError $e) {
            throw ValidationException::withMessages(['repository' => match (true) {
                $e->mayRetry() => RepositoryAccess::notNow($e),
                $e->kind === GithubErrorKind::Unexpected => __('zimam.ai.tools.connect_repository.unexpected', ['repository' => $repository]),
                default => RepositoryAccess::refusal($e, $connection->account_login, $repository),
            }]);
        }
    }

    /** @return array{int, int}|null */
    private static function ids(?array $github): ?array
    {
        return $github === null ? null : [$github['account_id'], $github['repository_id']];
    }

    /** The GitHub account a repository belongs to. */
    private static function owner(string $repository): string
    {
        return explode('/', $repository)[0];
    }

    /** @return array{repository: string|null, branch: string|null, github: array{account_id: int, repository_id: int}|null} */
    private function onServer(string $name): array
    {
        $sites = array_column(app(AgentClient::class)->call(new SiteList)->data['sites'] ?? [], null, 'name');

        return ['repository' => $sites[$name]['repository'] ?? null, 'branch' => $sites[$name]['branch'] ?? null, 'github' => $sites[$name]['github'] ?? null];
    }
}
