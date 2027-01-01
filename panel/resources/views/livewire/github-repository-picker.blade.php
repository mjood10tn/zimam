{{--
    A repository of a connected GitHub account, and its branch. What isn't known
    yet is asked for by the wire:init elements, one after the other: GitHub may
    be slow, and one request must not wait for two of its answers. Livewire puts
    actions of one moment into one request, so there is never more than one such
    element: the branches come after the lists. Both status boxes stay in the page, so a screen reader hears it when their text changes.
--}}
@php
    use App\Filament\Pages\Github;
@endphp
<div>
    <div role="status" class="zimam-text">
        @if ($next !== null)
            <p class="zimam-quiet" wire:key="load-{{ $next->id }}-{{ $round }}" wire:init="load({{ $next->id }})">{{ __('zimam.deployments.github.asking', ['account' => $next->account_login]) }}</p>
        @endif
        @foreach ($accounts as ['connection' => $connection, 'problem' => $problem])
            <p wire:key="account-{{ $connection->id }}">
                <strong>{{ $connection->account_login }}</strong>: {{ $problem ?? __('zimam.deployments.github.none_allowed') }}
                @if ($problem === null)
                    <a class="zimam-inline-link" href="{{ $connection->manageUrl() }}" target="_blank" rel="noopener noreferrer" aria-label="{{ __('zimam.deployments.github.allow_label', ['account' => $connection->account_login]) }}">{{ __('zimam.deployments.github.allow') }}</a>
                @elseif (! $connection->isInstalled())
                    <a class="zimam-inline-link" href="{{ Github::getUrl() }}">{{ __('zimam.deployments.github.page') }}</a>
                @endif
            </p>
        @endforeach
    </div>

    <form wire:submit="submit" class="zimam-spaced">
        {{ $this->form }}
        <div role="status">
            @if ($next === null && $chosen !== null && $branches === null && $branchProblem === null)
                <p class="zimam-note" wire:key="branches-{{ $chosen['key'] }}-{{ $round }}" wire:init="loadBranches">{{ __('zimam.deployments.github.asking_branches', ['repository' => $chosen['name']]) }}</p>
            @elseif ($branches === [] || $branchProblem !== null)
                <p class="zimam-note" wire:key="branches-problem">{{ $branchProblem ?? __('zimam.deployments.github.empty') }}</p>
            @endif
        </div>
        <div class="zimam-buttons">
            {{-- A button of its own once it can be pressed: when two requests overlap,
                 Livewire's loading state puts back the disabled look of before the first. --}}
            <x-filament::button type="submit" wire:key="connect-{{ $ready ? 'ready' : 'waiting' }}" :color="$primary ? 'primary' : 'gray'" :disabled="! $ready">{{ __('zimam.deployments.github.connect') }}</x-filament::button>
            <x-filament::button type="button" color="gray" wire:click="refresh">{{ __('zimam.deployments.github.refresh') }}</x-filament::button>
        </div>
    </form>
</div>
