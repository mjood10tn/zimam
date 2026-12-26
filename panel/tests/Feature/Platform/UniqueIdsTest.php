<?php

namespace Tests\Feature\Platform;

use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\PanelRestoring;
use App\Filament\Resources\SiteResource;
use App\Models\Site;
use Filament\Facades\Filament;
use Tests\Feature\Deployments\DeploymentsTestCase;
use Tests\Support\Ai\WaitingRequest;

/** An id used twice on a page makes one field's label act on another field. */
final class UniqueIdsTest extends DeploymentsTestCase
{
    public function testNoPageUsesAnIdTwice(): void
    {
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $site = $this->site(Site::LARAVEL);
        $this->connected($site);

        // The progress page of a panel restore goes to the Dashboard while none runs; a request's page needs its id.
        $pages = array_diff(Filament::getPanel('admin')->getPages(), [PanelRestoring::class, AiRequestPage::class]);
        $urls = array_map(fn (string $page): string => $page::getUrl(), $pages);
        $urls[] = AiRequestPage::getUrl(['request' => WaitingRequest::create($this->user, $site)->public_id]);
        $urls[] = SiteResource::getUrl('create');
        $urls[] = SiteResource::getUrl('view', ['record' => $site]);
        $this->assertGreaterThan(10, count($urls));

        foreach ($urls as $url) {
            preg_match_all('/\sid="([^"]+)"/', $this->get($url)->assertOk()->getContent(), $ids);
            $twice = array_keys(array_filter(array_count_values($ids[1]), fn (int $n): bool => $n > 1));
            $this->assertSame([], $twice, $url);
        }
    }
}
