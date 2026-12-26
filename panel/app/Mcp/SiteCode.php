<?php

namespace App\Mcp;

use App\Models\AgentJob;
use App\Models\Site;

/**
 * Which code a site runs beside its .env, as far as an AI tool chose it (v1.1.0,
 * D7): the repository, branch and script it has now, a repository that is on
 * its way, and what the site's deploys ran before, whoever started them: the
 * tool chose that code, and it can ask the owner to deploy. An earlier script
 * can have left something behind that each later deploy runs, so a harmless one
 * after it says nothing. The panel's row holds only the present; the rest is
 * in the site's jobs, which zimam:prune-history keeps for it.
 */
final readonly class SiteCode
{
    /** How many of the earlier ones are kept to show: the newest. */
    public const SHOWN = 10;

    /**
     * @param  bool  $unread  an AI tool chose some of it without asking, and the owner hasn't said that they read it
     * @param  array{string, string, string}|null  $current  repository, branch and script; null without a repository
     * @param  list<array{string, string, bool}>  $coming  a repository and branch that a job is setting, or may have set: the last is whether nobody heard how it ended
     * @param  list<array{string|null, string|null, string}>  $earlier  other code that the site's deploys ran, the newest first; the repository is null when nothing tells it any more
     * @param  int  $more  how many earlier ones there are beside those
     * @param  bool  $ran  a deploy has run, or may have
     * @param  string  $all  a hash over all of it, also of the ones that aren't shown
     */
    private function __construct(
        public bool $unread,
        public ?array $current,
        public array $coming,
        public array $earlier,
        public int $more,
        public bool $ran,
        private string $all,
    ) {}

    public static function of(Site $site): self
    {
        $row = $site->repository()->first();
        $current = $row === null ? null : [$row->repository, $row->branch, (string) $row->deploy_script];
        $states = self::repositories($site);
        $coming = array_values(array_filter(end($states)['open'], fn (array $open): bool => [$open[0], $open[1]] !== array_slice($current ?? [], 0, 2)));
        // Without a job that says otherwise, the site has always had the repository that its row names.
        $first = end($states)['set'] === null ? array_slice($current ?? [null, null], 0, 2) : [null, null];

        $seen = [];
        $earlier = [];
        // The newest first and a part at a time: each row holds a whole script.
        $deploys = $site->jobs()->where('command', 'site.deploy')
            ->where(fn ($query) => $query->whereNotNull('started_at')->orWhere('status', AgentJob::SUCCEEDED)->orWhere('status', AgentJob::FAILED));
        // Refused, or it never started.
        $unstarted = fn (AgentJob $job): bool => $job->status === AgentJob::FAILED && $job->started_at === null && ! $job->unheard();
        // The agent found no such branch or commit, which it looks for before the script.
        $notFound = fn (AgentJob $job): bool => $job->status === AgentJob::FAILED && $job->agent_job_id !== null
            && in_array($job->error_code, ['not_found', 'validation_failed'], true) && ! $job->unheard();
        // A script that ran may have planted a git hook, which the fetch of a later deploy runs and which can make it
        // end that way. So such a deploy is left out only while no other has run.
        // Asked only when there is such a deploy: it reads the jobs once more.
        $anyRan = null;
        $ran = function () use (&$anyRan, $deploys, $unstarted, $notFound): bool {
            return $anyRan ??= $deploys->clone()->lazyById(100)->contains(fn (AgentJob $job): bool => ! $unstarted($job) && ! $notFound($job));
        };
        foreach ($deploys->lazyByIdDesc(100) as $job) {
            if ($unstarted($job) || $notFound($job) && ! $ran()) {
                continue;
            }
            while (end($states)['id'] > $job->id) {
                array_pop($states);
            }
            $state = end($states);
            foreach ([$state['set'] ?? $first, ...$state['open']] as $repository) {
                $code = [$repository[0], $repository[1], (string) ($job->params['script'] ?? '')];
                $key = hash('sha256', serialize($code));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                if ($code !== $current) {
                    $earlier[] = count($earlier) < self::SHOWN ? $code : null;
                }
            }
        }

        return new self(
            $row?->ai_changed_at !== null,
            $current,
            $coming,
            array_values(array_filter($earlier)),
            max(0, count($earlier) - self::SHOWN),
            $seen !== [],
            hash('sha256', serialize([$current, $coming, array_keys($seen)])),
        );
    }

    /** All that the owner can read of it. Not whether they did: saying so is no change to it. */
    public function fingerprint(): string
    {
        return $this->all;
    }

    /**
     * What the server had as the site's repository after each site.repo job.
     *
     * @return non-empty-list<array{id: int, set: array{string, string}|null, open: list<array{string, string, bool}>}> in the jobs' order, after one for the time before them
     */
    private static function repositories(Site $site): array
    {
        $state = ['id' => 0, 'set' => null, 'open' => []];
        $states = [$state];
        foreach ($site->jobs()->where('command', 'site.repo')->orderBy('id')->get() as $job) {
            $code = [(string) ($job->params['repository'] ?? ''), (string) ($job->params['branch'] ?? '')];
            if ($job->status === AgentJob::SUCCEEDED) {
                $state = ['id' => $job->id, 'set' => $code, 'open' => []];
            } elseif ($job->unheard() || ! $job->isFinished()) {
                $state = ['id' => $job->id, 'set' => $state['set'], 'open' => [...$state['open'], [...$code, $job->unheard()]]];
            } else {
                continue;
            }
            $states[] = $state;
        }

        return $states;
    }
}
