{{--
    One change of a request (v1.1.0, D6): now and after, side by side where
    there is room. A box holds what may be an AI's own text, as plain text with
    its hidden characters shown. Zimam's words stand outside one, and nothing
    else does.
--}}
@php
    use App\Mcp\Change;
    use App\Mcp\Words;

    [, , $old, $new] = $change->parts();
    $sides = [
        ['zimam.ai.request.now', $change->old, 'zimam.ai.request.nothing'],
        ['zimam.ai.request.after', $change->new, 'zimam.ai.request.removed'],
    ];
    if ($old === $new && $new !== null) {
        $sides = [['zimam.ai.request.same', $change->new, '']];
    }
    $hidden = array_filter([$change->name, $change->old, $change->new], fn (mixed $text): bool => is_string($text) && Change::visible($text) !== $text) !== [];
@endphp
<h3 class="zimam-subhead">{{ $change->label->text }}</h3>
{{-- The line break after a pre's tag keeps a blank first line: the parser drops one. --}}
@if ($change->name !== null)
    <pre class="zimam-code zimam-ai-change-name" dir="ltr">
{{ Change::visible($change->name) }}</pre>
@endif
<dl @class(['zimam-ai-sides', 'zimam-ai-same' => count($sides) === 1])>
    @foreach ($sides as [$name, $value, $none])
        <div>
            <dt class="zimam-ai-side-name">{{ __($name) }}</dt>
            <dd>
                @if ($value instanceof Words)
                    <p>{{ $value->text }}</p>
                @elseif ($value === null || $value === '')
                    <p>{{ __($value === null ? $none : 'zimam.ai.request.empty') }}</p>
                @else
                    <pre class="zimam-code" dir="ltr">
{{ Change::visible($value) }}</pre>
                @endif
            </dd>
        </div>
    @endforeach
</dl>
@if ($hidden)
    <p class="zimam-ai-warning"><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __('zimam.ai.request.hidden') }}</p>
@endif
