<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Engine release</h3>
    @if ($releases->isEmpty())
        <x-protection.empty title="There is no release to deploy" class="mt-3">Register an engine release first (Engine &amp; Driver Releases). Retired releases cannot be deployed.</x-protection.empty>
    @else
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <div>
                <label for="ei-release" class="pr-label">Release</label>
                <select id="ei-release" name="release_id" class="pr-field" required>
                    <option value="">Choose a release...</option>
                    @foreach ($releases as $release)
                        <option value="{{ $release->id }}" @selected(strtolower((string) ($v['release_id'] ?? '')) === $release->id)>{{ $release->version }} ({{ $release->channel }}, {{ $release->platform }}, {{ $release->status }})</option>
                    @endforeach
                </select>
                @error('release_id')<p class="pr-error">{{ $message }}</p>@enderror
            </div>
            <div class="flex flex-col justify-end gap-1 pb-2 text-sm">
                <label class="flex items-center gap-2"><input type="checkbox" name="force" value="1" class="rounded border-slate-300" @checked(! empty($v['force']))> Install even where the same version already runs</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="allow_downgrade" value="1" class="rounded border-slate-300" @checked(! empty($v['allow_downgrade']))> Allow a rollback to an older release</label>
            </div>
        </div>
        <p class="pr-hint">Without the rollback option, devices that already run a newer engine are skipped.</p>
    @endif

    <div class="mt-4">
        <label for="ei-base" class="pr-label">Download base URL override (optional)</label>
        <input id="ei-base" type="url" name="public_base_url" maxlength="255" value="{{ $v['public_base_url'] }}" placeholder="{{ $artifactBase }}" class="pr-field">
        <p class="pr-hint">Devices download the package from this address with a signed link. Default: <span class="pr-mono">{{ $artifactBase }}</span>.</p>
        @if ($artifactBaseLocal)
            <p class="mt-1 rounded-lg border border-rose-300 bg-rose-50 p-2 text-xs text-rose-900">That default points at localhost, which client PCs cannot reach, so the command would fail. Enter a LAN address or DNS name here, or set the artifact base URL in Protection Settings.</p>
        @endif
        @error('public_base_url')<p class="pr-error">{{ $message }}</p>@enderror
    </div>
    <p class="pr-hint">The engine cannot be installed or upgraded while the device's current session is protected (it answers state_conflict). Thaw such a device first, install, then freeze it again.</p>
</section>
