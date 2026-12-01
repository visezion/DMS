# Admin dashboard design system

Calm, simple, professional: neutral greys, one accent colour (the brand primary from Settings > Branding), no gradients or
glows, no emoji, status always shown as icon + words. No external services: system font stack, inline Lucide icons.

## Navigation

One definition: `app/Support/Navigation/AdminNavigation.php` (`definition()`), filtered per user by `visible($can, $flags)`.
It is rendered by ONE partial, `resources/views/partials/admin-nav.blade.php`, included twice by
`components/admin-layout.blade.php` (desktop sidebar and mobile drawer). The topbar breadcrumb uses `current()`.
Permission gates are the original ones: `perm` = list of any-of lists (all must pass), `only` = `super`, `saas` or `intel`.
Active state = Laravel `routeIs` patterns. Groups are native `<details>`; the group with the current page is open; the
other open/closed choices are remembered in localStorage.

| Group | Items (gate) |
|---|---|
| Overview | Overview |
| Devices | Enroll devices (devices.write), All devices (devices.read/write), Groups (groups.*), Inventory and assets (devices.*; Asset register also assets.view) |
| Workstation Protection | the five Protection pages (protection.view) |
| Software and updates | Software packages, Policies (+ catalog, categories), Updates (patch.view), Jobs, Agent delivery (no gate, as before) |
| Security | Application control (app_control.view), Security hardening (super-admin) |
| Endpoint intelligence | Fleet health ... Simulation, each with its own permission; Autonomy, Autonomous decisions/policies, Risk mappings carry an "Experimental" tag |
| People and support | Directory, Remote support, Helpdesk |
| Classrooms and network | Classrooms, Network |
| Records and help | Audit logs (audit.read), Documentation, Getting started, Admin notes |
| Settings (super-admin) | General, Organization, Branding, Integrations, Certificates and trust, Users, Roles |
| Platform (SaaS mode) | SaaS dashboard, SaaS tenants |

Before: a flat list of about 30 links plus five ad-hoc `<details>`, written twice (desktop and mobile) in the layout, with an
icon-injecting script keyed on link text. All routes and URLs are unchanged.

To add a page: add one `self::item(...)` line to the right group in `AdminNavigation::definition()`. The navigation test
fails if the route does not exist or the icon is missing.

## Icons

`<x-icon name="shield-check" :size="16"/>` (16 inside buttons, badges and nav; 20 in page headers; 40 in empty states).
Decorative by default (`aria-hidden`); keep the text label. Pass `label="..."` only for a stand-alone icon.
Set: Lucide 0.468.0 (ISC). Files live in `backend/resources/icons/lucide/`; to add one, download
`https://unpkg.com/lucide-static@0.468.0/icons/<name>.svg` into that folder. Licence: `backend/resources/icons/LICENSE-lucide.txt`,
notice in `THIRD-PARTY-NOTICES.md`. Unknown names fall back to `circle-dashed`.

## Components (`resources/views/components/ui/`)

| Component | Use |
|---|---|
| `<x-ui.page-header title description icon eyebrow>` actions in the slot | the one h1 of every page |
| `<x-ui.tabs :items label>` | in-page section tabs |
| `<x-ui.card title description icon flush>` + `<x-slot:actions>` | content block |
| `<x-ui.stat label value hint icon tone href>` inside `<section class="ds-stats">` | a real number |
| `<x-ui.badge tone label icon>` (success, warning, danger, info, neutral) | status: icon + text |
| `<x-ui.empty icon title text>` | nothing here yet, and what to do |
| `<x-ui.button variant href icon size>` (primary, secondary, danger, ghost) | one primary per page |
| `<x-ui.alert tone>` | notices |
| `<x-ui.field label for help error>` with `.ds-input` | form fields |
| `.ds-table-wrap > table.ds-table`, `.ds-list`, `.ds-grid-2` | tables and lists |

## Tokens and critical CSS

`resources/views/partials/design-system.blade.php` is inlined in the layout head, so the shell and components look right even when
the compiled Tailwind build on a server is stale (no `npm run build` needed). Tokens: `--ds-bg/surface/border/text/text-2/muted`,
`--ds-accent*` (derived from the brand primary, darkened for text and buttons so contrast stays at or above 4.5:1),
`--ds-<tone>-bg/fg/bd` for the five statuses, `--ds-radius*` (from the brand radius). Dark theme: `html[data-theme="dark"]`
redefines the tokens. Type: system font stack, 0.875rem body, 1.5rem page title. Spacing: 16px gutters on phones, 32px desktop.
Focus: 2px outline on `:focus-visible`. Phone: no horizontal page scroll (tables scroll inside `.ds-table-wrap`).
Older Tailwind pages keep working through the existing dark-theme overrides in `resources/css/app.css`.

## Adding a page

1. Route + controller as usual; return a view using `<x-admin-layout title="..." heading="...">`.
2. Start with `<x-ui.page-header>`; use cards, stats, badges, empty states.
3. Add the nav line (above). Add a row to the page-render test list if it is a new top-level page.
4. Module pages (Protection, Assets, Helpdesk, ...) use their `<x-module.page>` wrapper, which already renders the header and tabs.

## Honesty rules

Nothing is shown as Protected unless the status logic says so; experimental or rule-based features are labelled; the dashboard
shows only numbers the controller computes.
