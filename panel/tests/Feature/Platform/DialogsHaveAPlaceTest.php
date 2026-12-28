<?php

namespace Tests\Feature\Platform;

use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\PanelRestoring;
use App\Models\ServerService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Deployments\DeploymentsTestCase;
use Tests\Support\Ai\WaitingRequest;

/** A page that leaves Filament's dialog container out answers every button with nothing. */
final class DialogsHaveAPlaceTest extends DeploymentsTestCase
{
    public function testEveryPageCanOpenADialogOnANewServer(): void
    {
        ServerService::query()->delete();

        // The progress page of a panel restore goes to the Dashboard while none runs.
        $pages = array_diff(Filament::getPanel('admin')->getPages(), [PanelRestoring::class]);
        $request = WaitingRequest::create($this->user);
        // The page's own container: other components in the layout have theirs.
        $without = array_filter($pages, fn (string $page): bool => ! str_contains(Livewire::test($page, $page === AiRequestPage::class ? ['request' => $request->public_id] : [])->html(), 'wire:partial="action-modals"'));

        $this->assertGreaterThan(10, count($pages));
        $this->assertSame([], array_values($without));
    }
}
