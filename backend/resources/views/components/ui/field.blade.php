@props(['label', 'for' => null, 'help' => null, 'error' => null])
{{-- Form field: label above, control in the slot, optional help text and error. --}}
<div class="ds-field">
    <label class="ds-label" @if ($for) for="{{ $for }}" @endif>{{ $label }}</label>
    {{ $slot }}
    @if ($help)<p class="ds-help">{{ $help }}</p>@endif
    @if ($error)<p class="ds-error" role="alert">{{ $error }}</p>@endif
</div>
