# DMS on Ubuntu Server: test, then go live

A step-by-step guide for putting DMS on an Ubuntu server and then into real use. It uses the deployment kit in this
folder (`scripts/install.sh` and `scripts/dmsctl`, Docker based). Details of each command are in [README.md](README.md),
[SETUP_AND_PKI.md](../docs/strategy/SETUP_AND_PKI.md), [BACKUP_AND_DR.md](../docs/strategy/BACKUP_AND_DR.md) and the
[operations runbook](../docs/runbooks/operations.md).

> **Read first.** The Linux install path (`install.sh`, `dmsctl install`, `mode`, `backup`, `restore`, `upgrade`)
> has automated checks but has **not yet been run on a real Linux server**. So do it twice: first on a **test server**
> (Part A), fix anything that goes wrong there, and only then build the **live server** (Part B). Never go straight to
> live.

## What the stack looks like

One Ubuntu server runs everything in Docker containers:

| Container | Job |
|---|---|
| `nginx` | The only container with a published port: 80, and 443 after TLS is on |
| `app` | The DMS dashboard and API (PHP) |
| `queue`, `scheduler` | Background jobs, renewals, policy checks. They must always run |
| `agent-backend` | Helper service used by the agents |
| `postgres` | Database (internal network only, never published) |
| `valkey` | Cache and queue (internal network only) |
| `auth-service` | Optional: Windows sign-in service on TCP 9443 |

All data lives in `/opt/dms/shared` (settings, keys, certificates, uploads, backups). The code lives in `/opt/dms/repo`.

## Part 0: decide and prepare (before you install anything)

1. **Server.** Ubuntu Server 24.04 LTS (22.04 also works), amd64. Starting point for a pilot: 4 vCPU, 8 GB RAM,
   100 GB disk. These are not measured figures; check usage during the pilot. Images and agent builds take space, and
   backups need room too. A VM is fine and makes snapshots easy.
2. **Fixed address and name.** Give the server a static IP and a DNS name that every PC can resolve, for example
   `dms.<your-domain>`. An A record in the domain's DNS (the Samba DC) is enough. Decide this now: the name goes into the
   server certificate and into every agent installer. Changing it later means re-issuing certificates and installers.
3. **Time.** Keep the clock exact (`timedatectl` should show `System clock synchronized: yes`). Kerberos and sign-in
   fail when clocks drift by more than 5 minutes. Point it at the DC if you have no other NTP server.
4. **Network paths to open.**

   | From | To | Port | Why |
   |---|---|---|---|
   | PCs and admins | DMS server | TCP 80, 443 | Dashboard and agent check-ins (80 only redirects to 443) |
   | PCs | DMS server | TCP 9443 | Only if you use Windows sign-in |
   | DMS server | Samba DC | TCP 389 (or 636), 445 | Directory sync and Group Policy (samba-tool) |
   | DMS server | OpenLDAP | TCP 389 (StartTLS) or 636 | Reading people and passwords checks |
   | DMS server | Internet | TCP 443 | Installing and updating (GitHub, Docker, Ubuntu). Can be closed after install if your policy needs it |
   | Admin PC | DMS server | TCP 22 | SSH, from the admin network only |

5. **Accounts you will need.** A sudo user on the server. A read-only bind account for OpenLDAP. The Samba domain's
   built-in Administrator login (DMS needs it once for "Set up automatically", then keeps it encrypted for Group Policy).
   An authenticator app on your phone (the first admin account requires MFA).
6. **No paid services.** Leave every `OPENAI_*` setting empty. The AI features are optional and use a paid API. DMS
   works fully without them.

## Part A: the test server

Use a VM you can snapshot and throw away. Same Ubuntu version and network as the future live server.

### A1. Prepare Ubuntu

