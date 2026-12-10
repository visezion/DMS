@php
    // Red banner shown wherever an agent installer can be built: without a trust root those agents can never run a job.
    $trustRootMissing = app(\App\Services\Trust\TrustRootService::class)->active() === null;
@endphp
@if ($trustRootMissing)
    <div class="mb-4 rounded-xl border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert" data-trust-root-warning>
        <p class="font-semibold">No agent trust root exists on this server.</p>
        <p class="mt-1 text-xs">Installers cannot be built now: an agent installed without the trust root refuses every command (E_SIG_UNKNOWN_KID) and can never run a job. Create the trust root first, then build the installer.</p>
        @if (auth()->user()?->hasPermission('platform.admin'))
            <p class="mt-1 text-xs"><a class="underline font-semibold" href="{{ route('admin.settings.certificates.index') }}#trust-root">Create the agent trust root</a></p>
        @else
            <p class="mt-1 text-xs">Ask a platform administrator to create it in Settings, Certificates and trust.</p>
        @endif
    </div>
@endif
