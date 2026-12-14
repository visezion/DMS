# Third-party notices

## Lucide icons (ISC licence)

The dashboard icons in `backend/resources/icons/lucide/*.svg` are copied unmodified from the Lucide project
(`lucide-static` 0.468.0, https://lucide.dev). Lucide is licensed under the ISC licence; portions derive from Feather
(MIT, Copyright (c) 2013-2022 Cole Bemis). The full licence text is in `backend/resources/icons/LICENSE-lucide.txt`.
Icons are inlined into the page by `<x-icon>`; nothing is fetched from a CDN at runtime.

## Fonts

None are bundled. The dashboard uses the operating system's UI font stack (system-ui, Segoe UI, Roboto, Arial).

## winget catalog index (downloaded at run time, not bundled)

The App catalog search downloads Microsoft's public winget source index (`source2.msix`, the search index of the
winget-pkgs community repository, which is MIT licensed) onto the server once a day. DMS ships no copy of it; it only reads
app names, ids and versions from it. Installing an app accepts that app's own licence for the organisation.

## Backup and recovery (nothing below is bundled)

DMS Backup and disaster recovery (`docs/strategy/BACKUP_AND_DR.md`) uses these optional external programs and libraries. None is shipped inside DMS,
so no notice is owed for redistribution today; they are listed so the owner knows what an installation may add.

| Component | Licence | How it is used |
| --- | --- | --- |
| restic | BSD-2-Clause (verified in `docs/strategy/research/08-licence-verification.md`, v0.20.0) | Optional endpoint file backup. The administrator supplies `restic.exe` and its SHA-256 in the policy; the agent runs it only if the hash matches. **If DMS ever bundles it**, BSD-2-Clause requires its copyright notice and licence text to travel with the binary: add them here first and re-verify the exact version |
| age (FiloSottile/age) | BSD-3-Clause as published in its repository; **not yet checked in `08-licence-verification.md`** (that file lists age as not checked) | Optional: used instead of the built-in container when the `age` program is installed and the recipient is an `age1...` key. Installed by the administrator, never bundled |
| phpseclib 4 | MIT (checked in the LICENSE file of phpseclib 4.0.4) | A `composer.json` dependency: SSH and SFTP to the domain controller for Group Policy (samba-tool over SSH) and the optional SFTP backup target |
| libsodium / paragonie/sodium_compat | ISC (libsodium), MIT (sodium_compat; already a DMS dependency) | Sealed-box key wrapping for backups (32-byte operations) |
| mysqldump, pg_dump | GPL-2.0 (MySQL/MariaDB client), PostgreSQL licence | Run as separate programs when present (never linked or redistributed by DMS). The production app image installs `postgresql-client` through the distribution package manager |

## Printing (nothing below is bundled)

The Printing module (`docs/strategy/PRINTING.md`) connects to print servers that the customer installs and runs. DMS ships
none of this software, so no licence text travels with DMS today.

| Component | Licence | How it is used |
| --- | --- | --- |
| CUPS (OpenPrinting) | Apache-2.0 | Installed and run by the customer on their own print server. DMS talks to it over IPP and runs the `lpstat`/`lpadmin` programs on it over SSH. Not bundled |
| Samba | GPL-3.0-or-later | Installed and run by the customer (print sharing of CUPS queues, domain membership). DMS only connects over SMB/RPC from Windows PCs and over SSH; no Samba code is linked into or shipped with DMS (the Samba AD integration already uses the customer's own `samba-tool`) |
| osslsigncode | GPL-3.0-or-later | Built from its pinned release source (2.16, SHA-256 checked) in the DMS server image and run as a separate program (never linked) to Authenticode-sign the DMS programs of the agents this server builds, with the server's own certificate. Not shipped inside the agent or to PCs |
| PaperCut | Trademark of PaperCut Software Pty Ltd; proprietary software | Optional. The customer uses their own PaperCut server and uploads their own client MSI as a package. DMS ships no PaperCut file, code or documentation and needs no PaperCut licence of its own; the name is used only to say what DMS can connect to |
