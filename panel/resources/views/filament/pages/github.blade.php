{{--
    The GitHub connection (v1.2.0): the accounts as they are stored, then what
    GitHub says of them, which load() fetches once the page is on screen.
--}}
@php
    use App\Models\GithubConnection;
    use App\Support\DisplayTime;
@endphp
<x-filament-panels::page>
    @if ($connections->isNotEmpty())
        <x-filament::section wire:key="sheet-accounts" wire:init="load" :heading="__('zimam.github.accounts')">
            <x-slot name="afterHeader">
                <x-filament::button color="gray" wire:click="load">{{ __('zimam.github.check') }}</x-filament::button>
            </x-slot>
            <p role="status" class="sr-only"><span wire:loading wire:target="load">{{ __('zimam.github.asking') }}</span></p>
            <ul class="zimam-entries">
                @foreach ($connections as $connection)
                    @php
                        $said = $live[$connection->id] ?? null;
                        $error = $said['error'] ?? null;
                        $status = ($said['refused'] ?? false) ? 'refused' : $connection->status();
                    @endphp
                    <li wire:key="account-{{ $connection->id }}">
                        <h3>{{ $connection->account_login }}</h3>
                        <x-fact-grid :stale="$error !== null">
                            <div>
                                <dt>{{ __('zimam.github.status') }}</dt>
                                <dd><span @class(['zimam-word', 'zimam-word-warning' => $status !== GithubConnection::CONNECTED])>{{ __("zimam.github.statuses.{$status}") }}</span></dd>
                            </div>
                            @if ($status === GithubConnection::CONNECTED)
                                <div>
                                    <dt>{{ __('zimam.github.repositories') }}</dt>
                                    <dd>
                                        @if (isset($said['count']))
                                            {{ trans_choice("zimam.github.repositories_count.{$connection->repository_selection}", $said['count'], ['count' => $said['count']]) }}
                                        @else
                                            {{ __("zimam.github.repositories_unknown.{$connection->repository_selection}") }}
                                        @endif
                                    </dd>
                                </div>
                            @endif
                            <div>
                                <dt>{{ __('zimam.github.app') }}</dt>
                                <dd><a class="zimam-link" href="{{ $connection->appUrl() }}" target="_blank" rel="noopener noreferrer">{{ $connection->slug }}</a></dd>
                            </div>
                            <div>
                                <dt>{{ __('zimam.github.checked') }}</dt>
                                <dd>
                                    <span wire:loading.remove wire:target="load">
                                        @if ($connection->checked_at === null)
                                            {{ __('zimam.github.never') }}
                                        @elseif ($error !== null)
                                            <s>{{ DisplayTime::format($connection->checked_at, 'j M Y, H:i') }}</s>
                                        @else
                                            {{ DisplayTime::format($connection->checked_at, 'j M Y, H:i') }}
                                        @endif
                                    </span>
                                    <span wire:loading wire:target="load">{{ __('zimam.github.asking') }}</span>
                                </dd>
                            </div>
                        </x-fact-grid>
                        @if ($error !== null)
                            <p role="status" class="zimam-note">{{ $error }}</p>
                        @endif
                        @if ($status !== GithubConnection::CONNECTED)
                            <div class="zimam-text zimam-quiet">
                                <p>{{ __("zimam.github.explained.{$status}", ['account' => $connection->account_login]) }}</p>
                            </div>
                        @endif
                        <div class="zimam-buttons">
                            @if ($connection->isInstalled())
                                <x-filament::button tag="a" color="gray" :href="$connection->manageUrl()" target="_blank" rel="noopener noreferrer" :aria-label="__('zimam.github.manage_label', ['account' => $connection->account_login])">{{ __('zimam.github.manage') }}</x-filament::button>
                            @elseif ($connection->awaitsInstallation())
                                <x-filament::button tag="a" :color="$connection->id === $next ? 'primary' : 'gray'" :href="$connection->installUrl()" :aria-label="__('zimam.github.continue_label', ['account' => $connection->account_login])">{{ __('zimam.github.continue') }}</x-filament::button>
                            @else
                                {{ ($this->connectAction)(['connection' => $connection->id]) }}
                            @endif
                            {{ ($this->disconnectAction)(['connection' => $connection->id]) }}
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section wire:key="sheet-connect" :heading="__($connections->isEmpty() ? 'zimam.github.connect.heading' : 'zimam.github.connect.another')">
        <div class="zimam-text">
            <p>{{ __('zimam.github.connect.what') }}</p>
            <p>{{ __('zimam.github.connect.only_select') }}</p>
        </div>
        <div class="zimam-buttons">{{ $this->connectAction }}</div>
        @if ($blocker !== null)
            <p class="zimam-note">{{ $blocker }}</p>
        @endif
    </x-filament::section>

    {{-- Takes the browser to GitHub with the manifest: GitHub accepts it only as a posted form. --}}
    <form method="post" wire:ignore x-data x-on:github-manifest.window="$el.action = $event.detail.url; $el.elements.manifest.value = $event.detail.manifest; $el.submit()">
        <input type="hidden" name="manifest">
    </form>
</x-filament-panels::page>
