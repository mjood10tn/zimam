{{-- The database DB_DATABASE is set to, in the Database tab's .env write. --}}
@if ($databases->isNotEmpty())
    <div class="zimam-field">
        <label for="env-database">{{ __('zimam.databases.write_env.database') }}</label>
        <x-filament::input.wrapper>
            <x-filament::input.select id="env-database" wire:model="envDatabase">
                @foreach ($databases as $database)
                    <option value="{{ $database->name }}">{{ $database->name }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>
@endif
@error('envDatabase')
    <p class="zimam-error" role="alert">{{ $message }}</p>
@enderror
