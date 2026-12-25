{{-- The new destination's keys in the add dialog, from its sealed state; gone once the destination is sent. --}}
@if ($keys !== null)
    <div class="zimam-text">
        @include('filament.backups.key-fields', ['keys' => $keys, 'id' => 'new'])
        <p class="zimam-quiet">{{ __('zimam.backups.destinations.add.once') }}</p>
    </div>
@endif
