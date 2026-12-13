@props(['name'])
@error($name)<span class="mt-1 block text-xs font-medium text-rose-700" data-field-error="{{ $name }}" role="alert">{{ $message }}</span>@enderror
