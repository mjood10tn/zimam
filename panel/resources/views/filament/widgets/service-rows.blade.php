{{-- One row a unit, with its state in a word; amber or red only for a problem. --}}
<ul class="zimam-units">
    @foreach ($services as $service)
        <x-status-row
            wire:key="unit-{{ $service['unit'] }}"
            :name="$service['unit']"
            :state="$service['state']"
            :severity="$service['active'] ? null : ($service['failed'] ? 'critical' : 'warning')"
            :stale="$stale"
        />
    @endforeach
</ul>
