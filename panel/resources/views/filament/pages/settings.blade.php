{{-- Settings: each section is a form that saves only itself. --}}
<x-filament-panels::page>
    @foreach (['logs' => 'saveLogs', 'display' => 'saveDisplay', 'access' => 'saveAccess'] as $section => $save)
        <x-filament::section :heading="__('zimam.settings.'.$section)">
            <form wire:submit="{{ $save }}" class="zimam-settings">
                {{ $this->{$section.'Form'} }}
                <div>
                    <x-filament::button type="submit" color="gray">{{ __('zimam.settings.save.'.$section) }}</x-filament::button>
                </div>
            </form>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
