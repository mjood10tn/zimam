{{-- One log source (§11.2). Following polls every 3 seconds. --}}
<div @if ($live) wire:poll.3s="poll" @endif>
    <div class="zimam-fields">
        <div class="zimam-field">
            <label for="log-search-{{ $this->getId() }}">{{ __('zimam.logs.search') }}</label>
            <x-filament::input.wrapper>
                <x-filament::input id="log-search-{{ $this->getId() }}" type="search" maxlength="200" wire:model.live.debounce.500ms="search" />
            </x-filament::input.wrapper>
        </div>
        @if ($this->isJournal())
            <div class="zimam-field">
                <label for="log-priority-{{ $this->getId() }}">{{ __('zimam.logs.priority') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="log-priority-{{ $this->getId() }}" wire:model.live="priority">
                        <option value="">{{ __('zimam.logs.priorities.all') }}</option>
                        @foreach (range(0, 7) as $p)
                            <option value="{{ $p }}">{{ __('zimam.logs.priorities.'.$p) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif
        @if ($archives !== [])
            <div class="zimam-field">
                <label for="log-archive-{{ $this->getId() }}">{{ __('zimam.logs.archive') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="log-archive-{{ $this->getId() }}" wire:model.live="archive">
                        <option value="">{{ __('zimam.logs.current') }}</option>
                        @foreach ($archives as $a)
                            <option value="{{ $a['name'] }}">{{ $a['name'] }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif
        @if ($archive === null && $search === '')
            <label class="zimam-choice">
                <x-filament::input.checkbox wire:model.live="follow" />
                {{ __('zimam.logs.follow') }}
            </label>
        @endif
    </div>

    @if ($error)
        <p class="zimam-error" role="alert">{{ $error }}</p>
    @endif

    {{-- A search may take 10 seconds. --}}
    <p role="status"><span class="zimam-said" wire:loading.delay wire:target="search,priority,archive,loadOlder">{{ __('zimam.logs.reading') }}</span></p>

    @if ($lines === [])
        <p class="zimam-quiet">{{ __('zimam.logs.empty') }}</p>
    @else
        <div @class(['zimam-log', 'zimam-log-still' => ! $live]) role="region" aria-label="{{ __('zimam.logs.source') }}" tabindex="0">
            <pre><code>@foreach ($lines as $line)<span wire:key="{{ $line['key'] }}">@if ($line['meta'] !== '')<span class="zimam-log-meta">{{ $line['meta'] }}</span> @endif{{ $line['text'] }}</span>@endforeach</code></pre>
            {{-- The column is reversed: this stands above the oldest line. --}}
            @if ($back !== null && $search === '')
                <x-filament::button color="gray" size="sm" wire:click="loadOlder">{{ __('zimam.logs.older') }}</x-filament::button>
            @endif
        </div>
    @endif

    @if ($stopped !== '')
        <p class="zimam-note">{{ __('zimam.logs.search_stopped.'.$stopped) }}</p>
    @endif
</div>
