{{-- A site's Domains tab (v0.9.0, D1): the main domain, the extra ones, and what the extra ones do. --}}
<div class="zimam-stack">
    <x-filament::section :heading="__('zimam.domains.heading')" :description="__('zimam.domains.lede', ['max' => \App\Filament\Resources\SiteResource\Pages\DomainsTab::MAX_ALIASES])">
        <ul class="grid gap-2 text-sm">
            <li class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-medium">{{ $main }}</span>
                <span class="text-gray-500 dark:text-gray-400">{{ __('zimam.domains.main') }}</span>
            </li>
            @foreach ($aliases as $alias)
                <li wire:key="alias-{{ $alias }}" class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium">{{ $alias }}</span>
                    <span class="flex items-center gap-3">
                        <span class="text-gray-500 dark:text-gray-400">
                            {{ $site->redirect_aliases ? __('zimam.domains.redirects', ['main' => $main]) : __('zimam.domains.serves') }}
                        </span>
                        {{ ($this->removeAction)(['domain' => $alias]) }}
                    </span>
                </li>
            @endforeach
            @if ($aliases === [])
                <li class="text-gray-500 dark:text-gray-400">{{ __('zimam.domains.none') }}</li>
            @endif
        </ul>

        <div class="mt-4 flex flex-wrap gap-2">
            {{ $this->addAction }}
            {{ $this->addWwwAction }}
        </div>

        @if ($site->last_error)
            <p class="mt-3 text-sm text-danger-600 dark:text-danger-400">{{ $site->last_error }}</p>
        @endif
    </x-filament::section>

    @if ($aliases !== [])
        <x-filament::section :heading="__('zimam.domains.mode.label')">
            <fieldset wire:key="redirect-{{ $this->redirectClicks }}" class="grid gap-2 text-sm" @disabled($site->hasUnfinishedJob())>
                <label class="flex items-center gap-2">
                    <input type="radio" name="redirect" value="1" @checked($site->redirect_aliases) wire:click="setRedirect(true)">
                    {{ __('zimam.domains.mode.redirect', ['main' => $main]) }}
                </label>
                <label class="flex items-center gap-2">
                    <input type="radio" name="redirect" value="0" @checked(! $site->redirect_aliases) wire:click="setRedirect(false)">
                    {{ __('zimam.domains.mode.serve') }}
                </label>
            </fieldset>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
