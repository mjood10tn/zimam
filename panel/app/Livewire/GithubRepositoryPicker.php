<?php

namespace App\Livewire;

use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\Repositories;
use App\Github\RepositoryAccess;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Chooses a repository of a connected GitHub account and its branch, on a
 * site's Deployments tab, which asks for the password and connects it. A
 * component of its own, so the tab's poll never draws it again.
 *
 * GitHub may take most of the time a request has, so one request asks one
 * thing: each account's list, then the branches of what was chosen. The view
 * starts them once it is on screen; the search only reads what is kept.
 */
class GithubRepositoryPicker extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    /** The choices shown at once; the search finds the others. */
    private const SHOWN = 50;

    private const BRANCHES_SECONDS = 300;

    #[Locked]
    public Site $site;

    /** Whether Connect is the page's one primary button. */
    #[Locked]
    public bool $primary = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<int, string> connection id => why its repositories can't be listed */
    #[Locked]
    public array $problems = [];

    /** @var list<int> the connections whose kept list Refresh asked to replace */
    #[Locked]
    public array $reload = [];

    /**
     * The chosen repository, as the list had it. Kept here because the list
     * itself is only kept for minutes.
     *
     * @var ?array{key: string, account_id: int, connection_id: int, id: int, name: string}
     */
    #[Locked]
    public ?array $chosen = null;

    /** Why the branches can't be listed. */
    #[Locked]
    public ?string $branchProblem = null;

    /**
     * How often Refresh was pressed. It is in the keys of the elements that ask
     * GitHub, so Refresh also asks again after a request that got no answer.
     */
    #[Locked]
    public int $round = 0;

    /** @var ?list<array{GithubConnection, ?list<array<string, mixed>>}> */
    private ?array $lists = null;

    public function mount(): void
    {
        $repository = $this->site->repository;
        $connection = $repository?->usesGithub() && $repository->isConnected()
            ? GithubConnection::firstWhere('account_id', $repository->github_account_id)
            : null;
        if ($connection !== null) {
            $this->chosen = self::choice($connection, $repository->github_repository_id, $repository->repository);
            $this->forgetBranches();
        }
        $this->form->fill(['repository' => $this->chosen['key'] ?? null, 'branch' => $connection === null ? null : $repository->branch]);
        $this->preselect();
    }

    /** A site that deploys with a key starts from the repository and branch it has, once a list with it is there. */
    private function preselect(): void
    {
        $repository = $this->site->repository;
        // The field can hold a choice before $chosen does: one whose list ran out waits for it.
        if (filled($this->data['repository'] ?? null) || ! $repository?->usesDeployKey()) {
            return;
        }
        foreach ($this->lists() as [$connection, $list]) {
            foreach ($list ?? [] as $listed) {
                // The owner typed the site's name, and GitHub takes one in any case.
                if ($listed['usable'] && strcasecmp($listed['name'], $repository->repository) === 0) {
                    $this->choose(self::key($connection, $listed['id']));
                    $this->data['branch'] = $repository->branch;

                    return;
                }
            }
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('repository')
                    ->label(__('zimam.deployments.github.repository'))
                    ->helperText(__('zimam.deployments.github.repository_help'))
                    ->placeholder(__('zimam.deployments.github.repository_placeholder'))
                    ->searchable()
                    ->options(fn (): array => $this->repositoryOptions(''))
                    ->getSearchResultsUsing(fn (string $search): array => $this->repositoryOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $value === ($this->chosen['key'] ?? null) ? $this->chosen['name'] : null)
                    ->disableOptionWhen(fn (mixed $value): bool => ! ($this->find($value)['usable'] ?? $value === ($this->chosen['key'] ?? null)))
                    ->noSearchResultsMessage(__('zimam.deployments.github.none_match', ['max' => number_format(Repositories::MAX_REPOSITORIES)]))
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (mixed $state) => $this->choose($state)),
                Select::make('branch')
                    ->label(__('zimam.deployments.fields.branch'))
                    ->helperText(__('zimam.deployments.github.branch_help'))
                    ->searchable()
                    ->options(fn (): array => $this->branchOptions(''))
                    ->getSearchResultsUsing(fn (string $search): array => $this->branchOptions($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::branch($value))
                    ->disableOptionWhen(fn (mixed $value): bool => self::branch($value) === null)
                    ->noSearchResultsMessage(__('zimam.deployments.validation.branch'))
                    ->visible(fn (): bool => $this->chosen !== null && $this->branches() !== [])
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (self::branch($value) === null) {
                            $fail(__('zimam.deployments.validation.branch'));
                        }
                    }),
            ]);
    }

    /** One account's repositories. The view asks for the next account in a request of its own. */
    public function load(int $id): void
    {
        $connection = GithubConnection::find($id);
        if ($connection === null) {
            return;
        }
        try {
            app(Repositories::class)->list($connection, refresh: in_array($id, $this->reload, true));
        } catch (GithubError $e) {
            $this->problems[$id] = self::problem($e, $connection->account_login);
        }
        $this->reload = array_values(array_diff($this->reload, [$id]));
        $this->lists = null;
        if ($this->chosen === null && filled($this->data['repository'] ?? null)) {
            $this->choose($this->data['repository']);
        }
        $this->preselect();
    }

    /** Marks every list to be asked for again, and the branches: the view does the asking. */
    public function refresh(): void
    {
        $this->round++;
        $this->problems = [];
        $this->reload = GithubConnection::whereNotNull('installation_id')->pluck('id')->all();
        $this->forgetBranches();
    }

    /**
     * The chosen repository's branches, and whether Zimam can use each name;
     * null until they are loaded. Kept outside the component: a dropdown opened
     * while they load brings back the component as it was before.
     *
     * @return array<array-key, bool>|null
     */
    private function branches(): ?array
    {
        return $this->chosen === null ? null : Cache::get($this->branchesKey());
    }

    /** Only for a chosen repository. */
    private function branchesKey(): string
    {
        return "github.branches.{$this->chosen['key']}";
    }

    private function forgetBranches(): void
    {
        $this->branchProblem = null;
        if ($this->chosen !== null) {
            Cache::forget($this->branchesKey());
        }
    }

    public function loadBranches(): void
    {
        $connection = $this->chosen === null ? null : GithubConnection::find($this->chosen['connection_id']);
        if ($connection === null) {
            return;
        }
        $this->branchProblem = null;
        try {
            $branches = array_column(app(Repositories::class)->branches($connection, $this->chosen['id']), 'usable', 'name');
            Cache::put($this->branchesKey(), $branches, self::BRANCHES_SECONDS);
        } catch (GithubError $e) {
            $this->branchProblem = $e->kind === GithubErrorKind::Invalid
                ? RepositoryAccess::refusal($e, $connection->account_login, $this->chosen['name'])
                : self::problem($e, $connection->account_login);
        }
    }

    /** Hands the choice to the tab, which asks for the password. */
    public function submit(): void
    {
        $state = $this->form->getState();
        if (! $this->ready()) {
            return;
        }
        $this->dispatch('github-repository-chosen', accountId: $this->chosen['account_id'], repositoryId: $this->chosen['id'], name: $this->chosen['name'], branch: self::branch($state['branch']));
    }

    /** Whether the branches are known, or known not to be: an empty repository has nothing to deploy. */
    private function ready(): bool
    {
        return $this->chosen !== null && ($this->branchProblem !== null || ! in_array($this->branches(), [null, []], true));
    }

    private function choose(mixed $key): void
    {
        $repository = $this->find($key);
        if ($repository === null && $this->next() !== null) {
            // The kept list ran out while it was on screen. The view asks for it again, and load() comes back with this choice.
            $this->chosen = null;
            $this->forgetBranches();

            return;
        }
        $this->chosen = ($repository['usable'] ?? false) ? self::choice($repository['connection'], $repository['id'], $repository['name']) : null;
        $this->forgetBranches();
        $this->data['repository'] = $this->chosen['key'] ?? null;
        $default = $repository['default_branch'] ?? '';
        $this->data['branch'] = $this->chosen !== null && SiteRepository::isValidBranch($default) ? $default : null;
    }

    /** @return array{key: string, account_id: int, connection_id: int, id: int, name: string} */
    private static function choice(GithubConnection $connection, int $id, string $name): array
    {
        return ['key' => self::key($connection, $id), 'account_id' => $connection->account_id, 'connection_id' => $connection->id, 'id' => $id, 'name' => $name];
    }

    private static function key(GithubConnection $connection, int $repositoryId): string
    {
        return "{$connection->id}:{$repositoryId}";
    }

    /**
     * What the kept lists have under $key, which comes from the browser.
     *
     * @return ?array<string, mixed>
     */
    private function find(mixed $key): ?array
    {
        if (! is_string($key) || preg_match('/^(\d+):(\d+)\z/', $key, $ids) !== 1) {
            return null;
        }
        foreach ($this->lists() as [$connection, $list]) {
            foreach ($connection->id === (int) $ids[1] ? $list ?? [] : [] as $repository) {
                if ($repository['id'] === (int) $ids[2]) {
                    return $repository + ['connection' => $connection];
                }
            }
        }

        return null;
    }

    /** @return array<string, string>|array<string, array<string, string>> by account, once there are several */
    private function repositoryOptions(string $search): array
    {
        $groups = [];
        $left = self::SHOWN;
        foreach ($this->lists() as [$connection, $list]) {
            foreach ($list ?? [] as $repository) {
                if ($left === 0) {
                    break 2;
                }
                if ($search === '' || mb_stripos($repository['name'], $search) !== false) {
                    $groups[$connection->account_login][self::key($connection, $repository['id'])] = match (true) {
                        ! $repository['usable'] => __('zimam.deployments.github.unusable', ['name' => $repository['name']]),
                        $repository['private'] => __('zimam.deployments.github.private', ['name' => $repository['name']]),
                        default => $repository['name'],
                    };
                    $left--;
                }
            }
        }

        return count($this->lists()) > 1 ? $groups : (reset($groups) ?: []);
    }

    /** The branch's name when Zimam can use it, else null. PHP makes a name of digits an int as an option's key. */
    private static function branch(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && SiteRepository::isValidBranch((string) $value) ? (string) $value : null;
    }

    /** @return array<string, string> the branches that match, and a name that was typed */
    private function branchOptions(string $search): array
    {
        $options = [];
        $branches = $this->branches() ?? [];
        foreach ($branches as $name => $usable) {
            // PHP makes a name of digits an int.
            $name = (string) $name;
            if ($search === '' || mb_stripos($name, $search) !== false) {
                $options[$name] = $usable ? $name : __('zimam.deployments.github.unusable', ['name' => $name]);
            }
            if (count($options) === self::SHOWN) {
                break;
            }
        }
        if ($search !== '' && ! isset($branches[$search]) && SiteRepository::isValidBranch($search)) {
            $options[$search] = __('zimam.deployments.github.typed', ['name' => $search]);
        }

        return $options;
    }

    /** The next account whose list GitHub is asked for, or null once they all have an answer. */
    private function next(): ?GithubConnection
    {
        foreach ($this->lists() as [$connection, $list]) {
            if ($connection->isInstalled() && ! isset($this->problems[$connection->id])
                && ($list === null || in_array($connection->id, $this->reload, true))) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Each account with its kept list, or null for one that has none yet.
     *
     * @return list<array{GithubConnection, ?list<array<string, mixed>>}>
     */
    private function lists(): array
    {
        return $this->lists ??= GithubConnection::orderBy('account_login')->orderBy('id')->get()
            ->map(fn (GithubConnection $c): array => [$c, $c->isInstalled() ? app(Repositories::class)->cached($c) : null])
            ->all();
    }

    private static function problem(GithubError $error, string $account): string
    {
        return match ($error->kind) {
            GithubErrorKind::RateLimited => RepositoryAccess::waiting($error),
            GithubErrorKind::Unreachable => __('zimam.deployments.github.unreachable'),
            GithubErrorKind::NotFound, GithubErrorKind::Suspended, GithubErrorKind::Unauthorized => RepositoryAccess::refusal($error, $account, ''),
            default => __('zimam.deployments.github.unexpected'),
        };
    }

    public function render(): View
    {
        $accounts = [];
        foreach ($this->lists() as [$connection, $list]) {
            $problem = $this->problems[$connection->id] ?? ($connection->isInstalled() ? null : __('zimam.deployments.github.not_installed'));
            if ($problem !== null || $list === []) {
                $accounts[] = ['connection' => $connection, 'problem' => $problem];
            }
        }

        return view('livewire.github-repository-picker', [
            'accounts' => $accounts,
            'next' => $this->next(),
            'branches' => $this->branches(),
            'ready' => $this->ready(),
        ]);
    }
}
