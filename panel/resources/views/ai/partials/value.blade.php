{{-- One side's value: Zimam's words, a word for what isn't there, or the box for what may be an AI's text. --}}
@php
    use App\Mcp\Change;
    use App\Mcp\Words;
@endphp
@if ($value instanceof Words)
    <p>{{ $value->text }}</p>
@elseif ($value === null || $value === '')
    <p>{{ __($value === null ? $none : 'zimam.ai.request.empty') }}</p>
@else
    <pre class="zimam-code" dir="ltr">
{{ Change::visible($value) }}</pre>
@endif
