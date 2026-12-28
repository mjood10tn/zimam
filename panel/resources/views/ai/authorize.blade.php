{{--
    The page where the owner decides what a connecting AI tool may do
    (v1.1.0, D1), or, with $refused, why it can't connect. A plain form and
    not Livewire, so the password and the boxes are sent once, with Connect,
    and no component holds them. The app chose its name itself, so the page
    prints it apart from the text around it, and the host in a place of its own.
--}}
@php
    use App\Mcp\Access;
    use App\Mcp\Permissions;
    use App\Mcp\Row;
    use Filament\Support\Enums\Width;
    use Filament\Support\Icons\Heroicon;
    use Illuminate\Support\HtmlString;

    $refused ??= null;
    $heading = $refused !== null ? __('zimam.ai.connect.refused_heading') : new HtmlString(__('zimam.ai.connect.heading', [
        'name' => '<bdi data-ai-name>'.e($name).'</bdi>',
        'panel' => '<bdi>'.e(request()->getHost()).'</bdi>',
    ]));
    // Filament's layout takes the page's title from its Livewire page, and there is none here.
    $page = new class
    {
        public function getTitle(): string
        {
            return __('zimam.ai.connect.title');
        }

        public function getRenderHookScopes(): ?array
        {
            return null;
        }

        public function getExtraBodyAttributes(): array
        {
            return [];
        }
    };
@endphp

{{-- As Livewire draws a layout: a component tag would drop what isn't a prop of it. --}}
@component('filament-panels::components.layout.simple', ['livewire' => $page, 'maxContentWidth' => Width::TwoExtraLarge])
    <div class="fi-simple-page zimam-connect">
        <div class="fi-simple-page-content">
            <x-filament-panels::header.simple :heading="$heading" />

            @if ($refused !== null)
                <div class="zimam-text">
                    <p>{{ $refused }}</p>
                </div>
            @else
                <div class="zimam-text">
                    <p>{{ __('zimam.ai.connect.back_to') }} <strong class="zimam-connect-host" data-ai-host>{{ $host }}</strong></p>
                    @unless ($known)
                        <p class="zimam-connect-warning">
                            <x-filament::icon :icon="Heroicon::OutlinedExclamationTriangle" class="zimam-icon" />
                            <span><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __('zimam.ai.connect.unknown_host') }}</span>
                        </p>
                    @endunless
                    <p><strong>{{ __('zimam.ai.connect.only_if_you') }}</strong></p>
                </div>

                @error('tools')
                    <p class="zimam-error" role="alert">{{ $message }}</p>
                @enderror

                {{-- One press sends the form once: a second would end the first one's answer. --}}
                <form
                    method="POST"
                    action="{{ route('passport.authorizations.approve') }}"
                    x-data="{
                        sent: false,
                        boxes(access) {
                            return this.$root.querySelectorAll(`[data-access=${access}]`)
                        },
                        tick(read, write) {
                            this.boxes('read').forEach((box) => (box.checked = read(box)))
                            this.boxes('write').forEach((box) => (box.checked = write))
                        },
                    }"
                    x-on:submit="sent ? $event.preventDefault() : (sent = true)"
                >
                    @csrf
                    <input type="hidden" name="auth_token" value="{{ $authToken }}" />

                    <div class="zimam-buttons" x-cloak>
                        <x-filament::button color="gray" x-on:click="tick((box) => 'default' in box.dataset, false)">{{ __('zimam.ai.connect.read_only') }}</x-filament::button>
                        <x-filament::button color="gray" x-on:click="tick(() => true, true)">{{ __('zimam.ai.connect.read_write') }}</x-filament::button>
                        <x-filament::button color="gray" x-on:click="tick(() => false, false)">{{ __('zimam.ai.connect.clear') }}</x-filament::button>
                    </div>

                    @include('ai.partials.boxes', [
                        'ids' => '',
                        'field' => fn (Row $row, Access $access): array => [
                            'name' => "permissions[{$row->value}][{$access->value}]",
                            'value' => '1',
                            'checked' => $boxes->allows($row, $access),
                            'data-default' => $access === Access::Read && Permissions::defaults()->allows($row, $access),
                        ],
                    ])

                    <div class="zimam-connect-password">
                        <label for="password">{{ __('zimam.ai.connect.password') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('password')">
                            <x-filament::input
                                type="password"
                                id="password"
                                name="password"
                                autocomplete="current-password"
                                required
                                :autofocus="$errors->has('password')"
                                :aria-invalid="$errors->has('password') ? 'true' : null"
                                :aria-describedby="$errors->has('password') ? 'password-error' : null"
                            />
                        </x-filament::input.wrapper>
                        @error('password')
                            <p id="password-error" class="zimam-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="zimam-buttons">
                        {{-- Its own form, so Cancel sends no password. --}}
                        <x-filament::button color="gray" type="submit" form-id="cancel">{{ __('zimam.ai.connect.cancel') }}</x-filament::button>
                        <x-filament::button type="submit" x-bind:disabled="sent">{{ __('zimam.ai.connect.submit') }}</x-filament::button>
                    </div>
                </form>

                <form id="cancel" method="POST" action="{{ route('passport.authorizations.deny') }}">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="auth_token" value="{{ $authToken }}" />
                </form>
            @endif
        </div>
    </div>
@endcomponent
