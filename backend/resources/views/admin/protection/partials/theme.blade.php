<style>
    .protection-shell {
        --pr-border: #d7deea;
        --pr-panel: #ffffff;
        --pr-soft: #f8fafc;
        position: relative;
    }

    html[data-theme="dark"] .protection-shell {
        --pr-border: #334155;
        --pr-panel: #111c2d;
        --pr-soft: #0f172a;
    }

    .protection-shell .pr-header__icon {
        border: 1px solid var(--brand-primary-border, #94a3b8);
        background: var(--brand-primary-soft, #e0f2fe);
        color: var(--brand-primary, #0ea5e9);
        border-radius: var(--brand-radius-2xl, 1rem);
    }

    .protection-shell .pr-eyebrow {
        color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-tabs {
        scrollbar-width: thin;
    }

    .protection-shell .pr-tab {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        white-space: nowrap;
        border: 1px solid var(--pr-border);
        border-radius: 9999px;
        background: var(--pr-panel);
        padding: 0.4rem 0.8rem;
        color: rgb(51 65 85);
        font-size: 0.78rem;
        font-weight: 600;
    }

    html[data-theme="dark"] .protection-shell .pr-tab {
        color: rgb(203 213 225);
    }

    .protection-shell .pr-tab:hover {
        color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-tab.is-active {
        border-color: var(--brand-primary-border, #94a3b8);
        background: var(--brand-primary-soft, #e0f2fe);
        color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.8125rem;
    }

    .protection-shell .pr-table thead th {
        padding: 0.5rem 0.75rem;
        text-align: left;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        color: rgb(100 116 139);
        white-space: nowrap;
        border-bottom: 1px solid var(--pr-border);
    }

    .protection-shell .pr-table tbody td {
        padding: 0.6rem 0.75rem;
        vertical-align: top;
        border-bottom: 1px solid rgba(226, 232, 240, 0.9);
    }

    html[data-theme="dark"] .protection-shell .pr-table tbody td {
        border-bottom-color: rgba(51, 65, 85, 0.9);
    }

    .protection-shell .pr-table tbody tr:hover td {
        background: var(--brand-primary-soft, rgba(14, 165, 233, 0.08));
    }

    .protection-shell .pr-table a.pr-sort {
        color: inherit;
        text-decoration: none;
    }

    .protection-shell .pr-table a.pr-sort:hover {
        color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-field {
        width: 100%;
        border: 1px solid rgba(148, 163, 184, 0.6);
        border-radius: var(--brand-radius-lg, 0.75rem);
        background: #ffffff;
        padding: 0.45rem 0.7rem;
        font-size: 0.875rem;
    }

    .protection-shell .pr-field:focus {
        outline: none;
        border-color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-label {
        display: block;
        margin-bottom: 0.25rem;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        color: rgb(71 85 105);
    }

    .protection-shell .pr-hint {
        margin-top: 0.25rem;
        font-size: 0.72rem;
        color: rgb(100 116 139);
    }

    .protection-shell .pr-error {
        margin-top: 0.25rem;
        font-size: 0.75rem;
        color: rgb(190 18 60);
    }

    .protection-shell .pr-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        border-radius: var(--brand-radius-lg, 0.75rem);
        padding: 0.5rem 0.9rem;
        font-size: 0.8125rem;
        font-weight: 600;
        line-height: 1.2;
        border: 1px solid transparent;
        cursor: pointer;
    }

    .protection-shell .pr-btn:disabled {
        cursor: not-allowed;
        opacity: 0.55;
    }

    .protection-shell .pr-btn-primary {
        background: var(--brand-primary, #0ea5e9);
        color: #ffffff;
    }

    .protection-shell .pr-btn-primary:hover:not(:disabled) {
        background: var(--brand-accent, var(--brand-primary, #0ea5e9));
    }

    .protection-shell .pr-btn-secondary {
        background: #ffffff;
        border-color: rgb(203 213 225);
        color: rgb(51 65 85);
    }

    html[data-theme="dark"] .protection-shell .pr-btn-secondary {
        background: transparent;
    }

    .protection-shell .pr-btn-secondary:hover:not(:disabled) {
        border-color: var(--brand-primary, #0ea5e9);
        color: var(--brand-primary, #0ea5e9);
    }

    .protection-shell .pr-btn-caution {
        background: #d97706;
        color: #ffffff;
    }

    .protection-shell .pr-btn-danger {
        background: #e11d48;
        color: #ffffff;
    }

    .protection-shell .pr-btn-danger:hover:not(:disabled) {
        background: #be123c;
    }

    .protection-shell .pr-btn-sm {
        padding: 0.3rem 0.6rem;
        font-size: 0.72rem;
    }

    .protection-shell summary.pr-summary {
        cursor: pointer;
        list-style: none;
    }

    .protection-shell summary.pr-summary::-webkit-details-marker {
        display: none;
    }

    .protection-shell .pr-mono {
        font-family: "IBM Plex Mono", ui-monospace, SFMono-Regular, monospace;
    }

    .protection-shell .pr-code {
        max-height: 18rem;
        overflow: auto;
        white-space: pre-wrap;
        word-break: break-all;
        border: 1px solid var(--pr-border);
        border-radius: var(--brand-radius-lg, 0.75rem);
        background: var(--pr-soft);
        padding: 0.6rem 0.75rem;
        font-size: 0.72rem;
    }

    .protection-shell .pr-ring {
        border-radius: 9999px;
        -webkit-mask: radial-gradient(farthest-side, transparent calc(100% - 1.1rem), #000 calc(100% - 1.1rem));
        mask: radial-gradient(farthest-side, transparent calc(100% - 1.1rem), #000 calc(100% - 1.1rem));
    }

    .protection-shell .pr-trend {
        display: grid;
        grid-auto-flow: column;
        grid-auto-columns: minmax(1.1rem, 1fr);
        gap: 0.3rem;
        min-width: 18rem;
    }

    @media (max-width: 768px) {
        .protection-shell .pr-table thead th,
        .protection-shell .pr-table tbody td {
            padding: 0.5rem 0.55rem;
        }
    }
</style>
