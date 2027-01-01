<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteReleases;
use App\Filament\Pages\AiRequestPage;
use App\Mcp\Approvals;
use App\Mcp\Change;
use App\Mcp\SiteSetup;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\BackupPlan;
use App\Models\GuardedChange;
use App\Models\Site;
use App\Support\DisplayTime;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * A tool whose call only asks (D6): the owner approves the request on a page
 * in the panel, and Approvals runs it then. The owner decides from changes()
 * and notes() alone, so whatever a request would do has to be there.
 */
abstract class ApprovalTool extends ZimamTool
{
    /** This call runs at once, for a site its tool is setting up (D7). */
    private bool $unasked = false;

    /**
     * The arguments as they will run. Runs when the tool is called, when the
     * page is drawn and again at approval, each time on its own answer, so it
     * must take that and give the same.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> stored with the request: never a secret
     *
     * @throws ValidationException
     */
    abstract public function check(array $input): array;

    /**
     * The row the request is about: the site, database, plan or worker, looked
     * up by what the arguments say. Null when it isn't there, which ends the
     * request; a tool that has no row says so in aboutServer().
     *
     * @param  array<string, mixed>  $arguments
     */
    abstract public function target(array $arguments): ?Model;

    /**
     * Every argument of the request, and everything it would do. The label is
     * Zimam's; what comes from the arguments or a row is a name or a side (see
     * Change). No size and no time that passes: the owner's approval holds for
     * exactly this list.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<Change>
     */
    abstract public function changes(array $arguments): array;

    /**
     * Warnings, and facts that change by themselves, such as a size: not in
     * the fingerprint. They stand outside the boxes, so they are Zimam's words
     * and numbers only.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<Words>
     */
    public function notes(array $arguments): array
    {
        return [];
    }

    /**
     * The names of the values the owner types on the page. perform() gets
     * exactly these, each one line of text that isn't empty. They follow from
     * the arguments alone: they aren't in the fingerprint, so names that came
     * from a row could change unseen under what the owner has typed.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public function typed(array $arguments): array
    {
        return [];
    }

    /**
     * Runs once, after the approval.
     *
     * What it throws ends the request as failed. A refusal (AgentException,
     * ValidationException) gives its own text, which is stored with the
     * request, shown to the owner and given to the AI; anything else is logged
     * with its message. So a tool with typed values must catch whatever could
     * repeat one, an agent's refusal included, and refuse() in its own words.
     * An agent that doesn't answer needs nothing: the owner is told that the
     * outcome isn't known.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $typed  values the owner typed on the page
     * @return AgentJob|null the job that does it, whose end is then its own; null when it is done already
     */
    abstract public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob;

    /**
     * Runs $work, which is all that a call or an approval does with this tool:
     * check(), what the page is compared with, and perform(). For a tool whose
     * work has to end in a given time.
     */
    public function limited(Closure $work): mixed
    {
        return $work();
    }

    /**
     * What to say after perform() has given $job, and again once that has
     * ended, or null: for a job that isn't all there is to it. By default, how
     * the guarded change that the job started stands now (R06-D1).
     */
    public function afterwards(AgentJob $job): ?string
    {
        // By the id the agent gave this job, never the latest change: that may be another's.
        $change = isset($job->result['change']) ? GuardedChange::where('agent_change_id', $job->result['change'])->first() : null;
        if ($change === null) {
            return null;
        }
        $state = match (true) {
            $change->status === GuardedChange::CONFIRMED => 'kept',
            // The page marks a row only when someone looks.
            $change->status === GuardedChange::PENDING && $change->deadline->isFuture() => 'waiting',
            default => 'reverted',
        };

        return __("zimam.ai.guarded.{$state}", ['what' => __("zimam.ai.guarded.what.{$change->kind}"), 'time' => DisplayTime::format($change->deadline, 'H:i T')]);
    }

    /**
     * Whether this request deletes, replaces or stops something, as the owner's
     * own page marks it with a red button. ToolCatalog::destructive() says
     * whether the tool can; a tool that only sometimes does says when.
     *
     * @param  array<string, mixed>  $arguments  as check() gave them
     */
    public function danger(array $arguments): bool
    {
        return ToolCatalog::destructive($this->name());
    }

    /** Whether it is about the server itself, so that target() is null and there is no row to compare. */
    public function aboutServer(): bool
    {
        return false;
    }

    /**
     * A change with a countdown: the owner goes to Server security next.
     * Asked on the instance whose check() passed, before it runs.
     *
     * @param  array<string, mixed>  $arguments  the request's
     */
    public function guarded(array $arguments): bool
    {
        return false;
    }

