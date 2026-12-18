{{-- Modern view fixes for the overview-people pages. Rules only; every selector starts with html[data-ui="modern"] body.admin-layout-shell. --}}
<style>
    {{-- Overview charts and KPI tones: the light-theme hues vanish on glass, so use the Command Center palette. --}}
    html[data-ui="modern"] body.admin-layout-shell .ov { --ov-good: #e8eef6; --ov-warn: #fbbf24; --ov-crit: #fb7185; --ov-info: #cfd8e4; --ov-neutral: #8a93a6; --ov-grid: rgba(255, 255, 255, .10); --ov-axis: rgba(255, 255, 255, .28); --ov-track: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi[data-c="green"] { --t: #e8eef6; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi[data-c="red"] { --t: #fb7185; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi[data-c="orange"] { --t: #fbbf24; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi[data-c="indigo"] { --t: #cfd8e4; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi[data-c="slate"] { --t: #8a93a6; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi__value[data-tone="warning"] { color: #fbbf24; }
    html[data-ui="modern"] body.admin-layout-shell .ov-kpi__value[data-tone="danger"] { color: #fb7185; }

    {{-- Tiny legend swatches keep a visible tint (stacked so it reads on glass). --}}
    html[data-ui="modern"] body.admin-layout-shell :is(.h-2.w-2, .h-3.w-3, .h-4.w-4)[class*="bg-"][class*="-50"],
    html[data-ui="modern"] body.admin-layout-shell :is(.h-2.w-2, .h-3.w-3, .h-4.w-4)[class*="bg-"][class*="-100"] {
        background-image: linear-gradient(var(--mu-tint), var(--mu-tint)), linear-gradient(var(--mu-tint), var(--mu-tint)), linear-gradient(var(--mu-tint), var(--mu-tint)) !important;
    }

    {{-- The current step of a guided list: accent tint over dark glass. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-step[data-state="current"] .ds-step__body {
        background: linear-gradient(var(--ds-accent-soft), var(--ds-accent-soft)), var(--mu-glass-fill, rgba(8, 8, 12, .55));
    }

    {{-- Empty states that sit straight on the wallpaper become a glass panel; the ones inside a card stay as they are. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-empty:not(:is(.ds-card, .bg-white, [class*="bg-white/"], [role="dialog"], dialog) *) {
        background: var(--mu-glass-fill, var(--ds-surface)); border: 1px solid rgba(255, 255, 255, .13); border-radius: 22px; box-shadow: var(--ds-shadow);
        backdrop-filter: var(--mu-glass-blur); -webkit-backdrop-filter: var(--mu-glass-blur);
    }

    {{-- Disabled primary buttons: a dim glass button instead of a washed-out blue one. --}}
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary:disabled,
    html[data-ui="modern"] body.admin-layout-shell .ds-btn--primary[aria-disabled="true"] {
        background: rgba(255, 255, 255, .06) !important; border-color: rgba(255, 255, 255, .16) !important; color: #c3ccd8 !important; opacity: 1; box-shadow: none;
    }

</style>
