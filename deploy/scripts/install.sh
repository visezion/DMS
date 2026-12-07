#!/usr/bin/env bash
# DMS installer for Ubuntu 22.04/24.04 or Debian 12: one command, every dependency installed for you.
#
#   curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
#
# Run it like that and it asks the few questions it needs (server address, confirmation). For scripts, give the answers:
#   ... | sudo bash -s -- --url https://dms.example.org --yes [--ref latest|vX.Y.Z|<branch>] [--dir /opt/dms] [--port 80]
#                          [--with-identity] [--auth-port 9443] [--repo URL]
#
# What it does (safe to run again; a second run upgrades the existing install):
#   1. checks the server: OS, CPU, memory, disk, ports, clock, internet;
#   2. asks for the address people and PCs will use (skipped with --url, or on an existing install);
#   3. installs the system packages it needs (ca-certificates curl git openssl tar gnupg age iproute2);
#   4. installs Docker Engine and the compose plugin from Docker's official repository, if missing;
#   5. downloads DMS: by default the newest STABLE release (tag vX.Y.Z), never a pre-release or an untested branch;
#   6. builds and starts it: random database password and APP_KEY, migrations, health check (an upgrade dumps the
#      database first and rolls back on failure);
#   7. optional Windows sign-in service, firewall ports (asks first), and a `dmsctl` command for later use.
# No account and no default password exist: the browser wizard (/setup, with the one-time setup token shown at the end)
# creates the first administrator. Full output goes to /var/log/dms-install.log (readable by root only).
#
# Options (each may also be given as an environment variable):
#   --url URL        address users will type, e.g. https://dms.example.org   (DMS_URL; asked for on a first install)
#   --ref REF        latest (newest stable release), a tag vX.Y.Z, or a branch for test servers  (DMS_REF; default latest)
#   --dir DIR        install base, holds repo/ and shared/                    (DMS_DIR; default /opt/dms)
#   --port PORT      HTTP port nginx publishes on the host                    (DMS_PORT; default 80)
#   --with-identity  also start the Windows sign-in Authentication Service    (DMS_WITH_IDENTITY=1)
#   --auth-port PORT port of that service                                     (DMS_AUTH_PORT; default 9443)
#   --repo URL       git repository to install from                           (DMS_REPO; default https://github.com/visezion/DMS.git)
#   --yes            no questions: use the given options and defaults        (DMS_YES=1)
set -Eeuo pipefail

URL="${DMS_URL:-}"
REF="${DMS_REF:-latest}"
DIR="${DMS_DIR:-/opt/dms}"
PORT="${DMS_PORT:-}"
WITH_IDENTITY="${DMS_WITH_IDENTITY:-0}"
AUTH_PORT="${DMS_AUTH_PORT:-}"
REPO="${DMS_REPO:-https://github.com/visezion/DMS.git}"
ASSUME_YES="${DMS_YES:-0}"
LOG_FILE="${DMS_INSTALL_LOG:-/var/log/dms-install.log}"

STEP=0
TOTAL_STEPS=7
STABLE_TAG_RE='^v[0-9]+\.[0-9]+\.[0-9]+$'
RESOLVED_REF=""
EXISTING=0
TTY_OK=0

# ------------------------------------------------------------------------------------------------------------- output

if [[ -t 1 && -z "${NO_COLOR:-}" ]]; then
  B=$'\e[1m' DIM=$'\e[2m' GRN=$'\e[32m' YEL=$'\e[33m' RED=$'\e[31m' CYN=$'\e[36m' OFF=$'\e[0m'
else
  B='' DIM='' GRN='' YEL='' RED='' CYN='' OFF=''
fi

