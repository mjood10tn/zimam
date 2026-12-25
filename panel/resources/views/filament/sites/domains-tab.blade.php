{{-- A site's Domains tab (v0.9.0, D1): the main domain, the extra ones, and what the extra ones do. --}}
<div class="zimam-stack" @if ($site->hasUnfinishedJob()) wire:poll.5s="mountedActions.length || $refresh()" @endif>
    <x-filament::section :heading="__('zimam.domains.heading')" :description="__('zimam.domains.lede', ['max' => \App\Models\Site::MAX_ALIASES])">
        <ul>
            <li class="zimam-row">
                <span class="zimam-row-name">{{ $main }}</span>
                <span class="zimam-count">{{ __('zimam.domains.main') }}</span>
            </li>
            @foreach ($aliases as $alias)
                <li wire:key="alias-{{ $alias }}" class="zimam-row">
                    <span class="zimam-row-name">{{ $alias }}</span>
                    {{ ($this->removeAction)(['domain' => $alias]) }}
                    <div class="zimam-row-sub">{{ $site->redirect_aliases ? __('zimam.domains.redirects', ['main' => $main]) : __('zimam.domains.serves') }}</div>
                </li>
            @endforeach
        </ul>
        @if ($aliases === [])
            <p class="zimam-quiet">{{ __('zimam.domains.none') }}</p>
        @endif

        <div class="zimam-buttons">
            {{ $this->addAction }}
            @if ($this->addWwwAction->isVisible())
                {{ $this->addWwwAction }}
            @endif
        </div>

        @if ($blocker = $site->jobBlocker())
            <p class="zimam-note">{{ $blocker }}</p>
        @endif
        @if ($site->last_error)
            <p class="zimam-error">{{ $site->last_error }}</p>
        @endif
    </x-filament::section>

    @if ($aliases !== [])
        <x-filament::section :heading="__('zimam.domains.mode.label')">
            <fieldset wire:key="redirect-{{ $this->redirectClicks }}" @disabled($site->hasUnfinishedJob() || ! app(\App\Agent\AgentHealth::class)->isReachable())>
                <legend class="sr-only">{{ __('zimam.domains.mode.label') }}</legend>
                <label class="zimam-choice">
                    <x-filament::input.radio name="redirect" value="1" :checked="$site->redirect_aliases" wire:click="setRedirect(true)" />
                    {{ __('zimam.domains.mode.redirect', ['main' => $main]) }}
                </label>
                <label class="zimam-choice">
                    <x-filament::input.radio name="redirect" value="0" :checked="! $site->redirect_aliases" wire:click="setRedirect(false)" />
                    {{ __('zimam.domains.mode.serve') }}
                </label>
            </fieldset>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
