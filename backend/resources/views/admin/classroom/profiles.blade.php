<x-classroom.page title="Room profiles" description="Limits applied while a session runs" help="A profile is applied to a room's PCs when a session starts and taken off when it ends. Application and website limits are a deterrent. A local administrator can bypass them, so users must use standard accounts.">
    @include('partials.modern-desk.classroom-forms')
    <x-ui.alert tone="warning" data-limits-note>
        <p class="font-semibold">What these controls can and cannot do</p>
        <ul class="mt-1 list-disc pl-5">
            <li>Website lists use browser policy (Microsoft Edge and Google Chrome only) plus a hosts-file block. Other browsers are not covered. A site reached by IP address, another DNS-over-HTTPS program or an administrator is not blocked.</li>
            <li>Program lists close the listed programs every few seconds. They are not a security boundary; use Application control (Lockdown) for that.</li>
            <li>Strict mode switches on: USB storage blocked, messaging apps closed, browser developer tools, InPrivate/Incognito and printing off, clipboard history off. Add a website allow list for the sites people need.</li>
        </ul>
    </x-ui.alert>
    <section class="ds-stats" data-profiles-summary>
        <x-ui.stat label="Room profiles" :value="$profiles->count()" icon="layers" no-translate />
        <x-ui.stat label="Strict profiles" :value="$profiles->where('exam_mode', true)->count()" icon="shield-check" no-translate />
    </section>
    @forelse ($profiles as $profile)
        <x-ui.card :title="$profile->name" icon="layers" dataTitle data-profile-row data-profile-name="{{ $profile->name }}">
            <x-slot:actions>
                <span class="flex flex-wrap gap-1">
                    @if ($profile->exam_mode)<x-protection.badge tone="amber">strict mode</x-protection.badge>@endif
                    <x-protection.badge tone="slate">{{ ['off' => 'No website limits', 'deny' => 'Block the listed sites', 'allow' => 'Only the listed sites open'][$profile->web_mode] ?? $profile->web_mode }}</x-protection.badge>
                    <x-protection.badge tone="slate">{{ ['off' => 'No program limits', 'block' => 'Close the listed programs', 'allow' => 'Close visible programs that are not listed'][$profile->app_mode] ?? $profile->app_mode }}</x-protection.badge>
                    @if ($profile->usb_block)<x-protection.badge tone="sky">USB blocked</x-protection.badge>@endif
                </span>
            </x-slot:actions>
            @if ($can['manage'])
                @include('admin.classroom.partials.profile-form', ['profile' => $profile, 'action' => route('admin.classroom.profiles.update', ['profileId' => $profile->id])])
                <div class="mt-4 flex items-center justify-end gap-2 rounded-xl border border-rose-300 p-3 dark:border-rose-400/30">
                    <form method="post" action="{{ route('admin.classroom.profiles.delete', ['profileId' => $profile->id]) }}" onsubmit="return confirm('Delete this room profile?');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete this profile</button></form>
                </div>
            @else
                <p class="mt-2 text-sm text-slate-600" translate="no">{{ $profile->description }}</p>
            @endif
        </x-ui.card>
    @empty
        <x-ui.empty icon="layers" title="No room profiles yet"><span>A profile sets the limits applied while a session runs. Add one below.</span></x-ui.empty>
    @endforelse
    @if ($can['manage'])
        <x-ui.card title="Add a room profile" icon="plus" data-new-profile>
            @include('admin.classroom.partials.profile-form', ['profile' => null, 'action' => route('admin.classroom.profiles.store')])
        </x-ui.card>
    @endif
</x-classroom.page>
