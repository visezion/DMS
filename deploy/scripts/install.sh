#!/usr/bin/env bash
# DMS installer for a fresh Ubuntu 22.04/24.04 or Debian 12 server: one command, every dependency included.
#
#   curl -fsSL https://raw.githubusercontent.com/visezion/DMS/<ref>/deploy/scripts/install.sh \
#     | sudo bash -s -- --url https://dms.example.org [--ref <branch|tag>] [--dir /opt/dms] [--port 80] [--with-identity] [--repo URL]
#
# What it does (safe to re-run; a second run upgrades the existing install through `dmsctl upgrade`):
#   1. checks OS and CPU (apt based Linux, amd64 or arm64) and root;
#   2. installs ca-certificates curl git openssl tar gnupg, and Docker Engine + the compose plugin from Docker's official apt
#      repository when they are missing; enables the docker service;
#   3. clones or updates the repository at --ref into <dir>/repo;
#   4. first run: `dmsctl install` (random database password and APP_KEY, build, start, migrate, prints the setup token);
#      later runs: `dmsctl upgrade --no-pull` (database dump, build, migrate, health check, automatic rollback);
#   5. optional --with-identity: `dmsctl enable-identity` (Windows sign-in Authentication Service on TCP 9443).
# No account is created and no password is printed: the browser wizard (/setup, with the one-time setup token) creates the
# first administrator. Nothing is changed outside <dir>, the docker packages and the docker service.
#
# Options (each may also be given as an environment variable):
#   --url URL        address users will type, e.g. https://dms.example.org   (DMS_URL; required on the first install)
#   --ref REF        branch or tag to install                                 (DMS_REF; default main)
#   --dir DIR        install base, holds repo/ and shared/                    (DMS_DIR; default /opt/dms)
#   --port PORT      HTTP port nginx publishes on the host                    (DMS_PORT; default 80)
#   --with-identity  also start the Windows sign-in Authentication Service    (DMS_WITH_IDENTITY=1)
#   --auth-port PORT port of that service                                     (DMS_AUTH_PORT; default 9443)
#   --repo URL       git repository to install from                           (DMS_REPO; default https://github.com/visezion/DMS.git)
set -Eeuo pipefail

URL="${DMS_URL:-}"
REF="${DMS_REF:-main}"
DIR="${DMS_DIR:-/opt/dms}"
PORT="${DMS_PORT:-}"
WITH_IDENTITY="${DMS_WITH_IDENTITY:-0}"
AUTH_PORT="${DMS_AUTH_PORT:-}"
REPO="${DMS_REPO:-https://github.com/visezion/DMS.git}"

log() { printf '[dms-install] %s\n' "$*"; }
warn() { printf '[dms-install][warn] %s\n' "$*" >&2; }
fail() { printf '[dms-install][error] %s\n' "$*" >&2; exit 1; }

on_error() { local rc=$? line="$1"; printf '[dms-install][error] Failed at line %s (exit %s). Fix the cause and run the same command again: it is safe to repeat.\n' "$line" "$rc" >&2; }
trap 'on_error $LINENO' ERR

