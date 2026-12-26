{{-- A site's Environment tab (R02-D10). It never polls: the .env is in no request but the one that reads it and the one that saves it. --}}
<div class="zimam-stack">
    @include('ai.partials.script-note', ['note' => $aiScript])

    <x-filament::section :heading="__('zimam.environment.heading')" :description="__('zimam.environment.help')">
        @if ($revealed)
            <form wire:key="env-editor-{{ $editorKey }}" x-data x-on:submit.prevent="$wire.save($refs.content.value)" class="zimam-text">
                @if ($missing)
                    <p>{{ __('zimam.environment.missing') }}</p>
                @endif
                {{--
                    The content is rendered only in the response that read it. wire:ignore keeps the browser's
                    copy, and what is typed into it, through later requests, whose HTML has no content; it
                    goes back only as save()'s argument. No name and no wire:model, so neither a form post
                    nor the component's state ever carries it. The newline after the tag keeps a leading
                    blank line: the parser drops the first one.
                --}}
                <label wire:ignore class="zimam-field">
                    <span>{{ __('zimam.environment.field') }}</span>
                    <textarea x-ref="content" rows="20" spellcheck="false" autocomplete="off" autocapitalize="off" class="zimam-editor">
{{ $content ?? '' }}</textarea>
                </label>
                <p>{{ __('zimam.environment.limit', ['max' => \App\Agent\Commands\SiteEnvWrite::MAX_BYTES]) }} {{ __('zimam.environment.line_endings') }}</p>
                @error('content')
                    <p class="zimam-error" role="alert">{{ $message }}</p>
                @enderror
                <div class="zimam-buttons">
                    <x-filament::button type="submit" :disabled="$site->hasUnfinishedJob() || ! app(\App\Agent\AgentHealth::class)->isReachable()">
                        {{ __('zimam.environment.save') }}
                    </x-filament::button>
                    <x-filament::button color="gray" wire:click="cancel">
                        {{ __('zimam.environment.cancel') }}
                    </x-filament::button>
                </div>
                @if ($blocker = $site->jobBlocker())
                    <p class="zimam-note">{{ $blocker }}</p>
                @endif
            </form>
        @else
            <div class="zimam-text">
                <p>{{ __('zimam.environment.hidden') }}</p>
                @if ($readError !== null)
                    <p class="zimam-error">{{ $readError }}</p>
                @endif
            </div>
            <div class="zimam-buttons">{{ $this->revealAction }}</div>
        @endif
    </x-filament::section>

    <x-filament-actions::modals />
</div>
