<?php

namespace App\Mcp;

use App\Agent\Exceptions\AgentUnavailable;
use App\Mcp\Tools\ApprovalTool;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
use Filament\Support\Exceptions\Halt;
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
            $request->target()->associate($tool->target($arguments));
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

    /**
     * What the owner sees of an open request: what it would do now, and why
     * it can't run now, if so. "shown" is null when it can't run at all.
     *
     * @return array{changes: list<Change>, notes: list<string>, typed: list<string>, shown: string|null, reason: string|null}
     */
    public function review(AiRequest $request): array
    {
        try {
            $tool = $this->ready($request);
            $arguments = $request->arguments;
            $reason = null;
            try {
                $arguments = $tool->check($arguments);
            } catch (Throwable $e) {
                $reason = self::words($tool, $e);
            }

            return [
                'changes' => $tool->changes($arguments),
                'notes' => $tool->notes($arguments),
                'typed' => $tool->typed($arguments),
                'shown' => $tool->fingerprint($arguments),
                'reason' => $reason,
            ];
        } catch (ValidationException $e) {
            // Also when its site goes while this reads it.
            return ['changes' => [], 'notes' => [], 'typed' => [], 'shown' => null, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Runs the request. Thrown before the claim: it stays as it was, and the
     * reason is under "request" or "typed". After it, a failure is the
     * request's own end, in its status and error.
     *
     * @param  string  $shown  the fingerprint of the page the owner approved
     * @param  array<array-key, mixed>  $typed  what the owner typed, as the browser sent it
     *
     * @throws ValidationException
     */
    public function approve(AiRequest $request, string $shown, #[SensitiveParameter] array $typed = []): AiRequest
    {
        AiRequest::whereKey($request->id)->where('status', AiRequest::OPEN)->where('expires_at', '<=', now())->update(['status' => AiRequest::EXPIRED]);
        $tool = $this->ready($request->refresh());

        $lock = ApprovalTool::lock(ApprovalTool::lockKey($tool->target($request->arguments)));
        if (! $lock->get()) {
            throw self::refusal('same_time');
        }
        try {
            $arguments = $this->confirmed($tool, $request, $shown, $typed);
            // The one place a request stops being open by approval: whoever's update finds it open runs it.
            $claimed = AiRequest::whereKey($request->id)->waiting()->update(['status' => AiRequest::APPROVED, 'decided_at' => now()]);
            $request->refresh();
            if ($claimed !== 1) {
                throw self::refusal('over');
            }
            $this->perform($tool, $request, $arguments, $typed);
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
     * @return array<string, mixed> the arguments as they will run
     */
    private function confirmed(ApprovalTool $tool, AiRequest $request, string $shown, #[SensitiveParameter] array $typed): array
    {
        $this->ready($request->refresh());
        try {
            $arguments = $tool->check($request->arguments);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['request' => self::words($tool, $e)]);
        }
        // check() may have waited for the agent, and the owner isn't held by the lock.
        $this->ready($request->refresh());
        if (! hash_equals($tool->fingerprint($arguments), $shown)) {
            throw self::refusal('changed');
        }
        self::checkTyped($tool->typed($arguments), $typed);

        return $arguments;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $typed
     */
    private function perform(ApprovalTool $tool, AiRequest $request, array $arguments, #[SensitiveParameter] array $typed): void
    {
        try {
            $job = $this->current->during($request->aiConnection, fn (): ?AgentJob => $tool->perform($arguments, $typed));
        } catch (Throwable $e) {
            // The command may have arrived, only its answer didn't: "nothing was changed" could be false.
            $error = $e instanceof Halt || $e instanceof AgentUnavailable ? __('zimam.ai.request.outcome_unknown') : self::words($tool, $e);
            $request->update(['status' => AiRequest::FAILED, 'error' => Str::limit($error, self::MAX_ERROR)]);

            return;
        }
        $request->update(['agent_job_id' => $job?->id]);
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
        $target = $tool->target($request->arguments);
        if ([$target?->getMorphClass(), $target?->getKey()] !== [$request->target_type, $request->target_id]) {
            throw self::refusal('target_gone');
        }

        return $tool;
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
                $errors[] = __('zimam.ai.request.typed_missing', ['key' => $name]);
            } elseif (preg_match('/[\r\n\0]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
                $errors[] = __('zimam.ai.request.typed_line', ['key' => $name]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['typed' => $errors]);
        }
        if (array_diff_key($typed, array_flip($names)) !== []) {
            throw self::refusal('changed');
        }
    }

    private static function words(ApprovalTool $tool, Throwable $e): string
    {
        return implode("\n", array_column($tool->reasons($e), 1));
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