    /**
     * What else must still be as it was when the owner approves, though the
     * request doesn't change it: it goes into the fingerprint, and the page
     * shows it in its own way or not at all.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function beside(array $arguments): string
    {
        return '';
    }

    /**
     * A hash of a list that changes() gave, and of beside(). The page keeps
     * the one of what it showed, so it hashes that same list and doesn't read
     * another.
     *
     * @param  list<Change>  $changes
     */
    final public static function fingerprint(array $changes, string $beside = ''): string
    {
        // serialize() writes each text with its length, and null apart from '', so no two lists read the same.
        return hash('sha256', serialize(array_map(fn (Change $change): array => $change->parts(), $changes)).$beside);
    }

    /** What the request must hold alone while it runs: the same lock as the tools that act on that row at once. */
    final public static function lockKey(?Model $target): string
    {
        $site = $target instanceof Site ? $target->id : ($target->site_id ?? null);

        return match (true) {
            $site !== null => "site:{$site}",
            $target instanceof BackupPlan => "backup:{$target->id}",
            $target !== null => $target->getMorphClass().":{$target->getKey()}",
            default => 'server',
        };
    }

    /** What the tool does, then the same for all: that its call only asks. */
    public function description(): string
    {
        return parent::description().' '.__(ToolCatalog::kind($this->name()) === ToolKind::SetupApproval ? 'zimam.ai.needs_approval_after_setup' : 'zimam.ai.needs_approval');
    }

    /** One of the tool's own texts. */
    final protected function text(string $key, int ...$numbers): Words
    {
        return new Words("zimam.ai.tools.{$this->name()}.{$key}", ...$numbers);
    }

    /** The first line of a change to a site, so that the list, not only the page's heading, says which. */
    final protected function siteChange(string $site): Change
    {
        return Change::fact(new Words('zimam.ai.request.site'), $site);
    }

    /** The pages' own words: the owner reads them too, on the request's page. */
    protected function needsIdle(Site $site): void
    {
        if ($this->unasked) {
            parent::needsIdle($site);
        }
        if (($blocker = $site->jobBlocker()) !== null) {
            throw ValidationException::withMessages(['site' => $blocker]);
        }
    }

    /** Whether perform() runs without the owner's approval. */
    final protected function unasked(): bool
    {
        return $this->unasked;
    }

    /**
     * Whether it asks also while its tool sets the site up, as what it would
     * do reaches beyond that site.
     *
     * @param  array<string, mixed>  $arguments  as check() gave them
     */
    protected function alwaysAsks(array $arguments): bool
    {
        return false;
    }

    /**
     * What a call that ran at once answers. Without a job it is done by then.
     *
     * @param  array<string, mixed>  $arguments
     * @param  AgentJob|null  $job  as perform() gave it
     * @return array<string, mixed>
     */
    protected function answer(array $arguments, ?AgentJob $job): array
    {
        return $job === null ? ['status' => 'done'] : $this->started($job);
    }

    final protected function run(array $input, AiConnection $connection): array
    {
        return $this->limited(fn (): array => $this->runOrAsk($input, $connection));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function runOrAsk(array $input, AiConnection $connection): array
    {
        $site = ToolCatalog::kind($this->name()) === ToolKind::SetupApproval ? Site::where('name', $input['site'])->first() : null;
        if ($site !== null && SiteSetup::covers($site, $connection)) {
            $done = $this->alone(self::lockKey($site), fn (): array => ['answer' => $this->inSetup($input, $site, $connection)])['answer'];
            if ($done !== null) {
                return $done;
            }
        }
        $request = app(Approvals::class)->open($connection, $this, $this->check($input));

        return [
            'status' => 'waiting_for_approval',
            'request' => $request->public_id,
            'url' => AiRequestPage::getUrl(['request' => $request->public_id]),
            'expires_at' => self::time($request->expires_at),
        ];
    }

    /**
     * Runs it without asking (D7), with the same check. A deploy that hasn't
     * ended may be going live, so nothing runs beside one. The server is asked
     * for a release: one can be live that the panel never heard of.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null null when the call has to ask: the setup is over, or the tool always asks for this
     */
    private function inSetup(array $input, Site $site, AiConnection $connection): ?array
    {
        $this->unasked = true;
        try {
            $this->needsIdle($site);
            $this->needsAgent();
            $releases = app(AgentClient::class)->call(new SiteReleases($site->name))->data;
            // One that is there now, or was, or that the agent has no record of: it may be or have been live.
            if (($releases['releases'] ?? []) !== [] || ($releases['missing'] ?? []) !== [] || ($releases['unlisted'] ?? []) !== []) {
                SiteSetup::end($site);

                return null;
            }
            $arguments = $this->check($input);
            // check() may have waited for the agent: the setup may have ended, or the name may be another site's.
            if (! SiteSetup::covers($site, $connection) || ! $site->is($this->target($arguments)) || $this->alwaysAsks($arguments)) {
                return null;
            }

            return $this->answer($arguments, $this->perform($arguments));
        } finally {
            $this->unasked = false;
        }
    }
}
