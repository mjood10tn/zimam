{{--
    AI access (v1.1.0, D1, D2): the switch, then while it is on the address and
    how to give it to a tool, then the connected tools, and last what they may do
    without asking. An app chose its name and the host it returns to, so both
    stand apart from the text around them.
--}}
@php
    use App\Filament\Pages\AiRequestPage;
    use App\Mcp\Access;
    use App\Mcp\Row;
    use App\Support\DisplayTime;
    use Filament\Support\Icons\Heroicon;

    $at = fn ($time): string => DisplayTime::format($time, 'j M Y, H:i');
@endphp
<x-filament-panels::page>
    @if ($waiting->isNotEmpty())
        <x-filament::section wire:key="sheet-waiting" :heading="__('zimam.ai.page.waiting')">
            <ul class="zimam-list">
                @foreach ($waiting as $request)
                    <li wire:key="waiting-{{ $request->id }}" class="zimam-list-action">
                        <a class="zimam-link" href="{{ AiRequestPage::getUrl(['request' => $request->public_id]) }}">{{ $request->title() }}{{ ($site = $request->siteName()) === null ? '' : ": {$site}" }}</a>
                        <span class="zimam-ai-name"><bdi>{{ $request->aiConnection->name }}</bdi>, {{ __('zimam.ai.page.waiting_until', ['time' => DisplayTime::format($request->expires_at, 'H:i')]) }}</span>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section wire:key="sheet-switch" :heading="__('zimam.ai.page.switch')">
        <div class="zimam-text">
            <p>{{ __($on ? 'zimam.ai.page.is_on' : 'zimam.ai.page.is_off') }}</p>
        </div>
        <div class="zimam-buttons">
            {{-- A hidden action still draws, disabled, so only the one that applies is printed. --}}
            {{ $on ? $this->turnOffAction : $this->turnOnAction }}
        </div>
        @if (! $on && $blocker !== null)
            <p class="zimam-note">{{ $blocker }}</p>
        @endif
    </x-filament::section>

    {{-- AI apps refuse plain HTTP, so there is no address to give over it. --}}
    @if ($on && $blocker !== null)
        <x-filament::section wire:key="sheet-blocked" :heading="__('zimam.ai.page.address')">
            <p class="zimam-note">{{ $blocker }}</p>
        </x-filament::section>
    @elseif ($on)
        <x-filament::section wire:key="sheet-address" :heading="__('zimam.ai.page.address')">
            <div class="zimam-text">
                <p>{{ __('zimam.ai.page.address_hint') }}</p>
                <pre class="zimam-code">{{ $url }}</pre>
            </div>
            <div class="zimam-buttons" x-data="{ copied: null }">
                <x-filament::button color="gray" x-on:click="navigator.clipboard.writeText({{ Js::from($url) }}).then(() => { copied = true; setTimeout(() => copied = null, 2000) }, () => copied = false)">
                    {{ __('zimam.ai.page.copy') }}
                </x-filament::button>
                <span role="status" class="zimam-said">
                    <span x-show="copied === true" x-cloak>{{ __('zimam.ai.page.copied') }}</span>
                    <span x-show="copied === false" x-cloak>{{ __('zimam.ai.page.copy_failed') }}</span>
                </span>
            </div>
        </x-filament::section>

        <x-filament::section wire:key="sheet-steps" :heading="__('zimam.ai.page.steps')">
            <div class="zimam-text">
                <h3 class="zimam-subhead">{{ __('zimam.ai.page.claude_title') }}</h3>
                <p>{{ __('zimam.ai.page.claude') }}</p>
                <h3 class="zimam-subhead">{{ __('zimam.ai.page.claude_code_title') }}</h3>
                <p>{{ __('zimam.ai.page.claude_code') }}</p>
                <pre class="zimam-code">claude mcp add --transport http zimam {{ $url }}</pre>
                <h3 class="zimam-subhead">{{ __('zimam.ai.page.chatgpt_title') }}</h3>
                <p>{{ __('zimam.ai.page.chatgpt') }}</p>
            </div>
        </x-filament::section>
    @endif

    @if ($on || $tools->isNotEmpty())
        <x-filament::section wire:key="sheet-tools" :heading="__('zimam.ai.page.tools')">
            @if ($tools->isEmpty())
                <p class="zimam-quiet">{{ __('zimam.ai.page.none') }}</p>
            @else
                <ul class="zimam-entries">
                    @foreach ($tools as $tool)
                        <li wire:key="tool-{{ $tool->id }}">
                            <h3><bdi>{{ $tool->name }}</bdi></h3>
                            <x-fact-grid>
                                <div>
                                    <dt>{{ __('zimam.ai.page.returns_to') }}</dt>
                                    <dd><bdi>{{ $tool->return_host }}</bdi></dd>
                                </div>
                                <div>
                                    <dt>{{ __('zimam.ai.page.last_used') }}</dt>
                                    <dd>{{ $tool->last_used_at === null ? __('zimam.ai.page.never_used') : __('zimam.ai.page.last_used_from', ['time' => $at($tool->last_used_at), 'address' => $tool->last_used_ip ?? '—']) }}</dd>
                                </div>
                                <div>
                                    <dt>{{ __('zimam.ai.page.approved') }}</dt>
                                    <dd>{{ $at($tool->approved_at) }}</dd>
                                </div>
                            </x-fact-grid>

                            {{-- wire:ignore.self: a save must not fold it shut. --}}
                            <details class="zimam-fold" wire:ignore.self>
                                <summary>
                                    {{ __('zimam.ai.page.may') }}<span class="sr-only">: <bdi>{{ $tool->name }}</bdi></span>
                                    <x-filament::icon :icon="Heroicon::ChevronDown" class="zimam-chevron" />
                                </summary>
                                <form wire:submit="save({{ $tool->id }})">
                                    @include('ai.partials.boxes', [
                                        'ids' => "tool-{$tool->id}-",
                                        'toolName' => $tool->name,
                                        'field' => fn (Row $row, Access $access): array => ['wire:model' => "boxes.{$tool->id}.{$row->value}.{$access->value}"],
                                    ])
                                    <div class="zimam-buttons">
                                        <x-filament::button type="submit" color="gray" :aria-label="__('zimam.ai.page.save_label', ['name' => $tool->name])">{{ __('zimam.ai.page.save') }}</x-filament::button>
                                    </div>
                                </form>
                            </details>

                            <div class="zimam-buttons">
                                {{ ($this->renameAction)(['connection' => $tool->id]) }}
                                {{ ($this->disconnectAction)(['connection' => $tool->id]) }}
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif

    @if ($on && $privateUnasked !== null)
        <x-filament::section wire:key="sheet-private" :heading="__('zimam.ai.page.private.heading')">
            <div class="zimam-text">
                <p>{{ __($privateUnasked ? 'zimam.ai.page.private.is_on' : 'zimam.ai.page.private.is_off') }}</p>
            </div>
            <div class="zimam-buttons">
                {{ $privateUnasked ? $this->askPrivateAction : $this->allowPrivateAction }}
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
