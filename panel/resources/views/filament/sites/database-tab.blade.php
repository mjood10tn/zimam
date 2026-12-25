{{-- A site's Database tab: its databases and MySQL user. The new password is in no request but the one that made it, and the one that writes it to .env. --}}
@php
    use App\Models\Database;
    use App\Support\DisplayTime;
@endphp

<div class="zimam-stack">
    <x-filament::section :heading="__('zimam.databases.tab.heading')" :description="__('zimam.databases.tab.help')">
        <x-slot name="afterHeader">
            <a href="{{ \App\Filament\Pages\Databases::getUrl() }}" class="zimam-link">{{ __('zimam.databases.tab.manage') }}</a>
        </x-slot>

        @if (! $installed)
            <p class="zimam-quiet">{{ __('zimam.databases.not_installed') }}</p>
        @elseif ($databases->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.databases.tab.none') }}</p>
        @else
            <ul>
                @foreach ($databases as $database)
                    {{-- The size stands in the trailing column; a state only when it isn't the usual one. --}}
                    <x-status-row
                        wire:key="database-{{ $database->id }}"
                        :name="$database->name"
                        :age="\App\Support\Bytes::format($database->size_bytes)"
                        :state="$database->status === Database::ACTIVE ? null : __('zimam.databases.status.'.$database->status)"
                        :severity="$database->status === Database::FAILED ? 'critical' : null"
                        :pending="in_array($database->status, [Database::CREATING, Database::DROPPING], true)"
                    />
                @endforeach
            </ul>
            <p class="zimam-note">{{ __('zimam.databases.sizes_note') }}</p>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('zimam.databases.tab.user')">
        <div class="zimam-text">
            <p>
                <strong>{{ \App\Models\SiteCredential::usernameFor($site->name) }}</strong>
                ·
                @if ($credential?->rotated_at)
                    {{ __('zimam.databases.tab.rotated', ['time' => DisplayTime::format($credential->rotated_at, 'j M Y, H:i')]) }}
                @else
                    {{ __('zimam.databases.tab.user_never') }}
                @endif
            </p>
            <p>{{ __('zimam.databases.tab.host') }}</p>
        </div>

        @include('filament.sites.rotation', ['lang' => 'databases', 'envFields' => 'filament.sites.database-env-fields'])
    </x-filament::section>

    <x-filament-actions::modals />
</div>
