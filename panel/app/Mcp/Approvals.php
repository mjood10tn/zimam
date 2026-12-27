<?php

namespace App\Mcp;

use App\Agent\Exceptions\AgentUnavailable;
use App\Mcp\Tools\ApprovalTool;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

/**
 * The requests that wait for the owner (D6): opens, shows, runs and refuses
 * them. A request runs at most once, within its hour, for a tool that still
 * has its access, on the row it was made for, and only as the page showed it.
 */
final class Approvals
{
    /** Requests a tool may have waiting at once (D6). */
    public const MAX_WAITING = 10;

    public const HOURS = 1;

    /** An agent's refusal can be a config test's whole output. */
    private const MAX_ERROR = 4000;

    public function __construct(private readonly CurrentConnection $current) {}

    /**
     * @param  array<string, mixed>  $arguments  as check() gave them
     *
     * @throws ValidationException
     */
    public function open(AiConnection $c, ApprovalTool $tool, array $arguments): AiRequest
    {
        // The transaction holds SQLite's write lock from its start, so of two
        // calls at once the second counts the first one's request.
        return DB::transaction(function () use ($c, $tool, $arguments): AiRequest {
            if (! self::mayWrite($c->fresh(), $tool)) {
                throw self::refusal('no_access');
            }
            if ($c->requests()->waiting()->count() >= self::MAX_WAITING) {
                throw self::refusal('too_many', ['max' => self::MAX_WAITING]);
            }
            $request = $c->requests()->make([
                'tool' => $tool->name(),
                'arguments' => $arguments,
                'status' => AiRequest::OPEN,
                'expires_at' => now()->addHours(self::HOURS),
            ]);
            $target = $tool->target($arguments);
            if ($target === null && ! $tool->aboutServer()) {
                throw self::refusal('target_missing');
            }
            $request->target()->associate($target);
            $request->save();

            return $request;
        });
    }

    /** The class that runs the request, or null when this release has none. */
    public static function tool(AiRequest $request): ?ApprovalTool
    {
        $class = ToolCatalog::className($request->tool);

        return ToolCatalog::kind($request->tool) !== null && is_subclass_of($class, ApprovalTool::class) ? app($class) : null;
    }

    /** What is left to do or to know after an approval whose job is still kept, for the owner and the AI, or null. */
    public static function afterwards(AiRequest $request): ?string
    {
        return $request->status === AiRequest::APPROVED && $request->agentJob !== null ? self::tool($request)?->afterwards($request->agentJob) : null;
    }

    /**
     * What the owner sees of an open request: what it would do now, and why
     * it can't run now, if so. "shown" is null when it can't run at all, as
     * when the tool breaks on it: refusing it always works.
     *
     * @return array{changes: list<Change>, notes: list<Words>, typed: list<string>, shown: string|null, reason: string|null, danger: bool}
     */
    public function review(AiRequest $request): array
    {
        $tool = self::tool($request);
        try {
            $this->ready($request);
            $arguments = $request->arguments;
            $reason = null;
            try {
                $arguments = $tool->check($arguments);
            } catch (Throwable $e) {
                $reason = self::reasonText($tool, $e, 'unreadable');
            }
            // Read once: what is hashed is what is shown.
            $changes = $tool->changes($arguments);

            return [
                'changes' => $changes,
                'notes' => $tool->notes($arguments),
                'typed' => $tool->typed($arguments),
                'shown' => ApprovalTool::fingerprint($changes, $tool->beside($arguments)),
                'reason' => $reason,
                'danger' => $tool->danger($arguments),
            ];
        } catch (Throwable $e) {
            return ['changes' => [], 'notes' => [], 'typed' => [], 'danger' => false, 'shown' => null, 'reason' => $tool === null ? __('zimam.ai.request.no_access') : self::reasonText($tool, $e, 'unreadable')];
        }
    }

