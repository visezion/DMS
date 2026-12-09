<x-classroom.page :title="$room->name" description="Live view of this room" help="Live view of this room. Locking, messaging and sign-out apply to the PCs you tick, or to all of them when none is ticked. This console never shows screen content.">
    @php $s = $state; @endphp
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-room-header>
        @if ($run)
            <p class="text-sm text-slate-700"><strong>{{ $run->title }}</strong> until {{ $run->ends_at->timezone(config('app.timezone'))->format('H:i') }}
                @if ($run->exam_mode)<x-protection.badge tone="amber">exam mode</x-protection.badge>@endif</p>
        @else
            <p class="text-sm text-slate-600">No class is running in this room.</p>
        @endif
    </section>

    <form method="post" action="#" id="room-form" data-room-form>
        @csrf
        @if ($controls)
            <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" data-room-actions>
                <div class="flex flex-wrap items-end gap-2">
                    <label class="min-w-[14rem] flex-1 text-xs text-slate-600">Message (shown on the screen, or sent as a pop-up)
                        <input class="pr-field w-full" name="message" maxlength="500" placeholder="Eyes on the front, please" data-room-message>
                    </label>
                    <button type="submit" class="pr-btn pr-btn-primary" formaction="{{ route('admin.classroom.room.lock', ['roomId' => $room->id]) }}" data-action="lock">Lock screens</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" formaction="{{ route('admin.classroom.room.unlock', ['roomId' => $room->id]) }}" data-action="unlock">Unlock</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" formaction="{{ route('admin.classroom.room.message', ['roomId' => $room->id]) }}" data-action="message">Send message</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 border-t border-slate-100 pt-3">
                    <button type="submit" class="pr-btn pr-btn-secondary" formaction="{{ route('admin.classroom.room.logoff', ['roomId' => $room->id]) }}" data-confirm="Sign out the selected PCs? Unsaved work is lost." data-action="logoff">Sign users out</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" formaction="{{ route('admin.classroom.room.power', ['roomId' => $room->id]) }}" name="action" value="restart" data-confirm="Restart the selected PCs?" data-action="restart">Restart</button>
                    <button type="submit" class="pr-btn pr-btn-secondary" formaction="{{ route('admin.classroom.room.power', ['roomId' => $room->id]) }}" name="action" value="shutdown" data-confirm="Shut down the selected PCs?" data-action="shutdown">Shut down</button>
                    @if ($run)
                        <button type="submit" class="pr-btn pr-btn-danger" formaction="{{ route('admin.classroom.room.end', ['roomId' => $room->id]) }}" data-confirm="End the class? Restrictions are removed, users are signed out and the PCs are reset." data-action="end">End class</button>
                    @endif
                </div>
                {{-- With nothing ticked the buttons act on every PC of the room; that was not said anywhere (GUI test). --}}
                <p class="mt-2 text-xs text-slate-500">The buttons act on the ticked PCs, or on every PC of the room when none is ticked.</p>
            </section>
        @else
            <section class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600" data-readonly-note>You can look at this room but not control it.</section>
        @endif

        <section class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" data-device-grid>
            @foreach ($s['devices'] as $d)
                <label class="block rounded-2xl border border-slate-200 bg-white p-3 shadow-sm" data-device-card data-device-id="{{ $d['id'] }}">
                    <span class="flex items-start justify-between gap-2">
                        <span class="text-sm font-semibold text-slate-900">@if ($controls)<input type="checkbox" name="device_ids[]" value="{{ $d['id'] }}" class="mr-2 h-5 w-5 align-middle">@endif{{ $d['seat'] ? $d['seat'].' · ' : '' }}{{ $d['hostname'] }}</span>
                        <span data-field="online" class="text-xs {{ $d['online'] ? 'text-emerald-700' : 'text-rose-700' }}">{{ $d['online'] ? 'online' : 'offline' }}</span>
                    </span>
                    <span class="mt-1 block text-sm text-slate-700" data-field="users">{{ count($d['users']) ? 'Signed in: '.implode(', ', $d['users']) : 'Nobody signed in' }}</span>
                    <span class="mt-1 block text-xs text-slate-500" data-field="state">{{ $d['locked'] ? 'Screen locked' : 'Screen open' }}@if ($d['profile']) &middot; profile {{ $d['profile'] }}@endif</span>
                </label>
            @endforeach
        </section>
    </form>

    <script>
        (function () {
            var form = document.getElementById('room-form');
            if (!form) { return; }
            form.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-confirm]');
                if (btn && !window.confirm(btn.getAttribute('data-confirm'))) { e.preventDefault(); }
            });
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
                            text(card, 'online', d.online ? 'online' : 'offline', 'text-xs ' + (d.online ? 'text-emerald-700' : 'text-rose-700'));
                            text(card, 'users', d.users.length ? 'Signed in: ' + d.users.join(', ') : 'Nobody signed in');
                            text(card, 'state', (d.locked ? 'Screen locked' : 'Screen open') + (d.profile ? ' · profile ' + d.profile : ''));
                        });
                    }).catch(function () {});
            }
            setInterval(refresh, 10000);
        })();
    </script>
</x-classroom.page>
