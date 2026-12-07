# Changelog

Releases of the DMS platform (server, dashboard, agent, protection engine and Windows sign-in package, released together).
Versions follow [Semantic Versioning](https://semver.org): `MAJOR.MINOR.PATCH`. A tag `vX.Y.Z` is a stable release; a tag
with a suffix (`v1.0.0-rc.1`) is a pre-release and is never installed by `install.sh --ref latest` or `dmsctl upgrade`.
How a release is made: [docs/RELEASING.md](docs/RELEASING.md). The Windows agent keeps its own build number (shown in the
dashboard); the platform version below is what you install and upgrade.

The release workflow copies the section of a version into its GitHub release, so every release needs a section here.

## [Unreleased]

### Changed

- README rewritten for organisations: install in about 15 minutes, everything DMS does, and what each integration (OpenLDAP,
  Samba AD, Active Directory, Keycloak and other OpenID Connect providers, MeshCentral, Guacamole, RustDesk, NetBox, LibreNMS,
  Zabbix, SNMP, Prometheus, SMTP, syslog, webhooks, S3, SFTP, local AI) adds, with a typical school or university setup.

## [0.9.0] - 2026-12-07

First versioned release, for a **pilot** (a few lab rooms), not yet for a whole campus. Version 1.0.0 follows when the pilot
has passed and the items under "Not tested yet" below have been tested on real machines.

### Included

- Device management: enrolment, inventory, jobs, packages, policies with priority and drift repair, dynamic groups (OU targeting).
- Windows sign-in with existing OpenLDAP accounts (no password change), sealed delivery of directory passwords, leaver lifecycle.
- Samba AD Group Policy managed from DMS: GPOs, security filtering, WMI filters, ADMX templates, import and export.
- Workstation protection (DMS Freeze; Native Protection is experimental), imaging, backups, internal PKI, setup wizard.
- Dashboard in English and Turkish.
- Ubuntu install and operations through `deploy/scripts/install.sh` and `dmsctl` (Docker), guide in `deploy/UBUNTU_GO_LIVE.md`.
  The installer is a full-screen menu (install, upgrade, integrations, services, backup and restore, diagnostics, repair,
  uninstall) with a progress screen; `sudo dms-setup` opens it again later. New `dmsctl` commands: `version`, `start`,
  `stop`, `restart`, `logs`, `doctor`, `uninstall` (keeps all data unless `--purge --confirm <host name>`), `menu`.

### Changed

- Libraries updated to fixed versions (Symfony, Guzzle, Laravel, CommonMark, axios, vite and others); the SSH/SFTP library
  is phpseclib 4. The domain-controller connection was checked against a Samba DC after the change.
- Releases: `VERSION` file, release workflow that publishes a GitHub release only after every test passes, deploy workflow
  that installs only stable releases, `install.sh --ref latest`, `dmsctl version` and `dmsctl upgrade --version`.

### Tested on real systems

A Samba AD domain controller, an OpenLDAP server, a virtual and a physical Windows PC (see Docs > Security and operations >
Tested so far in the dashboard).

### Not tested yet

- The Linux install, backup, restore and upgrade path on a real Ubuntu server.
- Offline sign-in grace, several domain controllers, command-job approval by two people.
- Native Protection and re-imaging on physical PCs; the load of a large site on the Linux server.
