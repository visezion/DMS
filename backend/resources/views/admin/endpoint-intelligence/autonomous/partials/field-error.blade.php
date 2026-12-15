{{-- Message under a field. $active limits it to the form that was sent (the simulate and evaluate forms share field names). --}}
@if(! empty($active))
    @error($name)<p class="ds-error" role="alert" data-field-error>{{ $message }}</p>@enderror
@endif