    /**
     * Runs the request. Thrown before the claim: it stays as it was, and the
     * reason is under "request" or "typed". After it, a failure is the
     * request's own end, in its status and error.
     *
     * @param  string  $shown  the fingerprint of the page the owner approved
     * @param  array<array-key, mixed>  $typed  what the owner typed, as the browser sent it
     * @param  bool|null  $guarded  set to whether what runs is a guarded change
     *
     * @throws ValidationException
     */
    public function approve(AiRequest $request, string $shown, #[SensitiveParameter] array $typed = [], ?bool &$guarded = null): AiRequest
    {
        AiRequest::whereKey($request->id)->where('status', AiRequest::OPEN)->where('expires_at', '<=', now())->update(['status' => AiRequest::EXPIRED]);
        $tool = $this->ready($request->refresh());

        $lock = ApprovalTool::lock(ApprovalTool::lockKey($this->target($tool, $request)));
        if (! $lock->get()) {
            throw self::refusal('same_time');
        }
        try {
            $guarded = $tool->limited(function () use ($tool, $request, $shown, $typed): bool {
                [$arguments, $guarded] = $this->confirmed($tool, $request, $shown, $typed);
                // The one place a request stops being open by approval: whoever's update finds it open runs it.
                // Until perform() returns its outcome isn't known, also when this process dies first.
                $claimed = AiRequest::whereKey($request->id)->waiting()->update(['status' => AiRequest::APPROVED, 'decided_at' => now(), 'error' => __('zimam.ai.request.outcome_unknown')]);
                $request->refresh();
                if ($claimed !== 1) {
                    throw self::refusal('over');
                }
                $this->perform($tool, $request, $arguments, $typed);

                return $guarded;
            });
        } finally {
            $lock->release();
        }

        return $request->refresh();
    }

    /** Ends it without running it; one that was decided or ended meanwhile stays so. */
    public function refuse(AiRequest $request): void
    {
        AiRequest::whereKey($request->id)->waiting()->update(['status' => AiRequest::REFUSED, 'decided_at' => now()]);
        $request->refresh();
    }

    /**
     * The checks that the claim follows, in their order (D6): tool and box,
     * target, check(), what the page showed, what the owner typed.
     *
     * @param  array<array-key, mixed>  $typed
     * @return array{array<string, mixed>, bool} the arguments as they will run, and whether as a guarded change
     */
    private function confirmed(ApprovalTool $tool, AiRequest $request, string $shown, #[SensitiveParameter] array $typed): array
    {
        $this->ready($request->refresh());
        try {
            $arguments = $tool->check($request->arguments);
            $changes = $tool->changes($arguments);
            $names = $tool->typed($arguments);
            // Asked before it runs: afterwards the server may already have what was asked for.
            $guarded = $tool->guarded($arguments);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['request' => self::reasonText($tool, $e, 'unreadable')]);
        }
        // check() may have waited for the agent, and the owner isn't held by the lock.
        $this->ready($request->refresh());
        if (! hash_equals(ApprovalTool::fingerprint($changes, $tool->beside($arguments)), $shown)) {
            throw self::refusal('changed');
        }
        self::checkTyped($names, $typed);

        return [$arguments, $guarded];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $typed
     */
    private function perform(ApprovalTool $tool, AiRequest $request, array $arguments, #[SensitiveParameter] array $typed): void
    {
        if (ToolCatalog::kind($tool->name()) === ToolKind::SetupApproval && $request->target instanceof Site) {
            // The owner decides about this site now, so whichever tool set it up asks from here on (D7).
            SiteSetup::end($request->target);
        }
        try {
            $job = $this->current->during($request->aiConnection, fn (): ?AgentJob => $tool->perform($arguments, $typed));
        } catch (Throwable $e) {
            // A lost agent may have got the command, and what nobody expected may have come after it.
            $error = $e instanceof Halt || $e instanceof AgentUnavailable ? __('zimam.ai.request.outcome_unknown') : self::reasonText($tool, $e, 'outcome_unknown');
            $request->update(['status' => AiRequest::FAILED, 'error' => Str::limit($error, self::MAX_ERROR)]);

            return;
        }
        $request->update(['agent_job_id' => $job?->id, 'error' => null]);
    }

    /** The request's tool, when the request is still open, its tool allowed and its row the one it was made for. */
    private function ready(AiRequest $request): ApprovalTool
    {
        $tool = self::tool($request);
        if ($request->state() !== AiRequest::OPEN) {
            throw self::refusal('over');
        }
        if ($tool === null || ! self::mayWrite($request->aiConnection()->first(), $tool)) {
            throw self::refusal('no_access');
        }
        $target = $this->target($tool, $request);
        if ($target === null && ! $tool->aboutServer() || [$target?->getMorphClass(), $target?->getKey()] !== [$request->target_type, $request->target_id]) {
            throw self::refusal('target_gone');
        }

        return $tool;
    }

    /** A tool that breaks while looking for its row gives its reason, not an error page. */
    private function target(ApprovalTool $tool, AiRequest $request): ?Model
    {
        try {
            return $tool->target($request->arguments);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['request' => self::reasonText($tool, $e, 'unreadable')]);
        }
    }

    private static function mayWrite(?AiConnection $c, ApprovalTool $tool): bool
    {
        $row = ToolCatalog::row($tool->name());

        return $c !== null && $c->disconnected_at === null && $row !== null && Permissions::fromArray($c->permissions)->allows($row, Access::Write);
    }

    /**
     * Exactly the request's own names, each a line of text with something in
     * it. An empty field is taken for a forgotten one.
     *
     * @param  list<string>  $names
     * @param  array<array-key, mixed>  $typed
     */
    private static function checkTyped(array $names, #[SensitiveParameter] array $typed): void
    {
        $errors = [];
        foreach ($names as $name) {
            $value = $typed[$name] ?? null;
            if (! is_string($value) || trim($value) === '') {
                $errors[] = __('zimam.ai.request.typed_missing');
            } elseif (preg_match('/[\r\n\0]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
                $errors[] = __('zimam.ai.request.typed_line');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['typed' => array_values(array_unique($errors))]);
        }
        if (array_diff_key($typed, array_flip($names)) !== []) {
            throw self::refusal('changed');
        }
    }

    /** Why, for the owner; $unexpected is the text under zimam.ai.request for what nobody expected. */
    private static function reasonText(ApprovalTool $tool, Throwable $e, string $unexpected): string
    {
        $reasons = $tool->reasons($e);

        return $reasons === null ? __("zimam.ai.request.{$unexpected}") : implode("\n", array_column($reasons, 1));
    }

    /**
     * @param  string  $key  under zimam.ai.request
     * @param  array<string, int>  $with
     */
    private static function refusal(string $key, array $with = []): ValidationException
    {
        return ValidationException::withMessages(['request' => __("zimam.ai.request.{$key}", $with)]);
    }
}
