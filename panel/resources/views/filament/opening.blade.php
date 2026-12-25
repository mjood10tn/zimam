@php
    use App\Models\Domain;
@endphp

{{-- A resource page's opening, in the place of Filament's header (Page::getHeader()), with the actions that belong in it. --}}
<x-page-opening wire:poll.10s :headline="$headline" :lede="$lede" :back="$back ?? null">
    @isset($address)
        <x-slot:issued>
            <a class="zimam-link" href="{{ $address->url() }}" target="_blank" rel="noopener noreferrer" title="{{ $address->primaryDomain?->hostname }}">{{ Domain::short((string) $address->primaryDomain?->hostname, 60) }}</a>
        </x-slot:issued>
    @endisset
    @if ($actions !== [])
        <div class="zimam-opening-action">
            @foreach ($actions as $action)
                {{ $action }}
            @endforeach
        </div>
    @endif
</x-page-opening>
