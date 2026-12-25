<?php

namespace Tests\Feature\Platform;

use Tests\TestCase;

/** The Blade components the redesigned pages share, in each of their states. */
final class SharedPiecesTest extends TestCase
{
    /** Without a title the headline is the page's only h1; with one, the page's name is. */
    public function testPageOpening(): void
    {
        $this->blade('<x-page-opening headline="No warnings." lede="Nothing needs your attention."><x-slot:issued>Issued 03:41</x-slot:issued></x-page-opening>')
            ->assertSee('<h1 class="zimam-headline">No warnings.</h1>', false)
            ->assertSeeInOrder(['aria-live="polite"', 'Nothing needs your attention.', 'Issued 03:41'], false)
            ->assertDontSee('zimam-opening-side', false);

        $this->blade('<x-page-opening title="Monitoring" headline="No warnings.">Readings</x-page-opening>')
            ->assertSee('<h1 class="zimam-opening-title">Monitoring</h1>', false)
            ->assertSee('<p class="zimam-headline">No warnings.</p>', false)
            ->assertDontSee('zimam-lede', false)
            ->assertDontSee('zimam-issued', false)
            ->assertSeeInOrder(['zimam-opening-side', 'Readings'], false);
    }

    /** The value is cut, not rounded, so a disk at 85.6% shows 85% as it does in its warning, and is still over. */
    public function testMeter(): void
    {
        $this->blade('<x-meter label="Memory" :value="41.9" :limit="90" note="2.3 of 3.8 GB available" />')
            ->assertSee(['Memory', '41%', '2.3 of 3.8 GB available', 'Limit 90%', 'width: 41%', 'inset-inline-start: 90%'])
            ->assertDontSee('zimam-over', false);

        $this->blade('<x-meter label="Disk /" :value="85.6" :limit="85" />')
            ->assertSee('zimam-over', false)
            ->assertSee(['85%', 'Over the limit of 85%']);

        $this->blade('<x-meter label="CPU" :value="12" />')
            ->assertDontSee('zimam-meter-note', false)
            ->assertDontSee('inset-inline-start', false);
    }

    public function testMeterWithoutACurrentValue(): void
    {
        $this->blade('<x-meter label="CPU" :value="null" />')
            ->assertSee('Measuring…')
            ->assertDontSee('width:', false);

        // Nothing is being measured while the agent is down.
        $this->blade('<x-meter label="CPU" :value="null" stale />')->assertSee('—')->assertDontSee('Measuring…');

        $this->blade('<x-meter label="Memory" :value="41" stale />')
            ->assertSee('zimam-stale', false)
            ->assertSee('<s>41%</s>', false);
    }

    public function testFactGrid(): void
    {
        $this->blade('<x-fact-grid :rows="[[\'Nginx\', \'1.28.3\'], [\'PHP\', \'<8.5>\']]" />')
            ->assertSee('<dt>Nginx</dt>', false)
            ->assertSee('<dd>1.28.3</dd>', false)
            ->assertSee('<dd>&lt;8.5&gt;</dd>', false)
            ->assertDontSee('zimam-stale', false);

        $this->blade('<x-fact-grid :rows="[[\'Nginx\', \'1.28.3\']]" stale />')->assertSee('zimam-stale', false);

        $this->blade('<x-fact-grid :rows="[[\'Valkey\', \'Stopped\', \'critical\']]" />')
            ->assertSee('<dd><span class="zimam-word zimam-word-critical">Stopped</span></dd>', false);
    }

    public function testStatusRow(): void
    {
        $this->blade('<x-status-row name="Backup plan nightly" href="/admin/jobs" age="04:00" state="Failed" severity="critical">Disk full</x-status-row>')
            ->assertSee('<a class="zimam-row-name" href="/admin/jobs">Backup plan nightly</a>', false)
            ->assertSee('<span class="zimam-age">04:00</span>', false)
            ->assertSeeInOrder(['zimam-word zimam-word-critical', 'Failed', 'Disk full'], false);

        // Without an age, the state takes the age's column and no second line is drawn.
        $this->blade('<x-status-row name="nginx.service" state="Active" />')
            ->assertSee('<span class="zimam-row-name">nginx.service</span>', false)
            ->assertSee('Active')
            ->assertDontSee('zimam-row-sub', false)
            ->assertDontSee('zimam-word-', false);
    }

    public function testStatusRowStaleAndPending(): void
    {
        $this->blade('<x-status-row name="shop" age="03:41" stale />')
            ->assertSee('zimam-stale', false)
            ->assertSee('<span class="zimam-age"><s>03:41</s></span>', false);

        $this->blade('<x-status-row name="blog" state="Setting up" pending />')->assertSee('zimam-pending', false);
    }

    /** A page's own note (the SSH settings, a site's workers) has no key; its detail is in view from the start. */
    public function testNoteWithoutAKeyShowsItsDetail(): void
    {
        $note = ['severity' => 'warning', 'title' => 'Settings not read', 'detail' => 'Saving may change them.', 'at' => ''];

        $html = view('filament.widgets.warning-list', ['warnings' => [$note]])->render();

        $this->assertStringContainsString('<p class="zimam-detail zimam-detail-shown">Saving may change them.</p>', $html);
        $this->assertStringNotContainsString('<details', $html);
        $html = view('filament.widgets.warning-list', ['warnings' => [['key' => 'memory'] + $note]])->render();
        $this->assertMatchesRegularExpression('/<details class="zimam-details"(?![^>]* open)/', $html);
    }
}
