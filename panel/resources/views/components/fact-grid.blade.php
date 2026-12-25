@props(['rows' => [], 'stale' => false])

{{-- Labels and their values, one pair to a line; a third item, warning or critical, makes the value a state's word. The slot takes pairs whose value is more than text, each in its own div. --}}
<dl {{ $attributes->class(['zimam-fact-grid', 'zimam-stale' => $stale]) }}>
    @foreach ($rows as $row)
        <div>
            <dt>{{ $row[0] }}</dt>
            <dd>
                @if (isset($row[2]))
                    <span class="zimam-word zimam-word-{{ $row[2] }}">{{ $row[1] }}</span>
                @else
                    {{ $row[1] }}
                @endif
            </dd>
        </div>
    @endforeach
    {{ $slot }}
</dl>
