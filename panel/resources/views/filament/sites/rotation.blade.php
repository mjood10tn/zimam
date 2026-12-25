{{--
    The new password of a site's service user, shown once, and writing it to .env. Shared by the Database and
    Cache tabs; $lang names the language group. The password is in no request but the one that made it, and the
    one that writes it to .env. $envFields may name a view with more fields for the .env write.
--}}
<div>
    @if ($rotationFailure !== null)
        <p class="zimam-error" role="alert">{{ $rotationFailure }}</p>
    @endif

    @if ($rotationKey !== null)
        {{-- Polls only while the job runs; the poll's responses carry no password. --}}
        <div wire:key="rotation-{{ $rotationKey }}" @if ($pending) wire:poll.3s="refreshRotation" @endif class="zimam-once">
            <p role="status">{{ $rotationDone ? __("zimam.{$lang}.rotate.ready") : __("zimam.{$lang}.rotate.pending") }}</p>
            {{--
                The password is rendered only in the response that made it. wire:ignore keeps the
                browser's copy through later requests, whose HTML has none; it is hidden until the job
                has succeeded, and goes back to the server only as writeEnv()'s argument. No name and no
                wire:model, so neither a form post nor the component's state carries it.
            --}}
            <div wire:ignore x-data>
                <label class="zimam-field" x-show="$wire.rotationDone" x-cloak>
                    <span>{{ __("zimam.{$lang}.rotate.password") }}</span>
                    <input id="service-password-{{ $rotationKey }}" type="text" readonly spellcheck="false" autocomplete="off" value="{{ $password ?? '' }}" class="zimam-editor">
                    <span>{{ __("zimam.{$lang}.rotate.once") }}</span>
                </label>
            </div>
            @if ($rotationDone)
                <p>{{ __("zimam.{$lang}.write_env.help") }}</p>
                @isset($envFields)
                    @include($envFields)
                @endisset
            @endif
            @if ($envWritten)
                <p role="status">{{ __("zimam.{$lang}.write_env.written") }}</p>
            @endif
            <div class="zimam-buttons">
                @if ($rotationDone)
                    <x-filament::button x-data x-on:click="$wire.writeEnv(document.getElementById('service-password-{{ $rotationKey }}').value)" :disabled="$envWritten">
                        {{ __("zimam.{$lang}.write_env.label") }}
                    </x-filament::button>
                @endif
                <x-filament::button color="gray" wire:click="closeRotation">
                    {{ __("zimam.{$lang}.rotate.done") }}
                </x-filament::button>
            </div>
        </div>
    @else
        <div class="zimam-buttons">{{ $this->rotateAction }}</div>
    @endif
</div>
