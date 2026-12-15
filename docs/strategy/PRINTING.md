# Printing module: design and contract

Status: **in development, pilot.** Approved plan: per-organization print servers (CUPS, Samba print server), printers deployed
to Windows PCs by the agent, server-side queue management over SSH, optional PaperCut connector. DMS ships no PaperCut
files and requires no paid licence. This file is the contract the backend, the agent and the UI build against: change it
first when a shape changes.

## Rules

- Nothing hard-coded: addresses, ports, queue names, driver names come from per-tenant connector config or printer rows.
- Secrets (SSH keys, PaperCut token and health key) live only in `connector_instances.secrets` (encrypted). Never in job
  payloads, job results, audit records, logs, URLs or HTML.
- Point and Print is never weakened. DMS refuses `NoWarningNoElevationOnInstall`≠0, `UpdatePromptSettings`≠0,
  `RestrictDriverInstallationToAdministrators`=0, `RpcUseNamedPipeProtocol`≠0 and `RpcAuthnLevelPrivacyEnabled`=0
  (`App\Services\Printing\PointAndPrintGuard`). The Windows 11 named-pipe workaround is never offered: if Samba spoolss
  does not work over RPC/TCP, the answer is IPP to CUPS.
- All tables are tenant-scoped (`BelongsToTenant`, `tenantParents()`), migrations have `down()`.
- Every UI string has Turkish in `backend/lang/tr/runtime/printing*.php`.

## Connectors (app/Integrations/Connectors)

| id | Class | config (non-secret) | secrets |
|---|---|---|---|
| `cups` | `CupsConnector` | `host`, `ipp_port` (default 631), `use_tls` (default true: `ipps`), `ca_pem` (optional), `allow_private_network` (default true), SSH block | SSH block secrets |
| `smb_print_server` | `SmbPrintServerConnector` | `host`, `cups_backend` (bool, default true: Samba with CUPS, manageable over SSH; false: Windows print server, not managed), `allow_private_network`, SSH block | SSH block secrets |
| `papercut` | `PaperCutConnector` | `server_host`, `server_name` (optional), `client_port` (default 9191), `api_port` (default 9192), `ca_pem` (optional), `allow_private_network` (default true), `licence_confirmed` (must be true) | `xmlrpc_token`, `health_key` |

SSH block (queue management, optional; defined once in `App\Services\Printing\Server\PrintServerSsh::schemaFields()` and
merged into both print-server manifests): config `ssh_enabled` (default false), `ssh_host` (empty = `host`), `ssh_port`
(default 22), `ssh_user`, `ssh_host_key_sha256` (pinned, required when enabled); secrets `ssh_private_key`,
`ssh_private_key_passphrase` (optional). The SSH user is in the `lpadmin` group, no sudo.

A tenant has at most one `papercut` instance. Printers reference a print server by explicit `connector_instance_id`
(never `firstEnabled()`). Disabling a connector never removes printers from PCs; deleting one that printers use is refused.

