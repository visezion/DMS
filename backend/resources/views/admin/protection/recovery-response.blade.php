@php
    use App\Support\Protection\ProtectionFormat;
@endphp
<x-protection.page title="Recovery response" description="Answer to a recovery challenge" help="The answer to a recovery challenge for one device. Read it out to the person at the PC.">
    <x-slot:actions>
        <a href="{{ route('admin.protection.recovery') }}" class="pr-btn pr-btn-secondary">Recovery Management</a>
        <a href="{{ route('admin.protection.devices.show', ['deviceId' => $device->id]) }}" class="pr-btn pr-btn-secondary">{{ $device->hostname }}</a>
    </x-slot:actions>

    @if ($status === 'issued')
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-6 text-amber-950 shadow-sm" data-recovery-code-panel>
            <p class="text-sm font-semibold">This response is shown once.</p>
            <p class="mt-1 text-sm">It is not stored on the server and cannot be shown again. If you refresh or leave this page, ask for a new code (the device accepts each code only once, and the engine locks out repeated wrong codes).</p>

            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Device</dt><dd class="font-semibold">{{ $device->hostname }}</dd></div>
                <div><dt class="text-[11px] uppercase tracking-wide opacity-70">Purpose</dt><dd class="font-semibold">{{ $purposeLabel }}</dd></div>
            </dl>

            <div class="mt-5 rounded-xl border border-amber-300 bg-white p-5 text-center">
                <p class="text-[11px] uppercase tracking-[0.2em] text-slate-500">Response code</p>
                <p id="recovery-code" class="pr-mono pr-recovery-code mt-2 text-4xl font-semibold tracking-[0.25em] text-slate-900" data-recovery-code>{{ $code }}</p>
                <p class="mt-2 text-xs text-slate-500">10 digits. Enter them at the prompt on the device, next to the challenge you were given.</p>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" id="hide-recovery-code">Hide the code</button>
                <p class="text-xs">It hides itself after two minutes.</p>
            </div>
            <script>
                (function () {
                    var node = document.getElementById('recovery-code');
                    var button = document.getElementById('hide-recovery-code');
                    function hide() { if (node) { node.textContent = '**********'; } if (button) { button.disabled = true; } }
                    if (button) { button.addEventListener('click', hide); }
                    window.setTimeout(hide, 120000);
                })();
            </script>
        </section>
    @else
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-6 text-amber-950 shadow-sm" data-recovery-approval-panel>
            <p class="text-sm font-semibold">This needs an approval before you get a code.</p>
            <p class="mt-1 text-sm">{{ $purposeLabel }} for {{ $device->hostname }} is waiting for approval (status: {{ str_replace('_', ' ', $operation->status) }}). Nothing has been released.</p>
            <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm">
                <li>{{ $distinctApprover
                    ? 'Ask another person who has the protection.recovery permission to open Recovery Management and approve the request.'
                    : 'Open Recovery Management and approve the request, or ask someone else with the protection.recovery permission to do it. The protection settings let you approve your own request.' }}</li>
                <li>Then repeat this request (same device, challenge and purpose). You receive the code once, here.</li>
            </ol>
            <p class="mt-3 text-xs">The request expires {{ ProtectionFormat::ago($operation->expires_at) ?? 'in 24 hours' }}.</p>
        </section>
    @endif
</x-protection.page>
