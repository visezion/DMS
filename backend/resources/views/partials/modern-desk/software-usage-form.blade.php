{{--
    Modern view, Software usage > Add or edit a licensed program ("the setup sheet"): a guided sheet in three numbered steps (name, how the
    program is recognized, seats and cost) as inset grouped fields, with a live preview chip of what will be matched. Included by
    admin/software-usage/form.blade.php; reads $program, $isNew, $exeText and $currency from that view. Same form action, field names and the
    delete confirmation as the classic page, which stays in the page (data-suform-classic) and is hidden here.
--}}
<section class="mu-only mu-ak mu-suf" data-mu-desk="software-usage-form" aria-label="Licensed program">
    <header class="mu-suf-head" style="--i: 0">
        <a class="mu-suf-back" href="{{ $isNew ? route('admin.software-usage.index') : route('admin.software-usage.show', ['programId' => $program->id]) }}"><x-icon name="arrow-left" :size="14" /> <span>Licensed programs</span></a>
    </header>

    <form method="post" action="{{ $isNew ? route('admin.software-usage.store') : route('admin.software-usage.update', ['programId' => $program->id]) }}" class="mu-suf-form" data-mu-program-form>
        @csrf
        <article class="mu-ak-glass mu-lg mu-suf-step" style="--i: 1">
            <h3><span class="mu-suf-n" aria-hidden="true">1</span> <span>Name</span></h3>
            <label class="mu-ak-field"><span>Name</span>
                <input name="name" value="{{ old('name', $program->name) }}" maxlength="120" required>
                <small>For example the product name as you know it.</small></label>
        </article>

        <article class="mu-ak-glass mu-lg mu-suf-step" style="--i: 2">
            <h3><span class="mu-suf-n" aria-hidden="true">2</span> <span>How it is recognized</span></h3>
            <label class="mu-ak-field"><span>Program file names</span>
                <input name="match_exe" value="{{ $exeText }}" maxlength="1000" required placeholder="stats.exe, spssengine.exe" class="mu-suf-mono">
                <small>One or more file names, separated by commas. Capital letters do not matter. Use the All programs tab to see the real names.</small></label>
            <label class="mu-ak-field"><span>Path text (optional)</span>
                <input name="match_path_contains" value="{{ old('match_path_contains', $program->match_path_contains) }}" maxlength="200" placeholder="IBM\SPSS" class="mu-suf-mono">
                <small>Only count the file when its folder path contains this text. Use it when other programs share the same file name.</small></label>
            <label class="mu-ak-field"><span>Installed software name (optional)</span>
                <input name="match_name_contains" value="{{ old('match_name_contains', $program->match_name_contains) }}" maxlength="200" placeholder="IBM SPSS Statistics">
                <small>Part of the name Windows lists the program under in installed software. DMS uses it to count the PCs where the program is installed. Without it, installed counts stay unknown.</small></label>
        </article>

        <article class="mu-ak-glass mu-lg mu-suf-step" style="--i: 3">
            <h3><span class="mu-suf-n" aria-hidden="true">3</span> <span>Seats and cost</span></h3>
            <div class="mu-suf-two">
                <label class="mu-ak-field"><span>Seats owned (optional)</span><input type="number" name="seats_owned" min="0" max="1000000" value="{{ old('seats_owned', $program->seats_owned) }}"></label>
                <label class="mu-ak-field"><span>Cost per seat (optional)</span><input type="number" name="cost_per_seat" min="0" step="0.01" value="{{ old('cost_per_seat', $program->cost_per_seat) }}">
                    @if ($currency !== '')<small><span>In</span> <span translate="no">{{ $currency }}</span></small>@endif</label>
            </div>
            <label class="mu-ak-field"><span>Notes (optional)</span><textarea name="notes" rows="3" maxlength="1000">{{ old('notes', $program->notes) }}</textarea></label>
        </article>

        <div class="mu-suf-dock mu-lg" style="--i: 4">
            <a class="mu-ak-btn" href="{{ $isNew ? route('admin.software-usage.index') : route('admin.software-usage.show', ['programId' => $program->id]) }}">Cancel</a>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Save</button>
        </div>
    </form>

    @unless ($isNew)
        <article class="mu-ak-glass mu-lg mu-suf-danger" style="--i: 5">
            <div>
                <h3>Delete this licensed program</h3>
                <p class="mu-ak-sub">Only the entry is removed. The recorded usage stays and the program still shows on the All programs tab.</p>
            </div>
            <form method="post" action="{{ route('admin.software-usage.delete', ['programId' => $program->id]) }}" onsubmit="return confirm('{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Delete this licensed program?', app()->getLocale())['text'] }}');">@csrf
                <button class="mu-ak-btn" type="submit"><x-icon name="trash-2" :size="15" /> <span>Delete</span></button>
            </form>
        </article>
    @endunless
</section>

<style>
    html[data-ui="modern"] [data-suform-classic] { display: none !important; }
    html[data-ui="modern"] .mu-suf { max-width: 760px; margin-inline: auto; width: 100%; }
    html[data-ui="modern"] .mu-suf > header { display: grid; gap: 8px; justify-items: start; }
    html[data-ui="modern"] .mu-suf-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-suf-form { display: grid; gap: 16px; }
    html[data-ui="modern"] .mu-suf-form > * { animation: mu-ak-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 80ms); }
    html[data-ui="modern"] .mu-suf-step { display: grid; gap: 14px; border-radius: var(--lg-r-xl); padding: 22px 24px; }
    html[data-ui="modern"] .mu-suf-step h3 { display: flex; align-items: center; gap: 10px; font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-suf-n { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: var(--lg-control-on); color: var(--lg-on-light); font-size: 14px; font-weight: 700; }
    html[data-ui="modern"] .mu-suf-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mu-suf .mu-suf-mono { font-family: ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mu-suf-dock { position: sticky; bottom: 14px; background: rgba(20, 20, 26, .9) !important; z-index: 3; display: flex; justify-content: flex-end; gap: 10px; padding: 10px 14px; border-radius: 99px; }
    html[data-ui="modern"] .mu-suf-danger { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; border-color: rgba(251, 113, 133, .4); }
    html[data-ui="modern"] .mu-suf-danger h3 { font-size: 17px; font-weight: 700; letter-spacing: -.02em; }
    @media (max-width: 560px) { html[data-ui="modern"] .mu-suf-step { padding: 18px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-suf-form > * { animation: none !important; } }
</style>
