<?php

namespace Tests\Feature\Platform;

use App\Filament\Palette;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The panel's Filament theme (DESIGN.md): its own build, its own font, navy ink for primary. */
final class ThemeTest extends TestCase
{
    // Every request reads the IP allowlist from the settings table.
    use RefreshDatabase;

    private const THEME = 'resources/css/filament/admin/theme.css';

    public function testPanelUsesTheTheme(): void
    {
        $this->assertSame(self::THEME, Filament::getPanel('admin')->getViteTheme());
    }

    /** Atkinson Hyperlegible ships with the panel, under its licence; no page asks a font CDN for it. */
    public function testFontIsBundled(): void
    {
        $panel = Filament::getPanel('admin');
        $this->assertSame('Atkinson Hyperlegible', $panel->getFontFamily());
        $this->assertSame(LocalFontProvider::class, $panel->getFontProvider());

        $css = file_get_contents(base_path(self::THEME));
        preg_match_all("/url\\('([^']+\\.woff2)'\\)/", $css, $urls);
        $this->assertCount(4, $urls[1]);
        foreach ($urls[1] as $url) {
            $this->assertFileExists(dirname(base_path(self::THEME)).'/'.$url);
        }
        $this->assertFileExists(resource_path('fonts/atkinson-hyperlegible/OFL.txt'));

        $this->get('/admin/login')->assertOk()
            ->assertDontSee('fonts.bunny.net')
            ->assertDontSee('fonts.googleapis.com');
    }

    /** The Emerald Is the Brand rule: primary drives navigation, focus and links, so it is navy ink. */
    public function testPrimaryIsInk(): void
    {
        $colors = Filament::getPanel('admin')->getColors();
        $this->assertSame(Palette::INK, $colors['primary']);
        $this->assertSame(Palette::INK, $colors['success']);
    }

    /** Tailwind builds only the classes it finds under an @source, so a view outside them renders unstyled. */
    public function testThemeScansEveryView(): void
    {
        $theme = base_path(self::THEME);
        preg_match_all("~@source '([^']+)/\\*\\*/\\*'~", file_get_contents($theme), $sources);
        $scanned = array_map(fn (string $source): string => realpath(dirname($theme).'/'.$source).DIRECTORY_SEPARATOR, $sources[1]);

        $views = File::allFiles(resource_path('views'));
        $this->assertNotEmpty($views);
        foreach ($views as $view) {
            $this->assertTrue(Str::startsWith($view->getRealPath(), $scanned), $view->getRelativePathname().' is under no @source of the theme');
        }
    }

    /** Every text colour reads on every ground it stands on, in both themes (WCAG AA). */
    public function testTextColoursHaveEnoughContrast(): void
    {
        $css = file_get_contents(base_path(self::THEME));
        foreach (['/^:root \{(.*?)^\}/ms', '/^:root\.dark \{(.*?)^\}/ms'] as $theme) {
            $this->assertSame(1, preg_match($theme, $css, $block));
            preg_match_all('/--z-([a-z0-9-]+): (#[0-9a-f]{6});/', $block[1], $found);
            // The dark theme keeps the light one's value where it sets none.
            $tokens = [...$tokens ?? [], ...array_combine($found[1], $found[2])];

            $pairs = [['on-brand', 'brand'], ['on-brand', 'brand-hover'], ['ink', 'track'], ['warn', 'warn-bg'], ['crit', 'crit-bg'], ['on-navy', 'navy'], ['on-navy-2', 'navy'], ['on-navy-warn', 'navy'], ['on-navy', 'topbar'], ['on-navy-2', 'topbar']];
            foreach (['ink', 'ink-2', 'ink-3', 'warn', 'crit'] as $text) {
                foreach (['ground', 'surface', 'tint'] as $ground) {
                    $pairs[] = [$text, $ground];
                }
            }
            foreach ($pairs as [$text, $ground]) {
                $ratio = $this->contrast($tokens[$text], $tokens[$ground]);
                $this->assertGreaterThanOrEqual(4.5, $ratio, "{$text} on {$ground} in {$theme}");
            }
        }
    }

    private function contrast(string $a, string $b): float
    {
        $luminance = function (string $hex): float {
            [$r, $g, $b] = array_map(function (string $part): float {
                $c = hexdec($part) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($hex, '#'), 2));

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        [$dark, $light] = [min($luminance($a), $luminance($b)), max($luminance($a), $luminance($b))];

        return ($light + 0.05) / ($dark + 0.05);
    }
}
