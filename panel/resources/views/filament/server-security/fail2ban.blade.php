{{-- The Server security page's fail2ban (R06-D5). --}}
<x-filament::section
    id="fail2ban"
    :heading="__('zimam.server_security.fail2ban.heading')"
    :description="match (true) {
        $status === null => __('zimam.server_security.fail2ban.unknown'),
        ! $status['installed'] => __('zimam.server_security.fail2ban.not_installed'),
        ! $status['running'] => __('zimam.server_security.fail2ban.stopped'),
        default => __('zimam.server_security.fail2ban.running'),
    }"
>
    <div class="zimam-stack">
        @if ($this->cloudflareNote())
            <p class="zimam-quiet">{{ __('zimam.server_security.fail2ban.cloudflare_note') }}</p>
        @endif

        @if ($status !== null && $status['running'])
            <div>
                <h3 class="zimam-subhead">{{ __('zimam.server_security.fail2ban.banned.heading') }}</h3>
                @php($bans = collect($status['jails'])->flatMap(fn (array $j): array => array_map(fn (array $b): array => $b + ['jail' => $j['name']], $j['banned'])))
                @foreach ($status['jails'] as $jail)
                    @if (($jail['total'] ?? 0) > count($jail['banned']))
                        <p class="zimam-quiet">
                            {{ __('zimam.server_security.fail2ban.banned.newest', ['jail' => __('zimam.server_security.fail2ban.jails.'.$jail['name']), 'total' => \Illuminate\Support\Number::format($jail['total']), 'shown' => count($jail['banned'])]) }}
                        </p>
                    @endif
                @endforeach
                @if ($bans->isEmpty())
                    <p class="zimam-quiet">{{ __('zimam.server_security.fail2ban.banned.none') }}</p>
                @else
                    <ul class="zimam-list">
                        @foreach ($bans as $ban)
                            <li wire:key="ban-{{ $ban['jail'] }}-{{ $ban['address'] }}" class="zimam-list-action">
                                <span>
                                    {{ $ban['address'] }} · {{ __('zimam.server_security.fail2ban.jails.'.$ban['jail']) }} ·
                                    {{ __('zimam.server_security.fail2ban.banned.until', ['time' => \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::parse($ban['until']), 'j M H:i')]) }}
                                </span>
                                {{ ($this->unbanAction)(['jail' => $ban['jail'], 'address' => $ban['address']]) }}
                            </li>
                        @endforeach
                    </ul>
                @endif
                <div class="zimam-buttons">{{ $this->unbanAddressAction }}</div>
            </div>
        @endif

        <form wire:submit.prevent class="zimam-settings">
            {{ $this->form }}

            <div>{{ $this->saveAction }}</div>
        </form>
    </div>

    <x-filament-actions::modals />
</x-filament::section>
