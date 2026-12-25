{{-- The Node.js page's rare changes: both remove the installed Node.js. --}}
<x-filament::section :heading="__('zimam.node.rare')">
    <div class="zimam-buttons">
        {{-- {{ $action }} renders a hidden action as a disabled button. --}}
        @if ($this->changeAction->isVisible())
            {{ $this->changeAction }}
        @endif
        {{ $this->uninstallAction }}
    </div>
</x-filament::section>
