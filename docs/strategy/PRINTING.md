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

- `printers`: `id` uuid, `tenant_id`, `name` (display name and the local Windows queue name; unique per tenant), `kind`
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
| `queue`, `lpr_queue` | `^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$` (no spaces, quotes, slashes, `@`, commas, leading `-`) |
| `driver` | empty, or `^[A-Za-z0-9][A-Za-z0-9 ()._+,/-]{0,199}$` |
| `ipp_url` | scheme `ipp` or `ipps`; host matches `host`; optional port 1-65535; path `^/[A-Za-z0-9._/-]{0,200}$`; no userinfo, query or fragment. For a printer on a `cups` connector the backend builds it: `ipps://<host>:<ipp_port>/printers/<queue>` (`ipp://` when `use_tls` is false) |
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

## PaperCut connector

`App\Integrations\Connectors\PaperCut\PaperCutApi`: https only, `SafeUrl` vetting, address pinning, no redirects,
optional CA, timeout, 2 MB response cap. XML-RPC at `https://<server_host>:<api_port>/rpc/api/xmlrpc`, token as the first
parameter, read-only constant methods only (`api.getTotalUsers`, `api.isUserExists`); responses with `<!DOCTYPE` refused,
parsed with `LIBXML_NONET`. Health API `https://<server_host>:<api_port>/api/health/...` with the key in the
`Authorization` header (never the query string). `App\Services\Printing\PaperCutStatus` caches health per tenant
(polled by `dms:printing:tick`). DMS's address must be in PaperCut's `auth.webservices.allowed-addresses`.

The PaperCut client is an ordinary tenant package (the admin uploads `pc-client-admin-deploy.msi` from their own
`\\<server>\PCClient\win`); `print_sync` only carries its `config.properties` values.
