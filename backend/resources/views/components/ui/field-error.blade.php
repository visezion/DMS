@props(['name'])
{{-- The validation message of one field, shown right under it. data-field-error keeps the top summary from repeating it. --}}
@error($name)<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
