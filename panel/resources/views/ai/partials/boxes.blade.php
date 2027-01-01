{{--
    One tool's boxes, on the page where it asks to connect and on AI access
    (v1.1.0, D1, D2). $field gives each checkbox its own attributes, and $ids
    keeps the ids apart when a page has several. Write brings Read with it, here
    and on the server (Permissions::fromForm). A box ticked by that says so with
    a change event, or wire:model wouldn't hear it. The three buttons set this
    table's boxes only, save nothing and tick only the rows there are now. Where
    a page has several tools, $toolName goes into each button's name.
--}}
@php
    use App\Github\Feature;
    use App\Mcp\Access;
    use App\Mcp\Permissions;
    use App\Mcp\Row;
    use Filament\Support\Icons\Heroicon;
    use Illuminate\View\ComponentAttributeBag;
@endphp
<div
    x-data="{
        set(box, checked) {
            if (box && box.checked !== checked) {
                box.checked = checked
                box.dispatchEvent(new Event('change', { bubbles: true }))
            }
        },
        tick(read, write) {
            this.$root.querySelectorAll('[data-access=read]').forEach((box) => this.set(box, read(box)))
            this.$root.querySelectorAll('[data-access=write]').forEach((box) => this.set(box, write))
        },
        tie(box) {
            const other = (access) => box.closest('tr').querySelector(`[data-access=${access}]`)
            if (box.dataset.access === 'write' && box.checked) this.set(other('read'), true)
            if (box.dataset.access === 'read' && ! box.checked) this.set(other('write'), false)
        },
    }"
    x-on:change="tie($event.target)"
>
    <div class="zimam-buttons" x-cloak>
        <x-filament::button color="gray" x-on:click="tick((box) => 'default' in box.dataset, false)" :aria-label="isset($toolName) ? __('zimam.ai.page.read_only_label', ['name' => $toolName]) : null">{{ __('zimam.ai.connect.read_only') }}</x-filament::button>
        <x-filament::button color="gray" x-on:click="tick(() => true, true)" :aria-label="isset($toolName) ? __('zimam.ai.page.full_access_label', ['name' => $toolName]) : null">{{ __('zimam.ai.connect.full_access') }}</x-filament::button>
        <x-filament::button color="gray" x-on:click="tick(() => false, false)" :aria-label="isset($toolName) ? __('zimam.ai.page.clear_label', ['name' => $toolName]) : null">{{ __('zimam.ai.connect.clear') }}</x-filament::button>
    </div>

    <table class="zimam-connect-boxes">
        <caption class="sr-only">{{ __('zimam.ai.connect.table') }}</caption>
        <thead>
            <tr>
                <th scope="col"><span class="sr-only">{{ __('zimam.ai.connect.feature') }}</span></th>
                <th scope="col">{{ __('zimam.ai.connect.read') }}</th>
                <th scope="col">{{ __('zimam.ai.connect.write') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach (Row::shown() as $row)
                @php($note = $row->approvalNote())
                <tr>
                    <th scope="row">{{ $row->label() }}</th>
                    @foreach (Access::cases() as $access)
                        <td>
                            @if ($access === Access::Read || $row->hasWrite())
                                {{-- A tag passes on only an attribute bag named $attributes. --}}
                                @php($attributes = new ComponentAttributeBag($field($row, $access)))
                                <label class="zimam-connect-box">
                                    <x-filament::input.checkbox
                                        {{ $attributes }}
                                        :data-access="$access->value"
                                        :data-default="$access === Access::Read && Permissions::defaults()->allows($row, $access)"
                                        :aria-describedby="$access === Access::Write && $note !== null ? $ids.'note-'.$row->value.(str_contains($note, '*') ? ' '.$ids.'asks' : '') : null"
                                    />
                                    <span class="sr-only">{{ __('zimam.ai.connect.box', ['access' => __("zimam.ai.connect.{$access->value}"), 'row' => $row->label()]) }}</span>
                                </label>
                                @if ($access === Access::Write && $note !== null)
                                    <span id="{{ $ids }}note-{{ $row->value }}" class="zimam-connect-note">{{ $note }}</span>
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
</div>

<div class="zimam-text">
    <p id="{{ $ids }}asks">{{ __('zimam.ai.connect.asks') }}</p>
    @foreach (['deploys_warning', ...Feature::available() ? ['github_warning'] : [], 'read_warning'] as $warning)
        <p class="zimam-connect-warning">
            <x-filament::icon :icon="Heroicon::OutlinedExclamationTriangle" class="zimam-icon" />
            <span><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __("zimam.ai.connect.{$warning}") }}</span>
        </p>
    @endforeach
</div>
