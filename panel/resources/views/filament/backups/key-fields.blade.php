{{-- A destination's encryption keys as read-only fields to copy (R05-D3). $keys holds password and salt; $id makes the ids unique. --}}
<p>{{ __('zimam.backups.destinations.keys.store') }}</p>
@foreach (['password', 'salt'] as $which)
    <label class="zimam-field" for="backup-{{ $which }}-{{ $id }}">
        <span>{{ __("zimam.backups.destinations.keys.{$which}") }}</span>
        <input id="backup-{{ $which }}-{{ $id }}" type="text" readonly spellcheck="false" autocomplete="off" value="{{ $keys[$which] }}" class="zimam-editor">
    </label>
@endforeach
