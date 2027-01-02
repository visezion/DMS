# Versions, releases and deployment from GitHub

## Versions

DMS uses [Semantic Versioning](https://semver.org): `MAJOR.MINOR.PATCH`.

| Change | Example | Meaning for an upgrade |
|---|---|---|
| PATCH | 0.9.0 → 0.9.1 | Fixes only. Safe to install soon. |
| MINOR | 0.9.1 → 0.10.0 | New features, backwards compatible. Read the changelog first. |
| MAJOR | 0.10.0 → 1.0.0 | Can need steps by the administrator; the changelog says which. |

The current version is in [`VERSION`](../VERSION). Every version has a section in [`CHANGELOG.md`](../CHANGELOG.md).

* **Stable release:** a git tag `vX.Y.Z` on `main`, for example `v0.9.0`. Servers install only these.
* **Pre-release:** a tag with a suffix, for example `v1.0.0-rc.1`. For test servers. Never installed automatically.
* **Branches** (`main`, feature branches) are development. Install them only on a test server (`--ref main`).

Version 1.0.0 is planned once a pilot has passed and the items under "Not tested yet" in the changelog have been tested on
real machines.

### Road to 1.0.0: what is tested on real machines

Updated with every release. "Tested" means run on a real server or PC, not only in automated tests.

| Item (changelog "Not tested yet") | Status | How it was tested / what it needs |
|---|---|---|
| Ubuntu install and upgrade (Docker, PostgreSQL) | Tested | Fresh install on a wiped Ubuntu 24.04 server (0.10.2), then every release with `dmsctl upgrade` (last: the 0.17.0 code on 2027-01-01, including an end-to-end browser test as admin and as a read-only user). |
| Ubuntu backup and restore | Tested 2026-12-14 | `dmsctl backup` (encrypted, mode 600, no secret readable) then `dmsctl restore --verify` and `--yes` on the same server: a value written after the backup was gone, all counts matched, the dashboard came back. Restoring onto a different server is not tested yet. |
| Production mode (HTTPS only) on Ubuntu | Tested | `dmsctl mode production` on the test server (0.10.2). |
| A Windows PC enrolled to an Ubuntu server, running jobs | Tested | Windows 11 PC, December 2026: policies, packages, printing, PaperCut client install. |
| Real print servers | Partly tested | CUPS IPP queue and a Windows print server's shared printers (0.13.0). A live PaperCut server needs the customer's keys. |
| Printing: default printer for a standard user, settings after a restart, removing every profile | Not tested | Needs the test PC: a restart and a sign-in with a standard account. |
| Upgrade without errors while people use the dashboard | Tested 2026-12-14 | Before: recreating the app container gave 187 errors in 40 seconds; after the startup fix: none. |
| Offline sign-in grace | Not tested | Needs a domain PC that signed in once, then a sign-in without the server. |
| Several domain controllers | Not tested | Needs a second domain controller in the lab. |
| Command jobs approved by two people | Not tested | Needs two real administrators (never one person with two accounts). |
| Microsoft UWF on Windows Education or Enterprise | Not tested | Only automated tests and simulated PCs so far. Needs a real Education or Enterprise PC (the test PC with Windows 11 Education is offline): set up, freeze, restart, unfreeze, maintenance, exclusions. |
| Native Protection (experimental) on physical PCs | Partly tested 2026-12-16 | One Windows 11 Pro PC (TESTPC): convert, freeze, maintenance and recovery boot work. Uninstall, Install from image, Windows Education/Home and weeks of use are not tested. |
| Re-imaging on physical PCs | Not tested | Destructive: needs a spare physical PC and the owner's explicit go-ahead. |
| Load of a large site on the Linux server | Not tested | Needs a load test that simulates many PCs checking in. |

## What protects `main` and a release

| Workflow | Runs on | Checks |
|---|---|---|
| Backend (`backend.yml`) | every pull request and push to `main` that touches `backend/` | PHPUnit (all tests must pass), `composer audit` (no known vulnerability), Deptrac (module boundaries) |
| Agent and engine (`agent-engine.yml`) | changes in `agent/` or `freeze/` | .NET build and tests of the agent and the protection engine |
| Licences (`licences.yml`) | dependency changes | no GPL/AGPL/SSPL/BUSL or unknown licence in production dependencies |
| CodeQL | pushes and pull requests | code scanning |
| Release (`release.yml`) | a tag `v*` | the tag matches `VERSION`, has a changelog section and is on `main`; then all backend checks, agent/engine tests, Windows builds; only then the GitHub release |
| Deploy (`deploy.yml`) | after a stable release, or by hand | installs that release on your server; off until configured |

Recommended repository settings (Settings > Branches > Branch protection rule for `main`): require a pull request,
require the checks "Tests (PHP 8.2)", "Composer audit", "Module boundaries (Deptrac)" and "Third-party notices and
licence policy" to pass, and do not allow force pushes. Settings > Tags (rulesets): only maintainers may create `v*` tags.

## Cutting a release (maintainers)

1. Everything that should ship is merged into `main` and the workflows on `main` are green.
2. On a branch, set the new version in `VERSION` and move the entries under `## [Unreleased]` in `CHANGELOG.md` into a new
   section `## [X.Y.Z] - YYYY-MM-DD`. Add a changelog entry to the dashboard docs (UI Update Log) if users see a change.
   Open a pull request and merge it when the checks pass.
3. Tag the merge commit and push the tag:

   ```bash
   git checkout main && git pull
   git tag -a vX.Y.Z -m "DMS X.Y.Z"
   git push origin vX.Y.Z
   ```

4. Watch the Release workflow (Actions tab). When every job is green, the GitHub release appears with the changelog
   section, the Windows files and `SHA256SUMS.txt`. If a check fails, nothing is published: fix it on `main`, delete the
   tag (`git push --delete origin vX.Y.Z && git tag -d vX.Y.Z`), and tag again. Never move a tag that was already
   published; release a new PATCH version instead.
5. For a pre-release, tag `vX.Y.Z-rc.N` with `VERSION` set to `X.Y.Z-rc.N`. It is published as a pre-release and is not
   deployed.

## Signing

The Windows zips in a GitHub release are **unsigned**, and no signing key may ever be given to GitHub. Authenticode signing
happens on the DMS server: when a server builds an agent (Agent delivery, Build and Register, or `dms:agent:release build`) it
signs the DMS programs with its own code-signing certificate, verifies the signatures and then takes the package hash. The agent
installs that certificate on the PCs, for code signing only. This gives a verified publisher on the PCs of that server and tamper
evidence; it does not give SmartScreen or antivirus reputation. See `docs/strategy/SETUP_AND_PKI.md` (Agent code signing).
A release that raises the agent feature level (`AgentVersionGuard::SOURCE_FEATURE_LEVEL`) needs a new agent build on each server.

## Installing and upgrading a server

First install (Ubuntu 22.04/24.04, Debian 12). It installs every dependency (Docker included) and the newest stable
release, and asks for the server address:

```bash
curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
```

Later:

```bash
sudo dmsctl version                      # installed version and the newest stable release
sudo dmsctl upgrade                      # move to the newest stable release (dump, build, migrate, health check, rollback)
sudo dmsctl upgrade --version v0.9.1     # a specific release
```

`dmsctl upgrade` refuses pre-releases, unknown tags, local changes and downgrades (database migrations are not reverted;
going back means restoring a backup of that version, see `docs/strategy/BACKUP_AND_DR.md`). Step-by-step guide:
[`deploy/UBUNTU_GO_LIVE.md`](../deploy/UBUNTU_GO_LIVE.md).

## Deploying from GitHub (for organisations)

An organisation can use this repository, or its own fork, to install every stable release on its server automatically,
with a person approving each deployment.

1. **Install the server once** with the command above and finish the setup wizard.
2. **Create a deploy user** on the server that may run only the upgrade:

   ```bash
   sudo adduser --disabled-password --gecos "" dms-deploy
   sudo -u dms-deploy mkdir -m 700 /home/dms-deploy/.ssh
   # put the PUBLIC key of a new ed25519 key pair in /home/dms-deploy/.ssh/authorized_keys (mode 600, owner dms-deploy)
   echo 'dms-deploy ALL=(root) NOPASSWD: /opt/dms/repo/deploy/scripts/dmsctl upgrade --version v*' | sudo tee /etc/sudoers.d/dms-deploy
   sudo chmod 440 /etc/sudoers.d/dms-deploy && sudo visudo -c
   ```

3. **Add the secrets** in GitHub (Settings > Secrets and variables > Actions): `DEPLOY_HOST`, `DEPLOY_USER` (`dms-deploy`),
   `DEPLOY_SSH_KEY` (the private key), `DEPLOY_KNOWN_HOSTS` (output of `ssh-keyscan -t ed25519 <server>`, checked against
   `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the server), optional `DEPLOY_PORT` and `DEPLOY_APP_BASE`.
4. **Add an approval step:** Settings > Environments > New environment `production` > Required reviewers. Each deployment
   then waits until a reviewer approves it.
5. From now on every stable release is offered for deployment right after it is published. To install a release by hand:
   Actions > Deploy > Run workflow > tag `vX.Y.Z`.

The server must be reachable over SSH from GitHub's runners. If it is only reachable inside the site network, run a
[self-hosted runner](https://docs.github.com/actions/hosting-your-own-runners) inside it (free) and change `runs-on` of the
deploy job, or keep upgrading by hand with `sudo dmsctl upgrade`.

## Known follow-ups

* Laravel 12 receives security fixes until early 2027. Plan the move to Laravel 13 (needs PHP 8.3 in the Docker image
  and on Windows servers) before then.
* Windows files are not code-signed yet (see the TODO in `release.yml`).
