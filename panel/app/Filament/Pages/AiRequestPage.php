<?php

namespace App\Filament\Pages;

use App\Filament\Actions\ConfirmsPassword;
use App\Filament\Concerns\ChecksAiScript;
use App\Filament\Resources\AgentJobResource;
use App\Filament\Resources\SiteResource;
use App\Mcp\Approvals;
use App\Models\AiRequest;
use App\Models\Site;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * One request of an AI tool (v1.1.0, D6): what it would change, and the
 * owner's Approve or Refuse. The password and the typed values are arguments
 * of approve() and never properties, which Livewire sends back and forth; a
 * Filament action would keep them in one. Every call looks the request up
 * again.
 */
class AiRequestPage extends Page
{
    use ChecksAiScript;

    protected static ?string $slug = 'ai-requests/{request}';

    /** Reached by the link the tool answered with, and from AI access. */
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.ai-request';

    #[Locked]
    public string $requestId = '';

    /** The fingerprint of the changes on screen: only these can be approved. */
    #[Locked]
    public ?string $shown = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'ai-request';
    }

    public function mount(string $request): void
    {
        $this->requestId = $request;
        $this->request();
    }

    public function getTitle(): string
    {
        return $this->request()->title();
    }

    public function getSubheading(): ?string
    {
        return $this->request()->state() === AiRequest::OPEN ? __('zimam.ai.request.lede') : null;
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [AiAccess::getUrl() => __('zimam.ai.request.back'), $this->getTitle()];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $request = $this->request();
        if ($request->state() !== AiRequest::OPEN) {
            return ['request' => $request, 'open' => false, 'afterwards' => Approvals::afterwards($request)];
        }
        $review = app(Approvals::class)->review($request);
        // Any redraw takes the new list, so any redraw has to say that it isn't the one read before.
        $changed = $this->shown !== null && $review['shown'] !== null && $this->shown !== $review['shown'];
        $this->shown = $review['shown'];

        return ['request' => $request, 'open' => true, 'changed' => $changed, 'aiScript' => $this->aiScriptNote()] + $review;
    }

    /** The parameters take anything: a call made by hand can hold any JSON. */
    public function approve(#[SensitiveParameter] mixed $password = null, #[SensitiveParameter] mixed $typed = []): void
    {
        $request = $this->request();
        if ($request->state() !== AiRequest::OPEN || $this->shown === null) {
            return;
        }
        if (($error = ConfirmsPassword::error($password)) !== null) {
            $this->addError('password', $error);

            return;
        }
        // A refusal before it runs is a ValidationException: Livewire shows it on the page.
        $request = app(Approvals::class)->approve($request, $this->shown, is_array($typed) ? $typed : [], $guarded);
        if ($request->status === AiRequest::APPROVED && $guarded) {
            // Its countdown runs, and only there can the owner keep it.
            $this->redirect(ServerSecurity::getUrl());
        }
    }

    public function refuse(): void
    {
        app(Approvals::class)->refuse($this->request());
    }

    /** Its job's page, while the job is still kept. */
    public function jobUrl(AiRequest $request): ?string
    {
        return $request->agentJob === null ? null : AgentJobResource::getUrl('view', ['record' => $request->agentJob]);
    }

    /**
     * The tab of the site where the owner can finish what the tool began: a
     * new password may be in force that the site doesn't have (D7).
     *
     * @return array{string, string}|null its address and its name
     */
    public function siteTab(AiRequest $request): ?array
    {
        $tab = ['connect_database' => 'database', 'connect_cache' => 'cache'][$request->tool] ?? null;
        if ($tab === null || ! $request->target instanceof Site) {
            return null;
        }

        return [SiteResource::getUrl('view', ['record' => $request->target, 'tab' => $tab]), __("zimam.ai.request.{$tab}_tab")];
    }

    /** Only where the owner is about to put values beside that code. */
    protected function aiScriptSite(): ?Site
    {
        $request = $this->request();

        return $request->tool === 'set_env_values' && $request->state() === AiRequest::OPEN && $request->target instanceof Site ? $request->target : null;
    }

    private function request(): AiRequest
    {
        return AiRequest::where('public_id', $this->requestId)->firstOrFail();
    }
}