step() { STEP=$((STEP + 1)); printf '\n%s[%d/%d] %s%s\n' "$B" "$STEP" "$TOTAL_STEPS" "$*" "$OFF"; }
ok() { printf '  %s✓%s %s\n' "$GRN" "$OFF" "$*"; }
info() { printf '  %s•%s %s\n' "$DIM" "$OFF" "$*"; }
warn() { printf '  %s!%s %s\n' "$YEL" "$OFF" "$*" >&2; }
fail() {
  printf '\n  %s✗ %s%s\n' "$RED" "$*" "$OFF" >&2
  [[ -s "$LOG_FILE" ]] && printf '  Full log: %s\n' "$LOG_FILE" >&2
  printf '  Fix the cause and run the same command again: it is safe to repeat.\n' >&2
  exit 1
}
logline() { printf '\n==== %s %s\n' "$(date -u +%FT%TZ)" "$*" >>"$LOG_FILE"; }

# run "what" cmd...   output to the log; a tick when it worked, the last log lines when it did not.
run() {
  local what="$1"; shift
  logline "$what: $*"
  printf '  %s…%s %s' "$DIM" "$OFF" "$what"
  if "$@" >>"$LOG_FILE" 2>&1; then
    printf '\r  %s✓%s %s\n' "$GRN" "$OFF" "$what"
  else
    printf '\r  %s✗%s %s\n' "$RED" "$OFF" "$what"
    printf '%s' "$DIM"; tail -n 15 "$LOG_FILE" | sed 's/^/      /'; printf '%s' "$OFF"
    fail "$what failed."
  fi
}

# run_long "what" cmd...   like run, with the elapsed time, for steps that take minutes.
run_long() {
  local what="$1"; shift
  logline "$what: $*"
  "$@" >>"$LOG_FILE" 2>&1 &
  local pid=$! start=$SECONDS rc=0
  if [[ -t 1 ]]; then
    while kill -0 "$pid" 2>/dev/null; do
      printf '\r  %s…%s %s %s(%dm%02ds, details: tail -f %s)%s' "$DIM" "$OFF" "$what" "$DIM" $(((SECONDS - start) / 60)) $(((SECONDS - start) % 60)) "$LOG_FILE" "$OFF"
      sleep 2
    done
    printf '\r\e[K'
  else
    printf '  … %s\n' "$what"
  fi
  wait "$pid" || rc=$?
  if [[ "$rc" -eq 0 ]]; then
    printf '  %s✓%s %s %s(%dm%02ds)%s\n' "$GRN" "$OFF" "$what" "$DIM" $(((SECONDS - start) / 60)) $(((SECONDS - start) % 60)) "$OFF"
  else
    printf '  %s✗%s %s\n' "$RED" "$OFF" "$what"
    printf '%s' "$DIM"; tail -n 25 "$LOG_FILE" | sed 's/^/      /'; printf '%s' "$OFF"
    fail "$what failed."
  fi
}

# Questions are read from the terminal (fd 3), never from stdin: with `curl | bash` stdin is the script itself.
ask() { # ask "Question" "default"  -> answer on stdout
  local reply=""
  printf '  %s?%s %s %s[%s]%s ' "$CYN" "$OFF" "$1" "$DIM" "$2" "$OFF" >/dev/tty
  read -r reply <&3 || reply=""
  printf '%s' "${reply:-$2}"
}
confirm() { # confirm "Question" -> 0 for yes (default yes)
  [[ "$TTY_OK" -eq 1 ]] || return 0
  local a; a="$(ask "$1 (Y/n)" "Y")"
  [[ "$a" =~ ^[Yy]([Ee][Ss])?$ ]]
}

on_error() { local rc=$? line="$1"; printf '\n  %s✗ Stopped at line %s (exit %s).%s See %s\n' "$RED" "$line" "$rc" "$OFF" "$LOG_FILE" >&2; }
trap 'on_error $LINENO' ERR

usage() { sed -n '2,32p' "${BASH_SOURCE[0]:-$0}" 2>/dev/null | sed 's/^# \{0,1\}//' || true; }

