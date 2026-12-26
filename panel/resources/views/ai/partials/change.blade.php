{{--
    One change of a request (v1.1.0, D6): now and after, side by side where
    there is room. The label is Zimam's. A value may be an AI's own text, so it
    stands in a box of its own as plain text with its hidden characters shown;
    what Zimam says about a value stands outside one.
--}}
@php
    use App\Mcp\Change;

    $sides = [
        ['zimam.ai.request.now', $change->old, 'zimam.ai.request.nothing'],
        ['zimam.ai.request.after', $change->new, 'zimam.ai.request.removed'],
    ];
    $hidden = array_filter($sides, fn (array $side): bool => $side[1] !== null && Change::visible($side[1]) !== $side[1]) !== [];
@endphp
<h3 class="zimam-subhead">{{ $change->label }}</h3>
@if ($change->old === $change->new && $change->new !== null)
    <p class="zimam-ai-side-name">{{ __('zimam.ai.request.same') }}</p>
    <pre class="zimam-code" dir="ltr">
{{ Change::visible($change->new) }}</pre>
@else
    <dl class="zimam-ai-sides">
        @foreach ($sides as [$name, $value, $none])
            <div>
                <dt class="zimam-ai-side-name">{{ __($name) }}</dt>
                <dd>
                    @if ($value === null || $value === '')
                        <p>{{ __($value === null ? $none : 'zimam.ai.request.empty') }}</p>
                    @else
                        {{-- The line break after the tag keeps a blank first line: the parser drops one. --}}
                        <pre class="zimam-code" dir="ltr">
{{ Change::visible($value) }}</pre>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
@endif
@if ($hidden)
    <p class="zimam-ai-warning"><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ __('zimam.ai.request.hidden') }}</p>
@endif
