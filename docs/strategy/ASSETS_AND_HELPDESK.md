# Assets and lifecycle, and the ITSM-lite helpdesk

Status: v1 (roadmap P3). Code: `app/Services/Assets`, `app/Services/Helpdesk`, `app/Http/Controllers/Web/Assets`, `app/Http/Controllers/Web/Helpdesk`,
`app/Providers/AssetsHelpdeskServiceProvider.php`, routes in `routes/assets.php` and `routes/helpdesk.php`, tests in `tests/Feature/Assets` and `tests/Feature/Helpdesk`.

## Permissions

| Permission | Allows |
|---|---|
| `assets.view` | Asset register, history, labels, CSV export, licences and compliance, planning and reports (read) |
| `assets.manage` | Create, edit, assign, retire, record repair/maintenance, CSV import, inventory backfill, licences, planning thresholds |
| `helpdesk.view` | Ticket list and page, published knowledge base, reports, download of attachments |
| `helpdesk.work` | Create tickets, comment, change status, take a ticket yourself, set priority, link devices/articles, attach files |
| `helpdesk.manage` | Assign to other people or teams, decide change approvals, SLA targets, automatic tickets, self-service form |
| `kb.manage` | Write, publish and delete knowledge base articles (drafts are visible only to these people) |

The migration `2026_12_04_100200_add_assets_helpdesk_permissions` inserts them idempotently and grants them to super-admin roles.
Existing pages (`/admin/assets`, `/hardware`, `/software`, `/clients`) keep `devices.read`.

## Assets

* **One record per thing.** `assets` rows are either *managed* (`device_id` set, 1:1 with a device, unique) or *unmanaged* (monitors, printers,
  projectors, network gear...), created by hand or by CSV.
* **Auto-feed.** `Device::saved` (only when the device is new or its tags/hostname/serial/OS changed) calls `AssetInventorySync`. It reads
  `tags['inventory']` and fills manufacturer, model, serial, CPU, RAM, disk total, OS, BIOS and MAC addresses. A hash of the extracted facts
  makes an unchanged check-in a no-op (no write, no history). A person's edit of manufacturer/model/serial is remembered
  (`manual_overrides`) and not overwritten. History records only material changes (hardware, serial, BIOS, MACs, OS family), not every Windows
  build. The hook swallows its own failures: it can never break a check-in. `Sync from inventory` (register page) backfills existing devices.
  A deleted device record detaches the asset (kept, with a history entry).
* **Fields.** Asset tag (auto `AST-00001` or your own), name, kind, status (in stock, deployed, in repair, retired, disposed), condition,
  assigned person (directory user, or free text), site/building/room (free text; the classroom module has its own rooms table, linking the two is a follow-up), supplier, purchase
  date/cost/currency/invoice, warranty end and provider, notes.
* **History is append-only** (`asset_events`): created, linked, inventory, assigned/unassigned, moved, status, condition, purchase/warranty,
  repair, maintenance, retired, disposed, note. The model refuses update and delete. Assigning a person puts a stocked asset in *deployed*; a
  repair that starts sets *in repair*, a completed one releases it.
* **Labels.** `Print labels` gives a printable page with a **Code 39** barcode (inline SVG, no dependency, no external request). QR codes
  are not generated because no QR library is installed and adding a dependency needs an explicit decision; the barcode scans with any 1D scanner.
* **CSV.** Export and import (`asset_tag, name, kind, manufacturer, model, serial_number, status, condition, assigned_to, site, building, room,
  supplier, purchase_date, purchase_cost, currency, invoice_ref, warranty_end, warranty_provider, notes`). Import is preview first, then apply
  with a one-time token tied to the person. Rows match by tag, else serial. Exported cells starting with `= + - @` are neutralised.
  A row with an unknown `kind`, `status` or `condition`, or a warranty that ends before the purchase date, is listed as an error in the preview and
  is not imported (it used to be changed to `other` silently). The asset form refuses the same warranty/purchase order.
* **Warranty lookup is manual or CSV only.** Manufacturers' warranty pages forbid automated scraping in their terms and have no stable public
  API; scraping would be fragile and risk the organisation's standing with the vendor. If a vendor offers a licensed API later, add a connector
  through the Integrations framework rather than screen-scraping.
* **Software.** Installed software is aggregated live from inventory (one count per device, versions listed). A *licence* record has a name, a
  match text ("installed title contains"), seats, expiry, supplier, cost and a key stored with Laravel `encrypted` casting (hidden from
  serialisation; the page shows only the last four characters and a new key replaces the old one). Compliance = devices with a matching title
  versus seats: `compliant`, `over` (installs exceed seats), `expired`, `expiring` (only if a warning window is configured).
* **Replacement planning.** Thresholds are **empty by default** (setting `assets.replacement`): maximum age (years), warranty ends within N
  days, warranty already ended, minimum RAM, minimum disk, licence expiry warning. Only the criteria that are set are evaluated. An asset lacking
  the data for a set criterion (no purchase date, no inventory) is listed as *cannot be judged* rather than guessed.
* **Reports.** Counts by status and kind, age in whole years (from purchase date), warranty valid/expired/unknown, licence compliance.

## Helpdesk

* **Tickets.** Type (incident, request, change, maintenance), priority, status workflow
  `new -> open/pending/resolved/cancelled`, `open <-> pending`, `resolved -> open/closed`, `closed/cancelled -> open`. Numbers `TKT-00001` are
  sequential. Requester: directory person or a free e-mail address (an address that matches the directory is linked silently). Linked device
  and/or asset (a device link finds its asset and vice versa). Public and internal comments. Every step appends to `ticket_events`
  (append-only, enforced in the model).
