# Admin dashboard design system

Clear and friendly, still professional: neutral greys for surfaces and text, the brand primary from Settings > Branding as the
accent, and color used with meaning (the 2026-12 refresh, asked for by the owner: "make it look better"). Status is always shown
as icon + words, never color only. No emoji. No external services: system font stack, inline Lucide icons.

How a page is built (reference pages: Getting started, Power schedules):

1. Page header (one h1, a short line, the "?" help).
2. A summary at the top when the page has key numbers or progress: `<x-ui.hero>` (tone strip, the body with progress, chips and
   the main action, an optional aside with a progress ring or key facts), or a row of `<x-ui.stat>` tiles. The hero has no
   heading block (icon, title, text): that repeated the page header and the stat tiles, so the title only names the section
   for screen readers, and a hero with no body renders nothing. Lists of records start with stat tiles
   or go straight to the table; they do not need a hero.
3. Content in cards with icon titles; long forms as numbered steps (`<ol class="ds-steps">` with `<x-ui.step>`); important
   either/or choices as `<x-ui.choice>` cards; histories as `<ol class="ds-timeline">` with `<x-ui.timeline-item>`.
4. Empty states say what is missing and offer the action (`<x-ui.empty>` with a button).
5. Dangerous actions at the end, in their own red-bordered card.

