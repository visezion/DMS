@php
    // $nativeInstall: {ready, blocked[], blocked_total, minutes, temp_mb} for the chosen devices (ProtectionActionController::nativeInstallReview).
    $mode = $v['mode'] === 'image' ? 'image' : 'convert';
    $ni = $nativeInstall ?? ['ready' => 0, 'blocked' => [], 'blocked_total' => 0, 'minutes' => null, 'temp_mb' => null];
@endphp
<section class="rounded-2xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-950 shadow-sm" data-native-experimental role="note">
    <p class="text-base font-semibold">Experimental: test on a spare lab PC with a full disk backup first.</p>
    <p class="mt-1">DMS Native Protection is certificate-free and still being validated. It is not production-ready. BitLocker is not available with it.</p>
</section>

<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-native-what-happens>
    <h3 class="font-semibold text-slate-900">What will happen on each PC</h3>
    <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-slate-700">
        <li>The PC checks itself again, then {{ $mode === 'image' ? 'downloads the Windows image you name and checks its SHA-256' : 'takes a snapshot of the running Windows (no downtime) and copies it into a temporary image' }}.</li>
        <li>A new virtual disk (VHDX) is created on the system drive and Windows is written into it. DMS then sets up the protected boot layout.</li>
        <li><strong>The original Windows is kept.</strong> It stays on the PC as the recovery system, hidden from the boot menu. Nothing in it is deleted, and you can boot it once from the dashboard ("Recovery boot").</li>
        <li>The PC restarts and from then on boots from the protected disk. It shows as protected here after it checks in.</li>
    </ol>
    <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">PCs ready (pre-flight passed)</dt><dd class="font-medium" data-native-ready>{{ number_format($ni['ready']) }} of {{ number_format($count) }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Expected time per PC</dt><dd class="font-medium">{{ $ni['minutes'] ? 'about '.$ni['minutes'].' minutes' : 'depends on the disk, often 20 to 60 minutes' }}</dd></div>
        <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Free disk space needed</dt><dd class="font-medium">{{ $ni['temp_mb'] ? \App\Support\Protection\ProtectionFormat::megabytes($ni['temp_mb']).' temporary, plus the new disk' : 'about 1.7 times the used space of Windows' }}</dd></div>
    </dl>
    @if ($ni['blocked_total'] > 0)
        <div class="mt-3 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900" data-native-blocked role="alert">
            <p class="font-semibold">{{ number_format($ni['blocked_total']) }} of these PCs will be skipped, nothing is sent to them:</p>
            <ul class="mt-1 list-disc pl-5 text-xs">
                @foreach ($ni['blocked'] as $row)
                    <li><span class="font-medium" translate="no">{{ $row['hostname'] ?? 'device' }}:</span> {{ $row['reason'] }} <span class="pr-mono" translate="no">{{ $row['code'] }}</span></li>
                @endforeach
            </ul>
            @if ($ni['blocked_total'] > count($ni['blocked']))<p class="mt-1 text-xs">and {{ number_format($ni['blocked_total'] - count($ni['blocked'])) }} more.</p>@endif
        </div>
    @endif
</section>