```bash
sudo apt-get update && sudo apt-get -y full-upgrade
sudo apt-get install -y unattended-upgrades
sudo timedatectl set-ntp true && timedatectl
# firewall: SSH from your admin network only, web open to the PCs
sudo ufw allow from <admin-network>/24 to any port 22 proto tcp
sudo ufw allow 80/tcp && sudo ufw allow 443/tcp
sudo ufw enable
```

Take a VM snapshot now ("clean Ubuntu").

### A2. Install DMS (one command)

```bash
curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
```

If the menu closes at once (newer sudo versions run a piped command in the background, without keyboard input; the
installer tries to take the keyboard back and otherwise says so), start it this way, which always works:
`sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh)"`

In a terminal it opens a full-screen menu (arrow keys, Enter, Esc). Choose **Install DMS Server**. It asks two questions,
the server address (type `https://dms.<your-domain>`) and whether to start Windows sign-in now (you can add it later),
shows a summary to confirm, and then a progress screen with every step. It:

1. checks memory, disk, port 80, the clock and internet access, and stops with a clear message if something is missing;
2. installs every dependency it needs, including Docker from Docker's official repository;
3. downloads **the newest stable release** (a tag such as `v0.9.0`, never untested code) to `/opt/dms/repo`;
4. creates `/opt/dms/shared` with a random database password and `APP_KEY`, builds and starts the containers and runs
   the database migrations;
5. offers to open the firewall ports, installs the `dmsctl` command, and shows a **one-time setup token** (valid 2 hours).

The first build takes 5 to 15 minutes. If a step fails, the installer shows the last lines of its log
(`/var/log/dms-install.log`); fix the cause and run the same command again. It is safe to repeat.

Check it:

```bash
sudo dmsctl status      # every container should say "healthy"
sudo dmsctl version     # installed version and the newest stable release
```

Lost the token or it expired: `sudo dmsctl setup-token`.

The installer also creates the **agent trust root** (the key every PC pins to verify the commands of this server). Without it every job on a new PC fails with `E_SIG_UNKNOWN_KID`. Check it:

```bash
sudo dmsctl status      # look for "Active root: root-..." in the dms:trust-root lines; "No trust root" is a problem
```

The same state is on **Settings > Certificates & trust** (card *Agent trust root*). If it is missing, create it there (password confirmation), or with `sudo dmsctl exec php artisan dms:trust-root ensure`.

The same menu is there for everything later: `sudo dms-setup` (upgrade, HTTPS and Windows sign-in, start/stop/restart and
logs, backup and restore, diagnostics, repair, uninstall). Every command also works directly with `sudo dmsctl ...`. For a
script or a server without a full terminal, add the answers and it runs in plain text:
`... | sudo bash -s -- --url https://dms.<your-domain> --yes`. To see the screens without installing anything:
`bash install.sh --demo`.

### A3. Setup wizard

Open `http://<server-ip-or-name>/setup` in a browser and enter the token. The wizard asks for:

1. organisation name and time zone;
2. the first administrator (12+ character password, then MFA with your authenticator app; keep the recovery codes);
3. the server address(es) people and agents will use (the same name as `--url`);
4. certificates: choose **internal CA** (free, made by DMS; no certificate is bought).

"Finish" closes the wizard for good. No default account or password exists.

### A4. Switch to production mode (HTTPS only)

The server starts in **testing mode** (plain HTTP only). Switch it to **production mode** now:

```bash
sudo dmsctl mode production --url https://dms.<your-domain>
```

or open `sudo dms-setup` > **Configure Integrations** > **Server mode** > **Production mode (HTTPS forced)**. DMS first
checks that the server certificate exists, has not expired and names the address; then nginx serves HTTPS only (HTTP is
redirected), sign-in cookies are secure and every link uses https://. If the dashboard does not answer afterwards, the
previous mode comes back by itself. `sudo dmsctl mode` shows the current mode. Testing mode (`sudo dmsctl mode testing`)
is for test servers only: passwords and agent commands cross the network unencrypted, and PCs need the lab HTTP override.