Gradients are allowed only as thin tone strips (hero top edge, progress fills). Depth comes from the layered `--ds-shadow`.
Dense pages (tables, logs) stay dense: improve the summary, toolbar, table and empty state, not the density.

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
| Software and updates | Software packages, Policies (+ catalog, categories), Updates (patch.view), Jobs, Agent delivery (jobs.write, the page's own requirement) |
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

## Where everything lives (Settings hub, module tabs, quick search)

Three layers, all driven by PHP definitions in `app/Support/Navigation/` and all permission-filtered by one rule
(`NavContext::allows`: the entry's own `only`/`perm` gate AND the `permission:` middleware of its target route, so nothing links to a 403):

| Layer | Where | Definition |
|---|---|---|
| Sidebar (daily work) | left menu, groups; legacy pages collapsed under "More" in a group | `AdminNavigation` |
| Settings hub | `/admin/settings/all` ("All settings" first in the Settings group, gear icon in the top bar, Ctrl+K) | `SettingsCatalog` |
| Module tabs | under the page header of Settings, Automation, Devices, Software and updates, Security, Account, Records, Platform | `ModuleMenus` (drawn by `<x-ui.page-header>` through `<x-ui.module-menu>`) |
| Quick search | Ctrl+K / Cmd+K or the search box in the top bar; JSON embedded per user | `CommandPalette` (nav pages + hub entries + key actions) |
| Breadcrumbs | top bar, every page: Home > Group > Page | `Breadcrumbs` |

`/admin/settings` stays the General settings page (URL unchanged); the hub is `/admin/settings/all`.
Modules that already draw their own tab strip (Helpdesk, Remote support, Network, Classrooms, Updates, Application control,
Workstation Protection, Assets, Directory, Access control) are not in `ModuleMenus`, so a page never has two strips.

### Hub categories and the screens in them

| Category | Screens (page, who may open it) |
|---|---|
| Organization and branding | General settings (super-admin: platform defaults, sign-in and MFA policy, environment and transport, enrolment, agent policy, operations controls), Organization (settings.manage), Branding (super-admin) |
| People and access | Users, Roles and permissions (super-admin), Directory sources LDAP/OIDC (directory.view), Sign-in and MFA policy (General settings), Local admin passwords (directory.view), My profile and MFA, My security keys (every admin). API tokens: there is no screen; tokens are issued through the API login |
| Devices and agents | Enroll devices (devices.write), Agent delivery (jobs.write), Agent policy (General settings), Branch relays (relays.view/manage), Groups (groups.read) |
| Protection and security | Protection settings, Protection policies, Protected drives, Engine updates (protection.view), Application control policies (app_control.view), Security hardening (super-admin), Certificates and trust (platform.admin) |
| Software and updates | Software packages (packages.read), Policies (policies.read), Policy catalog (super-admin), Update rings (patch.view) |
| Classrooms | Rooms, Profiles, Timetable (classroom.view or manage) |
| Network | Network settings: SNMP credentials, OUI import, sweep opt-in (network.view; changing needs network.manage), Subnets |
| Support | Helpdesk settings: SLA, automatic tickets, self-service link (helpdesk.manage), Remote support rules and device links (remote.view; saving rules needs settings.manage) |
| Automation and AI | Workflows (automation.view), AI helpers and provider (ai.use), Endpoint intelligence and legacy tools (automation.view) |
| Integrations and notifications | Integrations: LDAP, OIDC, MeshCentral, Guacamole, NetBox, AI/LLM provider, mail, chat, webhooks, and notification routing (settings.manage) |
| Backup and recovery | Backups and restore drills (backup.view/manage), Endpoint file backup (endpoint_backup.manage), Configuration history (config.history.view) |
| System | Platform settings (General), Organisations/tenants and Platform dashboard (SaaS mode, platform admin), Audit logs (audit.read), Documentation |

### Module menus (tabs)

Settings: All settings, General, Organization, Branding, Integrations, Certificates and trust, Users, Roles. Automation: Workflows, Runs and
approvals, AI helpers, Endpoint intelligence and legacy. Devices: All devices, Enroll devices, Groups, Branch relays, Inventory and assets.
Software and updates: Packages, Policies, Policy catalog and categories, Jobs, Agent delivery, Updates. Security: Security hardening,
Application control, Workstation protection, Certificates and trust, Audit logs. Account: Profile and MFA, Security keys. Records and help:
Audit logs, Documentation, Getting started, Admin notes. Helpdesk (own strip): Tickets, Knowledge base, Reports, Settings.
A tab with no page of its own to highlight is a link out to a neighbouring module.

### Adding a settings screen

Add one `self::e(...)` line to the right category in `SettingsCatalog::definition()` (give it the route name; permission comes from the
route's middleware, add `perm`/`only` only when the controller checks something the middleware does not). Add a tab to `ModuleMenus` if the
module has no strip. Pages reached from Ctrl+K appear automatically from the sidebar and the hub. `tests/Feature/Web/SettingsHubTest.php` fails
if a route is missing, an icon is missing, or any link the hub, sidebar or palette offers a user answers 403 or 404.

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
| `<x-ui.hero tone title>` + `<x-slot:aside>` | page summary: key numbers, progress, main action (tone: accent, success, warning, danger, neutral); no visible heading, title is the screen-reader name |
| `<x-ui.progress value max label tone>` / `<x-ui.progress ring sub size>` | progress bar or ring with the percentage |
| `<ol class="ds-steps">` + `<x-ui.step number state title icon>` | numbered path or long form (state: done, current, todo, skipped) |
| `<x-ui.choice type name value checked title text icon>` | a radio or checkbox drawn as a large card |
| `<x-ui.section title text icon>` + actions in the slot | heading between cards |
| `<ol class="ds-timeline">` + `<x-ui.timeline-item tone icon>` | history entries |
| `.ds-chip` (`data-tone`), `a.ds-chip` | small labels and links (targets, missing items) |

## Tokens and critical CSS

`resources/views/partials/design-system.blade.php` is inlined in the layout head, so the shell and components look right even when
the compiled Tailwind build on a server is stale (no `npm run build` needed). Tokens: `--ds-bg/surface/border/text/text-2/muted`,
`--ds-accent*` (derived from the brand primary, darkened for text and buttons so contrast stays at or above 4.5:1),
`--ds-<tone>-bg/fg/bd` for the five statuses, `--ds-radius*` (from the brand radius). Dark theme: `html[data-theme="dark"]`
redefines the tokens. Type: system font stack, 0.875rem body, 1.5rem page title. Spacing: 16px gutters on phones, 32px desktop.
Focus: 2px outline on `:focus-visible`. Phone: no horizontal page scroll (tables scroll inside `.ds-table-wrap`).
Older Tailwind pages keep working through the existing dark-theme overrides in `resources/css/app.css`.

## Branding

One source: `App\Support\Branding` (never read `ui.branding` in a view). It reads Settings > Branding and the organisation name,
caches per request, never throws, and falls back to defaults when nothing is configured or the database is down (setup wizard,
error pages).

**Configurable** (Settings > Branding, super admin): project name, tagline, primary colour, secondary accent, background, sidebar
tint, corner radius, logo, favicon (uploads go through `SecureUploadStore`, served by `UploadedAssetController`). Name order:
project name set in Branding, else the organisation name (`org.name`, set by the setup wizard), else "DMS". Defaults: name DMS,
sky-blue primary, bundled shield mark instead of a logo, inline shield favicon (no external request).

**Where it applies**: admin layout and every module page (title "<Page> · <Brand>", sidebar logo/name, favicon); sign-in, MFA and
sign-up; welcome page; first-run setup wizard (defaults until the organisation name is saved, then that name); public helpdesk
request form; error pages 403/404/409/419/429/500/503 (`resources/views/errors`, self-contained, no Vite/session/database
needed); notification e-mails (branded HTML header with logo or name, plus a plain-text part, "[Brand] SEVERITY: title", From name
defaults to the brand); asset label print page (brand line on each label). Partials: `partials/branding-head` (favicon +
`:root` variables, include in every `<head>`), `partials/brand-mark`, `emails/notification`.
Not branded on purpose: technical names (DMS Freeze, DMS Native Protection, job types), agent install scripts and the PKI root
download (plain text), and the agent's on-PC messages (see below).

**Contrast rules**: the configured primary is used as-is only for decoration (borders, tints, chart-like marks). Anything that
carries text uses derived variables computed server-side by `Branding::derive()`: `--brand-primary-strong` (text and button
background, at least 4.5:1 on white and on its own 10% tint, darkened step by step keeping the hue), `--brand-primary-on-strong`
(white or near-black, whichever reads better on it), and for dark theme `--brand-primary-on-dark` (at least 4.5:1 on the dark
surfaces and tint, lightened) with `--brand-primary-on-on-dark`. Design-system tokens map onto them: `--ds-accent-strong`,
`--ds-accent-text`, `--ds-focus`, `--ds-on-accent`. New components must use the `--ds-*` tokens, never raw `--brand-primary` for
text or a white label on `--brand-primary`. `tests/Unit/BrandingContrastTest` checks the rule for a spread of colours.

**Agent-side text**: the agent's consent and lock messages do not carry the brand name today (the payloads have technician,
method and reason only). Showing the organisation name there needs a server payload field plus an agent change and is
deliberately not part of this change.

## Adding a page

1. Route + controller as usual; return a view using `<x-admin-layout title="..." heading="...">`.
2. Start with `<x-ui.page-header>`; use cards, stats, badges, empty states.
3. Add the nav line (above). Add a row to the page-render test list if it is a new top-level page.
4. Module pages (Protection, Assets, Helpdesk, ...) use their `<x-module.page>` wrapper, which already renders the header and tabs.

## Honesty rules

Nothing is shown as Protected unless the status logic says so; experimental or rule-based features are labelled; the dashboard
shows only numbers the controller computes.
