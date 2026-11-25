<?php

namespace Tests\Feature\Access;

use App\Actions\IssueSetupLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** No other site may frame the panel, over HTTP too (R07-D15). */
final class FramingTest extends TestCase
{
    use RefreshDatabase;

    public function testCspFrameAncestors(): void
    {
        $setup = app(IssueSetupLink::class)();

        foreach (['/admin/login', parse_url($setup, PHP_URL_PATH), '/up'] as $path) {
            $this->get($path)->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        }
    }
}
