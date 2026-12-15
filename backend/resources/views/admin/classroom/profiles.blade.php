<x-classroom.page title="Room profiles" description="Limits applied while a session runs" help="A profile is applied to a room's PCs when a session starts and taken off when it ends. Application and website limits are a deterrent. A local administrator can bypass them, so users must use standard accounts.">
    <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-limits-note>
        <p class="font-semibold">What these controls can and cannot do</p>
        <ul class="mt-1 list-disc pl-5">
            <li>Website lists use browser policy (Microsoft Edge and Google Chrome only) plus a hosts-file block. Other browsers are not covered. A site reached by IP address, another DNS-over-HTTPS program or an administrator is not blocked.</li>
            <li>Program lists close the listed programs every few seconds. They are not a security boundary; use Application control (Lockdown) for that.</li>
            <li>Strict mode switches on: USB storage blocked, messaging apps closed, browser developer tools, InPrivate/Incognito and printing off, clipboard history off. Add a website allow list for the sites people need.</li>
        </ul>
    </section>
    @foreach ($profiles as $profile)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-profile-row data-profile-name="{{ $profile->name }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-lg font-semibold text-slate-900" translate="no">{{ $profile->name }}</h3>
                <span class="flex flex-wrap gap-1">
                    @if ($profile->exam_mode)<x-protection.badge tone="amber">strict mode</x-protection.badge>@endif
                    <x-protection.badge tone="slate">{{ ['off' => 'No website limits', 'deny' => 'Block the listed sites', 'allow' => 'Only the listed sites open'][$profile->web_mode] ?? $profile->web_mode }}</x-protection.badge>
                    <x-protection.badge tone="slate">{{ ['off' => 'No program limits', 'block' => 'Close the listed programs', 'allow' => 'Close visible programs that are not listed'][$profile->app_mode] ?? $profile->app_mode }}</x-protection.badge>
                    @if ($profile->usb_block)<x-protection.badge tone="sky">USB blocked</x-protection.badge>@endif
                </span>
            </div>
            @if ($can['manage'])
                @include('admin.classroom.partials.profile-form', ['profile' => $profile, 'action' => route('admin.classroom.profiles.update', ['profileId' => $profile->id])])
                <form method="post" action="{{ route('admin.classroom.profiles.delete', ['profileId' => $profile->id]) }}" class="mt-2" onsubmit="return confirm('Delete this room profile?');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete this profile</button></form>
            @else
                <p class="mt-2 text-sm text-slate-600" translate="no">{{ $profile->description }}</p>
            @endif
        </section>
    @endforeach
    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-new-profile>
            <h3 class="text-lg font-semibold text-slate-900">Add a room profile</h3>
            @include('admin.classroom.partials.profile-form', ['profile' => null, 'action' => route('admin.classroom.profiles.store')])
        </section>
    @endif
</x-classroom.page>
