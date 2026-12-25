{{-- The Server security page's firewall rules (R06-D3). --}}
<x-filament::section
    id="firewall"
    :heading="__('zimam.server_security.firewall.heading')"
    :description="match ($active) {
        true => __('zimam.server_security.firewall.active'),
        false => __('zimam.server_security.firewall.inactive'),
        null => __('zimam.server_security.firewall.stale'),
    }"
>
    <x-slot name="afterHeader">{{ $this->addAction }}</x-slot>

    {{ $this->table }}

    <div>
        <h3 class="zimam-subhead">{{ __('zimam.server_security.firewall.external.heading') }}</h3>
        @if ($external === [])
            <p class="zimam-quiet">{{ __('zimam.server_security.firewall.external.none') }}</p>
        @else
            <ul class="zimam-list">
                @foreach ($external as $rule)
                    <li>
                        {{ __('zimam.server_security.firewall.external.row', ['action' => $rule['action'], 'proto' => $rule['proto'], 'port' => $rule['port'], 'from' => $rule['from']]) }}
                        @if ($rule['ipv6'])
                            {{ __('zimam.server_security.firewall.external.v6') }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament::section>
