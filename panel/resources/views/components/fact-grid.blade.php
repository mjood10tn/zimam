@props(['rows' => [], 'stale' => false])

{{-- Labels and their values, one pair to a line. The slot takes pairs whose value is more than text, each in its own div. --}}
<dl {{ $attributes->class(['zimam-fact-grid', 'zimam-stale' => $stale]) }}>
    @foreach ($rows as [$label, $value])
        <div>
            <dt>{{ $label }}</dt>
            <dd>{{ $value }}</dd>
        </div>
    @endforeach
    {{ $slot }}
</dl>
