<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\SiteResource;
use App\Mcp\Change;
use App\Mcp\SiteCode;
use App\Mcp\SiteSetup;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Words;
use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Says beside a site's .env that an AI tool chose the code that runs next to
 * it, until the owner has read that code (v1.1.0, D7): it stays after the
 * site's setup, runs at each deploy, and can read what the .env holds. For a
 * Livewire component; its view includes ai.partials.script-note. It also
 * shows what the site's deploys ran before, which may have left something in
 * the site's folders.
 */
trait ChecksAiScript
{
    /** The hash of the code on screen: only that is marked as read. */
    #[Locked]
    public ?string $aiScriptShown = null;

    /** What the last press did, "done", "changed" or "same_time"; only in its own response. */
    private ?string $aiScriptOutcome = null;

    /** The site whose .env the page is about, or null when it shows none. */
    abstract protected function aiScriptSite(): ?Site;

    /** The owner read it. Nothing else takes the note away: no other form shows all of it. */
    public function checkedAiScript(): void
    {
        $site = $this->aiScriptSite();
        if ($site === null || $this->aiScriptShown === null) {
            return;
        }
        $free = $this->withoutAiTools($site, function () use ($site): void {
            // A job may be changing the repository right now, and its outcome would arrive after this.
            if ($site->hasUnfinishedJob()) {
                return;
            }
            // The transaction holds SQLite's write lock from its start, so an AI tool can't change it in between.
            $this->aiScriptOutcome = DB::transaction(function () use ($site): string {
                if (SiteCode::of($site)->fingerprint() !== $this->aiScriptShown) {
                    return 'changed';
                }
                $site->repository()->update(['ai_changed_at' => null]);
                // The owner relies on this code from here on, so the tool asks before it changes any.
                SiteSetup::end($site);

                return 'done';
            });
        });
        if (! $free) {
            $this->aiScriptOutcome = 'same_time';
        }
    }

    /**
     * Runs $work while no AI tool works on the site. One may have sent the
     * agent another repository already and wait for its answer: until then no
     * job in the panel says so. False, without running it, when one does.
     */
    protected function withoutAiTools(Site $site, Closure $work): bool
    {
        $lock = ApprovalTool::lock(ApprovalTool::lockKey($site));
        if (! $lock->get()) {
            return false;
        }
        try {
            $work();
        } finally {
            $lock->release();
        }

        return true;
    }

    /** Whether there is code of an AI tool's that the owner hasn't read and that isn't what is on screen. */
    protected function aiScriptUnseen(): bool
    {
        $site = $this->aiScriptSite();
        $code = $site === null ? null : SiteCode::of($site);

        return $code !== null && $code->unread && $code->fingerprint() !== $this->aiScriptShown;
    }

    /** @return array{outcome: string|null, code: list<Change>, ran: bool, earlier: list<list<Change>>, more: int, jobs: string|null, busy: bool} for the partial; without code there is nothing to check */
    protected function aiScriptNote(): array
    {
        $site = $this->aiScriptSite();
        $code = $site === null ? null : SiteCode::of($site);
        $code = $code?->unread ? $code : null;
        $this->aiScriptShown = $code?->fingerprint();

        return [
            'outcome' => $this->aiScriptOutcome,
            'busy' => $code !== null && $site->hasUnfinishedJob(),
            'code' => $code === null ? [] : [
                ...self::aiScriptCode($code->current),
                ...array_map(fn (array $coming): Change => Change::fact(new Words('zimam.ai.script_check.'.($coming[2] ? 'unheard' : 'coming')), "{$coming[0]}\n{$coming[1]}"), $code->coming),
            ],
            'ran' => $code !== null && $code->ran,
            'earlier' => $code === null ? [] : array_map(self::aiScriptCode(...), $code->earlier),
            'more' => $code === null ? 0 : $code->more,
            'jobs' => $code === null ? null : SiteResource::getUrl('view', ['record' => $site, 'tab' => 'jobs']),
        ];
    }

    /**
     * @param  array{string|null, string|null, string}  $code
     * @return list<Change>
     */
    private static function aiScriptCode(array $code): array
    {
        return [
            Change::fact(new Words('zimam.ai.script_check.repository'), $code[0] === null ? new Words('zimam.ai.script_check.repository_gone') : "{$code[0]}\n{$code[1]}"),
            Change::fact(new Words('zimam.ai.script_check.script'), $code[2]),
        ];
    }
}
