@props(['sources'])

{{-- Which log the viewer below it shows, on the Logs page and a site's Logs tab. --}}
<div class="zimam-field">
    <label for="log-source">{{ __('zimam.logs.source') }}</label>
    <x-filament::input.wrapper>
        <x-filament::input.select id="log-source" wire:model.live="source">
            @foreach ($sources as $id => $label)
                <option value="{{ $id }}">{{ $label }}</option>
            @endforeach
        </x-filament::input.select>
    </x-filament::input.wrapper>
</div>
