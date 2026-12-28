{{--
    One request of an AI tool (v1.1.0, D6). Zimam writes all of it; the only
    text that may be an AI's stands in a box: those of ai.partials.change, and
    the name beside a field to type in. What
    the owner types is in no property and has no name or wire:model: it goes
    to the server only as approve()'s arguments.
--}}
@php
    use App\Mcp\Change;
    use App\Models\AgentJob;
    use App\Support\DisplayTime;

    $at = fn ($time): string => DisplayTime::format($time, 'j M Y, H:i');
@endphp
<x-filament-panels::page>
    <x-filament::section wire:key="sheet-facts">
        <x-fact-grid>
            <div>
                <dt>{{ __('zimam.ai.request.asked_by') }}</dt>
                {{-- The app chose its name: whatever it draws stays off the facts below. --}}
                <dd class="zimam-ai-name"><bdi>{{ $request->aiConnection?->name }}</bdi></dd>
            </div>
            @if ($site = $request->siteName())
                <div>
                    <dt>{{ __('zimam.ai.request.site') }}</dt>
                    <dd>{{ $site }}</dd>
                </div>
            @endif
            <div>
                <dt>{{ __('zimam.ai.request.asked_at') }}</dt>
                <dd>{{ $at($request->created_at) }}</dd>
            </div>
            @if ($open)
                <div>
                    <dt>{{ __('zimam.ai.request.ends_at') }}</dt>
                    <dd>{{ $at($request->expires_at) }}</dd>
                </div>
            @endif
        </x-fact-grid>
    </x-filament::section>

    @if (! $open)
        <x-filament::section wire:key="sheet-result" :heading="__('zimam.ai.request.result')">
            <div class="zimam-text" role="status">
                <p>{{ __('zimam.ai.request.state.'.$request->state()) }}</p>
                @if ($afterwards !== null)
                    {{-- The job's end, unless it went well, needs the owner. --}}
                    <p @class(['zimam-error' => in_array($request->agentJob->status, [AgentJob::FAILED, AgentJob::CANCELLED], true)])>{{ $afterwards }}</p>
                @endif
            </div>
            @if ($request->error !== null)
                <p class="zimam-error">{{ Change::visible($request->error) }}</p>
            @endif
            @if ($job = $this->jobUrl($request))
                <div><a class="zimam-link" href="{{ $job }}">{{ __('zimam.ai.request.job') }}</a></div>
            @endif
            @if ($tab = $this->siteTab($request))
                <div><a class="zimam-link" href="{{ $tab[0] }}">{{ $tab[1] }}</a></div>
            @endif
        </x-filament::section>
    @else
        @if ($changes !== [])
            <x-filament::section wire:key="sheet-changes" :heading="__('zimam.ai.request.changes')">
                <ul class="zimam-ai-changes">
                    @foreach ($changes as $change)
                        <li>@include('ai.partials.change')</li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @include('ai.partials.script-note', ['note' => $aiScript])

        @if ($notes !== [])
            <x-filament::section wire:key="sheet-notes" :heading="__('zimam.ai.request.good_to_know')">
                <ul class="zimam-list">
                    @foreach ($notes as $note)
                        <li>{{ $note->text }}</li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        <x-filament::section wire:key="sheet-decide" :heading="__('zimam.ai.request.decide')">
            {{-- Why the last press ran nothing, else why the next one couldn't. --}}
            @if ($errors->has('request'))
                <p class="zimam-ai-blocked" role="alert">{{ Change::visible($errors->first('request')) }}</p>
            @elseif ($reason !== null)
                <p class="zimam-ai-blocked"><strong>{{ __('zimam.ai.request.cant_run') }}.</strong> {{ Change::visible($reason) }}</p>
            @endif
            {{-- Beside any other reason: the next press approves the list that is new here. --}}
            @if ($changed && $errors->first('request') !== __('zimam.ai.request.changed'))
                <p class="zimam-ai-blocked" role="alert">{{ __('zimam.ai.request.changed') }}</p>
            @endif

            @if ($shown === null)
                <div class="zimam-buttons">
                    <x-filament::button color="gray" wire:click="refuse">{{ __('zimam.ai.request.refuse') }}</x-filament::button>
                </div>
            @else
                <form
                    method="POST"
                    x-data="{
                        sent: false,
                        async send() {
                            if (this.sent) return
                            this.sent = true
                            const password = this.$refs.password.value
                            this.$refs.password.value = ''
                            const typed = Object.fromEntries([...this.$root.querySelectorAll('[data-typed]')].map((field) => [field.dataset.typed, field.value]))
                            try {
                                await this.$wire.approve(password, typed)
                            } finally {
                                this.sent = false
                                this.$nextTick(() => this.$refs.password?.focus())
                            }
                        },
                    }"
                    x-on:submit.prevent="send()"
                >
                    @if ($typed !== [])
                        <div class="zimam-text">
                            <p id="typing-hint">{{ __('zimam.ai.request.typed') }}</p>
                        </div>
                        {{-- wire:ignore keeps what is typed here through a wrong password; the server's answer never holds it. --}}
                        <div wire:ignore class="zimam-ai-typed">
                            @foreach ($typed as $name)
                                <div class="zimam-field">
                                    <label for="typed-{{ $name }}">{{ __('zimam.ai.request.value_for') }} <code class="zimam-code" dir="ltr">{{ Change::visible($name) }}</code></label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input type="text" id="typed-{{ $name }}" data-typed="{{ $name }}" required autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="typing-hint" />
                                    </x-filament::input.wrapper>
                                </div>
                            @endforeach
                        </div>
                        @if ($errors->has('typed'))
                            <p class="zimam-error" role="alert">{{ implode("\n", $errors->get('typed')) }}</p>
                        @endif
                    @endif

                    <div class="zimam-connect-password">
                        <label for="password">{{ __('zimam.ai.request.password') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('password')">
                            <x-filament::input
                                type="password"
                                id="password"
                                x-ref="password"
                                autocomplete="current-password"
                                required
                                :aria-invalid="$errors->has('password') ? 'true' : null"
                                :aria-describedby="$errors->has('password') ? 'password-error' : null"
                            />
                        </x-filament::input.wrapper>
                        @error('password')
                            <p id="password-error" class="zimam-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="zimam-buttons">
                        <x-filament::button color="gray" wire:click="refuse">{{ __('zimam.ai.request.refuse') }}</x-filament::button>
                        <x-filament::button type="submit" :color="$danger ? 'danger' : 'primary'" x-bind:disabled="sent">{{ __('zimam.ai.request.approve') }}</x-filament::button>
                    </div>
                </form>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
