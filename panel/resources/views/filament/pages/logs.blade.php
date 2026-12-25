<x-filament-panels::page>
    <x-filament::section>
        <x-log-source :sources="$sources" />
        <livewire:log-viewer :source="$source" :key="'log-'.$source" />
    </x-filament::section>
</x-filament-panels::page>
