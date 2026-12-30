{{-- The Server security page's SSH settings (R06-D4). --}}
<x-filament::section id="ssh" :heading="__('zimam.server_security.ssh.heading')" :description="__('zimam.server_security.ssh.lede')">
    <form wire:submit.prevent class="zimam-settings">
        @if ($status === null)
            @include('filament.widgets.warning-list', ['warnings' => [[
                'severity' => 'warning',
                'title' => __('zimam.server_security.ssh.unknown_title'),
                'detail' => __('zimam.server_security.ssh.unknown'),
                'at' => '',
            ]]])
        @endif

        @if (($files = $this->unshownFiles()) !== [])
            <p class="zimam-quiet break-words">{{ __('zimam.server_security.ssh.unshown', ['files' => implode(', ', $files)]) }}</p>
        @endif

        {{ $this->form }}

        <div>{{ $this->saveAction }}</div>
    </form>

    <x-filament-actions::modals />
</x-filament::section>
