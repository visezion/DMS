{{-- One setting of the GPO editor's list (built-in, your own, or imported from an ADMX template). --}}
@php $current = old('catalog.'.$item['key'], $catalogValues[$item['key']] ?? ''); @endphp
<x-ui.field :label="$item['label'].' ('.($item['class'] === 'USER' ? 'User' : 'Computer').')'" :for="'cat-'.$item['key']" :help="$item['help']">
    @if (is_array($item['options']))
        <select id="cat-{{ $item['key'] }}" name="catalog[{{ $item['key'] }}]" class="ds-select" @disabled(! $editable) data-catalog="{{ $item['key'] }}">
            <option value="">Not configured</option>
            @foreach ($item['options'] as $v => $l)<option value="{{ $v }}" @selected((string) $current === (string) $v)>{{ $l }}</option>@endforeach
        </select>
    @else
        <input id="cat-{{ $item['key'] }}" name="catalog[{{ $item['key'] }}]" class="ds-input" value="{{ $current }}" placeholder="Not configured" @disabled(! $editable) data-catalog="{{ $item['key'] }}" @if ($item['max_length']) maxlength="{{ $item['max_length'] }}" @endif @if ($item['range']) inputmode="numeric" @endif>
    @endif
</x-ui.field>
