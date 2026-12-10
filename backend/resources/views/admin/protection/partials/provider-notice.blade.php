{{-- Notices shown when an experimental provider is selected in #cv-provider. Static text is always rendered; a script shows the one for the chosen provider. --}}
<div class="hidden rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950" data-vhdx-notice role="note">
    <p class="font-semibold">DMS Native Protection (experimental): not production-ready</p>
    <ul class="mt-1 list-disc space-y-0.5 pl-5">
        <li>Certificate-free: Windows boots from a protected VHDX baseline and a disposable differencing child. It protects the system volume C: only in this version; overlay settings do not apply.</li>
        <li><span class="font-semibold">BitLocker is not available with this provider</span> (Microsoft does not support BitLocker on the host volume or inside a VHDX that Windows boots from).</li>
        <li>Pending validation on lab devices. Devices that are not booted from the DMS virtual disk report <span class="pr-mono" translate="no">native_boot_not_active</span> and stay unprotected.</li>
    </ul>
</div>
<script>
    (function () {
        var provider = document.getElementById('cv-provider');
        var notice = document.querySelector('[data-vhdx-notice]');
        if (!provider || !notice) { return; }
        function refresh() { notice.classList.toggle('hidden', provider.value !== 'vhdx'); }
        provider.addEventListener('change', refresh);
        refresh();
    })();
</script>