parse_args() {
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --url) URL="${2:?--url needs a value}"; shift 2 ;;
      --ref|--branch) REF="${2:?--ref needs a value}"; shift 2 ;;
      --dir) DIR="${2:?--dir needs a value}"; shift 2 ;;
      --port) PORT="${2:?--port needs a value}"; shift 2 ;;
      --with-identity) WITH_IDENTITY=1; shift ;;
      --auth-port) AUTH_PORT="${2:?--auth-port needs a value}"; shift 2 ;;
      --repo) REPO="${2:?--repo needs a value}"; shift 2 ;;
      -y|--yes) ASSUME_YES=1; shift ;;
      -h|--help) usage; exit 0 ;;
      *) usage >&2; fail "Unknown option: $1" ;;
    esac
  done
  validate_url "$URL"
  [[ "$REF" =~ ^[A-Za-z0-9._/-]+$ && "$REF" != -* ]] || fail "--ref may only contain letters, digits and . _ / - (got: $REF)."
  [[ "$DIR" == /* ]] || fail "--dir must be an absolute path (got: $DIR)."
  [[ -z "$PORT" || "$PORT" =~ ^[0-9]+$ ]] || fail "--port must be a number."
  [[ -z "$AUTH_PORT" || "$AUTH_PORT" =~ ^[0-9]+$ ]] || fail "--auth-port must be a number."
  [[ "$REPO" =~ ^(https://|git@|ssh://|file://|/)[^[:space:]]+$ ]] || fail "--repo must be a git URL (https://...)."
  DIR="${DIR%/}"
}

validate_url() { [[ -z "$1" || "$1" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?/?$ ]] || fail "The address must look like https://dms.example.org (got: $1)."; }

host_address() { local ip; ip="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"; printf '%s' "${ip:-<server-ip>}"; }

# ------------------------------------------------------------------------------------------------------------- 1. checks

check_system() {
  step "Checking the server"
  [[ "$(uname -s)" == "Linux" ]] || fail "This installer supports Linux servers only. For Windows Server see deploy/windows/README.md."
  [[ "${EUID:-$(id -u)}" -eq 0 ]] || fail "Run as root: put 'sudo' in front of 'bash', e.g.  curl -fsSL <url> | sudo bash"
  command -v apt-get >/dev/null 2>&1 || fail "apt-get not found. Supported: Ubuntu 22.04/24.04 and Debian 12."
  [[ -r /etc/os-release ]] || fail "/etc/os-release not found."
  # The log can hold the setup token: root only.
  { touch "$LOG_FILE" && chmod 600 "$LOG_FILE"; } 2>/dev/null || fail "Cannot write the log file $LOG_FILE."
  logline "DMS installer started: $*"

  # shellcheck disable=SC1091
  . /etc/os-release
  OS_ID="${ID:-}" OS_VERSION="${VERSION_ID:-}" OS_CODENAME="${VERSION_CODENAME:-}"
  if [[ "$OS_ID" != "ubuntu" && "$OS_ID" != "debian" ]]; then
    # Derivatives (Mint, Pop!_OS ...) use the Ubuntu/Debian repository of their base.
    case " ${ID_LIKE:-} " in
      *" ubuntu "*) OS_ID=ubuntu; OS_CODENAME="${UBUNTU_CODENAME:-$OS_CODENAME}" ;;
      *" debian "*) OS_ID=debian ;;
      *) fail "Unsupported OS '${ID:-unknown}'. Supported: Ubuntu 22.04/24.04 and Debian 12." ;;
    esac
    warn "Detected a derivative of $OS_ID; continuing with the $OS_ID packages."
  fi
  case "$OS_ID:$OS_VERSION" in
    ubuntu:22.04|ubuntu:24.04|debian:12) ;;
    *) warn "$OS_ID $OS_VERSION is not a tested release (tested: Ubuntu 22.04/24.04, Debian 12). Continuing." ;;
  esac
  [[ -n "$OS_CODENAME" ]] || fail "Cannot determine the release codename for Docker's apt repository."
  ARCH="$(dpkg --print-architecture)"
  case "$ARCH" in amd64|arm64) ;; *) fail "Unsupported CPU architecture '$ARCH' (need amd64 or arm64)." ;; esac
  ok "System: ${PRETTY_NAME:-$OS_ID $OS_VERSION}, $ARCH"

  local cpus mem_mb disk_gb probe
  cpus="$(nproc 2>/dev/null || echo 1)"
  mem_mb="$(awk '/^MemTotal:/ {print int($2 / 1024)}' /proc/meminfo 2>/dev/null || echo 0)"
  probe="$DIR"; while [[ ! -d "$probe" ]]; do probe="$(dirname "$probe")"; done
  disk_gb="$(df -Pk "$probe" | awk 'NR == 2 {print int($4 / 1048576)}')"
  if (( mem_mb < 1800 )); then fail "Only ${mem_mb} MB memory. DMS needs at least 2 GB (4 GB or more recommended)."; fi
  if (( mem_mb < 3800 )); then warn "${cpus} CPU, ${mem_mb} MB memory: works for a small test, 4 GB or more is recommended."; else ok "${cpus} CPU, $((mem_mb / 1024)) GB memory"; fi
  if (( disk_gb < 15 )); then fail "Only ${disk_gb} GB free on $probe. DMS needs at least 15 GB (40 GB or more recommended)."; fi
  if (( disk_gb < 40 )); then warn "${disk_gb} GB free on $probe: enough to start, 40 GB or more is recommended (images, backups)."; else ok "${disk_gb} GB free disk on $probe"; fi

  [[ -f "$DIR/shared/.env" ]] && EXISTING=1
  if [[ "$EXISTING" -eq 0 ]]; then
    local p
    for p in "${PORT:-80}" 443; do
      if command -v ss >/dev/null 2>&1 && ss -ltnH "sport = :$p" 2>/dev/null | grep -q .; then
        local who; who="$(ss -ltnpH "sport = :$p" 2>/dev/null | grep -o 'users:(("[^"]*' | head -n1 | cut -d'"' -f2)"
        if [[ "$p" == "${PORT:-80}" ]]; then
          fail "Port $p is already used by ${who:-another program}. Stop it, or choose another port with --port 8080."
        fi
        warn "Port $p is already used by ${who:-another program}; HTTPS (enable-tls) will need it later."
      fi
    done
    ok "Port ${PORT:-80} is free"
  else
    ok "Existing installation in $DIR: this run upgrades it"
  fi

  if [[ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null || true)" == "yes" ]]; then
    ok "Clock is synchronised"
  else
    warn "The clock is not synchronised (timedatectl). Windows sign-in and Kerberos fail with a wrong clock: run 'timedatectl set-ntp true'."
  fi

  if curl -fsS --max-time 15 -o /dev/null https://github.com 2>>"$LOG_FILE" && curl -fsS --max-time 15 -o /dev/null https://download.docker.com 2>>"$LOG_FILE"; then
    ok "Internet access (GitHub, Docker)"
  elif command -v docker >/dev/null 2>&1; then
    warn "GitHub or Docker could not be reached; continuing because Docker is already installed."
  else
    fail "GitHub and download.docker.com must be reachable over HTTPS (check the proxy or firewall)."
  fi
}

# ------------------------------------------------------------------------------------------------------------- 2. questions

choose_settings() {
  step "Settings"
  if [[ "$ASSUME_YES" != "1" ]] && { exec 3</dev/tty; } 2>/dev/null; then TTY_OK=1; fi

  if [[ "$EXISTING" -eq 1 ]]; then
    ok "Keeping the address and secrets of the existing installation"
  elif [[ -z "$URL" ]]; then
    [[ "$TTY_OK" -eq 1 ]] || fail "--url is required without a terminal, e.g. --url https://dms.example.org"
    info "The address people and PCs will use. Use the DNS name if you have one: it goes into the server certificate."
    while :; do
      URL="$(ask "Server address" "http://$(host_address)")"
      if [[ "$URL" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?/?$ ]]; then break; fi
      warn "That does not look like http(s)://name-or-ip"
    done
  fi
  if [[ -n "$URL" ]]; then
    local host; host="${URL#*://}"; host="${host%%[:/]*}"
    if [[ ! "$host" =~ ^[0-9.]+$ ]] && ! getent hosts "$host" >/dev/null 2>&1; then
      warn "$host does not resolve yet. Add a DNS record pointing to $(host_address) before PCs use it."
    fi
    ok "Address: $URL"
  fi

  if [[ "$WITH_IDENTITY" != "1" && "$EXISTING" -eq 0 && "$TTY_OK" -eq 1 ]]; then
    local a; a="$(ask "Also start the Windows sign-in service now? (y/N)" "N")"
    [[ "$a" =~ ^[Yy] ]] && WITH_IDENTITY=1
  fi

  info "Install folder: $DIR    Version: $([[ "$REF" == latest ]] && echo 'newest stable release' || echo "$REF")    Source: $REPO"
  [[ "$REF" == latest || "$REF" =~ $STABLE_TAG_RE ]] || warn "'$REF' is not a stable release. Use branches and pre-releases on test servers only."
  confirm "Continue?" || fail "Stopped. Nothing was changed."
}

# ------------------------------------------------------------------------------------------------------------- 3-4. packages

apt_install() { DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "$@"; }

install_prerequisites() {
  step "Installing system packages"
  run "Updating the package lists" env DEBIAN_FRONTEND=noninteractive apt-get update -y
  run "Installing ca-certificates curl git openssl tar gnupg age iproute2" apt_install ca-certificates curl git openssl tar gnupg age iproute2
}

add_docker_repo() {
  local list=/etc/apt/sources.list.d/docker.list
  install -m 0755 -d /etc/apt/keyrings
  if [[ ! -s /etc/apt/keyrings/docker.gpg ]]; then
    curl -fsSL "https://download.docker.com/linux/$OS_ID/gpg" | gpg --dearmor --yes -o /etc/apt/keyrings/docker.gpg
    chmod a+r /etc/apt/keyrings/docker.gpg
  fi
  printf 'deb [arch=%s signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/%s %s stable\n' "$ARCH" "$OS_ID" "$OS_CODENAME" >"$list"
  DEBIAN_FRONTEND=noninteractive apt-get update -y
}

install_docker() {
  step "Installing Docker"
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    ok "Docker is already installed ($(docker --version | sed 's/,.*//'))"
  elif command -v docker >/dev/null 2>&1; then
    run "Adding Docker's official repository" add_docker_repo
    apt_install docker-compose-plugin >>"$LOG_FILE" 2>&1 \
      || fail "Could not install docker-compose-plugin next to the existing Docker (a distribution docker.io package?). Remove it (apt-get remove docker.io) and run this installer again."
    ok "Installed the compose plugin"
  else
    run "Adding Docker's official repository" add_docker_repo
    run "Installing Docker Engine and the compose plugin" apt_install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  fi
  if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
    run "Starting the Docker service" systemctl enable --now docker
  else
    warn "systemd is not running; make sure the docker daemon is started."
  fi
  local i
  for i in $(seq 1 30); do docker info >/dev/null 2>&1 && break; sleep 1; done
  docker info >/dev/null 2>&1 || fail "The docker daemon is not answering. Check: systemctl status docker"
  docker compose version >/dev/null 2>&1 || fail "docker compose plugin is not working."
  ok "Docker is running"
}

# ------------------------------------------------------------------------------------------------------------- 5. download

resolve_ref() {
  if [[ "$REF" == "latest" ]]; then
    RESOLVED_REF="$(git ls-remote --tags --refs "$REPO" 'v*' 2>>"$LOG_FILE" | awk '{sub("refs/tags/", "", $2); print $2}' \
      | grep -E "$STABLE_TAG_RE" | sort -V | tail -n 1 || true)"
    [[ -n "$RESOLVED_REF" ]] || fail "No stable release (tag vX.Y.Z) found in $REPO. For a test server choose a branch: --ref main"
  else
    RESOLVED_REF="$REF"
  fi
}

fetch_repo() {
  step "Downloading DMS"
  resolve_ref
  local repo_dir="$DIR/repo" kind=""
  mkdir -p "$DIR"
  if [[ ! -d "$repo_dir/.git" ]]; then
    [[ ! -e "$repo_dir" ]] || [[ -z "$(ls -A "$repo_dir" 2>/dev/null)" ]] || fail "$repo_dir exists and is not a git checkout. Move it away or choose another --dir."
    run "Downloading $RESOLVED_REF from $REPO" git clone --quiet --depth 1 --branch "$RESOLVED_REF" "$REPO" "$repo_dir"
  else
    [[ -z "$(git -C "$repo_dir" status --porcelain --untracked-files=no)" ]] \
      || fail "$repo_dir has local modifications. Commit or discard them (git -C $repo_dir status), then run this installer again."
    git -C "$repo_dir" remote set-url origin "$REPO"
    if git -C "$repo_dir" ls-remote --exit-code --heads origin "$RESOLVED_REF" >/dev/null 2>&1; then
      kind=branch
    elif git -C "$repo_dir" ls-remote --exit-code --tags origin "refs/tags/$RESOLVED_REF" >/dev/null 2>&1; then
      kind=tag
    else
      fail "'$RESOLVED_REF' is neither a branch nor a tag of $REPO."
    fi
    if [[ "$kind" == "tag" ]]; then
      local current; current="$(tr -d '[:space:]' <"$repo_dir/VERSION" 2>/dev/null || true)"
      if [[ -n "$current" && "$RESOLVED_REF" =~ $STABLE_TAG_RE && "v$current" != "$RESOLVED_REF" \
            && "$(printf '%s\n%s\n' "$RESOLVED_REF" "v$current" | sort -V | head -n 1)" == "$RESOLVED_REF" ]]; then
        fail "$RESOLVED_REF is older than the installed $current. Downgrades need a backup restore (docs/strategy/BACKUP_AND_DR.md)."
      fi
      run "Downloading $RESOLVED_REF" git -C "$repo_dir" fetch --quiet --depth 1 origin "+refs/tags/$RESOLVED_REF:refs/tags/$RESOLVED_REF"
      git -C "$repo_dir" checkout --quiet --detach "refs/tags/$RESOLVED_REF"
    else
      run "Downloading branch $RESOLVED_REF" git -C "$repo_dir" fetch --quiet --depth 1 origin "+refs/heads/$RESOLVED_REF:refs/remotes/origin/$RESOLVED_REF"
      git -C "$repo_dir" checkout --quiet -B "$RESOLVED_REF" "origin/$RESOLVED_REF"
    fi
  fi
  ok "DMS $(tr -d '[:space:]' <"$repo_dir/VERSION" 2>/dev/null || echo "$RESOLVED_REF") in $repo_dir"
}

# ------------------------------------------------------------------------------------------------------------- 6-7. start

existing_install_running() {
  local env_file="$DIR/shared/docker.env" project
  [[ -f "$env_file" && -f "$DIR/shared/.env" ]] || return 1
  project="$(grep -E '^COMPOSE_PROJECT_NAME=' "$env_file" | head -n1 | cut -d= -f2- | tr -d '"' || true)"
  project="${project:-dms}"
  [[ -n "$(docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=postgres" 2>/dev/null)" ]]
}

start_dms() {
  step "Building and starting DMS"
  DMSCTL="$DIR/repo/deploy/scripts/dmsctl"
  [[ -f "$DMSCTL" ]] || fail "$DMSCTL not found: this version ('$RESOLVED_REF') has no dmsctl. Choose a newer release."
  chmod +x "$DMSCTL"
  export APP_BASE="$DIR"
  if existing_install_running; then
    run_long "Upgrading (database dump, build, migrate, health check)" "$DMSCTL" upgrade --no-pull
  else
    local args=(install --dir "$DIR")
    [[ -z "$URL" ]] || args+=(--url "$URL")
    [[ -z "$PORT" ]] || args+=(--port "$PORT")
    info "The first build takes 5 to 15 minutes."
    run_long "Building the containers and starting them" "$DMSCTL" "${args[@]}"
  fi
}

finish() {
  step "Finishing"
  if [[ "$WITH_IDENTITY" == "1" ]]; then
    local iargs=(enable-identity)
    [[ -z "$AUTH_PORT" ]] || iargs+=(--port "$AUTH_PORT")
    run_long "Starting the Windows sign-in service" "$DMSCTL" "${iargs[@]}"
  fi

  ln -sf "$DMSCTL" /usr/local/bin/dmsctl && ok "Command 'dmsctl' installed (try: sudo dmsctl status)"

  local http_port="${PORT:-80}" auth="${AUTH_PORT:-9443}" ports
  ports="$http_port/tcp 443/tcp"; [[ "$WITH_IDENTITY" == "1" ]] && ports+=" $auth/tcp"
  if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
    if [[ "$TTY_OK" -eq 1 ]] && confirm "The ufw firewall is on. Open $ports for DMS?"; then
      local p; for p in $ports; do ufw allow "$p" >>"$LOG_FILE" 2>&1; done
      ok "Firewall: opened $ports"
    else
      warn "Firewall: open $ports yourself (sudo ufw allow <port>)."
    fi
  else
    info "Open $ports in any firewall between the PCs and this server."
  fi

  # A fresh token for the summary (it replaces the one in the log). Empty once setup is finished.
  TOKEN="$("$DMSCTL" setup-token 2>>"$LOG_FILE" | grep -Eo 'dms-[a-z0-9]{6}(-[a-z0-9]{6}){3}' | tail -n 1 || true)"
}

summary() {
  local shown="${URL:-http://$(host_address)}" version
  version="$(tr -d '[:space:]' <"$DIR/repo/VERSION" 2>/dev/null || echo "$RESOLVED_REF")"
  printf '\n%s%s DMS %s is %s.%s\n\n' "$GRN" "$B" "$version" "$([[ "$EXISTING" -eq 1 ]] && echo upgraded || echo installed)" "$OFF"
  if [[ -n "${TOKEN:-}" ]]; then
    printf '  %sNext:%s open %s%s/setup%s in a browser and enter the setup token\n' "$B" "$OFF" "$CYN" "http://$(host_address):${PORT:-80}" "$OFF"
    printf '        %s%s%s   (valid 2 hours; new one: sudo dmsctl setup-token)\n' "$B" "$TOKEN" "$OFF"
    printf '        The wizard creates the administrator (with MFA), sets the address %s and the certificates.\n' "$shown"
    printf '  %sThen:%s sudo dmsctl enable-tls      HTTPS with the certificate from the wizard\n' "$B" "$OFF"
  else
    printf '  Open %s and sign in.\n' "$shown"
  fi
  printf '\n  %sEveryday commands%s\n' "$B" "$OFF"
  printf '    sudo dmsctl status        health, certificates, latest backup\n'
  printf '    sudo dmsctl version       installed version and the newest release\n'
  printf '    sudo dmsctl upgrade       install the newest stable release (database dump first, rollback on failure)\n'
  printf '    sudo dmsctl backup        encrypted backup (set DMS_BACKUP_AGE_RECIPIENT first)\n'
  printf '\n  Guide: %s/repo/deploy/UBUNTU_GO_LIVE.md    Log: %s\n\n' "$DIR" "$LOG_FILE"
}

main() {
  # `curl | bash` feeds this script on stdin: from here on nothing below may read it (questions use /dev/tty).
  exec </dev/null
  parse_args "$@"
  printf '\n%sDMS installer%s  %s(Ctrl+C to stop; nothing is changed before the confirmation)%s\n' "$B" "$OFF" "$DIM" "$OFF"
  check_system "$@"
  choose_settings
  install_prerequisites
  install_docker
  fetch_repo
  start_dms
  finish
  summary
}

main "$@"
