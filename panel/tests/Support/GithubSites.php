<?php

namespace Tests\Support;

use App\Models\Site;
use App\Models\SiteRepository;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Sites that deploy through a connected account, and a GitHub that hands out a new token at every ask. */
trait GithubSites
{
    use GithubFixtures;

    protected const REPOSITORY_ID = 4004;

    /** @var list<string> every token GitHub gave, in order */
    protected array $tokens = [];

    /** A site connected through GitHub, in the panel and on the fake's server. */
    protected function onGithub(Site $site, array $with = []): SiteRepository
    {
        $ids = ['account_id' => 2002, 'repository_id' => self::REPOSITORY_ID];
        $this->agent->connectRepository($site->name, 'acme/shop', 'main', $ids);
        $repository = SiteRepository::createFor($site, 'acme/shop', 'main', SiteRepository::SOURCE_GITHUB_APP);
        $repository->fill($with + ['github_account_id' => 2002, 'github_repository_id' => self::REPOSITORY_ID])->save();
        $site->unsetRelation('repository');

        return $repository;
    }

    /**
     * GitHub's answers: a new token for the repository at every ask, unless $access says otherwise, one answer per ask.
     *
     * @param  list<Closure|null>  $access  null for a token
     * @param  array<string, mixed>  $more
     * @param  non-empty-list<int>  $allowed  the ids the owner allowed
     */
    protected function tokens(array $access = [], string $name = 'acme/shop', array $more = [], array $allowed = [self::REPOSITORY_ID]): void
    {
        $this->github($more + [
            'DELETE /installation/token' => Http::response('', 204),
            'POST /app/installations/3003/access_tokens' => function (Request $request) use (&$access, $name, $allowed) {
                $answer = array_shift($access);
                if ($answer !== null) {
                    return $answer();
                }
                $id = $request['repository_ids'][0] ?? $allowed[0];
                if (! in_array($id, $allowed, true)) {
                    return Http::response('', 422);
                }
                $this->tokens[] = $token = 'ghs_secret-token-number-'.(count($this->tokens) + 1);

                return Http::response(['token' => $token, 'repositories' => [['id' => $id, 'full_name' => $name]]], 201);
            },
        ]);
    }

    /** @param array<string, mixed> $with */
    protected static function listed(int $id, string $name, array $with = []): array
    {
        return $with + ['id' => $id, 'full_name' => $name, 'private' => true, 'default_branch' => 'main'];
    }

    /**
     * What GitHub answers about the account's repositories and one's branches.
     *
     * @param  list<array<string, mixed>>  $repositories
     * @param  list<string>|null  $branches  null for an answer that never comes
     * @param  string  $name  the repository whose branches are asked for
     * @return array<string, mixed>
     */
    protected static function lists(array $repositories, ?array $branches = ['develop', 'main'], string $name = 'acme/shop'): array
    {
        return [
            'GET /installation/repositories' => Http::response(['total_count' => count($repositories), 'repositories' => $repositories]),
            "GET /repos/{$name}/branches" => $branches === null ? Http::response('', 503) : Http::response(array_map(fn (string $branch): array => ['name' => $branch], $branches)),
        ];
    }

    /** @return list<string> the tokens that were revoked, in order */
    protected function revoked(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/installation/token'))
            ->map(fn (array $pair): string => str_replace('Bearer ', '', $pair[0]->header('Authorization')[0]))
            ->values()->all();
    }

    /** The token must be nowhere in the database, not even inside a queued job or an encoding of it. */
    protected function assertNoTokenStored(): void
    {
        $this->assertNotSame([], $this->tokens);
        $all = '';
        foreach (DB::connection()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            foreach (DB::table($table)->get() as $row) {
                $all .= json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES)."\n";
                $payload = $table === 'jobs' ? json_decode($row->payload, true)['data']['command'] : null;
                if ($payload !== null) {
                    $all .= str_starts_with($payload, 'O:') ? $payload : Crypt::decrypt($payload, unserialize: false);
                }
            }
        }
        $this->assertStringContainsString('shop', $all);
        foreach ($this->tokens as $token) {
            foreach ([$token, base64_encode($token)] as $form) {
                $this->assertStringNotContainsString($form, $all);
            }
        }
    }

    protected function useDatabaseQueue(): void
    {
        // Undoes Queue::fake().
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        config(['queue.default' => 'database']);
    }

    /** Moves the clock to the next queued job, and runs it with a real worker. */
    protected function work(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(max(now()->getTimestamp(), (int) DB::table('jobs')->min('available_at'))));
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    }
}
