{{-- Notifications: the channels, then the email server that email channels need. --}}
<x-filament-panels::page>
    <x-filament::section :heading="__('zimam.notify.channels')">
        <x-slot name="afterHeader">{{ $this->addAction }}</x-slot>

        {{ $this->table }}
    </x-filament::section>

    <x-filament::section :heading="__('zimam.notify.smtp.label')">
        <p @class(['zimam-quiet' => ! $emailStuck, 'zimam-word zimam-word-warning' => $emailStuck])>
            {{ $host === '' ? __('zimam.notify.smtp.none') : __('zimam.notify.smtp.using', ['host' => $host]) }}
        </p>
        <div class="zimam-buttons">{{ $this->smtpAction }}</div>
    </x-filament::section>
</x-filament-panels::page>