Open `https://dms.<your-domain>`. Your browser will warn until you trust the DMS root certificate: download it from
**Settings > Certificates & trust**, compare the SHA-256 fingerprint shown there, and install it on your PC under
"Trusted Root Certification Authorities" (Local Machine). For the lab PCs, push it with Group Policy once the domain
connection works.

Certificates renew by themselves 30 days before expiry. nginx must reload to use the new one, so add a weekly cron:

```bash
echo '30 4 * * 0 root /usr/local/bin/dmsctl reload-proxy' | sudo tee /etc/cron.d/dms-reload-proxy
```

### A5. Backups (do this before any real data goes in)

On **your PC, not the server**, create a backup key pair with `age-keygen -o dms-backup.key`. Keep `dms-backup.key`
safe and offline: without it no backup can be opened. Copy only the public key (`age1...`) to the server:

```bash
sudo DMS_BACKUP_AGE_RECIPIENT=age1...your-public-key... dmsctl backup     # test once by hand first
# nightly at 02:15, keeping the public key in the cron file
echo 'DMS_BACKUP_AGE_RECIPIENT=age1...your-public-key...
15 2 * * * root /usr/local/bin/dmsctl backup' | sudo tee /etc/cron.d/dms-backup
```

Backups land in `/opt/dms/shared/backups`. Copy them off the server every day (another server, NAS). A backup that
exists only on the DMS server is lost with it. The archive contains `APP_KEY` and every secret, which is why it is
always encrypted.

**Test the restore** (this is the step most people skip):

```bash
DMS_BACKUP_AGE_IDENTITY_FILE=/path/to/dms-backup.key \
  sudo -E dmsctl restore /opt/dms/shared/backups/<file>.age --verify
```

On the test server, also do a full restore once (`--yes` instead of `--verify`) and check that you can still log in.

### A6. Connect the directory and the domain

In the dashboard:

1. **Directory sources:** add OpenLDAP (people) with the read-only bind account and StartTLS. Run a sync and check the
   people count.
2. **Samba AD connection:** add the domain controller(s), base DN, realm and NetBIOS name, and enable it. If you want
   OU-based targeting, add a second Samba AD source that reads only computer accounts (see Docs > Policies).
3. **Group Policy > Domain connection > Set up automatically** with the domain's Administrator login. DMS creates its own
   low-privilege account. Nothing is done on the DC by hand.
4. **Windows sign-in** (optional): turn the service on in the dashboard, then on the server:

   ```bash
   sudo dmsctl enable-identity
   sudo ufw allow 9443/tcp
   ```

The containers must reach the DC on TCP 389 and 445, and the DC's name must resolve inside them. If it does not, check
the server's DNS (`resolvectl status`) points at the DC.

### A7. First agents

Before the first PC, check this list (also on the dashboard: Docs, "Prepare the server before you enroll PCs"):

- HTTPS is on (A4) and you open the dashboard with `https://`.
- The server certificate covers the exact address PCs will use (DNS name, LAN IP, or both). Check with
  `sudo dmsctl exec php artisan dms:pki status`. If one is missing:
  `sudo dmsctl exec php artisan dms:pki issue-server --host=dms.<your-domain> --host=<server LAN IP>` (list every address:
  it replaces the old list), then `sudo dmsctl reload-proxy`. The agent refuses a certificate for another address.
- An agent release is built and **Active**: open **Agent delivery** (`https://<your server>/admin/agent`), keep
  **Activate after build** ticked and click **Build and Register** (or Upload Release, then Make Active).
- **Run Connectivity Test** on Agent delivery passes, and the PCs reach the server on TCP 443.
- The command made on Enroll Devices shows no red "The server certificate does not cover this address" box. Make a new
  command after you change the certificate or build a new agent.

1. Build the agent installer in **Agent delivery** (`/admin/agent`). Build it *after* the internal CA and the agent trust
   root exist (the install and the wizard create both), so the installer carries the root certificate and the trust
   root. Agent delivery refuses to build one, with a red warning, while the trust root is missing.
