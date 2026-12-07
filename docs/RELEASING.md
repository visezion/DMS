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

The server must be reachable over SSH from GitHub's runners. If it is only reachable inside the campus network, run a
[self-hosted runner](https://docs.github.com/actions/hosting-your-own-runners) inside it (free) and change `runs-on` of the
deploy job, or keep upgrading by hand with `sudo dmsctl upgrade`.

## Known follow-ups

* Laravel 12 receives security fixes until early 2027. Plan the move to Laravel 13 (needs PHP 8.3 in the Docker image
  and on Windows servers) before then.
* Windows files are not code-signed yet (see the TODO in `release.yml`).
