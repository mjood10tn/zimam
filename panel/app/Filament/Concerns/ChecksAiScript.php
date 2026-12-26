<?php

namespace App\Filament\Concerns;

use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\Site;
use App\Models\SiteRepository;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Says beside a site's .env that an AI tool chose the code that runs next to
 * it, until the owner has read that code (v1.1.0, D7): it stays after the
 * site's setup, runs at each deploy, and can read what the .env holds. For a
 * Livewire component; its view includes ai.partials.script-note.
 */
trait ChecksAiScript
{
    /** The hash of the code on screen: only that is marked as read. */
    #[Locked]
    public ?string $aiScriptShown = null;

    /** What the last press did, "done" or "changed"; only in its own response. */
    private ?string $aiScriptOutcome = null;

    /** The site whose .env the page is about, or null when it shows none. */
    abstract protected function aiScriptSite(): ?Site;

    /** The owner read it. Nothing else takes the note away: no other form shows all of it. */
    public function checkedAiScript(): void
    {
        $site = $this->aiScriptSite();
        // A job may be changing the repository right now, and its outcome would arrive after this.
        if ($site === null || $this->aiScriptShown === null || $site->hasUnfinishedJob()) {
            return;
        }
        // The transaction holds SQLite's write lock from its start, so an AI tool can't change it in between.
        $this->aiScriptOutcome = DB::transaction(function () use ($site): string {
            $repository = $site->repository()->first();
            if ($repository?->codeFingerprint() !== $this->aiScriptShown) {
                return 'changed';
            }
            $repository->update(['ai_changed_at' => null]);

            return 'done';
        });
    }

    /** @return array{outcome: string|null, code: list<Change>, busy: bool} for the partial; without code there is nothing to check */
    protected function aiScriptNote(): array
    {
        $site = $this->aiScriptSite();
        $repository = $site?->repository()->whereNotNull('ai_changed_at')->first();
        $this->aiScriptShown = $repository?->codeFingerprint();

        return [
            'outcome' => $this->aiScriptOutcome,
            'busy' => $repository !== null && $site->hasUnfinishedJob(),
            'code' => $repository === null ? [] : self::aiScriptCode($repository),
        ];
    }

    /** @return list<Change> */
    private static function aiScriptCode(SiteRepository $repository): array
    {
        return [
            Change::fact(new Words('zimam.ai.script_check.repository'), "{$repository->repository}\n{$repository->branch}"),
            Change::fact(new Words('zimam.ai.script_check.script'), (string) $repository->deploy_script),
        ];
    }
}
