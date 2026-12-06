{{-- The generated "join this computer to the domain" command. Needs $domainJoin (LogonServiceManager::domainJoin()); $joinId keeps ids unique. --}}
@php($joinId = $joinId ?? 'domain-join-command')
<div class="space-y-2" data-domain-join>
    <ol class="list-decimal pl-5 text-sm space-y-1">
        <li>On the computer, open <strong>PowerShell as administrator</strong>. If DMS Freeze protects it, thaw it first, or it forgets the join at the next restart.</li>
        <li>Paste this command. It @if ($domainJoin['dns'])points the computer at the domain's DNS ({{ implode(', ', $domainJoin['dns']) }}), @endif joins <strong>{{ $domainJoin['domain'] }}</strong> and restarts.</li>
        <li>When Windows asks, type the password of <code>{{ $domainJoin['account'] }}</code> (or change the name to another account allowed to join computers). The password is never part of the command.</li>
    </ol>
    <textarea id="{{ $joinId }}" readonly rows="3" class="ds-input w-full font-mono text-xs" data-domain-join-command>{{ $domainJoin['command'] }}</textarea>
    <div class="flex flex-wrap items-center gap-2">
        <x-ui.button size="sm" icon="copy" data-copy-join="{{ $joinId }}">Copy command</x-ui.button>
        <span class="text-xs">To rename the computer at the same time, add <code>-NewName LAB01-PC02</code> before <code>-Restart</code>.</span>
    </div>
    <p class="text-xs">If it says "the specified domain does not exist", the computer cannot find the domain: check that <code>{{ $domainJoin['check'] }}</code> answers. @if (! $domainJoin['dns'])Set the computer's DNS server to a domain controller first (none of the configured domain controllers could be turned into an IP address).@endif</p>
    <p class="text-xs">After the restart the agent reports the computer as domain-joined at its next check-in; then the sign-in tile can be installed.</p>
</div>
@once
    <script>
        document.addEventListener('click', async function (event) {
            const btn = event.target.closest('[data-copy-join]');
            const box = btn ? document.getElementById(btn.getAttribute('data-copy-join')) : null;
            if (!box) return;
            try {
                await navigator.clipboard.writeText(box.value);
                const text = btn.querySelector('span') || btn;
                const label = text.textContent;
                text.textContent = 'Copied';
                setTimeout(function () { text.textContent = label; }, 1500);
            } catch (e) {
                box.focus();
                box.select();
            }
        });
    </script>
@endonce
