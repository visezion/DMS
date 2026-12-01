@php use App\Services\Lockdown\LockdownText; @endphp
<section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-lockdown-notes>
    <p class="font-semibold">What this does and does not do</p>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
        <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
        <li>{{ LockdownText::ADMIN_NOTE }}</li>
        <li>{{ LockdownText::TOOLS_NOTE }}</li>
    </ul>
</section>
