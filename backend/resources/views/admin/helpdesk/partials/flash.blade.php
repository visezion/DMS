@if (session('status'))
    <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-flash-status>{{ session('status') }}</section>
@endif
@if ($errors->any())
    <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-flash-errors>@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
@endif
