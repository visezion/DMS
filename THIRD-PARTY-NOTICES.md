# Third-party notices

## Lucide icons (ISC licence)

The dashboard icons in `backend/resources/icons/lucide/*.svg` are copied unmodified from the Lucide project
(`lucide-static` 0.468.0, https://lucide.dev). Lucide is licensed under the ISC licence; portions derive from Feather
(MIT, Copyright (c) 2013-2022 Cole Bemis). The full licence text is in `backend/resources/icons/LICENSE-lucide.txt`.
Icons are inlined into the page by `<x-icon>`; nothing is fetched from a CDN at runtime.

## Fonts

None are bundled. The dashboard uses the operating system's UI font stack (system-ui, Segoe UI, Roboto, Arial).

## Backup and recovery (nothing below is bundled)

DMS Backup and disaster recovery (`docs/strategy/BACKUP_AND_DR.md`) uses these optional external programs and libraries. None is shipped inside DMS,
so no notice is owed for redistribution today; they are listed so the owner knows what an installation may add.

| Component | Licence | How it is used |
| --- | --- | --- |
| restic | BSD-2-Clause (verified in `docs/strategy/research/08-licence-verification.md`, v0.20.0) | Optional endpoint file backup. The administrator supplies `restic.exe` and its SHA-256 in the policy; the agent runs it only if the hash matches. **If DMS ever bundles it**, BSD-2-Clause requires its copyright notice and licence text to travel with the binary: add them here first and re-verify the exact version |
| age (FiloSottile/age) | BSD-3-Clause as published in its repository; **not yet checked in `08-licence-verification.md`** (that file lists age as not checked) | Optional: used instead of the built-in container when the `age` program is installed and the recipient is an `age1...` key. Installed by the administrator, never bundled |
| phpseclib 3 | MIT (from its project; **not verified in this repository's research**) | Optional SFTP backup target. Not in `composer.json`; the administrator runs `composer require phpseclib/phpseclib` if they want SFTP |
| libsodium / paragonie/sodium_compat | ISC (libsodium), MIT (sodium_compat; already a DMS dependency) | Sealed-box key wrapping for backups (32-byte operations) |
| mysqldump, pg_dump | GPL-2.0 (MySQL/MariaDB client), PostgreSQL licence | Run as separate programs when present (never linked or redistributed by DMS). The production app image installs `postgresql-client` through the distribution package manager |
