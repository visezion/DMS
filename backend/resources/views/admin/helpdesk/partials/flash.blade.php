@if (session('status'))
    <x-ui.alert tone="success" data-flash-status>{{ session('status') }}</x-ui.alert>
@endif
@if ($errors->any())
    <x-ui.alert tone="danger" data-flash-errors>@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</x-ui.alert>
@endif
