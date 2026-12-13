{{-- Message under a field. $active limits it to the form that was sent (the simulate and evaluate forms share field names). --}}
@if(! empty($active))
    @error($name)<p class="mt-1 text-xs text-rose-700" role="alert" data-field-error>{{ $message }}</p>@enderror
@endif
