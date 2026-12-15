<x-admin-layout title="Backups and recovery" heading="Backups and recovery">
    @php
        $fmtBytes = function ($b) { if ($b === null) { return '-'; } $u = ['B', 'KB', 'MB', 'GB', 'TB']; $i = 0; $b = (float) $b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, $i ? 1 : 0).' '.$u[$i]; };
        $can = (object) $can;
        $hasKey = $cfg['recipient'] !== '';
        $failed = $last && ($last->verify_status === 'failed' || $last->drill_status === 'failed');
        $heroTone = ! $hasKey ? 'warning' : ($failed ? 'danger' : (! $last || $stale ? 'warning' : 'success'));
        $heroIcon = ['success' => 'shield-check', 'warning' => 'triangle-alert', 'danger' => 'shield-alert'][$heroTone];
        $heroTitle = ! $hasKey ? 'Backups are not set up yet' : ($failed ? 'The last backup check failed' : (! $last ? 'No backup has run yet' : ($stale ? 'The last backup is out of date' : 'Backups are working')));
    @endphp
    <div class="space-y-5" data-backups-page>
        <x-ui.page-header title="Backups and recovery" description="Encrypted server backups" help="Encrypted backups of this DMS server (database, keys, certificate authority, settings), checked automatically and tested with restore drills. Restoring the live server is done on the host with dmsctl, never from this page." icon="hard-drive">
            @if ($can->manage)
                <form method="post" action="{{ route('admin.backups.run') }}">@csrf<x-ui.button variant="primary" type="submit" icon="play" data-backup-run :disabled="$cfg['recipient'] === ''" :title="$cfg['recipient'] === '' ? __('Set a backup passphrase first') : null">Back up now</x-ui.button></form>
                @if ($cfg['recipient'] === '')<p class="text-xs text-slate-500 self-center" data-backup-run-hint>Set a backup passphrase first</p>@endif
            @endif
            <x-ui.button :href="route('admin.config-history.index')" icon="history">Configuration history</x-ui.button>
            <x-ui.button :href="route('admin.backups.endpoints')" icon="monitor">Endpoint file backup</x-ui.button>
        </x-ui.page-header>

        @if (session('status'))<x-ui.alert tone="success"><span data-backup-status>{{ session('status') }}</span>@if (session('status_detail')) @include('admin.backups.partials.verify-detail', ['text' => session('status_detail')])@endif</x-ui.alert>@endif
        @if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p data-backup-error>{{ $m }}</p>@endforeach @if (session('backup_reason'))<p class="mt-1 text-xs" data-backup-reason><span>Reason</span>: <span translate="no">{{ session('backup_reason') }}</span></p>@endif</x-ui.alert>@endif
        @if ($stale)<x-ui.alert tone="warning"><span data-backup-stale>Backups are enabled but the last successful one is older than {{ config('backup.stale_after_hours') }} hours (or there is none).</span></x-ui.alert>@endif
        @if ($cfg['recipient'] === '')<x-ui.alert tone="warning">No backup passphrase is set yet. Backups are never written unencrypted, so set a passphrase below first.</x-ui.alert>@endif

        <x-ui.hero :tone="$heroTone" :icon="$heroIcon" eyebrow="Server backup status" :title="$heroTitle" data-backup-hero="{{ $heroTone }}">
            <div class="flex flex-wrap gap-2">
                <span class="ds-chip" data-tone="{{ $hasKey ? 'success' : 'warning' }}"><x-icon name="key-round" :size="14" /><span>Encryption key</span>: <span>{{ $hasKey ? 'Set' : 'Not set' }}</span></span>
                <span class="ds-chip" data-tone="{{ $cfg['enabled'] ? 'success' : 'warning' }}"><x-icon name="clock" :size="14" /><span>Scheduled backups</span>: <span>{{ $cfg['enabled'] ? 'On' : 'Off' }}</span></span>
                <span class="ds-chip" data-tone="{{ count((array) $cfg['destinations']) > 0 ? 'success' : 'info' }}"><x-icon name="upload" :size="14" /><span>Copies off this server</span>: <span translate="no">{{ count((array) $cfg['destinations']) }}</span></span>
            </div>
        </x-ui.hero>

        <section class="ds-stats">
            <x-ui.stat label="Last successful backup" icon="hard-drive" :value="$last?->finished_at?->diffForHumans() ?? 'never'" :hint="$last?->file_name" :tone="$stale ? 'warning' : ($last ? 'success' : null)" />
            <x-ui.stat label="Size" icon="database" :value="$fmtBytes($last?->size_bytes)" />
            <x-ui.stat label="Last verification" icon="shield-check" :value="$last?->verify_status === 'ok' ? 'OK ('.$last->verify_level.')' : ($last?->verify_status === 'failed' ? 'FAILED' : 'not yet')" :tone="$last?->verify_status === 'failed' ? 'danger' : ($last?->verify_status === 'ok' ? 'success' : null)" />
            <x-ui.stat label="Last restore drill" icon="rotate-ccw" :value="$last?->drill_status === 'ok' ? 'passed' : ($last?->drill_status === 'failed' ? 'FAILED' : 'not yet')" :hint="$last?->drill_at?->diffForHumans()" :tone="$last?->drill_status === 'failed' ? 'danger' : ($last?->drill_status === 'ok' ? 'success' : null)" />
        </section>

        @if ($can->manage && (! $hasKey || ! $cfg['enabled']))
            <x-ui.card title="Set up backups" icon="list-checks" description="Three short steps. Each one is on this page, below the backup list." data-backup-steps>
                <ol class="ds-steps">
                    <x-ui.step :number="1" :state="$hasKey ? 'done' : 'current'" title="Set an encryption key"><p class="text-sm text-slate-600">Backups are never written unencrypted. Use the Encryption key card.</p></x-ui.step>
                    <x-ui.step :number="2" :state="$cfg['enabled'] ? 'done' : ($hasKey ? 'current' : 'todo')" title="Turn on scheduled backups"><p class="text-sm text-slate-600">Pick how often and how long to keep them in the Schedule card.</p></x-ui.step>
                    <x-ui.step :number="3" :state="count((array) $cfg['destinations']) > 0 ? 'done' : 'todo'" title="Copy backups off this server"><p class="text-sm text-slate-600">Optional but wise: a folder, share, SFTP or S3-compatible target.</p></x-ui.step>
                </ol>
            </x-ui.card>
        @endif

        <x-ui.card title="Backups" icon="history" description="Newest first. Verify checks the checksum and file structure without any key. Paste your secret key or passphrase (used once, never stored) to also decrypt and re-hash every file, or to run a restore drill.">
            <div class="ds-table-wrap">
                <table class="ds-table" data-backup-table>
                    <thead><tr><th>When</th><th>Result</th><th>File</th><th>Verify</th><th>Restore drill</th><th>Copies</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($runs as $run)
                        <tr data-backup-run-id="{{ $run->id }}">
                            <td><span translate="no">{{ \App\Support\Protection\ProtectionFormat::dateTime($run->finished_at ?? $run->created_at) }}</span><br><span class="text-xs">{{ $run->trigger }}</span></td>
                            <td>@if ($run->status === 'success')<x-ui.badge tone="success">Success</x-ui.badge>@elseif ($run->status === 'failed')<x-ui.badge tone="danger">Failed</x-ui.badge><p class="text-xs mt-1">{{ $run->error }}</p>@else<x-ui.badge tone="info">Running</x-ui.badge>@endif</td>
                            <td class="text-xs">@if ($run->file_name)<span translate="no">{{ $run->file_name }}</span><br><span>{{ $fmtBytes($run->size_bytes) }}</span> &middot; <span translate="no">{{ $run->encryption }}</span> &middot; <span>key</span> <code>{{ $run->key_id }}</code><br><span class="font-mono break-all" translate="no">{{ $run->sha256 }}</span>@if ($run->pruned)<br><em>pruned</em>@endif @endif</td>
                            <td class="text-xs">@if ($run->verify_status)<x-ui.badge :tone="$run->verify_status === 'ok' ? 'success' : 'danger'"><span>{{ $run->verify_status === 'ok' ? 'OK' : 'Failed' }}</span> (<span>{{ $run->verify_level }}</span>)</x-ui.badge><br>@include('admin.backups.partials.verify-detail', ['text' => $run->verify_detail])@else - @endif</td>
                            <td class="text-xs">
                                @if ($run->drill_status)
                                    <x-ui.badge :tone="$run->drill_status === 'ok' ? 'success' : 'danger'">{{ $run->drill_status === 'ok' ? 'Passed' : 'Failed' }}</x-ui.badge> {{ $run->drill_at?->diffForHumans() }}
                                    <details><summary>Report</summary>
                                        <p><span>{{ $run->drill_report['source'] ?? '' }}</span> (<span>{{ $run->drill_report['level'] ?? '' }}</span>, <span>{{ $run->drill_report['seconds'] ?? '' }} s</span>)</p>
                                        <ul>@foreach (($run->drill_report['checks'] ?? []) as $c)<li><span>{{ $c['ok'] ? 'ok' : 'FAIL' }}</span> - <span>{{ $c['name'] }}</span>: <span>{{ $c['detail'] }}</span></li>@endforeach</ul>
                                    </details>
                                @else - @endif
                            </td>
                            <td class="text-xs">@foreach (($run->destinations ?? []) as $d)<div>{{ $d['ok'] ? 'ok' : 'FAILED' }} - {{ $d['name'] }}@if (! $d['ok']) ({{ $d['message'] }})@endif</div>@endforeach</td>
                            <td>
                                @if ($run->status === 'success' && ! $run->pruned && $can->manage)
                                    <form method="post" action="{{ route('admin.backups.verify', ['id' => $run->id]) }}" class="mb-2">@csrf
                                        <input class="ds-input" type="password" name="secret" placeholder="Secret key or passphrase (optional)" autocomplete="off">
                                        <x-ui.button size="sm" type="submit">Verify</x-ui.button>
                                    </form>
                                    <form method="post" action="{{ route('admin.backups.drill', ['id' => $run->id]) }}" class="mb-2">@csrf
                                        <input class="ds-input" type="password" name="secret" placeholder="Secret key or passphrase" autocomplete="off" required>
                                        <x-ui.button size="sm" type="submit">Restore drill</x-ui.button>
                                    </form>
                                @endif
                                @if ($run->status === 'success' && ! $run->pruned && $can->download)
                                    <form method="post" action="{{ route('admin.backups.download', ['id' => $run->id]) }}">@csrf
                                        <input class="ds-input" type="password" name="confirm_password" placeholder="Your password" autocomplete="current-password" required>
                                        <x-ui.button size="sm" type="submit" icon="download">Download (encrypted)</x-ui.button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><x-ui.empty icon="hard-drive" title="No backups yet." text="Set an encryption key, then back up now or turn on the schedule." /></td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        @if ($can->manage)
        <div class="grid gap-5 lg:grid-cols-2">
            <x-ui.card title="Encryption key" icon="key-round" description="Backups are encrypted to a PUBLIC key. DMS never stores anything that can open them: keep the secret key or passphrase off this server (password manager and a printed copy).">
                <p class="text-sm mb-2" data-backup-key>Current key id: <strong>{{ $keyId !== '' ? $keyId : 'none' }}</strong>@if ($cfg['recipient'] !== '') ({{ str_starts_with($cfg['recipient'], 'age1') ? 'age' : 'built-in' }})@endif</p>
                <form method="post" action="{{ route('admin.backups.key') }}" class="space-y-3">@csrf
                    <x-ui.field label="Passphrase (at least 12 characters)" help="Only a public key derived from it is kept; the passphrase is forgotten immediately. Needed again to read or restore a backup.">
                        <input class="ds-input" type="password" name="passphrase" autocomplete="new-password">
                    </x-ui.field>
                    <x-ui.field label="Repeat passphrase"><input class="ds-input" type="password" name="passphrase_confirmation" autocomplete="new-password"></x-ui.field>
                    <x-ui.field label="or paste a recipient" help="dmsr1:... from 'php artisan dms:backup keygen' (the secret stays with you){{ $ageAvailable ? ', or an age1... public key (age is installed here)' : '' }}.">
                        <input class="ds-input" name="recipient" maxlength="300" placeholder="dmsr1:...">
                    </x-ui.field>
                    <x-ui.button variant="primary" type="submit" icon="key-round">Set key</x-ui.button>
                </form>
            </x-ui.card>

            <x-ui.card title="Schedule, retention and destinations" icon="calendar-clock">
                <form method="post" action="{{ route('admin.backups.settings') }}" class="space-y-3">@csrf
                    <label class="flex gap-2 items-center"><input type="checkbox" name="enabled" value="1" @checked($cfg['enabled'])> Run scheduled backups</label>
                    <div class="grid grid-cols-3 gap-2">
                        <x-ui.field label="Frequency"><select class="ds-select" name="frequency">@foreach (['hourly', 'daily', 'weekly'] as $f)<option value="{{ $f }}" @selected($cfg['frequency'] === $f)>{{ $f }}</option>@endforeach</select></x-ui.field>
                        <x-ui.field label="Time (server)"><input class="ds-input" name="time" value="{{ old('time', $cfg['time']) }}" pattern="[0-2][0-9]:[0-5][0-9]"></x-ui.field>
                        <x-ui.field label="Weekday (weekly)"><select class="ds-select" name="weekday">@foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $i => $d)<option value="{{ $i }}" @selected((int) $cfg['weekday'] === $i)>{{ $d }}</option>@endforeach</select></x-ui.field>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <x-ui.field label="Keep the newest"><input class="ds-input" type="number" name="keep_last" min="1" max="365" value="{{ old('keep_last', $cfg['keep_last']) }}"></x-ui.field>
                        <x-ui.field label="and anything newer than (days)"><input class="ds-input" type="number" name="keep_days" min="1" max="3650" value="{{ old('keep_days', $cfg['keep_days']) }}"></x-ui.field>
                    </div>
                    <label class="flex gap-2 items-center"><input type="checkbox" name="include_env" value="1" @checked($cfg['include_env'])> Include the server .env (needed to rebuild on a new host; contains APP_KEY and passwords)</label>
                    <label class="flex gap-2 items-center"><input type="checkbox" name="include_artifacts" value="1" @checked($cfg['include_artifacts'])> Include uploaded agent releases and package files (can be large)</label>
                    <label class="flex gap-2 items-center"><input type="checkbox" name="inline_drill" value="1" @checked($cfg['inline_drill'])> Run a restore drill on every backup (in a temporary database; the live one is never touched)</label>
                    <fieldset>
                        <legend class="ds-label">Copy backups off this server to</legend>
                        @forelse ($targets as $t)
                            <label class="flex gap-2 items-center"><input type="checkbox" name="destinations[]" value="{{ $t->id }}" @checked(in_array($t->id, (array) $cfg['destinations'], true))> {{ $t->name }} <span class="text-xs">({{ $t->connector }}, {{ $t->state ?? '' }})</span></label>
                        @empty
                            <p class="text-sm">None configured. Add a "Backups: ..." connector (folder or share, SFTP, S3-compatible) under <a href="{{ route('admin.integrations.index') }}">Integrations</a>. Without one, backups stay on this server: copy them off by hand.</p>
                        @endforelse
                    </fieldset>
                    <x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button>
                </form>
            </x-ui.card>
        </div>
        @endif

        <x-ui.card title="How to restore" icon="rotate-ccw" description="Restoring is a host operation by design: nothing in the web console can overwrite the live server.">
            <ol class="list-decimal pl-5 space-y-1 text-sm">
                <li>Get the archive (<code>dms-backup-*.dmsb</code>) from this server, your off-server copy, or the Download button in the table above, and keep your secret key or passphrase ready.</li>
                <li>On the DMS host: <code>dmsctl restore FILE --verify</code> decrypts and checks it without changing anything.</li>
                <li>Then <code>dmsctl restore FILE --yes</code> stops the app, replaces the database, keys and certificate authority, and starts it again.</li>
                <li>Full runbook (server lost, new host, failed upgrade, branch relays): <code>docs/strategy/BACKUP_AND_DR.md</code>.</li>
            </ol>
        </x-ui.card>
    </div>
</x-admin-layout>