2. Install it on 2 or 3 test PCs (a VM is best). Check they appear as online under Devices, and run one harmless job
   (inventory refresh) on each.
3. Try the things you will use: a policy, a Group Policy refresh, a package install, and Windows sign-in if you use it.

#### Optional: a print server for the Printing module (pilot)

Skip this unless you will deploy printers with DMS (runbook: `docs/runbooks/operations.md`, "Printing"). The print server is a
**separate Ubuntu machine** (CUPS, optionally Samba), never the DMS server and never the domain controller. The DMS
server's own ports (80, 443, 9443) do not change. On the print server open:

```bash
sudo ufw allow from <PC-network>/16 to any port 631 proto tcp      # IPP/IPPS from the PCs
sudo ufw allow from <PC-network>/16 to any port 445 proto tcp      # SMB printing (only if you share queues with Samba)
sudo ufw allow from <PC-network>/16 to any port 135 proto tcp      # RPC endpoint mapper (SMB printing, Windows 11)
sudo ufw allow from <PC-network>/16 to any port 49152:49200 proto tcp   # Samba's RPC range; pin it in smb.conf: rpc server dynamic port range = 49152-49200
sudo ufw allow from <DMS-server-IP> to any port 22 proto tcp       # SSH from DMS only (queue management)
```

Open 445, 135 and the RPC range only when you use SMB printers; IPP-only setups need just 631 and 22. If PaperCut is used,
the DMS server must reach the PaperCut web-services port (default 9192) and PaperCut must list the DMS address in
`auth.webservices.allowed-addresses`. Do not enable the Windows named-pipe printing workaround to avoid opening these
ports: use IPP instead. Not yet tested against a real Samba print server.

### A8. Checks before you build the live server

| Check | How | Pass when |
|---|---|---|
| Containers healthy | `dmsctl status` | all healthy, health URL answers |
| HTTPS | open the dashboard from a lab PC | no warning once the root is installed |
| Backup and restore | A5 | `--verify` passes and a full restore works |
| Upgrade and rollback | install an older release with `--ref vX.Y.Z`, then `sudo dmsctl upgrade` | stack comes back healthy on the newer version |
| Reboot | `sudo reboot` | everything starts by itself |
| Load | `tools/loadtest` against the test server (see its README) | about 100 requests/s with no errors for 2,000 PCs (one check-in per PC per minute) |
| Agents | A7 | online, jobs finish, policies apply |

Write down every problem and fix. If a step in this guide was wrong, correct the guide.

## Part B: the live server

1. Build a new server exactly like the test server (Part 0 and A1). Do not reuse the test server for live use.
2. Run A2 to A6 again with the real name. Use a **new** admin account and a **new** backup key.
3. Restrict SSH: key login only (`PasswordAuthentication no` in `/etc/ssh/sshd_config`), from the admin network only.
4. Check `APP_DEBUG=false` and `APP_ENV=production` in `/opt/dms/shared/.env` (the installer sets these).
5. **Upgrades only to stable releases.** A push to `main` never reaches the server. Either upgrade by hand after reading
   the changelog (`sudo dmsctl version`, then `sudo dmsctl upgrade`), or let GitHub deploy each stable release after a
   person approves it: set up the deploy user, secrets and the `production` environment as described in
   [docs/RELEASING.md](../docs/RELEASING.md), "Deploying from GitHub". Try the new release on the test server first.
6. Monitoring (optional): see "Monitoring with Prometheus" in the operations runbook.

## Part C: go live in steps

Do not enrol every PC on day one.

1. **Pilot: one lab room, 5 to 10 PCs, 1 to 2 weeks.** Install the agent, use the features you need, and watch
   **Devices**, **Jobs** and the audit log every day (operations runbook, "Daily checks").
2. **Go/no-go** (operations runbook, "Go/no-go gate after pilot"): no stuck jobs, no PC left unusable, a backup restored
   successfully, staff can do their normal work.
