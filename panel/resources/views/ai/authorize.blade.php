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

                {{-- Write brings Read with it, here and on the server (Permissions::fromForm). One press sends the form once: a second would end the first one's answer. --}}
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
                        tie(box) {
                            const other = (access) => box.closest('tr').querySelector(`[data-access=${access}]`)
                            if (box.dataset.access === 'write' && box.checked) other('read').checked = true
                            if (box.dataset.access === 'read' && ! box.checked && other('write')) other('write').checked = false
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

                    <table class="zimam-connect-boxes" x-on:change="tie($event.target)">
                        <caption class="sr-only">{{ __('zimam.ai.connect.table') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col"><span class="sr-only">{{ __('zimam.ai.connect.feature') }}</span></th>
                                <th scope="col">{{ __('zimam.ai.connect.read') }}</th>
                                <th scope="col">{{ __('zimam.ai.connect.write') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (Row::cases() as $row)
                                @php($note = $row->approvalNote())
                                <tr>
                                    <th scope="row">{{ $row->label() }}</th>
                                    @foreach (Access::cases() as $access)
                                        <td>
                                            @if ($access === Access::Read || $row->hasWrite())
                                                <label class="zimam-connect-box">
                                                    <x-filament::input.checkbox
                                                        name="permissions[{{ $row->value }}][{{ $access->value }}]"
                                                        value="1"
                                                        :checked="$boxes->allows($row, $access)"
                                                        :data-access="$access->value"
                                                        :data-default="$access === Access::Read && Permissions::defaults()->allows($row, $access)"
                                                        :aria-describedby="$access === Access::Write && $note !== null ? 'note-'.$row->value.(str_contains($note, '*') ? ' asks' : '') : null"
                                                    />
                                                    <span class="sr-only">{{ __('zimam.ai.connect.box', ['access' => __("zimam.ai.connect.{$access->value}"), 'row' => $row->label()]) }}</span>
                                                </label>
                                                @if ($access === Access::Write && $note !== null)
                                                    <span id="note-{{ $row->value }}" class="zimam-connect-note">{{ $note }}</span>
                                                @endif
                                            @else
                                                <span class="zimam-connect-box" aria-hidden="true">–</span><span class="sr-only">{{ __('zimam.ai.connect.no_write') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>

                    <div class="zimam-text">
                        <p id="asks">{{ __('zimam.ai.connect.asks') }}</p>
                        @foreach (['deploys_warning', 'read_warning'] as $warning)
                            <p class="zimam-connect-warning">
                                <x-filament::icon :icon="Heroicon::OutlinedExclamationTriangle" class="zimam-icon" />
                                <span><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __("zimam.ai.connect.{$warning}") }}</span>
                            </p>
                        @endforeach
                    </div>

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
