{{--
    An AI tool chose the code that runs beside this site's .env (v1.1.0, D7):
    the repository and the whole script, until the owner says that they have
    read them. Below it, what the site's deploys ran before. For a component
    with ChecksAiScript, whose aiScriptNote() is $note. The text in the boxes
    may be the AI tool's own.
--}}
@if ($note['code'] !== [])
    <x-filament::section wire:key="ai-script-note" :heading="__('zimam.ai.script_check.heading')">
        <div class="zimam-text">
            <p><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __('zimam.ai.script_note') }}</p>
            @if (in_array($note['outcome'], ['changed', 'same_time'], true))
                <p class="zimam-error" role="alert">{{ __("zimam.ai.script_check.{$note['outcome']}") }}</p>
            @endif
        </div>
        <ul class="zimam-ai-changes">
            @foreach ($note['code'] as $change)
                <li>@include('ai.partials.change')</li>
            @endforeach
        </ul>
        @if ($note['ran'])
            <div class="zimam-text">
                <p><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __('zimam.ai.script_check.ran') }}</p>
                @if ($note['earlier'] !== [])
                    <p>{{ __('zimam.ai.script_check.earlier') }}</p>
                @endif
            </div>
            @if ($note['earlier'] !== [])
                <ol class="zimam-ai-changes">
                    @foreach ($note['earlier'] as $code)
                        <li>
                            @foreach ($code as $change)
                                @include('ai.partials.change')
                            @endforeach
                        </li>
                    @endforeach
                </ol>
            @endif
            @if ($note['more'] > 0)
                <div class="zimam-text">
                    <p>{{ trans_choice('zimam.ai.script_check.more', $note['more']) }} <a class="zimam-link" href="{{ $note['jobs'] }}">{{ __('zimam.ai.script_check.jobs') }}</a></p>
                </div>
            @endif
        @endif
        <div class="zimam-buttons">
            <x-filament::button type="button" color="gray" wire:click="checkedAiScript" :disabled="$note['busy']">{{ __('zimam.ai.script_check.button') }}</x-filament::button>
        </div>
        @if ($note['busy'])
            <p class="zimam-note">{{ __('zimam.sites.busy') }}</p>
        @endif
    </x-filament::section>
@elseif ($note['outcome'] === 'done')
    {{-- The pressed button is gone, so the focus goes to what it did. --}}
    <p wire:key="ai-script-checked" class="zimam-text" role="status" tabindex="-1" x-data x-init="$el.focus()">{{ __('zimam.ai.script_check.done') }}</p>
@endif