Tenant settings (`ControlPlaneSetting`, not secret): `printing.enabled` (bool, default false),
`printing.printer_authority` (`dms` | `papercut_print_deploy`, default `dms`; with Print Deploy DMS deploys only the
PaperCut client config and sends `printers: []` without removing anything: see `manage_printers`),
`printing.papercut_package_version_id` (the tenant's uploaded PaperCut client package version, optional).

## Tables

- `printers`: `id` uuid, `tenant_id`, `name` (display name and the local Windows queue name; unique per tenant, ignoring case: Windows printer names are case insensitive), `kind`
  (`ipp` | `smb` | `tcpip`), `connector_instance_id` (nullable; required for `smb`, optional for `ipp`), `queue_name`
  (nullable; smb share or CUPS queue), `ipp_url` (nullable; direct IPP printers only), `host` (nullable; tcpip), `port`
  (nullable int; tcpip, default 9100), `protocol` (`raw` | `lpr`, tcpip), `lpr_queue` (nullable), `driver_name` (nullable;
  required for tcpip), `driver_package_version_id` (nullable; a package that installs the driver), `location`,
  `comment`, `enabled` (bool), `created_by` (nullable int), timestamps.
- `printer_assignments`: `id`, `tenant_id`, `printer_id`, `target_type` (`device` | `group`), `target_id` uuid,
  `created_by`, timestamps; unique (`printer_id`, `target_type`, `target_id`).
- `print_device_syncs`: `id`, `tenant_id`, `device_id` (unique), `dirty` bool, `desired_hash`, `queued_hash`,
  `applied_hash`, `status` (`idle` | `queued` | `applied` | `partial` | `failed` | `refused`), `refusal` (nullable text),
  `attempts` int, `next_attempt_at`, `last_job_id` (nullable uuid), `last_result_at`, timestamps.
- `print_device_states`: `id`, `tenant_id`, `device_id`, `printer_id` (nullable), `local_name`, `status`, `message`
  (max 500), `observed_at`; unique (`device_id`, `local_name`).
- `print_server_changes`: `id`, `tenant_id`, `connector_instance_id`, `action` (`import` | `create_queue` |
  `remove_queue`), `queue_name`, `before` json, `after` json, `status` (`ok` | `failed`), `error` (scrubbed),
  `duration_ms`, `actor_user_id`, `created_at`.

Permissions: `printing.view`, `printing.manage` (printers, servers, queues, settings), `printing.deploy` (assignments,
sync now). Routes `admin.printing.*` in `routes/printing.php`.

## Validation (backend `App\Services\Printing\PrintingRules` and agent `PrintPayload` use the same rules)

| field | rule |
|---|---|
| printer `name` | `^[A-Za-z0-9][A-Za-z0-9 ._()-]{0,63}$` |
| `host` | `^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*$` (hostname or IPv4; no IPv6, no userinfo) |
| `lpr_queue`, and the CUPS queue name of an `ipp` printer (`smb` has its own row) | `^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$` (no spaces, quotes, slashes, `@`, commas, leading `-`) |
| `queue` of a kind `smb` printer | `^[A-Za-z0-9](?:[A-Za-z0-9._ -]{0,78}[A-Za-z0-9._-])?$` (`PrintingRules::SMB_SHARE`, agent `PrintRules.SmbShare`): the queue rule plus single spaces inside the name (never first or last; no tab, quote, slash or control character). The name is only ever data: a separate `rundll32` argument (`/n`, then `\host
ame`, quoted by `ProcessStartInfo.ArgumentList`), a WQL filter with the existing escaping, or JSON. **Agent 1.13.1 or newer** (`PrintingRules::SMB_SPACES_MIN_AGENT_VERSION`): an older agent rejects the whole `print_sync` job for one invalid value, so `PrintDesiredState` never sends a name with a space to it; that printer is skipped and the PC page shows "Needs a newer DMS agent" while the other printers of the PC still sync. |
| `driver` | empty, or `^[A-Za-z0-9][A-Za-z0-9 ()._+,/-]{0,199}$` |
| `ipp_url` | scheme `ipp` or `ipps`; host matches `host`; optional port 1-65535; path `^/[A-Za-z0-9._/-]{0,200}$`; no userinfo, query or fragment. The add and edit forms also accept `http://` and `https://` and store them as `ipp://` and `ipps://` (`PrintingRules::toIppAddress`, the same conversion as "add by address"); the agent only ever sees `ipp` or `ipps`. For a printer on a `cups` connector the backend builds it: `ipps://<host>:<ipp_port>/printers/<queue>` (`ipp://` when `use_tls` is false) |
| `port` | integer 1-65535 |
| `protocol` | `raw` or `lpr` |
| PaperCut config | keys exactly `server-name`, `server-ip`, `server-port`; `server-name` and `server-ip` match `host` (or empty), `server-port` digits 1-65535 as a string |

## Agent job `print_sync` (agent 1.10.0 or newer: `PrintingRules::MIN_AGENT_VERSION = '1.10.0'`)

One job per device (`target_type=device`), never fanned out from a group job. No automatic retry
(`PrintingRules::disablesAutoRetry`): the reconciler re-queues. A newer `print_sync` supersedes pending ones
(`JobHousekeeping::cancelJobs(..., 'superseded')`). Payload (integers and strings only, no floats; printers sorted by
`key`):

```json
{
  "schema": 1,
  "desired_hash": "<sha256 hex of the canonical JSON of {manage_printers, printers, papercut}>",
  "manage_printers": true,
  "printers": [
    {"key": "<printer uuid>", "name": "Lab 1 Printer", "kind": "ipp", "ipp_url": "ipps://print.example.org:631/printers/lab1"},
    {"key": "<uuid>", "name": "Lab 1 Laser", "kind": "smb", "host": "print.example.org", "queue": "lab1-laser", "driver": "HP Universal Printing PCL 6"},
    {"key": "<uuid>", "name": "Room 204", "kind": "tcpip", "host": "10.1.2.3", "port": 9100, "protocol": "raw", "lpr_queue": "", "driver": "Generic / Text Only"}
  ],
  "papercut": {"present": true, "config": {"server-name": "papercut.example.org", "server-ip": "", "server-port": "9191"}}
}
```

- `manage_printers: false` (printer authority = PaperCut Print Deploy): the agent adds and removes no printers.
- `papercut: null`: PaperCut is not managed by DMS on this device; the agent leaves any PaperCut config alone.
  `{"present": false}`: remove what DMS added (config values it wrote, the Run entry it created).
- One invalid entry rejects the whole job (status `failed`, `error_code` `invalid_payload`), and nothing changes.

Agent behaviour:
- `ipp`: `Add-Printer -Name <name> -IppURL <url>` (Microsoft IPP Class Driver), machine-wide.
- `smb`: `rundll32 printui.dll,PrintUIEntry /ga /n\\<host>\<queue> /q` (per-machine connection, appears at the next user
  logon: status `pending_logon`). Removal `/gd` (status `pending_removal_logon` until the next logon). If `driver` is set
  and not in the driver store, status `failed` with "driver not installed" (install it with its package first).
- `tcpip`: port named by the agent (`DMS_<host>_<port>`), `Add-PrinterPort`, `Add-Printer -DriverName` (driver must be in
  the driver store; never `-InfPath`).
- Windows protected print mode on: `smb` and `tcpip` entries get `refused_wpp`, `ipp` still works.
- The agent removes only printers recorded in its ledger (`ProgramData\DMS\Agent\state\printing`, signed state) whose
  connection still matches. A same-named printer it did not create is never touched: `conflict_existing`.
- The signed desired state is re-applied at service start (frozen PCs). An expired stored state changes nothing.
- PowerShell only through the shipped script `dms-printing.ps1` with `-File` and JSON on stdin; never `-Command`; no
  registry writes for Point and Print (read only).

Result (the job result object; `status` `success` unless the payload was invalid or the platform failed entirely):

```json
{
  "desired_hash": "<echo>",
  "printers": [{"key": "<uuid>", "name": "Lab 1 Printer", "status": "installed", "message": ""}],
  "removed": [{"name": "Old Printer", "status": "removed", "message": ""}],
  "papercut": {"status": "configured", "message": ""},
  "wpp": false
}
```

Printer statuses: `installed`, `pending_logon`, `refused_wpp`, `conflict_existing`, `failed`. Removed statuses:
`removed`, `pending_removal_logon`, `failed`. PaperCut statuses: `configured`, `not_installed`, `removed`, `unchanged`,
`failed`, `not_managed`.

## Print profiles

A print profile is a named printer setup given to groups and PCs: printers with settings per printer, a default printer, a
PaperCut client choice and a priority. Printer assignments (`printer_assignments`) keep working next to profiles.

Tables (reversible migrations `2026_12_20_10000x`, tenant-scoped with `BelongsToTenant`):

- `print_profiles`: `id`, `tenant_id`, `name` (unique per tenant, max 80), `description` (max 500), `priority` (0 to 1000,
  default 50), `enabled`, `default_printer_id` (nullable; must be one of the profile's printers), `default_printer_mode`
  (`none` | `set_once` | `always`), `papercut_mode` (`inherit` | `on` | `off`), `papercut_server` json (`server-name`,
  `server-ip`, `server-port`; only with `on`, empty means the organization's server), `created_by`, timestamps.
- `print_profile_printers`: `profile_id`, `printer_id`, `settings` json (section "Printer settings" below), `print_ticket_id`
  (nullable), `sort`; unique (`profile_id`, `printer_id`). At most 50 printers per profile. An `smb` printer takes no
  settings and no ticket.
- `print_profile_assignments`: `profile_id`, `target_type` (`device` | `group`), `target_id`; unique triple.
- `print_tickets`: `name`, `source` (`upload` | `captured`), `source_device_id`, `source_printer`, `xml` (at most 256 KB,
  cleaned by `PrintTicketXml`), `sha256`, `created_by`.
- `print_captures`: `device_id`, `printer_name`, `job_id`, `status` (`pending` | `done` | `failed`), `message`, `driver`,
  `capabilities` json (at most 100 features of 200 options), `current` json, `print_ticket_id`, `created_by`.
- Added columns: `print_device_states.settings_status`, `settings_message`; `print_device_syncs.default_printer_status`,
  `default_printer_message`.

Conflict rule (`PrintProfileResolver`). The enabled profiles of a PC are ordered:

1. given to the PC itself before given through a group;
2. higher `priority` first;
3. name (alphabetical).

| What | Comes from |
|---|---|
| Printers | the union of all profiles and the direct printer assignments |
| Settings and PrintTicket of one printer | the first profile in the order that has the printer, all keys together (never mixed) |
| Default printer | the first profile that sets one |
| PaperCut client | the first profile whose `papercut_mode` is not `inherit`; otherwise the organization setting |

Every case where a later profile loses is reported as a conflict (`kind` settings, default_printer or papercut). The
profile page, the PC page and the group page show the order and the winners. A disabled profile reaches nothing.

The agent writes only the settings the winning profile names, on top of what the printer has. "Leave as it is" means
not touched, so a value that an earlier profile wrote stays on the printer until a profile names another value (seen in
the TESTPC lab: after a higher-priority profile set colour, two-sided and the tray of the earlier profile remained).

Changes sync at once: saving, giving, removing or deleting a profile calls `PrintSyncService::syncNow` for the PCs before
and after the change (at most 50 PCs inside the request; the others are marked dirty and `dms:printing:tick` queues them
within 5 minutes). A turned off profile reaches no PC. Captures the PC does not answer within an hour are marked failed by
the tick. Giving a profile to a group of more than 25 PCs, or deleting one that reaches more than 25 PCs,
asks for the admin's password again. Audit actions: `printing.profile.created`, `updated`, `deleted`, `duplicated`,
`assigned`, `unassigned`, `exported`, `imported`, `printing.ticket.uploaded`, `printing.ticket.deleted`, `printing.capture.requested`.
The success messages promise "at their next check-in" (a PC is reached when it next answers), not "at once".

Uploads:

- PrintTicket XML (`PrintTicketXml::clean` through `App\Support\SafeXml`): UTF-8 or UTF-16, at most 256 KB, no DOCTYPE or
  ENTITY, no network (`LIBXML_NONET`), no processing instructions, root `psf:PrintTicket` in the Print Schema framework
  namespace, only the elements PrintTicket, Feature, Option, ParameterInit, ParameterRef, Property, ScoredProperty and
  Value, at most 4000 elements and depth 12. Stored re-serialized as UTF-8.
- Profile files, format `dms.print-profile.v1` (JSON, at most 2 MB): the profile, its printers by name and address (print
  server by connector name, never a secret) with settings and tickets. Import shows a plan first (reuse a printer with the
  same name and address, create one, or refuse: same name with another address, or a print server that is not connected
  here). The plan checks every part with the rules of the forms (profile name, priority, default and PaperCut mode, the
  PaperCut server, and each new printer through `PrinterService::problems`, the same checks as saving a printer) and lists each
  problem with its real reason; a file of the right format with bad values is never called "not a DMS print profile file".
  Printer names are matched ignoring case. A failed preview is shown once and not kept; a valid one is kept in the session
  until Import or Cancel, and a new upload replaces it. The imported profile starts turned off and given to nobody.
- PrintTickets: listed on the Print profiles page (name, size, profiles that use it, date). `POST
  admin/printing/profiles/tickets/{id}/delete` (`printing.manage`, audit `printing.ticket.deleted`) is refused while a printer of
  a profile uses the ticket, naming the profile; captures that point at it are cleared.
- Add a printer by address (`PrinterService::createFromAddress`): `http(s)://` and `ipp(s)://` become an `ipp` printer
  (`https`/`ipps` as `ipps`); a shared printer path (two backslashes, host, backslash, queue) becomes `smb` and needs a
  connected print server with that host. A printer with the same address is reused.

Permissions: viewing needs `printing.view`; making, changing, importing, uploading and reading options need
`printing.manage`; giving and removing need `printing.deploy`. Jobs of type `print_sync` and `print_capture` cannot be
made by hand on the Jobs page.

## Printer settings and default printer (agent 1.13.0 or newer: `PrintingRules::SETTINGS_MIN_AGENT_VERSION = '1.13.0'`)

Print profiles (section "Print profiles" above) add optional fields to `print_sync`. `schema` stays 1. An agent older
than 1.13.0 ignores unknown printer fields, so the server never sends `settings`, `print_ticket` or `default_printer` to
it (the printers still go out) and shows "Settings need agent 1.13.0 or newer" (`settings_status = agent_too_old`).

Extra fields of a printer entry (only `ipp` and `tcpip`; for `smb` the print server's queue defaults apply and the server
sends neither field; an `smb` entry with one of them is an invalid payload):

```json
{
  "key": "<uuid>", "name": "Lab 1 Printer", "kind": "ipp", "ipp_url": "ipps://print.example.org:631/printers/lab1",
  "settings": {
    "color": "mono", "duplex": "long_edge", "paper_size": "ISOA4", "orientation": "portrait", "collate": true,
    "quality": "normal", "pages_per_sheet": 2,
    "input_bin": {"ns": "http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords", "name": "AutoSelect"},
    "media_type": {"ns": "http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords", "name": "Plain"},
    "vendor": [{"feature": {"ns": "<uri>", "name": "PageXrxHalftone"}, "option": {"ns": "<uri>", "name": "Auto"}}]
  },
  "print_ticket": "<?xml version=\"1.0\"?><psf:PrintTicket ...>...</psf:PrintTicket>"
}
```

| Field | Rule | Print Schema feature (psk = `http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords`) |
|---|---|---|
| `color` | `color`, `mono`, `grayscale` | psk:PageOutputColor: psk:Color, psk:Monochrome, psk:Grayscale |
| `duplex` | `one_sided`, `long_edge`, `short_edge` | psk:JobDuplexAllDocumentsContiguously: psk:OneSided, psk:TwoSidedLongEdge, psk:TwoSidedShortEdge |
| `paper_size` | `ISOA3`, `ISOA4`, `ISOA5`, `ISOA6`, `ISOB4`, `ISOB5`, `JISB4`, `JISB5`, `NorthAmericaLetter`, `NorthAmericaLegal`, `NorthAmericaTabloid`, `NorthAmericaExecutive`, `NorthAmericaStatement` | psk:PageMediaSize: psk:&lt;value&gt; |
| `orientation` | `portrait`, `landscape` | psk:PageOrientation: psk:Portrait, psk:Landscape |
| `collate` | boolean | psk:DocumentCollate: psk:Collated, psk:Uncollated |
| `quality` | `draft`, `normal`, `high` | psk:PageOutputQuality: psk:Draft, psk:Normal, psk:High |
| `pages_per_sheet` | integer 1, 2, 4, 6, 9 or 16 | psk:JobNUpAllDocumentsContiguously: the option whose ScoredProperty psk:PagesPerSheet has that value |
| `input_bin`, `media_type` | `{ns, name}` | input_bin: the first of psk:PageInputBin, psk:DocumentInputBin, psk:JobInputBin that the printer has and that offers that option (some printers, such as Xerox, report trays only as JobInputBin; the profile page lists the trays of that feature under "Paper tray", `PrintCaptureService::TRAY_FEATURES`, and no agent change is needed). media_type: psk:PageMediaType (there is no job or document media type in the Print Schema). When no such feature has the option, the setting is reported as not supported. |
| `vendor` | list of at most 20 `{feature:{ns,name}, option:{ns,name}}`, no feature twice | that feature: that option |
| `ns` | URI, at most 200 characters, `^[A-Za-z][A-Za-z0-9+.-]*:[^\s"'<>]{1,190}$` | |
| `name` | `^[A-Za-z_][A-Za-z0-9_.-]{0,99}$` | |
| `print_ticket` | string, at most 262144 bytes UTF-8, no DTD, root `PrintTicket` in the framework namespace `http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework` | the base ticket; the settings above are applied on top |

Every settings key is optional; `settings` with no key is invalid (leave it out instead). Unknown keys inside
`settings` are invalid (unlike unknown printer fields, which old agents must tolerate).

Agent behaviour for settings:
- Only for printers in the agent's ledger (created by DMS) whose status is `installed`; never for other printers.
- The agent reads the printer's PrintCapabilities and PrintTicket (`Get-PrintConfiguration`), starts from `print_ticket`
  (or the current ticket), and for each wanted value **copies the matching `psf:Option` element of the capabilities**
  into the ticket's feature (so scored properties such as media size dimensions come from the driver itself). Then
  `Set-PrintConfiguration -PrinterName <name> -PrintTicketXml <xml>` and reads the ticket back.
- A feature or option the printer does not offer is skipped and listed in `not_supported`.
- Settings are written only when the settings hash in the ledger changed or the read-back no longer matches.
- These are the printer's defaults for every user. People can still change settings for one print job.

Top-level field `default_printer` (null: DMS manages no default printer on this PC; remove its task if there is one):

```json
"default_printer": {"name": "Lab 1 Printer", "mode": "set_once", "stamp": "<16 lowercase hex>"}
```

- `name`: the local name of a printer in this payload (`\\host\queue` for `smb`). `mode`: `set_once` (set once per
  `stamp`; people may change it afterwards) or `always` (set at every sign-in). `stamp` changes when the profile's
  default changes.
- The agent writes `ProgramData\DMS\Printing\default-printer.json` (`{printer, mode, stamp}`; SYSTEM and Administrators
  full control, Users read) and registers the scheduled task `\DMS\Default printer` (group principal BUILTIN\Users,
  trigger at logon) that runs the shipped script `dms-default-printer.ps1` as the signed-in person. The script waits up to
  60 seconds for the printer, sets it with `Win32_Printer.SetDefaultPrinter`, sets
  `HKCU\Software\Microsoft\Windows NT\CurrentVersion\Windows\LegacyDefaultPrinterMode = 1` and records the stamp in
  `HKCU\Software\DMS\Printing\DefaultPrinterStamp`. The agent starts the task once after a change for people already
  signed in.
- `default_printer: null` removes the task and the file; people keep their current default.

Result additions:

```json
{
  "printers": [{"key": "<uuid>", "name": "Lab 1 Printer", "status": "installed", "message": "",
                "settings": {"status": "applied", "message": "", "not_supported": ["paper_size"]}}],
  "default_printer": {"status": "set", "message": ""}
}
```

Settings statuses: `applied`, `unchanged`, `partial` (some values not supported), `not_supported` (none supported),
`not_installed` (the printer is not installed yet), `failed`. Default printer statuses: `set` (task and file written),
`unchanged`, `removed`, `not_managed`, `failed`.

## Agent job `print_capture` (agent 1.13.0+, read only)

Payload `{"printer_name": "<local name, rules of name or \\host\queue>"}`. The printer must be visible to the machine
(`Get-Printer`). Nothing is changed. Result:

```json
{
  "printer_name": "Lab 1 Printer", "driver": "Microsoft IPP Class Driver",
  "features": [{"ns": "<uri>", "name": "PageInputBin", "display": "Paper source",
                "options": [{"ns": "<uri>", "name": "AutoSelect", "display": "Automatically select"}]}],
  "current": {"color": "color", "duplex": "one_sided", "paper_size": "ISOA4", "collate": true},
  "print_ticket": "<xml>", "print_ticket_truncated": false
}
```

At most 100 features and 200 options per feature; strings at most 200 characters; `print_ticket` at most 262144 bytes
(else empty and `print_ticket_truncated` true). Options without a name are listed with `name` "" (they can only be used
through `pages_per_sheet`). `current` holds only the values it could map to the settings above.

## Inventory section `printers` (agent 1.10.0+)

```json
{
  "printers": [{"name": "...", "driver": "...", "port": "...", "kind": "ipp|smb|tcpip|local|other", "dms_managed": true, "shared": false, "status": "..."}],
  "machine_connections": ["\\\\print.example.org\\lab1-laser"],
  "point_and_print": {"restrict_driver_installation_to_administrators": 1, "no_warning_no_elevation_on_install": null,
    "update_prompt_settings": null, "rpc_use_named_pipe_protocol": null, "rpc_authn_level_privacy_enabled": null},
  "weak_point_and_print": false,
  "wpp_enabled": false
}
```

## Server-side queues (CUPS / Samba with CUPS backend)

`App\Services\Printing\Server\LpadminCommands` is the only command builder (allowlist: `lpstat -v`, `lpstat -p`,
`lpadmin -p <queue> -E -v <device-uri> -m everywhere`, `lpadmin -p <queue> -D <description> -L <location>`,
`lpadmin -x <queue>`). Device URIs: `ipp://`/`ipps://` (same URL rule) or `socket://<host>:<port>`; no credentials in URIs.
`SshPrintServerRunner` runs them over `App\Support\Ssh\PinnedSshSession` (pinned host key, `env -i`, argv quoting).
Each create/remove is password-confirmed, audited (`printing.queue.*`) and recorded in `print_server_changes`. On a Samba
print server with `load printers = yes`, a new CUPS queue is shared as `\\<host>\<queue>` automatically.

## Shared printers of Windows and Samba print servers (read only)

A Windows print server (or Samba without SSH) cannot be managed, but its shared printers can be listed so nobody types share names.
`App\Services\Printing\Server\SmbShareLister` runs `smbclient -g -L <vetted ip> -N` (or `-A <auth file>`) on the DMS server
(Symfony Process, argument array, no shell, 15 s timeout; package `samba-client` in `deploy/docker/php/Dockerfile`). The `-g` output marks the
type of every share (`Printer|name|comment`), so disks, `IPC$` and hidden `$` shares are dropped; names that fail `PrintingRules::SMB_SHARE`
(for example with a quote or a slash) are dropped and counted and named on the page; names with single spaces are listed (they need agent 1.13.1 on the PC); at most 500 shares. The connector `smb_print_server` has the optional fields `smb_user`
(`DOMAIN\user` or `user@domain`) and `smb_password` (a connector secret: stored encrypted, never shown again). Empty means anonymous.
The password goes to smbclient only in an authentication file (0600, temp dir, deleted in `finally`), never on the command line, and is
scrubbed from every error message; it is never logged or audited. Page: `GET admin/printing/servers/{id}/windows-shares` (ticked shares are
added as `smb` printers with `POST` on the same path; both need `printing.manage`). Nothing is changed on the print server.
Visible printer shares whose names DMS cannot send to a PC (spaces, for example) are named on the page (at most 50) with what to do:
rename the share on the print server, or add the printer by its own network address.

## Compatibility (what works today)

| Where the printer is | How DMS adds it | Queue list from the server |
|---|---|---|
| CUPS server | `ipp`/`ipps` printer, or a queue import | Yes, over SSH (`lpstat`), when SSH is on and the host key is confirmed |
| Samba with CUPS behind it | `smb` printer (`\\server\share`), or a queue import | Yes, over SSH, as for CUPS; also the share list |
| Windows print server, Samba without SSH | `smb` printer (`\\server\share`) | The share list (smbclient, read only) |
| A printer with no server (IPP Everywhere, network card) | `ipp`/`ipps` address, or `tcpip` (raw 9100 or LPR) | No |
| PaperCut | PaperCut's own queues on the print server, as above; with authority `papercut_print_deploy` PaperCut Print Deploy adds the printers and DMS only sends the client settings | No |

- PCs: Windows only (the DMS agent). Other systems are refused with the reason "does not run Windows".
- Addresses: host names or IPv4. No IPv6, no WSD, no DNS-SD/Bonjour discovery, no SNMP probe.
- `ipps` with a self-signed certificate works only when the PCs trust that certificate; DMS does not put it on the PCs.
- Queue names: letters, digits, dot, dash and underscore (`PrintingRules::QUEUE`, the same rule in the agent). Shared printer (SMB) names may also contain single spaces (`PrintingRules::SMB_SHARE`), for agent 1.13.1 and newer; see Validation.

## Printers page and overview

- Add by address on the Printers page (`POST admin/printing/printers/by-address`, `printing.manage`): the same parser as the profile quick
  add (`PrinterService::createFromAddress`), then the printer's "Who gets this printer" section.
- Give many printers to a group at once (`POST admin/printing/printers/assign-bulk`, `printing.deploy`): the same `PrinterService::assign`
  per printer (audit, sync, duplicates skipped); a group of more than 25 PCs asks for the admin password. Importing queues can give the new
  printers to a group in the same step.
- Queue names a server listed in the last 15 minutes are offered in the printer form (cache, names only); "Load queue names" reads them
  again on request. No SSH call happens on a page render.
- The servers table says per server whether DMS can import queues and links the fix (turn on SSH, confirm the host key, or the share
  list for Windows servers).
- Every number of "PCs by printer sync status" opens `GET admin/printing/pcs?status=...` (`printing.view`): the PCs with that status
  (worked out exactly like the counts, `PrintingOverview::statusMap`), when they last answered, why they were refused, and per printer
  what went wrong. At most 200 PCs per status are listed.
- The "assigned" setup step counts printers and print profiles given to groups and links to the print profiles.

## PaperCut end to end

`App\Services\Printing\PaperCutHealth` checks the whole chain in order and is shown on the PaperCut client page, in the PaperCut card of
the overview and in the PaperCut step of the setup checklist (the first check that is not done is the next step, with a link that fixes it):

1. The PaperCut connector is added and turned on.
2. The PaperCut server answers (the cached status only; no network call on a page render).
3. The client folder is uploaded (PaperCut client page).
4. The client server address is set; a note when it differs from the connector address (fine when the PCs reach PaperCut another way).
5. Groups get the client.
6. PCs have the client installed (installed, failed, waiting: the package install runs).
7. PCs wrote the client settings: `print_device_syncs.papercut_status` (migration `2026_12_20_100003`), stored by
   `PrintResultIngestor::papercutResult` from the `papercut` block of every `print_sync` result: `configured`, `removed`, `not_managed`,
   `not_installed` or `failed` (an unknown word is `failed`); the agent's `unchanged` is stored as what is in place (`configured` when the
   job sent a server, `removed` when it sent off, `not_managed` when it sent nothing). `papercut_message` (500 characters, control
   characters removed) and `papercut_at` go with it.
8. No printer is in error on the PaperCut server (cached status).

The device page has a "PaperCut on this PC" block when PaperCut is in use for that PC: client installed, client settings written (with the
PC's message), and which PaperCut server address the PC gets and where it comes from (a print profile, the PaperCut client page or the
connector).

## PaperCut connector

`App\Integrations\Connectors\PaperCut\PaperCutApi`: https only, `SafeUrl` vetting, address pinning, no redirects,
optional CA, timeout, 2 MB response cap. XML-RPC at `https://<server_host>:<api_port>/rpc/api/xmlrpc`, token as the first
parameter, read-only constant methods only (`api.getTotalUsers`, `api.isUserExists`); responses with `<!DOCTYPE` refused,
parsed with `LIBXML_NONET`. Health API `https://<server_host>:<api_port>/api/health/...` with the key in the
`Authorization` header (never the query string). `App\Services\Printing\PaperCutStatus` caches health per tenant
(polled by `dms:printing:tick`). DMS's address must be in PaperCut's `auth.webservices.allowed-addresses`.

The PaperCut client is an ordinary tenant package (the admin uploads `pc-client-admin-deploy.msi` from their own
`\\<server>\PCClient\win`); `print_sync` only carries its `config.properties` values.