* **SLA.** `sla_policies`: first-response and resolution minutes per priority, edited under Helpdesk, Settings. **There are no default targets**:
  a priority without a policy has no due time and cannot breach. Calendar time, no business-hours calendar in v1. Due times are set on
  creation and recalculated when the priority changes. Breach flags are evaluated on every change and by a scheduled sweep every minute; a flag,
  once set, stays set. A first public reply by staff stops the response clock.
* **Attachments** use the secure upload store (`SecureUploadStore::storePrivateFile`): type decided from the file content (PNG, JPEG, GIF, WebP,
  PDF, plain text; no HTML or SVG), generated name, stored under `storage/app/private`, streamed only to signed-in people with `helpdesk.view`
  with `Content-Disposition: attachment`, `nosniff` and a sandbox CSP. 5 MB limit.
* **Changes** open an `ApprovalRequest` (`request_type = change_request`, so it also shows in the approvals list). The ticket cannot move to
  *open* or *resolved* until the approval is approved; approving asks for the approver's own password and the requester may approve their own change (no second person; the decision and a denied password are audited); a rejection cancels the ticket. A decision
  taken through the generic approvals API is noticed on the next transition.
* **Knowledge base.** Markdown, rendered with raw HTML stripped and unsafe link schemes refused. Drafts only for `kb.manage`. Articles link to
  tickets (published only).
* **Ticket page** shows device health (status, last seen, OS, agent, protection state, latest health score) and links only to features that
  exist and that the person may use: device page, Workstation Protection device page, Updates device page, diagnostics/telemetry, health detail.
  Nothing is faked: **remote support** is built separately; when it lands, add one `$add(...)` line in `TicketController::deviceActions`. The
  device page shows the asset and open tickets (view composer plus one include; `AdminConsoleController` is untouched).
* **Tickets from events.** `EventTicketCreator` (listeners in `AssetsHelpdeskServiceProvider`): critical `ProtectionEvent`, critical
  `DeviceSecurityEvent` and a patch failure (`PatchRunDevice.alerted` turning true) open an incident with the device linked. Dedupe: one active
  ticket per key (`protection:{device}:{type}`, `security:{device}:{kind}`, `patch:{device}`); repeats raise the occurrence counter and add a
  history line. After resolve/close the next occurrence opens a new ticket. Settings: master switch, per source, priority (default high).
  These listeners are local inserts like the Integrations ones. Notifying people about the new ticket uses the existing Integrations routes
  (`protection.alert`, `security.event`, `patch.failed` already go out by SMTP/webhook); a dedicated `ticket.created` event type is a follow-up.
* **Self-service form.** DMS has no end-user sign-in (SSO is for console administrators), so v1 uses a **secret link per organisation**
  (`/helpdesk/request/{token}`), created under Settings. Only the SHA-256 of the token is stored; the link is shown once; rotating or disabling
  kills it. Wrong token, disabled form and no form all return the same 404. Rate limit 10/minute and 60/hour per IP (named limiter
  `helpdesk-request`), hidden honeypot field, encrypted minimum-fill-time stamp (3 s to 24 h): no CAPTCHA, no third party. A dropped (bot)
  submission gets exactly the same redirect and text as a real one; the confirmation never contains a ticket number, so the form cannot be used
  to enumerate people or tickets; the directory match is silent. `Referrer-Policy: no-referrer`, `noindex`, `no-store`, frame denial.
  If end-user SSO appears later, put a signed-in variant behind it and keep this token form optional.
* **E-mail-in (optional, not built).** Design: an Integrations *inbound* connector polls an IMAP mailbox (TLS only, credentials in the
  connector's encrypted secrets), creates `source = email` tickets with the sender as free requester, appends replies to a ticket when the
  subject carries `[TKT-00012]`, ignores auto-replies (`Auto-Submitted`, `Precedence: bulk`) and rate limits per sender. Not implemented because it
  needs a mailbox to test against and a loop-prevention policy that the owner should choose.
* **AI guardrails.** An AI assistant may *draft* (`TicketService::addAiDraft`: internal, flagged "AI draft, not sent", never counts as a
  response) and summarise. `transition`, `decideChange` refuse a call made with `$viaAi = true` or without a person, so an AI caller cannot
  close, resolve, cancel or approve. A person must read a draft and click *publish as my reply* (`publishDraft`), which records them as author.
  No AI is wired to these endpoints in v1; the guard is in the service so any future caller gets it.
* **Reports.** Open by priority, by status, by type and source, SLA response/resolution breaches, mean time to resolve (created to resolved,
  computed from the tickets, overall and per priority and technician), per-technician open/resolved. No benchmarks.

## Navigation

Existing *Asset Management* sidebar section gains **Asset Register** (it also shows the new tab strip on the old pages); one new top-level
**Helpdesk** link. Users with only `assets.view` and no `devices.read/write` do not see the Asset Management group in the sidebar (it is gated
by the existing device permissions) but can use the URLs and the Helpdesk link works independently.

## Known limits (v1)

* Installed-software aggregation reads every device's inventory per page view (fine for hundreds of devices; add a cached snapshot table for thousands).
* Asset location is free text (not yet linked to classroom rooms).
* No business-hours SLA calendar, no pause-on-waiting, no requester notifications by e-mail from a ticket (use Integrations routing).
* Barcode is Code 39 only (no QR).
