<?php

namespace App\Mcp\Tools;

use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\Repositories;
use App\Github\RepositoryAccess;
use App\Models\AiConnection;
use App\Models\GithubConnection;
use App\Models\SiteRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The connected GitHub accounts and the repositories the owner allowed: names only, never GitHub's ids or a repository's description. */
final class ListGithubRepositories extends ZimamTool
{
    private const PER_PAGE = 100;

    private const MAX_PAGE = 1000;

    private const MAX_SEARCH = 100;

    /**
     * GitHub is asked about no further account after this: all tools share two
     * calls at once. An account started just before it can take about 45 s
     * more, and Nginx waits 60 s for the answer.
     */
    private const LOAD_SECONDS = 10;

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->max(self::MAX_SEARCH)->description(__('zimam.ai.tools.list_github_repositories.search')),
            'page' => $schema->integer()->min(1)->max(self::MAX_PAGE)->default(1)->description(__('zimam.ai.tools.list_github_repositories.page')),
        ];
    }

    protected function rules(): array
    {
        return ['search' => ['string', 'max:'.self::MAX_SEARCH], 'page' => ['integer', 'between:1,'.self::MAX_PAGE]];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $connections = GithubConnection::orderBy('account_login')->orderBy('id')->get();
        $lists = $problems = [];
        $until = now()->addSeconds(self::LOAD_SECONDS);
        // In another order each time: a slow account would else use up the time of the same ones on every call.
        foreach ($connections->shuffle() as $github) {
            if (! $github->isInstalled()) {
                continue;
            }
            try {
                $lists[$github->id] = now()->greaterThan($until)
                    ? app(Repositories::class)->cached($github) ?? throw new GithubError(GithubErrorKind::Unreachable)
                    : app(Repositories::class)->list($github);
            } catch (GithubError $e) {
                $problems[$github->id] = RepositoryAccess::listProblem($e, $github->account_login) ?? __('zimam.ai.tools.list_github_repositories.unread');
            }
        }
        $accounts = $all = [];
        foreach ($connections as $github) {
            $list = $lists[$github->id] ?? null;
            $accounts[] = [
                'account' => $github->account_login,
                'status' => $github->status(),
                'read' => $list !== null,
                'cut' => $list !== null && count($list) >= Repositories::MAX_REPOSITORIES,
                'problem' => $problems[$github->id] ?? null,
            ];
            array_push($all, ...$list ?? []);
        }
        $search = $input['search'] ?? '';
        $found = array_values(array_filter($all, fn (array $repository): bool => $search === '' || mb_stripos($repository['name'], $search) !== false));
        $offset = ((int) ($input['page'] ?? 1) - 1) * self::PER_PAGE;

        return [
            'accounts' => $accounts,
            'repositories' => array_map(self::summary(...), array_slice($found, $offset, self::PER_PAGE)),
            'total' => count($found),
            'more' => count($found) > $offset + self::PER_PAGE,
        ];
    }

    /**
     * @param  array{id: int, name: string, private: bool, default_branch: string, usable: bool}  $repository
     * @return array{name: string, private: bool, default_branch: string|null, usable: bool}
     */
    private static function summary(array $repository): array
    {
        return [
            'name' => $repository['name'],
            'private' => $repository['private'],
            // A branch's name can be almost any text: only one that connect_repository takes is of use.
            'default_branch' => SiteRepository::isValidBranch($repository['default_branch']) ? $repository['default_branch'] : null,
            'usable' => $repository['usable'],
        ];
    }
}
