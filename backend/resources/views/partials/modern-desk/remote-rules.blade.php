{{--
    Modern view, Remote support > Rules per group: a title with the count of groups that have a rule. The rule forms themselves are the classic ones
    (same routes and field names, the password-confirmation switch included), shown as glass rows. Included by admin/remote/rules.blade.php; reads $ruleCount, $rows.
--}}
<section class="mu-only rm-root" data-mu-desk="remote-rules" aria-label="Rules per group">
    <div class="rm-head">
        <div>
            <p class="rm-eyebrow"><x-icon name="shield-check" :size="14" /> <span>Remote support</span></p>
            <h2>Rules per group</h2>
            <p>When the user must agree</p>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            <span class="rm-chip" @if ($ruleCount > 0) data-tone="ok" @endif><i></i><span>Groups with a rule</span> <b>{{ $ruleCount }}</b></span>
            <span class="rm-chip"><span>Groups</span> <b>{{ count($rows) }}</b></span>
        </div>
    </div>
</section>
