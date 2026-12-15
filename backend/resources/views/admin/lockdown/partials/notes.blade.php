@php use App\Services\Lockdown\LockdownText; @endphp
<x-ui.card title="What this does and does not do" icon="info" data-lockdown-notes>
    <ul class="list-disc space-y-1 pl-5 text-sm" style="color: var(--ds-text-2)">
        <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
        <li>{{ LockdownText::ADMIN_NOTE }}</li>
        <li>{{ LockdownText::TOOLS_NOTE }}</li>
    </ul>
</x-ui.card>
