<x-filament::section :heading="__('zimam.logs.title')">
    <x-log-source :sources="$sources" />
    <livewire:log-viewer :source="$source" :site="$site->name" :key="'site-log-'.$source" />
</x-filament::section>
