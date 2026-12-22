{{-- After a panel restore or its undo (v0.9.0, D7). --}}
<div>
    @if ($restore !== null)
        <x-filament::section role="status" class="mt-5">
            <p class="text-sm">
                {{ trans_choice('zimam.backups.panel_restore.banner.'.($restore['undo'] ? 'undone' : 'restored'), count($restore['changes']), ['backup' => $restore['backup'], 'date' => $date]) }}
                {{ $this->undoAction }}
            </p>
            @if ($restore['changes'] !== [])
                <ul class="list-disc ps-5 text-sm">
                    @foreach ($restore['changes'] as $change)
                        <li>{{ $change }}</li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
