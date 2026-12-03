#!/usr/bin/env bash
# DEPRECATED. This script used to install Docker, Apache and .NET and seed a default administrator account.
# It is now a thin wrapper around deploy/scripts/install.sh, which uses dmsctl (random secrets, setup wizard, no default
# password). Use install.sh directly:
#   curl -fsSL https://raw.githubusercontent.com/visezion/DMS/<ref>/deploy/scripts/install.sh | sudo bash -s -- --url https://dms.example.org
set -Eeuo pipefail

if [[ $# -lt 1 ]]; then
  echo "DEPRECATED: use deploy/scripts/install.sh (see deploy/README.md, 'Install on a new server')."
  echo "Usage: $0 <github_repo_url> [branch] [app_base]      (set DMS_URL=https://dms.example.org first)"
  echo "Example: DMS_URL=https://dms.example.org $0 https://github.com/visezion/DMS.git main /opt/dms"
  echo ""
  echo "Optional environment variables: DMS_URL (required on a first install), APP_PORT (HTTP port), DMS_WITH_IDENTITY=1."
  echo "The old WITH_APACHE, WITH_DOTNET, APACHE_*, LARAVEL_*, AGENT_BACKEND_* and RUN_SEEDERS settings are no longer used."
  exit 1
fi

echo "[bootstrap-docker][warn] DEPRECATED: forwarding to install.sh. No default administrator is created; finish the browser setup wizard." >&2

GITHUB_REPO="$1"
BRANCH="${2:-main}"
APP_BASE="${3:-/opt/dms}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

args=(--repo "$GITHUB_REPO" --ref "$BRANCH" --dir "$APP_BASE")
[[ -z "${DMS_URL:-${APP_URL:-}}" ]] || args+=(--url "${DMS_URL:-$APP_URL}")
[[ -z "${APP_PORT:-}" ]] || args+=(--port "$APP_PORT")
[[ "${DMS_WITH_IDENTITY:-0}" != "1" ]] || args+=(--with-identity)

if [[ -f "$SCRIPT_DIR/install.sh" ]]; then
  exec bash "$SCRIPT_DIR/install.sh" "${args[@]}"
fi

# Run on its own (for example downloaded alone): fetch the installer of the same branch.
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
curl -fsSL "https://raw.githubusercontent.com/visezion/DMS/${BRANCH}/deploy/scripts/install.sh" -o "$tmp"
bash "$tmp" "${args[@]}"
