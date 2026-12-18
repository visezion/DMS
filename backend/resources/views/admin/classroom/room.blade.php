<x-classroom.page :title="$room->name" :title-is-data="true" description="Live view of this room" help="Live view of this room. Locking, messaging and sign-out apply to the PCs you tick, or to all of them when none is ticked. This console never shows screen content.">
    @php $s = $state; @endphp
    @php
        $devs = collect($s['devices']);
        $onlineN = $devs->where('online', true)->count();
        $lockedN = $devs->where('locked', true)->count();
        $signedN = $devs->filter(fn ($d) => count($d['users']) > 0)->count();
    @endphp
    {{-- Modern view only: the seating plan ribbon (partials/modern-desk/classroom-room); it hides the classic header and number cards. --}}
    @include('partials.modern-desk.classroom-room')
    <x-ui.hero :tone="$run ? ($run->exam_mode ? 'warning' : 'success') : 'neutral'" :icon="$run ? ($run->exam_mode ? 'shield-check' : 'play') : 'graduation-cap'" data-room-header>
        @if ($run)
            <p class="ds-hero__title" style="margin:0"><strong translate="no">{{ $run->title }}</strong> <span>until</span> {{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}
                @if ($run->exam_mode)<x-protection.badge tone="amber">strict mode</x-protection.badge>@endif</p>
        @else
            <p class="ds-hero__title" style="margin:0">No session is running in this room.</p>
        @endif
    </x-ui.hero>
    <section class="ds-stats" data-room-summary>
        <x-ui.stat label="PCs online" :value="$onlineN.' / '.$devs->count()" icon="monitor" no-translate />
        <x-ui.stat label="Screens locked" :value="$lockedN" icon="lock" no-translate />
        <x-ui.stat label="Users signed in" :value="$signedN" icon="users" no-translate />
    </section>

    <form method="post" action="#" id="room-form" data-room-form>
        @csrf
        @if ($controls)
            <section class="ds-card" data-room-actions><div class="ds-card__body">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="min-w-[14rem] flex-1 text-xs text-slate-600">Message (shown on the screen, or sent as a pop-up)
                        <input class="pr-field w-full" style="min-height:3rem;font-size:1rem" name="message" maxlength="500" placeholder="Eyes on the front, please" data-room-message>
                    </label>
                    <button type="submit" class="pr-btn pr-btn-primary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.lock', ['roomId' => $room->id]) }}" data-action="lock">Lock screens</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.unlock', ['roomId' => $room->id]) }}" data-action="unlock">Unlock</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.message', ['roomId' => $room->id]) }}" data-action="message">Send message</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 border-t border-slate-100 pt-3" style="gap:.75rem">
                    <button type="submit" class="pr-btn pr-btn-secondary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.logoff', ['roomId' => $room->id]) }}" data-confirm-ticked="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Sign out the selected PCs? Unsaved work is lost.', app()->getLocale())['text'] }}" data-confirm-all="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Sign out all PCs of this room? Unsaved work is lost.', app()->getLocale())['text'] }}" data-action="logoff">Sign users out</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.power', ['roomId' => $room->id]) }}" name="action" value="restart" data-confirm-ticked="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Restart the selected PCs?', app()->getLocale())['text'] }}" data-confirm-all="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Restart all PCs of this room?', app()->getLocale())['text'] }}" data-action="restart">Restart</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.power', ['roomId' => $room->id]) }}" name="action" value="shutdown" data-confirm-ticked="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Shut down the selected PCs?', app()->getLocale())['text'] }}" data-confirm-all="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Shut down all PCs of this room?', app()->getLocale())['text'] }}" data-action="shutdown">Shut down</button>
                    @if ($run)
                        <button type="submit" class="pr-btn pr-btn-danger" style="min-height:3rem;padding-inline:1.25rem;font-size:1rem" formaction="{{ route('admin.classroom.room.end', ['roomId' => $room->id]) }}" data-confirm-ticked="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('End the session? Restrictions are removed, users are signed out and the PCs are reset.', app()->getLocale())['text'] }}" data-confirm-all="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('End the session? Restrictions are removed, users are signed out and the PCs are reset.', app()->getLocale())['text'] }}" data-action="end">End session</button>
                    @endif
                </div>
                {{-- With nothing ticked the buttons act on every PC of the room; that was not said anywhere (GUI test). --}}
                <p class="mt-2 text-xs text-slate-500">The buttons act on the ticked PCs, or on every PC of the room when none is ticked.</p>
            </div></section>
        @else
            <x-ui.alert tone="neutral" data-readonly-note>You can look at this room but not control it.</x-ui.alert>
        @endif

        <section class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" data-device-grid>
            @if ($devs->isEmpty())
                <div class="sm:col-span-2 lg:col-span-3 xl:col-span-4"><x-ui.empty icon="monitor" title="No PCs in this room"><span>Add PCs to this room under Rooms and PCs.</span><div class="mt-3"><x-ui.button variant="secondary" icon="plus" :href="route('admin.classroom.rooms')">Rooms and PCs</x-ui.button></div></x-ui.empty></div>
            @endif
            @foreach (collect($s['devices'])->sortBy(fn ($d) => ($d['seat'] ?: '~').' '.$d['hostname'], SORT_NATURAL)->values() as $d)
                <label class="ds-card block p-4" style="padding:1rem;cursor:pointer;--i: {{ $loop->index }}" data-device-card data-device-id="{{ $d['id'] }}" data-online="{{ $d['online'] ? 1 : 0 }}" data-locked="{{ $d['locked'] ? 1 : 0 }}" data-signed="{{ count($d['users']) > 0 ? 1 : 0 }}">
                    <span class="flex items-start justify-between gap-2">
                        <span class="text-sm font-semibold text-slate-900">@if ($controls)<input type="checkbox" name="device_ids[]" value="{{ $d['id'] }}" class="mr-2 h-6 w-6 align-middle">@endif<span translate="no">{{ $d['seat'] ? $d['seat'].' · ' : '' }}{{ $d['hostname'] }}</span></span>
                        <span data-field="online" class="text-xs {{ $d['online'] ? 'text-emerald-700' : 'text-rose-700' }}">{{ $d['online'] ? 'online' : 'offline' }}</span>
                    </span>
                    <span class="mt-1 block text-sm text-slate-700" data-field="users">@if (count($d['users']))<span>Signed in:</span> <span translate="no">{{ implode(', ', $d['users']) }}</span>@else Nobody signed in @endif</span>
                    <span class="mt-1 block text-xs text-slate-500" data-field="state">@if ($d['online'])<span>{{ $d['locked'] ? 'Screen locked' : 'Screen open' }}</span>@endif @if ($d['profile'])@if ($d['online']) &middot; @endif<span>profile</span> <span translate="no">{{ $d['profile'] }}</span>@endif</span>
                </label>
            @endforeach
        </section>
    </form>

    <span hidden>
        <span data-label="online">online</span><span data-label="offline">offline</span><span data-label="signed_in">Signed in:</span><span data-label="nobody">Nobody signed in</span>
        <span data-label="locked">Screen locked</span><span data-label="open">Screen open</span><span data-label="profile">profile</span>
    </span>
    <script>
        (function () {
            var form = document.getElementById('room-form');
            if (!form) { return; }
            // The in-page confirm window of the layout asks (it reads data-confirm-message of the form). The clicked button's
            // target and value are copied into the form first, because the window submits the form without the button.
            var extra = null;
            form.addEventListener('click', function (e) {
                var btn = e.target.closest('button[type="submit"]');
                if (!btn) { return; }
                if (extra) { extra.remove(); extra = null; }
                form.removeAttribute('data-confirm-message');
                if (!btn.hasAttribute('data-confirm-ticked')) { return; }
                var ticked = form.querySelector('input[name="device_ids[]"]:checked') !== null;
                form.setAttribute('data-confirm-message', btn.getAttribute(ticked ? 'data-confirm-ticked' : 'data-confirm-all'));
                form.setAttribute('action', btn.getAttribute('formaction'));
                if (btn.name) {
                    extra = document.createElement('input'); extra.type = 'hidden'; extra.name = btn.name; extra.value = btn.value;
                    form.appendChild(extra);
                }
            }, true);
            // The words shown on the cards come from this hidden list, so they are in the language of the page.
            function label(key) { var n = document.querySelector('[data-label="' + key + '"]'); return n ? n.textContent : key; }
            var url = @json(route('admin.classroom.room.state', ['roomId' => $room->id]));
            function text(card, field, value, cls) {
                var n = card.querySelector('[data-field="' + field + '"]');
                if (n) { n.textContent = value; if (cls) { n.className = cls; } }
            }
            function refresh() {
                if (document.hidden) { return; }
                fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (s) {
                        if (!s) { return; }
                        s.devices.forEach(function (d) {
                            var card = document.querySelector('[data-device-id="' + d.id + '"]');
                            if (!card) { return; }
                            card.setAttribute('data-online', d.online ? '1' : '0');
                            card.setAttribute('data-locked', d.locked ? '1' : '0');
                            card.setAttribute('data-signed', d.users.length ? '1' : '0');
                            text(card, 'online', d.online ? label('online') : label('offline'), 'text-xs ' + (d.online ? 'text-emerald-700' : 'text-rose-700'));
                            text(card, 'users', d.users.length ? label('signed_in') + ' ' + d.users.join(', ') : label('nobody'));
                            text(card, 'state', (d.online ? (d.locked ? label('locked') : label('open')) : '') + (d.profile ? (d.online ? ' · ' : '') + label('profile') + ' ' + d.profile : ''));
                        });
                        // The counters of the modern view's ribbon follow the same refresh.
                        var cards = document.querySelectorAll('[data-device-card]');
                        var n = { online: 0, locked: 0, signed: 0, total: cards.length };
                        cards.forEach(function (c) {
                            if (c.getAttribute('data-online') === '1') { n.online++; }
                            if (c.getAttribute('data-locked') === '1') { n.locked++; }
                            if (c.getAttribute('data-signed') === '1') { n.signed++; }
                        });
                        Object.keys(n).forEach(function (k) { var el = document.querySelector('[data-mu-room-count="' + k + '"]'); if (el) { el.textContent = n[k]; } });
                    }).catch(function () {});
            }
            setInterval(refresh, 10000);
        })();
    </script>
</x-classroom.page>
