@props(['type' => 'radio', 'name', 'value' => '1', 'checked' => false, 'title', 'text' => null, 'icon' => null, 'disabled' => false])
{{--
    Choice card: a real radio or checkbox drawn as a large card; the card turns accent when checked.
    Extra attributes (data-*, id, onchange) go on the input itself. Use several radios with the same name for "pick one".
--}}
<label class="ds-choice">
    <input type="{{ $type === 'checkbox' ? 'checkbox' : 'radio' }}" name="{{ $name }}" value="{{ $value }}" @checked($checked) @disabled($disabled) {{ $attributes }}>
    <span class="min-w-0">
        <span class="ds-choice__title">@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span>{{ $title }}</span></span>
        @if ($text)<span class="ds-choice__text block">{{ $text }}</span>@endif
        {{ $slot }}
    </span>
</label>