3. **Waves:** one room or building at a time, a few days apart. Keep at least one room without changes until the
   others have run well for a week.
4. **Before enabling any risky feature on real PCs**, test it on one PC first: Native Protection (still marked
   experimental), re-imaging, offline sign-in grace, bulk account actions. Several of these have not been tested on
   physical PCs yet (Docs > Security and operations > Tested so far).

## Everyday commands

All commands run as root (`sudo dmsctl ...`). The installer links `dmsctl` into `/usr/local/bin`; it finds its install
folder by itself.

| Task | Command |
|---|---|
| Status | `dmsctl status` |
| Installed version and the newest stable release | `dmsctl version` |
| Upgrade to the newest stable release (dump, build, migrate, health check, rollback on failure) | `dmsctl upgrade` |
| Install a specific release | `dmsctl upgrade --version vX.Y.Z` |
| Backup now | `dmsctl backup` |
| Check a backup | `dmsctl restore FILE --verify` |
| Restore | `dmsctl restore FILE --yes` |
| Reload nginx after a certificate renewal | `dmsctl reload-proxy` |
| New setup token (only before setup is finished) | `dmsctl setup-token` |
| Run an artisan command | `dmsctl exec php artisan <command>` |
| Logs of one container | `docker compose --env-file /opt/dms/shared/docker.env -f /opt/dms/repo/deploy/docker/docker-compose.prod.yml logs --tail=200 app` |

Downgrades are refused: database migrations are not reverted, so going back means restoring a backup of the older version.

## If something goes wrong

- **Install stops with an error:** the message says which line failed. Fix the cause and run the same command again.
- **Port 80 already in use:** another web server runs on the host (`sudo ss -ltnp | grep :80`). Stop it, or install
  with `--port 8080` and put your own proxy in front.
- **A container is not healthy:** look at its logs (table above). The most common causes are a full disk
  (`df -h`) and a wrong value in `/opt/dms/shared/.env`.
- **Every page shows "Something went wrong" and the brand changed to "DMS" after someone ran `php artisan config:clear`:**
  the settings file `/opt/dms/shared/.env` is readable by root only, so DMS runs from a settings cache. Rebuild it with
  `sudo dmsctl exec php artisan config:cache`. Do not clear that cache on a Docker installation; change settings in
  `/opt/dms/shared/.env` and run `sudo dmsctl restart`, or use the menu (`sudo dms-setup`).
- **`/api/v1/device/keyset` answers 500 or 503 (`trust_root_unusable`)**: a key file in storage was created by root (an older `dmsctl exec` ran as root) and the web server cannot read it. Fix: `sudo chown -R 82:82 /opt/dms/shared/storage` (an upgrade does it too). Current dmsctl runs artisan and `exec` as the web user.
- **Every job on a PC fails with `E_SIG_UNKNOWN_KID`** (the device page says "This PC does not trust this server's command keys"; Agent security shows `not_provisioned` or `rejected`): the PC was installed before the agent trust root existed. Check the root as in A2, create it if it is missing, then **reinstall the agent on that PC with an installer downloaded from this server afterwards** (Agent delivery, then Enroll Devices). The PC cannot be repaired remotely because it cannot verify any command. An upgrade of a server that already has PCs and no root only warns ("NO TRUST ROOT"): create the root on purpose (Settings > Certificates & trust, or `sudo dmsctl exec php artisan dms:trust-root init --offer-days=0`).
- **Upgrade failed:** `dmsctl upgrade` already put the previous images back. Migrations are not undone automatically.
  If the database must go back too, see "failed upgrade" in `BACKUP_AND_DR.md`.
- **The whole server is lost:** new server, `install.sh` with the same version, then `dmsctl restore FILE --yes`. The
  full runbook is in `BACKUP_AND_DR.md`.
- More cases: the troubleshooting list in [README.md](README.md) and the operations runbook.