usage() { sed -n '2,25p' "${BASH_SOURCE[0]:-$0}" 2>/dev/null | sed 's/^# \{0,1\}//' || true; }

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
      -h|--help) usage; exit 0 ;;
      *) usage >&2; fail "Unknown option: $1" ;;
    esac
  done
  [[ -z "$URL" || "$URL" =~ ^https?://[^[:space:]]+$ ]] || fail "--url must look like https://dms.example.org (got a value that is not an http(s) URL)."
  [[ "$REF" =~ ^[A-Za-z0-9._/-]+$ && "$REF" != -* ]] || fail "--ref may only contain letters, digits and . _ / - (got: $REF)."
  [[ "$DIR" == /* ]] || fail "--dir must be an absolute path (got: $DIR)."
  [[ -z "$PORT" || "$PORT" =~ ^[0-9]+$ ]] || fail "--port must be a number."
  [[ -z "$AUTH_PORT" || "$AUTH_PORT" =~ ^[0-9]+$ ]] || fail "--auth-port must be a number."
  [[ "$REPO" =~ ^(https://|git@|ssh://|file://|/)[^[:space:]]+$ ]] || fail "--repo must be a git URL (https://...)."
  DIR="${DIR%/}"
}

check_system() {
  [[ "$(uname -s)" == "Linux" ]] || fail "This installer supports Linux servers only. For Windows Server see deploy/windows/README.md."
  [[ "${EUID:-$(id -u)}" -eq 0 ]] || fail "Run as root: put 'sudo' in front of 'bash', e.g.  curl -fsSL <url> | sudo bash -s -- --url https://dms.example.org"
  command -v apt-get >/dev/null 2>&1 || fail "apt-get not found. Supported: Ubuntu 22.04/24.04 and Debian 12."
  [[ -r /etc/os-release ]] || fail "/etc/os-release not found."
  # shellcheck disable=SC1091
  . /etc/os-release
  OS_ID="${ID:-}"
  OS_VERSION="${VERSION_ID:-}"
  OS_CODENAME="${VERSION_CODENAME:-}"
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
  case "$ARCH" in
    amd64|arm64) ;;
    *) fail "Unsupported CPU architecture '$ARCH' (need amd64 or arm64)." ;;
  esac
  log "System: $OS_ID $OS_VERSION ($OS_CODENAME), $ARCH"
}

apt_install() { DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "$@"; }

install_prerequisites() {
  log "Installing prerequisites (ca-certificates curl git openssl tar gnupg)"
  DEBIAN_FRONTEND=noninteractive apt-get update -y
  apt_install ca-certificates curl git openssl tar gnupg
}

add_docker_repo() {
  local list=/etc/apt/sources.list.d/docker.list
  install -m 0755 -d /etc/apt/keyrings
  if [[ ! -s /etc/apt/keyrings/docker.gpg ]]; then
    log "Adding Docker's official apt repository"
    curl -fsSL "https://download.docker.com/linux/$OS_ID/gpg" | gpg --dearmor --yes -o /etc/apt/keyrings/docker.gpg
    chmod a+r /etc/apt/keyrings/docker.gpg
  fi
  printf 'deb [arch=%s signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/%s %s stable\n' "$ARCH" "$OS_ID" "$OS_CODENAME" >"$list"
  DEBIAN_FRONTEND=noninteractive apt-get update -y
}

install_docker() {
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    log "Docker already installed: $(docker --version)"
  elif command -v docker >/dev/null 2>&1; then
    log "Docker is installed but the compose plugin is missing; installing docker-compose-plugin"
    add_docker_repo
    apt_install docker-compose-plugin || fail "Could not install docker-compose-plugin next to the existing Docker (a distribution docker.io package?). Remove it (apt-get remove docker.io) and run this installer again."
  else
    log "Installing Docker Engine and the compose plugin"
    add_docker_repo
    apt_install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  fi
  if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
    systemctl enable --now docker
  else
    warn "systemd is not running; make sure the docker daemon is started."
  fi
  local i
  for i in $(seq 1 30); do
    docker info >/dev/null 2>&1 && break
    sleep 1
  done
  docker info >/dev/null 2>&1 || fail "The docker daemon is not answering. Check: systemctl status docker"
  docker compose version >/dev/null 2>&1 || fail "docker compose plugin is not working."
}

fetch_repo() {
  local repo_dir="$DIR/repo" kind=""
  mkdir -p "$DIR"
  if [[ ! -d "$repo_dir/.git" ]]; then
    [[ ! -e "$repo_dir" ]] || [[ -z "$(ls -A "$repo_dir" 2>/dev/null)" ]] || fail "$repo_dir exists and is not a git checkout. Move it away or choose another --dir."
    log "Cloning $REPO ($REF) into $repo_dir"
    git clone --quiet --depth 1 --branch "$REF" "$REPO" "$repo_dir" || fail "Cannot clone $REPO at '$REF'. Check the repository URL and that the branch or tag exists."
    return 0
  fi

  log "Updating $repo_dir to $REF"
  if [[ -n "$(git -C "$repo_dir" status --porcelain --untracked-files=no)" ]]; then
    fail "$repo_dir has local modifications. Commit or discard them (git -C $repo_dir status), then run this installer again."
  fi
  git -C "$repo_dir" remote set-url origin "$REPO"
  if git -C "$repo_dir" ls-remote --exit-code --heads origin "$REF" >/dev/null 2>&1; then
    kind=branch
  elif git -C "$repo_dir" ls-remote --exit-code --tags origin "refs/tags/$REF" >/dev/null 2>&1; then
    kind=tag
  else
    fail "'$REF' is neither a branch nor a tag of $REPO."
  fi
  if [[ "$kind" == "branch" ]]; then
    git -C "$repo_dir" fetch --quiet --depth 1 origin "+refs/heads/$REF:refs/remotes/origin/$REF"
    git -C "$repo_dir" checkout --quiet -B "$REF" "origin/$REF"
  else
    git -C "$repo_dir" fetch --quiet --depth 1 origin "+refs/tags/$REF:refs/tags/$REF"
    git -C "$repo_dir" checkout --quiet --detach "refs/tags/$REF"
  fi
}

existing_install_running() {
  local env_file="$DIR/shared/docker.env" project
  [[ -f "$env_file" && -f "$DIR/shared/.env" ]] || return 1
  project="$(grep -E '^COMPOSE_PROJECT_NAME=' "$env_file" | head -n1 | cut -d= -f2- | tr -d '"' || true)"
  project="${project:-dms}"
  [[ -n "$(docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=postgres" 2>/dev/null)" ]]
}

host_address() {
  local ip=""
  ip="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
  printf '%s' "${ip:-<server-ip>}"
}

main() {
  # `curl | bash` feeds this script on stdin: from here on nothing below may read it.
  exec </dev/null
  parse_args "$@"
  check_system
  install_prerequisites
  install_docker
  fetch_repo

  local dmsctl="$DIR/repo/deploy/scripts/dmsctl" first=0
  [[ -f "$dmsctl" ]] || fail "$dmsctl not found: this ref ('$REF') has no dmsctl. Use a newer branch or tag."
  chmod +x "$dmsctl"
  export APP_BASE="$DIR"

  if existing_install_running; then
    log "Existing installation found in $DIR: upgrading"
    "$dmsctl" upgrade --no-pull
    "$dmsctl" setup-token || true
  else
    first=1
    [[ -n "$URL" || -f "$DIR/shared/.env" ]] || fail "--url is required on the first install, e.g. --url https://dms.example.org"
    local args=(install --dir "$DIR")
    [[ -z "$URL" ]] || args+=(--url "$URL")
    [[ -z "$PORT" ]] || args+=(--port "$PORT")
    "$dmsctl" "${args[@]}"
  fi

  if [[ "$WITH_IDENTITY" == "1" ]]; then
    local iargs=(enable-identity)
    [[ -z "$AUTH_PORT" ]] || iargs+=(--port "$AUTH_PORT")
    "$dmsctl" "${iargs[@]}"
  fi

  local http_port="${PORT:-80}" auth="${AUTH_PORT:-9443}" shown="${URL:-http://$(host_address)}"
  printf '\n'
  log "Done ($([[ "$first" -eq 1 ]] && echo installed || echo upgraded) at ref $REF)."
  printf '\nNext steps\n'
  printf '  1. Open the firewall: TCP 80 and 443 (443 once TLS is on)'
  [[ "$WITH_IDENTITY" == "1" ]] && printf ', and TCP %s for Windows sign-in' "$auth"
  printf '.\n     Example: sudo ufw allow 80/tcp && sudo ufw allow 443/tcp'
  [[ "$WITH_IDENTITY" == "1" ]] && printf ' && sudo ufw allow %s/tcp' "$auth"
  printf '\n'
  printf '  2. Open http://%s:%s/setup (or %s/setup once DNS points here), enter the setup token printed above\n     (re-issue it any time with: APP_BASE=%s %s setup-token),\n     and finish the wizard: administrator + MFA, server address, certificates.\n' "$(host_address)" "$http_port" "${shown%/}" "$DIR" "$dmsctl"
  printf '  3. After the wizard created the server certificate: APP_BASE=%s %s enable-tls\n' "$DIR" "$dmsctl"
  if [[ "$WITH_IDENTITY" == "1" ]]; then
    printf '  4. Dashboard > Identity > Windows sign-in: turn the service on (creates its local token).\n'
  else
    printf '  4. Windows sign-in later: APP_BASE=%s %s enable-identity\n' "$DIR" "$dmsctl"
  fi
  printf '  Status and backups: APP_BASE=%s %s status | backup   (see %s/repo/deploy/README.md)\n' "$DIR" "$dmsctl" "$DIR"
}

main "$@"
