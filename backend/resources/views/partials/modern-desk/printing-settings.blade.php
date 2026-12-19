{{--
    Modern view, Printing > Settings: "The control panel". Like the Settings app of a phone: one switch row for printing, two big tiles for who manages the
    printers, a package picker row, the PaperCut connection as its own group, and a Save capsule that floats at the bottom. Same form, field names
    (enabled, printer_authority, papercut_package_version_id), route and permission as the classic card, which stays underneath (data-pk-classic).
    Reads $enablePending, $enabled, $authority, $versions, $packageVersionId, $papercutAvailable, $papercut and $can.
--}}
@include('partials.modern-desk.printing-kit')
@php
    $pkLike = array_values(array_filter($versions, fn ($v) => $v['papercut']));
    $pkOther = array_values(array_filter($versions, fn ($v) => ! $v['papercut']));
    $pkGroupLabels = \App\Services\Printing\PrintingFieldLabels::translate(['like' => 'Looks like PaperCut', 'other' => 'Other packages']);
@endphp
<div class="mu-only pk" data-pk-settings>
    <form method="post" action="{{ route('admin.printing.settings.update') }}" class="pk" data-printing-settings-modern>@csrf
        @if ($enablePending)<p class="pk-note" data-pk-enable-pending style="color: var(--lg-warn)">The box below is ticked for you. Click Save to turn printing on.</p>@endif
        <p class="pk-cap" style="--i: 0">Printing</p>
        <ul class="pk-group mu-lg" style="--i: 1">
            <li class="pk-row">
                <span class="pk-led {{ $enabled ? 'pk-led--ok' : 'pk-led--warn' }}" aria-hidden="true"></span>
                <label class="pk-row__text" for="pk-enabled">
                    <span class="pk-row__title">Turn printing on for this organization</span>
                    <span class="pk-row__sub">{{ $enabled ? 'Printing is on' : 'Printing is off' }}</span>
                </label>
                <input id="pk-enabled" class="pk-switch" type="checkbox" role="switch" name="enabled" value="1" @checked($enabled) @disabled(! $can['manage'])>
            </li>
        </ul>

        <p class="pk-cap" style="--i: 2">Who manages the printers on PCs</p>
        <fieldset class="pk-group pk-tiles mu-lg" style="--i: 3" @disabled(! $can['manage'])>
            <legend class="sr-only">Who manages the printers on PCs</legend>
            <label class="pk-tile"><input class="mu-switch peer" type="radio" name="printer_authority" value="dms" @checked($authority === 'dms')><span><b>DMS</b><em>It adds the printers you assign and removes the ones it added.</em></span></label>
            <label class="pk-tile"><input class="mu-switch peer" type="radio" name="printer_authority" value="papercut_print_deploy" @checked($authority === 'papercut_print_deploy')><span><b>PaperCut Print Deploy</b><em>DMS only installs the PaperCut client settings and never adds or removes a printer.</em></span></label>
        </fieldset>

        <p class="pk-cap" style="--i: 4">PaperCut client package (optional)</p>
        <ul class="pk-group mu-lg" style="--i: 5">
            <li class="pk-row pk-row--stack">
                <label class="sr-only" for="pk-package">PaperCut client package (optional)</label>
                <select id="pk-package" name="papercut_package_version_id" class="pk-field" @disabled(! $can['manage'])>
                    <option value="">None</option>
                    @if ($pkLike !== [])
                        <optgroup label="{{ $pkGroupLabels['like'] }}" data-papercut-like>@foreach ($pkLike as $v)<option value="{{ $v['id'] }}" @selected($packageVersionId === $v['id'])>{{ $v['label'] }}</option>@endforeach</optgroup>
                    @endif
                    @if ($pkOther !== [])
                        <optgroup label="{{ $pkGroupLabels['other'] }}" data-papercut-other>@foreach ($pkOther as $v)<option value="{{ $v['id'] }}" @selected($packageVersionId === $v['id'])>{{ $v['label'] }}</option>@endforeach</optgroup>
                    @endif
                </select>
                <span class="pk-row__sub">Set by the PaperCut client page when you upload the client folder there. The MSI alone does not install: it needs the files next to it. DMS ships no PaperCut files.</span>
            </li>
            <li class="pk-row">
                <span class="pk-row__text"><a class="pk-row__title" href="{{ route('admin.printing.papercut-client') }}" style="color: var(--lg-text); text-decoration: none">Open the PaperCut client page</a></span>
                <a class="pk-btn pk-btn--sm" href="{{ route('admin.printing.papercut-client') }}" aria-label="Open the PaperCut client page">&rsaquo;</a>
            </li>
        </ul>

        @if ($can['manage'])
            <div class="pk-dock mu-lg" style="--i: 6"><button type="submit" class="pk-btn pk-btn--primary">Save</button></div>
        @endif
    </form>

    <p class="pk-cap" style="--i: 7" data-pk-papercut-link>PaperCut connection</p>
    <ul class="pk-group mu-lg" style="--i: 8">
        @if (! $papercutAvailable)
            <li class="pk-row"><span class="pk-led" aria-hidden="true"></span><span class="pk-row__text"><span class="pk-row__title">The PaperCut connector is not available in this version.</span></span></li>
        @elseif ($papercut)
            <li class="pk-row">
                <span class="pk-led pk-led--ok" aria-hidden="true"></span>
                <span class="pk-row__text"><span class="pk-row__title" translate="no">{{ $papercut->name }}</span><span class="pk-row__sub">A PaperCut server is connected:</span></span>
                @if ($can['integrations'])<a class="pk-btn pk-btn--sm" href="{{ route('admin.integrations.edit', ['id' => $papercut->id, 'return' => 'printing-settings']) }}">Open the PaperCut connection</a>@endif
            </li>
        @else
            <li class="pk-row">
                <span class="pk-led" aria-hidden="true"></span>
                <span class="pk-row__text"><span class="pk-row__title">No PaperCut server is connected. This is optional.</span></span>
                @if ($can['integrations'])<a class="pk-btn pk-btn--sm" href="{{ route('admin.integrations.create', ['connector' => 'papercut', 'return' => 'printing-settings']) }}">Connect PaperCut</a>@endif
            </li>
        @endif
    </ul>
</div>