<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Source of the protected Windows</h3>
    <fieldset class="mt-3 space-y-2">
        <legend class="sr-only">Install mode</legend>
        <label class="flex items-start gap-2 text-sm"><input type="radio" name="mode" value="convert" class="mt-1" data-native-mode @checked($mode === 'convert')> <span><span class="font-medium">Convert this PC</span> - protect the Windows (with its apps and settings) that is installed now.</span></label>
        <label class="flex items-start gap-2 text-sm"><input type="radio" name="mode" value="image" class="mt-1" data-native-mode @checked($mode === 'image')> <span><span class="font-medium">Install from image</span> - build the protected Windows from a standard Windows image (WIM) of your lab.</span></label>
    </fieldset>
    @error('mode')<p class="pr-error">{{ $message }}</p>@enderror

    <div id="ni-image-fields" @if ($mode !== 'image') hidden @endif>
    <div class="mt-4 grid gap-3 sm:grid-cols-3">
        <div class="sm:col-span-3">
            <label for="ni-url" class="pr-label">Image link (http or https, reachable from the PCs)</label>
            <input id="ni-url" type="url" name="image_url" maxlength="1000" value="{{ $v['image_url'] }}" class="pr-field" placeholder="https://server.lab/images/win11.wim">
            @error('image_url')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label for="ni-sha" class="pr-label">SHA-256 of the image (64 characters)</label>
            <input id="ni-sha" type="text" name="image_sha256" maxlength="64" value="{{ $v['image_sha256'] }}" class="pr-field pr-mono" autocomplete="off" spellcheck="false">
            @error('image_sha256')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="ni-index" class="pr-label">Image index (1-99)</label>
            <input id="ni-index" type="number" name="image_index" min="1" max="99" value="{{ $v['image_index'] }}" class="pr-field">
            @error('image_index')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <p class="pr-hint sm:col-span-3">The PC refuses an image whose SHA-256 does not match. Keep the hash from the place you built the image.</p>
    </div>
    </div>

    <label class="mt-4 flex items-start gap-2 text-sm"><input type="checkbox" name="fixed_vhdx" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['fixed_vhdx']))> <span>Use a fixed-size disk (reserves the full space now; more predictable, needs more free space). Unchecked: a dynamic disk that grows as needed.</span></label>
    @error('fixed_vhdx')<p class="pr-error">{{ $message }}</p>@enderror
</section>

<section class="rounded-2xl border border-rose-300 bg-rose-50 p-5 text-sm text-rose-950 shadow-sm" data-native-acks>
    <h3 class="font-semibold">Confirm before you continue</h3>
    <div class="mt-2 space-y-2">
        <label class="flex items-start gap-2"><input type="checkbox" name="ack_backup" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['ack_backup']))> <span>I have a full disk backup (an image) of each of these PCs, or they hold nothing I need.</span></label>
        @error('ack_backup')<p class="pr-error">{{ $message }}</p>@enderror
        <label class="flex items-start gap-2"><input type="checkbox" name="ack_bitlocker" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['ack_bitlocker']))> <span>BitLocker is turned off on these PCs. DMS never turns it off for you; the pre-flight check blocks PCs where it is on.</span></label>
        @error('ack_bitlocker')<p class="pr-error">{{ $message }}</p>@enderror
        <label class="flex items-start gap-2"><input type="checkbox" name="ack_experimental" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['ack_experimental']))> <span>I understand this is experimental and not production-ready, and that the PC restarts.</span></label>
        @error('ack_experimental')<p class="pr-error">{{ $message }}</p>@enderror
    </div>
</section>

@if ($count > 1)
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-native-waves>
        <h3 class="font-semibold text-slate-900">Staged install (recommended for more than one PC)</h3>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <div>
                <label for="ni-wave" class="pr-label">PCs per wave (1-500)</label>
                <input id="ni-wave" type="number" name="wave_size" min="1" max="500" value="{{ $v['wave_size'] }}" placeholder="all at once" class="pr-field">
                @error('wave_size')<p class="pr-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="ni-gap" class="pr-label">Minutes between waves (1-1440)</label>
                <input id="ni-gap" type="number" name="wave_gap_minutes" min="1" max="1440" value="{{ $v['wave_gap_minutes'] }}" placeholder="all at once" class="pr-field">
                @error('wave_gap_minutes')<p class="pr-error">{{ $message }}</p>@enderror
            </div>
        </div>
        <p class="pr-hint">The first wave is deliverable at once, each next wave one gap later. Choose a gap longer than the expected time per PC so no more than one wave runs at the same time. Waves are timed, not confirmed: the server does not wait for the previous wave to finish.</p>
    </section>
@endif

<script>
    (function () {
        var box = document.getElementById('ni-image-fields');
        document.querySelectorAll('[data-native-mode]').forEach(function (radio) {
            radio.addEventListener('change', function () { if (box) { box.hidden = radio.value !== 'image' || !radio.checked; } });
        });
    })();
</script>
