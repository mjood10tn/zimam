{{--
    One tool's boxes, on the page where it asks to connect and on AI access
    (v1.1.0, D1, D2). $field gives each checkbox its own attributes, and $ids
    keeps the ids apart when a page has several. Write brings Read with it, here
    and on the server (Permissions::fromForm). A box ticked by that says so with
    a change event, or wire:model wouldn't hear it.
--}}
@php
    use App\Mcp\Access;
    use App\Mcp\Row;
    use Filament\Support\Icons\Heroicon;
    use Illuminate\View\ComponentAttributeBag;
@endphp
<table
    class="zimam-connect-boxes"
    x-data="{
        tie(box) {
            const other = (access) => box.closest('tr').querySelector(`[data-access=${access}]`)
            const set = (access, checked) => {
                const to = other(access)
                if (to && to.checked !== checked) {
                    to.checked = checked
                    to.dispatchEvent(new Event('change', { bubbles: true }))
                }
            }
            if (box.dataset.access === 'write' && box.checked) set('read', true)
            if (box.dataset.access === 'read' && ! box.checked) set('write', false)
        },
    }"
    x-on:change="tie($event.target)"
>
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
                            {{-- A tag passes on only an attribute bag named $attributes. --}}
                            @php($attributes = new ComponentAttributeBag($field($row, $access)))
                            <label class="zimam-connect-box">
                                <x-filament::input.checkbox
                                    {{ $attributes }}
                                    :data-access="$access->value"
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

<div class="zimam-text">
    <p id="{{ $ids }}asks">{{ __('zimam.ai.connect.asks') }}</p>
    @foreach (['deploys_warning', 'read_warning'] as $warning)
        <p class="zimam-connect-warning">
            <x-filament::icon :icon="Heroicon::OutlinedExclamationTriangle" class="zimam-icon" />
            <span><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __("zimam.ai.connect.{$warning}") }}</span>
        </p>
    @endforeach
</div>
