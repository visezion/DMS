{{--
    Modern view, Devices > Groups > Create Group: "New group sheet". A big title, and the form restyled as a guided sheet of inset
    groups (name and note, how PCs join as a segmented Static/Dynamic control, then rules or members). Included by
    admin/groups-create.blade.php; the form, its field names, routes and script are the page's own and stay as they are.
    Shown only in the modern view (.mu-only); it hides the classic page header (data-gc-classic).
--}}
<section class="mu-only mu-desk-gc" data-mu-desk="groups-create" aria-label="Create Group">
    <a class="mu-gc-back" href="{{ route('admin.groups') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Groups</span></a>
    <h2>Create Group</h2>
    <p>Create the group now. You can always add more members, policies, and packages later.</p>
    <ol class="mu-gc-steps" aria-hidden="true">
        <li><span>1</span> Group name</li>
        <li><span>2</span> How PCs join this group</li>
        <li><span>3</span> Members</li>
    </ol>
</section>

<style>
    html[data-ui="modern"] [data-gc-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-desk-gc { display: grid !important; gap: 8px; justify-items: start; font-family: var(--lg-font); color: var(--lg-text); animation: mu-gc-rise .6s var(--lg-spring) backwards; }
    @keyframes mu-gc-rise { from { opacity: 0; transform: translateY(14px); } }
    html[data-ui="modern"] .mu-desk-gc h2 { margin: 0; font-size: clamp(2.2rem, 3.6vw, 3.2rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.02; color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-gc p { margin: 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-gc-back { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 99px; font-size: 13px; font-weight: 600; color: var(--lg-text) !important; background: var(--lg-control); text-decoration: none; transition: transform .25s var(--lg-spring); }
    html[data-ui="modern"] .mu-gc-back:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-gc-steps { list-style: none; margin: 8px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-gc-steps li { display: inline-flex; align-items: center; gap: 8px; padding: 5px 14px 5px 6px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .mu-gc-steps li span { display: grid; place-items: center; width: 20px; height: 20px; border-radius: 50%; font-weight: 700; color: var(--lg-on-light); background: var(--lg-control-on); }

    {{-- The form: one glass sheet, fields as inset groups --}}
    html[data-ui="modern"] .group-create-form > section.ds-card { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); animation: mu-gc-rise .7s var(--lg-spring) backwards .1s; }
    html[data-ui="modern"] .group-create-form > section.ds-card::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .group-create-form .ds-card__body { padding: 26px; }
    html[data-ui="modern"] .group-create-form .ds-label { color: var(--lg-text-2); font-size: 12px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
    html[data-ui="modern"] .group-create-form .ds-help { color: var(--lg-text-3); }
    html[data-ui="modern"] .group-create-form :is(input.ds-input, select.ds-input, textarea.ds-textarea) { border: 1px solid var(--lg-border); border-radius: 16px; background: rgba(0, 0, 0, .22); color: var(--lg-text); transition: border-color .2s, background .2s; }
    html[data-ui="modern"] .group-create-form :is(.ds-input, .ds-textarea)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .group-create-form :is(.ds-input, .ds-textarea):focus { outline: 0; border-color: rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .group-create-form select.ds-input option { color: #111; }
    html[data-ui="modern"] .group-create-form .ds-error { color: var(--lg-bad); }
    html[data-ui="modern"] .group-create-form .border-red-500 { border-color: var(--lg-bad) !important; }
    html[data-ui="modern"] .group-create-form .gc-rule-row { padding: 12px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .14); }
    html[data-ui="modern"] .group-create-form [data-rule-fields] { padding: 16px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .group-create-form [data-rule-fields]:not([hidden]) { animation: mu-gc-rise .4s var(--lg-spring) backwards; }
    html[data-ui="modern"] .group-create-form [data-member-fields] { padding: 16px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); }
    {{-- Static / Dynamic as a segmented control --}}
    html[data-ui="modern"] .group-create-form .gc-cols-2:has(.gc-mode) { gap: 2px; padding: 4px; border-radius: 22px; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .group-create-form .gc-mode { position: relative; border: 0; border-radius: 18px; padding: 12px 16px; cursor: pointer; color: var(--lg-text-2); transition: background .35s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .group-create-form .gc-mode input { position: absolute; opacity: 0; width: 0; height: 0; margin: 0; pointer-events: none; }
    html[data-ui="modern"] .group-create-form .gc-mode:has(input:checked) { background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 2px 10px rgba(0, 0, 0, .28); }
    html[data-ui="modern"] .group-create-form .gc-mode:has(input:checked) .ds-help { color: rgba(11, 11, 15, .65); }
    html[data-ui="modern"] .group-create-form .gc-mode:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .group-create-form .ds-alert { border-radius: var(--lg-r-md); background: var(--lg-control); border-color: var(--lg-sep); color: var(--lg-text-2); }
    html[data-ui="modern"] .group-create-form [data-group-create-form] .ds-btn--primary, html[data-ui="modern"] .group-create-form button[type="submit"] { border-radius: 99px; padding-left: 24px; padding-right: 24px; background: var(--lg-control-on); color: var(--lg-on-light); border: 0; }
    html[data-ui="modern"] .group-create-form :is(.ds-btn, button, a.ds-btn):active { transform: scale(.97); }
    html[data-ui="modern"] .group-create-form .ds-btn--ghost { border-radius: 99px; color: var(--lg-text); background: var(--lg-control); border: 0; }
    @media (max-width: 640px) { html[data-ui="modern"] .group-create-form .ds-card__body { padding: 16px; } html[data-ui="modern"] .mu-gc-steps { display: none; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-desk-gc, html[data-ui="modern"] .group-create-form * { animation: none !important; transition: none !important; } }
</style>
