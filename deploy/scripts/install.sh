#!/usr/bin/env bash
# DMS installer and setup menu for Ubuntu 22.04/24.04 or Debian 12: one command, every dependency installed for you.
#
#   curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
#
# In a terminal this opens a full-screen menu (arrow keys, Enter, Esc): install, upgrade, integrations, services, backup and
# restore, diagnostics, repair, uninstall. After installing, open it again with `sudo dms-setup` (or `sudo dmsctl menu`).
# A new server starts in TESTING mode (plain HTTP only). After the setup wizard made the certificate, switch to PRODUCTION mode
# (HTTPS only, HTTP redirected): Configure Integrations > Server mode, or `sudo dmsctl mode production`.
# For scripts, give the answers and it runs without questions in plain text:
#   ... | sudo bash -s -- --url https://dms.example.org --yes [--ref latest|vX.Y.Z|<branch>] [--dir /opt/dms] [--port 80]
#                          [--with-identity] [--auth-port 9443] [--repo URL]
#
# What an installation does (safe to run again; a second run upgrades the existing install):
#   1. checks the server: OS, CPU, memory, disk, ports, clock, internet;
#   2. asks for the address people and PCs will use (skipped with --url, or on an existing install);
#   3. installs the system packages it needs (ca-certificates curl git openssl tar gnupg age iproute2);
#   4. installs Docker Engine and the compose plugin from Docker's official repository, if missing;
#   5. downloads DMS: by default the newest STABLE release (tag vX.Y.Z), never a pre-release or an untested branch;
#   6. builds and starts it: random database password and APP_KEY, migrations (an upgrade dumps the database first and
#      rolls back on failure), then a health check;
#   7. optional Windows sign-in service, firewall ports (asks first), and the `dmsctl` and `dms-setup` commands.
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
#   --menu           open the full-screen menu (the default without options in a terminal)
#   --plain          plain step-by-step output instead of the full-screen screens
#   --demo           show the full-screen screens with a simulated installation; changes nothing, needs no root
set -Eeuo pipefail
# git must never wait for an answer nobody sees (a password or host-key prompt hidden behind the menu, a stalled connection):
# it fails instead, and release lookups are limited in time.
export GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="${GIT_SSH_COMMAND:-ssh -o BatchMode=yes -o ConnectTimeout=15}"

URL="${DMS_URL:-}"
REF="${DMS_REF:-latest}"
DIR="${DMS_DIR:-/opt/dms}"
PORT="${DMS_PORT:-}"
WITH_IDENTITY="${DMS_WITH_IDENTITY:-0}"
AUTH_PORT="${DMS_AUTH_PORT:-}"
REPO="${DMS_REPO:-https://github.com/visezion/DMS.git}"
ASSUME_YES="${DMS_YES:-0}"
LOG_FILE="${DMS_INSTALL_LOG:-/var/log/dms-install.log}"
MODE=""

STABLE_TAG_RE='^v[0-9]+\.[0-9]+\.[0-9]+$'
RESOLVED_REF=""
EXISTING=0
TTY_OK=0
ANSWER=""
DMSCTL=""
TOKEN=""
WARNINGS=()

# The steps of the flow being run: step() moves to the next one, the full-screen view lists all of them.
FLOW_STEPS=()
FLOW_W=()
STEP_STATE=()
STEP=0

# ------------------------------------------------------------------------------------------------------------- output

if [[ -t 1 && -z "${NO_COLOR:-}" ]]; then
  B=$'\e[1m' DIM=$'\e[2m' GRN=$'\e[32m' YEL=$'\e[33m' RED=$'\e[31m' CYN=$'\e[36m' REV=$'\e[7m' OFF=$'\e[0m'
else
  B='' DIM='' GRN='' YEL='' RED='' CYN='' REV='' OFF=''
fi
TUI=0

step() {
  if ((STEP > 0)) && [[ "${STEP_STATE[STEP - 1]:-}" == run ]]; then STEP_STATE[STEP - 1]=done; fi
  STEP_STATE[STEP]=run
  local title="${FLOW_STEPS[STEP]:-}"
  STEP=$((STEP + 1))
  PROG_PART=0
  logline "step $STEP: $title"
  if ((TUI)); then TUI_ACTIVITY="$title"; prog_draw; else printf '\n%s[%d/%d] %s%s\n' "$B" "$STEP" "${#FLOW_STEPS[@]}" "$title" "$OFF"; fi
}
flow_done() { if ((STEP > 0)) && [[ "${STEP_STATE[STEP - 1]:-}" == run ]]; then STEP_STATE[STEP - 1]=done; fi; PROG_PART=0; }

ok() { logline "ok: $*"; if ((TUI)); then TUI_ACTIVITY="$*"; prog_draw; else printf '  %s✓%s %s\n' "$GRN" "$OFF" "$*"; fi; }
info() { logline "info: $*"; if ((TUI)); then TUI_ACTIVITY="$*"; prog_draw; else printf '  %s•%s %s\n' "$DIM" "$OFF" "$*"; fi; }
warn() {
  WARNINGS+=("$*"); logline "warning: $*"
  if ((TUI)); then TUI_ACTIVITY="! $*"; prog_draw; else printf '  %s!%s %s\n' "$YEL" "$OFF" "$*" >&2; fi
}
fail() {
  logline "error: $*"
  if ((TUI)); then
    ((STEP > 0)) && STEP_STATE[STEP - 1]=fail
    prog_draw
    tui_error "$*"
    exit 3   # menu_run: the error screen was shown
  fi
  printf '\n  %s✗ %s%s\n' "$RED" "$*" "$OFF" >&2
  [[ -s "$LOG_FILE" ]] && printf '  Full log: %s\n' "$LOG_FILE" >&2
  printf '  Fix the cause and run the same command again: it is safe to repeat.\n' >&2
  exit 1
}
logline() { [[ -w "$LOG_FILE" ]] && printf '\n==== %s %s\n' "$(date -u +%FT%TZ)" "$*" >>"$LOG_FILE" || true; }

# run "what" cmd...   output to the log; a tick when it worked, the last log lines when it did not.
run() {
  local what="$1"; shift
  logline "$what: $*"
  if ((TUI)); then
    TUI_ACTIVITY="$what"; PROG_PART=0.3; prog_draw
    "$@" >>"$LOG_FILE" 2>&1 || fail "$what failed."
    return 0
  fi
  printf '  %s…%s %s' "$DIM" "$OFF" "$what"
  if "$@" >>"$LOG_FILE" 2>&1; then
    printf '\r  %s✓%s %s\n' "$GRN" "$OFF" "$what"
  else
    printf '\r  %s✗%s %s\n' "$RED" "$OFF" "$what"
    printf '%s' "$DIM"; tail -n 15 "$LOG_FILE" | sed 's/^/      /'; printf '%s' "$OFF"
    fail "$what failed."
  fi
}

# run_long "what" cmd...   like run, with the elapsed time, for steps that take minutes (RUN_EXPECT: usual seconds).
run_long() {
  local what="$1"; shift
  logline "$what: $*"
  "$@" >>"$LOG_FILE" 2>&1 &
  local pid=$! start=$SECONDS rc=0 expect="${RUN_EXPECT:-120}"
  if ((TUI)); then
    TUI_ACTIVITY="$what"
    while kill -0 "$pid" 2>/dev/null; do
      PROG_PART="$(awk -v e=$((SECONDS - start)) -v x="$expect" 'BEGIN { p = e / x; if (p > 0.95) p = 0.95; printf "%.3f", p }')"
      TUI_ELAPSED=$((SECONDS - start)); prog_draw; sleep 1
    done
    TUI_ELAPSED=""
    wait "$pid" || rc=$?
    ((rc == 0)) || fail "$what failed."
    return 0
  fi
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
ask() { # ask "Question" "default"  -> ANSWER
  if ((TUI)); then
    tui_input "Settings" "$1" "$2" || fail "Stopped. Nothing was changed."
    ANSWER="$TUI_VALUE"; prog_draw; return 0
  fi
  local reply=""
  printf '  %s?%s %s %s[%s]%s ' "$CYN" "$OFF" "$1" "$DIM" "$2" "$OFF" >/dev/tty
  read -r reply <&3 || reply=""
  ANSWER="${reply:-$2}"
}
confirm() { # confirm "Question" -> 0 for yes (default yes)
  [[ "$TTY_OK" -eq 1 ]] || return 0
  if ((TUI)); then local rc=0; tui_confirm "Please confirm" "$1" || rc=$?; prog_draw; return "$rc"; fi
  ask "$1 (Y/n)" "Y"
  [[ "$ANSWER" =~ ^[Yy]([Ee][Ss])?$ ]]
}

on_error() {
  local rc=$? line="$1"
  logline "stopped at line $line (exit $rc)"
  ((TUI)) || printf '\n  %s✗ Stopped at line %s (exit %s).%s See %s\n' "$RED" "$line" "$rc" "$OFF" "$LOG_FILE" >&2
}
trap 'on_error $LINENO' ERR

usage() { sed -n '2,37p' "${BASH_SOURCE[0]:-$0}" 2>/dev/null | sed 's/^# \{0,1\}//' || true; }

parse_args() {
  [[ $# -eq 0 ]] && MODE=menu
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
      --menu) MODE=menu; shift ;;
      --plain) MODE=plain; shift ;;
      --demo) MODE=demo; shift ;;
      -h|--help) usage; exit 0 ;;
      *) usage >&2; fail "Unknown option: $1" ;;
    esac
  done
  [[ -n "$MODE" ]] || MODE=plain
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

require_root() { [[ "${EUID:-$(id -u)}" -eq 0 ]] || fail "Run as root: put 'sudo' in front of 'bash', e.g.  curl -fsSL <url> | sudo bash"; }

# The log can hold the setup token: root only.
ensure_log() { { touch "$LOG_FILE" && chmod 600 "$LOG_FILE"; } 2>/dev/null || fail "Cannot write the log file $LOG_FILE."; }

installed() { [[ -f "$DIR/shared/.env" && -f "$DIR/repo/deploy/scripts/dmsctl" ]]; }
env_value() { # env_value FILE KEY  (a value from a KEY=value file; empty when missing)
  local line; line="$(grep -E "^$2=" "$1" 2>/dev/null | head -n1 || true)"
  line="${line#"$2"=}"; line="${line%\"}"; line="${line#\"}"; printf '%s' "$line"
}
# Server mode, as dmsctl reads it: testing (plain HTTP only), production (HTTPS only), or empty (older installations).
current_mode() {
  local m; m="$(env_value "$DIR/shared/.env" DMS_SERVER_MODE | tr '[:upper:]' '[:lower:]')"
  case "$m" in testing | production) printf '%s' "$m" ;; *) printf '' ;; esac
}
mode_text() {
  case "$1" in
    production) printf 'Production (HTTPS only)' ;;
    testing) printf 'Testing (HTTP only)' ;;
    *) printf 'Not chosen (HTTPS when a certificate exists)' ;;
  esac
}
tls_port_value() { local p; p="$(env_value "$DIR/shared/docker.env" APP_TLS_PORT)"; printf '%s' "${p:-443}"; }
# nginx serves HTTPS: the same rule as dmsctl (never in testing mode, else when the certificate exists).
https_served() {
  [[ "$(current_mode)" != testing && -f "$DIR/shared/storage/app/pki/deploy/fullchain.pem" && -f "$DIR/shared/storage/app/pki/deploy/privkey.pem" ]]
}
# Releases before server modes have no `dmsctl mode`.
dmsctl_has_modes() { grep -q '^cmd_mode()' "$DIR/repo/deploy/scripts/dmsctl" 2>/dev/null; }
installed_version() { tr -d '[:space:]' <"$DIR/repo/VERSION" 2>/dev/null || true; }
latest_release() {
  timeout 30 git ls-remote --tags --refs "$REPO" 'v*' 2>>"$LOG_FILE" | awk '{sub("refs/tags/", "", $2); print $2}' \
    | grep -E "$STABLE_TAG_RE" | sort -V | tail -n 1 || true
}

# ------------------------------------------------------------------------------------------------------------- full-screen view

TUI_W=64            # inner width of every box
TUI_ROWS=24
TUI_COLS=80
TUI_ACTIVITY=""
TUI_ELAPSED=""
TUI_VALUE=""
TUI_SPIN=0
PROG_TITLE=""
PROG_ACTIVE=0
PROG_PART=0
PROG_START=0
M="  "              # left margin

tui_glyphs() {
  if [[ -z "${DMS_ASCII:-}" && "$(locale charmap 2>/dev/null)" == "UTF-8" ]]; then
    G_H='─' G_V='│' G_TL='┌' G_TR='┐' G_BL='└' G_BR='┘' G_LT='├' G_RT='┤'
    G_OK='✓' G_TODO='○' G_FAIL='✗' G_WARN='!' G_PTR='❯' G_FULL='█' G_EMPTY='░' G_UPDN='↑↓'
    G_SPIN=('◐' '◓' '◑' '◒')
    LOGO=(
      "██████╗ ███╗   ███╗███████╗"
      "██╔══██╗████╗ ████║██╔════╝"
      "██║  ██║██╔████╔██║███████╗"
      "██║  ██║██║╚██╔╝██║╚════██║"
      "██████╔╝██║ ╚═╝ ██║███████║"
      "╚═════╝ ╚═╝     ╚═╝╚══════╝"
    )
  else
    G_H='-' G_V='|' G_TL='+' G_TR='+' G_BL='+' G_BR='+' G_LT='+' G_RT='+'
    G_OK='x' G_TODO='.' G_FAIL='X' G_WARN='!' G_PTR='>' G_FULL='#' G_EMPTY='.' G_UPDN='Up/Down'
    G_SPIN=('|' '/' '-' '\')
    LOGO=(
      " ____  __  __ ____  "
      "|  _ \\|  \\/  / ___| "
      "| | | | |\\/| \\___ \\ "
      "| |_| | |  | |___) |"
      "|____/|_|  |_|____/ "
      "                    "
    )
  fi
}

# sudo 1.9.14+ (Ubuntu 24.04) runs a command that is part of a pipeline, as in `curl ... | sudo bash`, in the BACKGROUND of
# its pseudo-terminal: the screen works, but keys never reach a background process. When this script is not the terminal's
# foreground process group, it makes itself the foreground group (perl, part of every Ubuntu/Debian; SIGTTOU ignored so
# the change is allowed). Nothing else changes; without perl, or when it fails, the menu explains how to start it instead.
tty_take_foreground() {
  local tpgid="" pgid=""
  read -r tpgid pgid < <(ps -o tpgid=,pgid= -p $$ 2>/dev/null || true) || true
  [[ "$tpgid" =~ ^[0-9]+$ && "$pgid" =~ ^[0-9]+$ && "$tpgid" != "$pgid" ]] || return 0
  command -v perl >/dev/null 2>&1 || return 0
  if perl -MPOSIX -e '$SIG{TTOU} = "IGNORE"; open(my $t, "+<", "/dev/tty") or exit 1; tcsetpgrp(fileno($t), getpgrp()) or exit 1' 2>/dev/null; then
    logline "the terminal's foreground group was $tpgid (a pipeline under sudo); the menu took it to receive keys"
    TTY_TOOK=1
  fi
  return 0
}

# In that pipeline case sudo (use_pty, Ubuntu 24.04) gives the command its OWN pseudo-terminal and feeds it from sudo's
# stdin, which is the pipe from curl: keys typed on the user's terminal never reach that pseudo-terminal at all (field
# report: the menu showed and ignored every key, arrows were echoed as ^[[B). Then the menu reads the keys and draws
# directly on the user's own terminal: the first parent process on another terminal is sudo, and when sudo's stdin is
# not that terminal (a pipe), nobody else reads it, so reading it here is safe. Without a pipe (sudo bash -c "$(curl ...)")
# sudo relays the keys itself and nothing changes. The user's terminal is set to pass every key at once, without echo;
# tui_end puts its settings back.
USER_TTY=""
USER_TTY_STTY=""
PROC_ROOT="${DMS_PROC_ROOT:-/proc}"
user_tty_keys() {
  local mine pid tty i in0
  mine="$(ps -o tty= -p $$ 2>/dev/null | tr -d ' ' || true)"
  [[ -n "$mine" && "$mine" != "?" ]] || return 0
  pid="$PPID"
  for i in 1 2 3 4 5 6 7 8; do
    [[ "$pid" =~ ^[0-9]+$ ]] && ((pid > 1)) || return 0
    tty="$(ps -o tty= -p "$pid" 2>/dev/null | tr -d ' ' || true)"
    if [[ -n "$tty" && "$tty" != "?" && "$tty" != "$mine" ]]; then
      [[ -c "/dev/$tty" ]] || return 0
      # Only when that process (sudo) does not read the terminal itself: its stdin is a pipe or a file, not a terminal.
      in0="$(readlink "$PROC_ROOT/$pid/fd/0" 2>/dev/null || true)"
      if [[ -z "$in0" || "$in0" == /dev/pts/* || "$in0" == /dev/tty* || "$in0" == /dev/console ]]; then
        logline "a parent on /dev/$tty reads the terminal itself (stdin ${in0:-unknown}): keys come through it"
        return 0
      fi
      USER_TTY_STTY="$(stty -g <"/dev/$tty" 2>/dev/null || true)"
      [[ -n "$USER_TTY_STTY" ]] || return 0
      { exec 3<"/dev/$tty"; } 2>/dev/null || return 0
      { exec 4>"/dev/$tty"; } 2>/dev/null || { exec 3</dev/tty; return 0; }
      USER_TTY="/dev/$tty"
      stty -icanon -echo min 1 time 0 <"$USER_TTY" 2>/dev/null || true
      logline "piped into sudo (its stdin: $in0): the menu reads keys and draws directly on $USER_TTY"
      return 0
    fi
    pid="$(ps -o ppid= -p "$pid" 2>/dev/null | tr -d ' ' || true)"
  done
  return 0
}

# Opens the terminal for drawing (fd 4) and keys (fd 3). Returns 1 when there is no usable terminal.
tui_init() {
  [[ "${TERM:-dumb}" != "dumb" ]] || return 1
  { exec 3</dev/tty; } 2>/dev/null || return 1
  { exec 4>/dev/tty; } 2>/dev/null || return 1
  tty_take_foreground
  user_tty_keys
  if locale -a 2>/dev/null | grep -qiE '^c\.utf-?8$'; then export LC_ALL=C.UTF-8; fi
  tui_size
  ((TUI_COLS >= 70 && TUI_ROWS >= 22)) || return 1
  if [[ -z "${NO_COLOR:-}" ]]; then
    B=$'\e[1m' DIM=$'\e[2m' GRN=$'\e[32m' YEL=$'\e[33m' RED=$'\e[31m' CYN=$'\e[36m' REV=$'\e[7m' OFF=$'\e[0m'
  fi
  FR="$CYN"
  tui_glyphs
  TUI_STTY="$(stty -g <&3 2>/dev/null || true)"
  stty -echo <&3 2>/dev/null || true
  printf '\e[?1049h\e[?25l' >&4
  TUI=1
  TTY_OK=1
  trap tui_end EXIT
  trap 'exit 130' INT TERM
  return 0
}

tui_end() { # EXIT trap: restores the terminal and keeps the script's exit code
  local rc=$?
  if ((TUI)); then
    TUI=0
    printf '\e[?25h\e[?1049l' >&4
    if [[ -n "${TUI_STTY:-}" ]]; then stty "$TUI_STTY" <&3 2>/dev/null || true; fi
  fi
  if [[ -n "${USER_TTY:-}" ]]; then stty "$USER_TTY_STTY" <"$USER_TTY" 2>/dev/null || true; USER_TTY=""; fi
  return "$rc"
}

tui_size() { local s; s="$(stty size <&3 2>/dev/null || echo '24 80')"; TUI_ROWS="${s% *}"; TUI_COLS="${s#* }"; }
rep() { local s="" i; for ((i = 0; i < $2; i++)); do s+="$1"; done; printf '%s' "$s"; }
tui_clear() { printf '\e[H\e[2J' >&4; }
box_top() { printf '%s%s%s%s%s%s\n' "$M" "$FR" "$G_TL" "$(rep "$G_H" "$TUI_W")" "$G_TR" "$OFF" >&4; }
box_sep() { printf '%s%s%s%s%s%s\n' "$M" "$FR" "$G_LT" "$(rep "$G_H" "$TUI_W")" "$G_RT" "$OFF" >&4; }
box_bot() { printf '%s%s%s%s%s%s\n' "$M" "$FR" "$G_BL" "$(rep "$G_H" "$TUI_W")" "$G_BR" "$OFF" >&4; }
# box_row "plain text" ["the same text with colours"]: indented by two spaces, padded to the box width.
box_row() {
  local plain="$1" col="${2:-$1}" pad
  if ((${#plain} > TUI_W - 3)); then plain="${plain:0:TUI_W-4}…"; col="$plain"; fi
  pad=$((TUI_W - 2 - ${#plain}))
  printf '%s%s%s%s  %s%*s%s%s%s\n' "$M" "$FR" "$G_V" "$OFF" "$col" "$pad" '' "$FR" "$G_V" "$OFF" >&4
}
box_center() {
  local plain="$1" col="${2:-$1}" left right
  left=$(((TUI_W - ${#plain}) / 2)); right=$((TUI_W - ${#plain} - left))
  printf '%s%s%s%s%*s%s%*s%s%s%s\n' "$M" "$FR" "$G_V" "$OFF" "$left" '' "$col" "$right" '' "$FR" "$G_V" "$OFF" >&4
}
# Long text in a box, wrapped at the box width.
box_wrap() { local line; while IFS= read -r line; do box_row "$line" "${2:-}$line${2:+$OFF}"; done < <(printf '%s\n' "$1" | fold -s -w $((TUI_W - 4))); }

tui_key() { # -> KEY: UP DOWN LEFT RIGHT PGUP PGDN HOME END ENTER ESC TAB or the character
  local k="" rest="" tilde=""
  # End of input on the terminal (it gives no keys, e.g. with `curl | sudo bash` on some systems): leave every screen.
  if ! IFS= read -rsn1 k <&3; then TUI_NO_INPUT=1; k=q; fi
  if [[ "$k" == $'\e' ]]; then
    IFS= read -rsn2 -t 0.05 rest <&3 || rest=""
    case "$rest" in
      '[A' | 'OA') k=UP ;; '[B' | 'OB') k=DOWN ;; '[C' | 'OC') k=RIGHT ;; '[D' | 'OD') k=LEFT ;; '[H' | 'OH') k=HOME ;; '[F' | 'OF') k=END ;;
      '[1' | '[4' | '[5' | '[6')
        IFS= read -rsn1 -t 0.05 tilde <&3 || tilde=""
        case "$rest$tilde" in '[5~') k=PGUP ;; '[6~') k=PGDN ;; '[1~') k=HOME ;; '[4~') k=END ;; *) k=OTHER ;; esac ;;
      '') k=ESC ;; *) k=OTHER ;;
    esac
  elif [[ -z "$k" ]]; then
    k=ENTER
  elif [[ "$k" == $'\t' ]]; then
    k=TAB
  fi
  KEY="$k"
}

tui_header() { # tui_header "subtitle" "status line"
  box_top
  if ((MENU_LOGO && TUI_ROWS >= 24)); then local l; for l in "${LOGO[@]}"; do box_center "$l" "$CYN$l$OFF"; done; fi
  box_center "DEVICE MANAGEMENT SYSTEM" "${B}DEVICE MANAGEMENT SYSTEM$OFF"
  box_center "$1" "$DIM$1$OFF"
  [[ -n "${2:-}" ]] && box_center "$2" "$GRN$2$OFF"
  return 0
}

# menu_select "subtitle" "status" item...   descriptions in MENU_DESC (same order), unavailable items listed in MENU_OFF
# (" 1 3 "). Sets MENU_CHOICE to the chosen index, or -1 for Esc / q.
MENU_DESC=()
MENU_OFF=""
MENU_LOGO=0
menu_select() {
  local sub="$1" status="$2"; shift 2
  local items=("$@") n=$# sel=0 i plain
  while [[ "$MENU_OFF" == *" $sel "* ]] && ((sel < n - 1)); do sel=$((sel + 1)); done
  while :; do
    tui_size; tui_clear
    tui_header "$sub" "$status"
    box_sep
    for ((i = 0; i < n; i++)); do
      if [[ "$MENU_OFF" == *" $i "* ]]; then
        plain="  ${items[i]}  (needs an installation)"
        box_row "$plain" "$DIM$plain$OFF"
      elif ((i == sel)); then
        box_row "$G_PTR ${items[i]}" "$CYN$G_PTR$OFF $REV$B${items[i]}$OFF"
      else
        box_row "  ${items[i]}"
      fi
    done
    box_sep
    box_row "$G_UPDN Navigate    ENTER Select    ESC Back    Q Quit" "$DIM$G_UPDN Navigate    ENTER Select    ESC Back    Q Quit$OFF"
    box_bot
    printf '%s %s%s%s' "$M" "$DIM" "${MENU_DESC[sel]:-}" "$OFF" >&4
    tui_key
    case "$KEY" in
      UP | k) for ((i = 0; i < n; i++)); do sel=$(((sel - 1 + n) % n)); [[ "$MENU_OFF" == *" $sel "* ]] || break; done ;;
      DOWN | j | TAB) for ((i = 0; i < n; i++)); do sel=$(((sel + 1) % n)); [[ "$MENU_OFF" == *" $sel "* ]] || break; done ;;
      ENTER) MENU_CHOICE=$sel; return 0 ;;
      ESC | q | Q) MENU_CHOICE=-1; return 0 ;;
      [1-9]) if ((KEY <= n)) && [[ "$MENU_OFF" != *" $((KEY - 1)) "* ]]; then MENU_CHOICE=$((KEY - 1)); return 0; fi ;;
    esac
  done
}

tui_dialog() { # tui_dialog "title" "message" [tone: info|warn|error]
  local tone="${3:-info}" c="$CYN"
  [[ "$tone" == warn ]] && c="$YEL"
  [[ "$tone" == error ]] && c="$RED"
  tui_clear
  printf '\n' >&4
  local FR="$c"
  box_top
  box_center "$1" "$B$c$1$OFF"
  box_sep
  box_row ""
  box_wrap "$2"
  box_row ""
}

tui_message() { # tui_message "title" "message" [tone]  -> waits for Enter or Esc
  tui_dialog "$1" "$2" "${3:-info}"
  local FR="$CYN"; [[ "${3:-}" == warn ]] && FR="$YEL"; [[ "${3:-}" == error ]] && FR="$RED"
  box_sep; box_center "ENTER Continue" "${DIM}ENTER Continue$OFF"; box_bot
  while :; do tui_key; [[ "$KEY" == ENTER || "$KEY" == ESC || "$KEY" == q ]] && return 0; done
}

tui_confirm() { # tui_confirm "title" "question" [default: yes|no] -> 0 yes, 1 no
  local sel=0 yes no
  [[ "${3:-yes}" == no ]] && sel=1
  while :; do
    tui_dialog "$1" "$2" "${4:-info}"
    if ((sel == 0)); then yes="$REV$B  Yes  $OFF"; no="  No  "; else yes="  Yes  "; no="$REV$B  No  $OFF"; fi
    local FR="$CYN"; [[ "${4:-}" == warn ]] && FR="$YEL"
    box_center "[  Yes  ]     [  No  ]" "[$yes]     [$no]"
    box_row ""
    box_sep; box_center "LEFT/RIGHT Choose    ENTER Confirm    ESC No" "${DIM}LEFT/RIGHT Choose    ENTER Confirm    ESC No$OFF"; box_bot
    tui_key
    [[ "${TUI_NO_INPUT:-0}" == 1 ]] && return 1 # no keyboard input: answer No, never Yes
    case "$KEY" in
      LEFT | RIGHT | TAB | h | l) sel=$((1 - sel)) ;;
      y | Y) return 0 ;;
      n | N | ESC) return 1 ;;
      ENTER) return "$sel" ;;
    esac
  done
}

tui_input() { # tui_input "title" "prompt" "default" -> TUI_VALUE; returns 1 on Esc
  local v="$3" k rest row width=$((TUI_W - 6)) shown
  tui_dialog "$1" "$2"
  box_row "" ; box_row ""
  box_sep; box_center "Type, BACKSPACE to correct, ENTER Accept, ESC Cancel" "${DIM}Type, BACKSPACE to correct, ENTER Accept, ESC Cancel$OFF"; box_bot
  # The input field sits on the second empty row above the separator.
  row=$(($(printf '%s\n' "$2" | fold -s -w $((TUI_W - 4)) | wc -l) + 7))
  printf '\e[?25h' >&4
  while :; do
    shown="$v"; ((${#shown} > width)) && shown="…${shown: -$((width - 1))}"
    printf '\e[%d;%dH%s%-*s%s' "$row" $((${#M} + 4)) "$REV" "$width" "$shown" "$OFF" >&4
    printf '\e[%d;%dH' "$row" $((${#M} + 4 + ${#shown})) >&4
    # No input at all must never accept the value: cancel.
    if ! IFS= read -rsn1 k <&3; then TUI_NO_INPUT=1; printf '\e[?25l' >&4; return 1; fi
    case "$k" in
      '') break ;;
      $'\x7f' | $'\b') v="${v%?}" ;;
      $'\e') IFS= read -rsn2 -t 0.05 rest <&3 || rest=""; if [[ -z "$rest" ]]; then printf '\e[?25l' >&4; return 1; fi ;;
      *) [[ "$k" == [[:print:]] ]] && v+="$k" ;;
    esac
  done
  printf '\e[?25l' >&4
  TUI_VALUE="$v"
  return 0
}

tui_error() { # the step that failed, the message and the end of the log
  local tail_txt=""
  [[ -s "$LOG_FILE" ]] && tail_txt="$(tail -n 8 "$LOG_FILE" 2>/dev/null | sed 's/\x1b\[[0-9;]*m//g' | cut -c1-$((TUI_W - 6)))"
  tui_dialog "Something went wrong" "$1" error
  local FR="$RED" l
  if [[ -n "$tail_txt" ]]; then
    box_row "Last lines of $LOG_FILE:" "${DIM}Last lines of $LOG_FILE:$OFF"
    while IFS= read -r l; do box_row "  $l" "$DIM  $l$OFF"; done <<<"$tail_txt"
    box_row ""
  fi
  box_wrap "Fix the cause and choose the same action again: it is safe to repeat." "$DIM"
  box_sep; box_center "ENTER Back" "${DIM}ENTER Back$OFF"; box_bot
  while :; do tui_key; [[ "$KEY" == ENTER || "$KEY" == ESC || "$KEY" == q ]] && return 0; done
}

# --- progress screen ---

prog_start() { # prog_start "TITLE"; FLOW_STEPS and FLOW_W must be set
  PROG_TITLE="$1"; STEP=0; STEP_STATE=(); WARNINGS=(); PROG_PART=0; PROG_START=$SECONDS; TUI_ACTIVITY=""
  ((TUI)) && PROG_ACTIVE=1 && prog_draw
  return 0
}
prog_end() { flow_done; prog_draw; PROG_ACTIVE=0; }

prog_percent() {
  local i total=0 done_w=0 w
  for i in "${!FLOW_STEPS[@]}"; do
    w="${FLOW_W[i]:-1}"; total=$((total + w))
    case "${STEP_STATE[i]:-}" in done) done_w=$((done_w + w)) ;; esac
  done
  local cur=$((STEP - 1)) part_w=0
  ((cur >= 0)) && [[ "${STEP_STATE[cur]:-}" == run ]] && part_w="$(awk -v w="${FLOW_W[cur]:-1}" -v p="$PROG_PART" 'BEGIN { printf "%d", w * p }')"
  ((total > 0)) || total=1
  echo $(((done_w + part_w) * 100 / total))
}

prog_draw() {
  ((TUI && PROG_ACTIVE)) || return 0
  tui_size
  local i st t mark col tag plain colored name_w=$((TUI_W - 16)) pct bar_w=$((TUI_W - 10)) filled spin
  TUI_SPIN=$(((TUI_SPIN + 1) % ${#G_SPIN[@]})); spin="${G_SPIN[TUI_SPIN]}"
  tui_clear
  printf '\n' >&4
  box_top
  box_center "$PROG_TITLE" "$B$PROG_TITLE$OFF"
  box_sep
  box_row ""
  for i in "${!FLOW_STEPS[@]}"; do
    st="${STEP_STATE[i]:-todo}"; t="${FLOW_STEPS[i]}"; ((${#t} > name_w)) && t="${t:0:name_w-2}.."
    case "$st" in
      done) mark="$G_OK" col="$GRN" tag="[DONE]" ;;
      run) mark="$spin" col="$CYN" tag="[RUNNING]" ;;
      fail) mark="$G_FAIL" col="$RED" tag="[FAILED]" ;;
      *) mark="$G_TODO" col="$DIM" tag="[PENDING]" ;;
    esac
    plain="$(printf '%s %-*s %10s' "$mark" "$name_w" "$t" "$tag")"
    colored="$(printf '%s%s%s %-*s %s%10s%s' "$col" "$mark" "$OFF" "$name_w" "$t" "$col" "$tag" "$OFF")"
    box_row "$plain" "$colored"
  done
  box_row ""
  pct="$(prog_percent)"; filled=$((pct * bar_w / 100))
  plain="$(rep "$G_FULL" "$filled")$(rep "$G_EMPTY" $((bar_w - filled)))  $(printf '%3d%%' "$pct")"
  box_row "$plain" "$GRN$(rep "$G_FULL" "$filled")$DIM$(rep "$G_EMPTY" $((bar_w - filled)))$OFF  $(printf '%3d%%' "$pct")"
  box_row ""
  local act="$TUI_ACTIVITY"
  [[ -n "$TUI_ELAPSED" ]] && act="$act ($((TUI_ELAPSED / 60))m$(printf '%02d' $((TUI_ELAPSED % 60)))s)"
  box_row "$act" "$CYN$act$OFF"
  local foot
  foot="Elapsed $(((SECONDS - PROG_START) / 60))m$(printf '%02d' $(((SECONDS - PROG_START) % 60)))s"
  ((${#WARNINGS[@]})) && foot="$foot  ·  ${#WARNINGS[@]} warning(s)"
  foot="$foot  ·  log: $LOG_FILE"
  box_row "$foot" "$DIM$foot$OFF"
  box_bot
}

# Runs a command with a spinner, then shows what it printed in a pager (q to go back).
tui_output() { # tui_output "title" cmd...
  local title="$1"; shift
  local tmp rc=0 start=$SECONDS
  tmp="$(mktemp)"
  "$@" >"$tmp" 2>&1 &
  local pid=$!
  while kill -0 "$pid" 2>/dev/null; do
    TUI_SPIN=$(((TUI_SPIN + 1) % ${#G_SPIN[@]}))
    tui_dialog "$title" "${G_SPIN[TUI_SPIN]} Working... $((SECONDS - start))s"
    box_bot
    sleep 0.5
  done
  wait "$pid" || rc=$?
  {
    printf '%s\n\n' "$title"
    sed 's/\x1b\[[0-9;]*m//g' "$tmp"
    if ((rc == 0)); then printf '\n[Finished]  Press q to go back.\n'; else printf '\n[Failed with exit code %s]  Press q to go back. Details: %s\n' "$rc" "$LOG_FILE"; fi
  } >"$tmp.view"
  cat "$tmp" >>"$LOG_FILE" 2>/dev/null || true
  # less reads its keys from /dev/tty, not from fd 3. When the menu reads the user's terminal directly (piped into sudo,
  # see user_tty_keys) /dev/tty is sudo's own pseudo-terminal, which gets no keys: q did nothing (field report, 0.10.2).
  # There the built-in pager is used, which reads fd 3 like every other screen. DMS_PAGER=less|builtin forces one (tests).
  local pager="${DMS_PAGER:-auto}"
  if [[ "$pager" == auto ]]; then
    if [[ -z "$USER_TTY" ]] && command -v less >/dev/null 2>&1; then pager=less; else pager=builtin; fi
  fi
  if [[ "$pager" == less ]] && command -v less >/dev/null 2>&1; then
    printf '\e[?25h' >&4
    LESSSECURE=1 less -R -S -P "$title  (arrows to scroll, q to go back)" "$tmp.view" <&3 >&4 2>/dev/null || true
    printf '\e[?25l' >&4
  else
    tui_pager "$tmp.view" "$title"
  fi
  rm -f "$tmp" "$tmp.view"
  return "$rc"
}

# A small pager that reads keys like every other screen (fd 3): arrows/j/k one line, PgUp/PgDn/b/space one page, Home/End
# or g/G to the top/bottom; q, Esc or Enter go back.
tui_pager() { # tui_pager FILE "title"
  local file="$1" title="$2" top=0 n h i last line
  local -a lines=()
  mapfile -t lines < <(expand -t 8 "$file" 2>/dev/null | tr -d '\r' || cat "$file")
  n=${#lines[@]}
  while :; do
    tui_size
    h=$((TUI_ROWS - 1)); ((h < 3)) && h=3
    ((top > n - h)) && top=$((n - h))
    ((top < 0)) && top=0
    printf '\e[H' >&4
    for ((i = 0; i < h; i++)); do
      if ((top + i < n)); then line="${lines[top + i]}"; printf '%s\e[K\n' "${line:0:TUI_COLS-1}" >&4; else printf '%s~%s\e[K\n' "$DIM" "$OFF" >&4; fi
    done
    last=$((top + h)); ((last > n)) && last=$n
    line="$title  ($((n == 0 ? 0 : top + 1))-$last of $n)  arrows/PgUp/PgDn to scroll, q to go back"
    printf '%s%s%s\e[K' "$REV" "${line:0:TUI_COLS-1}" "$OFF" >&4
    tui_key
    case "$KEY" in
      UP | k) top=$((top - 1)) ;;
      DOWN | j) top=$((top + 1)) ;;
      PGUP | b) top=$((top - h)) ;;
      PGDN | ' ' | f) top=$((top + h)) ;;
      HOME | g) top=0 ;;
      END | G) top=$n ;;
      q | Q | ESC | ENTER) return 0 ;;
    esac
  done
}

# ------------------------------------------------------------------------------------------------------------- 1. checks

check_system() {
  step
  [[ "$(uname -s)" == "Linux" ]] || fail "This installer supports Linux servers only. For Windows Server see deploy/windows/README.md."
  require_root
  command -v apt-get >/dev/null 2>&1 || fail "apt-get not found. Supported: Ubuntu 22.04/24.04 and Debian 12."
  [[ -r /etc/os-release ]] || fail "/etc/os-release not found."
  ensure_log
  logline "DMS installer started"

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

  installed && EXISTING=1
  if [[ "$EXISTING" -eq 0 ]]; then
    local p who
    for p in "${PORT:-80}" 443; do
      if command -v ss >/dev/null 2>&1 && ss -ltnH "sport = :$p" 2>/dev/null | grep -q .; then
        who="$(ss -ltnpH "sport = :$p" 2>/dev/null | grep -o 'users:(("[^"]*' | head -n1 | cut -d'"' -f2)"
        if [[ "$p" == "${PORT:-80}" ]]; then
          fail "Port $p is already used by ${who:-another program}. Stop it, or choose another port with --port 8080."
        fi
        warn "Port $p is already used by ${who:-another program}; production mode (HTTPS) will need it later."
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
  step
  if ((TUI == 0)) && [[ "$ASSUME_YES" != "1" ]] && { exec 3</dev/tty; } 2>/dev/null; then TTY_OK=1; fi

  if [[ "$EXISTING" -eq 1 ]]; then
    ok "Keeping the address and secrets of the existing installation"
  elif [[ -z "$URL" ]]; then
    [[ "$TTY_OK" -eq 1 ]] || fail "--url is required without a terminal, e.g. --url https://dms.example.org"
    info "The address people and PCs will use. Use the DNS name if you have one: it goes into the server certificate."
    while :; do
      ask "Server address people and PCs will use (http(s)://name-or-ip). Use the DNS name if you have one: it goes into the server certificate." "http://$(host_address)"
      URL="$ANSWER"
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
    if ((TUI)); then
      tui_confirm "Windows sign-in" "Also start the Windows sign-in service now? PCs reach it on TCP ${AUTH_PORT:-9443}. You can add it later." no && WITH_IDENTITY=1
      prog_draw
    else
      ask "Also start the Windows sign-in service now? (y/N)" "N"
      [[ "$ANSWER" =~ ^[Yy] ]] && WITH_IDENTITY=1
    fi
  fi

  local version_txt summary w
  version_txt="$([[ "$REF" == latest ]] && echo 'newest stable release' || echo "$REF")"
  [[ "$REF" == latest || "$REF" =~ $STABLE_TAG_RE ]] || warn "'$REF' is not a stable release. Use branches and pre-releases on test servers only."
  if ((TUI)); then
    if [[ "$EXISTING" -eq 1 ]]; then summary="Update the existing installation in $DIR to DMS ($version_txt). A database dump is made first; the address and secrets stay."; else summary="Install DMS ($version_txt) into $DIR"; fi
    [[ -n "$URL" ]] && summary+=" for $URL"
    summary+=". Docker and the other packages are installed if missing."
    ((WITH_IDENTITY)) && summary+=" The Windows sign-in service is started too."
    for w in "${WARNINGS[@]}"; do summary+=$'\n'"! $w"; done
    tui_confirm "Ready to install" "$summary"$'\n\n'"Continue?" || fail "Stopped. Nothing was changed."
    prog_draw
  else
    info "Install folder: $DIR    Version: $version_txt    Source: $REPO"
    confirm "Continue?" || fail "Stopped. Nothing was changed."
  fi
}

# ------------------------------------------------------------------------------------------------------------- 3-4. packages

apt_install() { DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "$@"; }

install_prerequisites() {
  step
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
  step
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    ok "Docker is already installed ($(docker --version | sed 's/,.*//'))"
  elif command -v docker >/dev/null 2>&1; then
    run "Adding Docker's official repository" add_docker_repo
    apt_install docker-compose-plugin >>"$LOG_FILE" 2>&1 \
      || fail "Could not install docker-compose-plugin next to the existing Docker (a distribution docker.io package?). Remove it (apt-get remove docker.io) and run this installer again."
    ok "Installed the compose plugin"
  else
    run "Adding Docker's official repository" add_docker_repo
    RUN_EXPECT=90 run_long "Installing Docker Engine and the compose plugin" apt_install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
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
    RESOLVED_REF="$(latest_release)"
    [[ -n "$RESOLVED_REF" ]] || fail "No stable release (tag vX.Y.Z) found in $REPO. For a test server choose a branch: --ref main"
  else
    RESOLVED_REF="$REF"
  fi
}

fetch_repo() {
  step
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
      local current; current="$(installed_version)"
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
  ok "DMS $(installed_version) in $repo_dir"
}

# ------------------------------------------------------------------------------------------------------------- 6-8. start

existing_install_running() {
  local env_file="$DIR/shared/docker.env" project
  [[ -f "$env_file" && -f "$DIR/shared/.env" ]] || return 1
  project="$(grep -E '^COMPOSE_PROJECT_NAME=' "$env_file" | head -n1 | cut -d= -f2- | tr -d '"' || true)"
  project="${project:-dms}"
  [[ -n "$(docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=postgres" 2>/dev/null)" ]]
}

start_dms() {
  step
  DMSCTL="$DIR/repo/deploy/scripts/dmsctl"
  [[ -f "$DMSCTL" ]] || fail "$DMSCTL not found: this version ('$RESOLVED_REF') has no dmsctl. Choose a newer release."
  chmod +x "$DMSCTL"
  export APP_BASE="$DIR"
  if existing_install_running; then
    RUN_EXPECT=300 run_long "Upgrading (database dump, build, migrate)" "$DMSCTL" upgrade --no-pull
  else
    local args=(install --dir "$DIR")
    [[ -z "$URL" ]] || args+=(--url "$URL")
    [[ -z "$PORT" ]] || args+=(--port "$PORT")
    ((TUI)) || info "The first build takes 5 to 15 minutes."
    RUN_EXPECT=600 run_long "Building the containers and starting them (5 to 15 minutes the first time)" "$DMSCTL" "${args[@]}"
  fi
}

health_check() {
  step
  local port url i
  port="$(grep -E '^APP_PORT=' "$DIR/shared/docker.env" 2>/dev/null | head -n1 | cut -d= -f2- | tr -d '"' || true)"
  if https_served; then url="https://127.0.0.1:$(tls_port_value)/up"; else url="http://127.0.0.1:${port:-80}/up"; fi
  for i in $(seq 1 30); do
    if curl -fsSk --max-time 5 -o /dev/null "$url" 2>>"$LOG_FILE"; then ok "The dashboard answers ($url)"; return 0; fi
    PROG_PART="$(printf '0.%02d' $((i * 3)))"; ((TUI)) && TUI_ACTIVITY="Waiting for the dashboard to answer ($i/30)" && prog_draw
    sleep 2
  done
  fail "The dashboard does not answer at $url. See: sudo dmsctl logs app"
}

# run_long hides the output of dmsctl unless it fails, and a missing agent trust root is only a warning there. Ask again
# (dmsctl trust-check: ensure --require, which only fails when PCs are enrolled and there is still no root) and say it on the console, because every job fails until fixed.
trust_root_notice() {
  [[ -n "$DMSCTL" ]] || return 0
  if "$DMSCTL" trust-check >>"$LOG_FILE" 2>&1 </dev/null; then
    ok "The agent trust root is in place"
  else
    warn "There is no agent trust root, so PCs cannot run any job (E_SIG_UNKNOWN_KID). Fix: Settings > Certificates and trust in the dashboard (offer days 0), or: sudo dmsctl exec php artisan dms:trust-root init --offer-days=0. Then reinstall the agents with a new installer."
  fi
}

finish() {
  step
  if [[ "$WITH_IDENTITY" == "1" ]]; then
    local iargs=(enable-identity)
    [[ -z "$AUTH_PORT" ]] || iargs+=(--port "$AUTH_PORT")
    RUN_EXPECT=180 run_long "Starting the Windows sign-in service" "$DMSCTL" "${iargs[@]}"
  fi

  ln -sf "$DMSCTL" /usr/local/bin/dmsctl && ln -sf "$DIR/repo/deploy/scripts/install.sh" /usr/local/bin/dms-setup \
    && ok "Commands installed: sudo dmsctl (operations), sudo dms-setup (this menu)"

  local http_port="${PORT:-80}" auth="${AUTH_PORT:-9443}" ports
  ports="$http_port/tcp 443/tcp"; [[ "$WITH_IDENTITY" == "1" ]] && ports+=" $auth/tcp"
  open_firewall "$ports"

  # A fresh token for the summary (it replaces the one in the log). Empty once setup is finished.
  TOKEN="$("$DMSCTL" setup-token 2>>"$LOG_FILE" | grep -Eo 'dms-[a-z0-9]{6}(-[a-z0-9]{6}){3}' | tail -n 1 || true)"
}

open_firewall() { # open_firewall "80/tcp 443/tcp ..."
  if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
    if [[ "$TTY_OK" -eq 1 ]] && confirm "The ufw firewall is on. Open $1 for DMS?"; then
      local p; for p in $1; do ufw allow "$p" >>"$LOG_FILE" 2>&1; done
      ok "Firewall: opened $1"
    else
      warn "Firewall: open $1 yourself (sudo ufw allow <port>)."
    fi
  else
    info "Open $1 in any firewall between the PCs and this server."
  fi
}

summary() {
  local shown="${URL:-http://$(host_address)}" version setup_url
  version="$(installed_version)"; version="${version:-$RESOLVED_REF}"
  setup_url="http://$(host_address):${PORT:-80}/setup"
  if ((TUI)); then
    local msg="DMS $version is $([[ "$EXISTING" -eq 1 ]] && echo upgraded || echo installed)."
    if [[ -n "$TOKEN" ]]; then
      msg+=$'\n\n'"Next: open $setup_url in a browser and enter the setup token:"$'\n\n'"    $TOKEN"$'\n\n'"It is valid for 2 hours (new one: Configure Integrations > Show a new setup token). The wizard creates the administrator with MFA, sets the address $shown and the certificates."$'\n\n'"The server starts in testing mode (plain HTTP only). Before real use, switch to production mode (HTTPS only): Configure Integrations > Server mode."
    else
      msg+=$'\n\n'"Open $shown and sign in."
    fi
    for w in "${WARNINGS[@]}"; do msg+=$'\n'"! $w"; done
    msg+=$'\n\n'"Guide: $DIR/repo/deploy/UBUNTU_GO_LIVE.md"
    tui_message "Done" "$msg"
    return 0
  fi
  printf '\n%s%s DMS %s is %s.%s\n\n' "$GRN" "$B" "$version" "$([[ "$EXISTING" -eq 1 ]] && echo upgraded || echo installed)" "$OFF"
  if [[ -n "$TOKEN" ]]; then
    printf '  %sNext:%s open %s%s%s in a browser and enter the setup token\n' "$B" "$OFF" "$CYN" "$setup_url" "$OFF"
    printf '        %s%s%s   (valid 2 hours; new one: sudo dmsctl setup-token)\n' "$B" "$TOKEN" "$OFF"
    printf '        The wizard creates the administrator (with MFA), sets the address %s and the certificates.\n' "$shown"
    printf '  %sThen:%s sudo dmsctl mode production   the server starts in testing mode (plain HTTP only);\n' "$B" "$OFF"
    printf '        production mode serves HTTPS only, with the certificate from the wizard (or: sudo dms-setup > Configure Integrations > Server mode)\n'
  else
    printf '  Open %s and sign in.\n' "$shown"
  fi
  printf '\n  %sEveryday commands%s\n' "$B" "$OFF"
  printf '    sudo dms-setup            this installer as a full-screen menu\n'
  printf '    sudo dmsctl status        health, certificates, latest backup\n'
  printf '    sudo dmsctl version       installed version and the newest release\n'
  printf '    sudo dmsctl upgrade       install the newest stable release (database dump first, rollback on failure)\n'
  printf '    sudo dmsctl backup        encrypted backup (set DMS_BACKUP_AGE_RECIPIENT first)\n'
  printf '\n  Guide: %s/repo/deploy/UBUNTU_GO_LIVE.md    Log: %s\n\n' "$DIR" "$LOG_FILE"
}

# ------------------------------------------------------------------------------------------------------------- flows

INSTALL_STEPS=("Checking system requirements" "Choosing settings" "Installing dependencies" "Installing Docker"
  "Downloading DMS" "Building and starting DMS services" "Performing health checks" "Finishing")
INSTALL_WEIGHTS=(5 2 10 13 8 52 5 5)

flow_install() {
  FLOW_STEPS=("${INSTALL_STEPS[@]}"); FLOW_W=("${INSTALL_WEIGHTS[@]}")
  prog_start "DMS INSTALLATION"
  check_system
  choose_settings
  install_prerequisites
  install_docker
  fetch_repo
  start_dms
  health_check; trust_root_notice
  finish
  prog_end
  summary
}

# Moves the code to a release and lets THAT release's dmsctl do the upgrade (dump, build, migrate, health check, image
# rollback). An older dmsctl is never trusted with the result: 0.9.0's ended every command with exit code 1. On failure the
# code goes back to the previous version, matching the images dmsctl restored.
upgrade_to() { # upgrade_to vX.Y.Z
  local tag="$1" repo="$DIR/repo" before
  before="$(git -C "$repo" rev-parse HEAD)"
  [[ -z "$(git -C "$repo" status --porcelain --untracked-files=no)" ]] || { echo "$repo has local changes (git -C $repo status)."; return 1; }
  git -C "$repo" fetch --quiet --depth 1 origin "+refs/tags/$tag:refs/tags/$tag" || return 1
  git -C "$repo" checkout --quiet --detach "refs/tags/$tag" || return 1
  chmod +x "$repo/deploy/scripts/dmsctl"
  if APP_BASE="$DIR" "$repo/deploy/scripts/dmsctl" upgrade --no-pull; then
    return 0
  fi
  echo "The upgrade to $tag failed; the code goes back to ${before:0:8} (dmsctl restarted the previous images)."
  git -C "$repo" checkout --quiet --detach "$before" || true
  return 1
}

flow_upgrade() {  FLOW_STEPS=("Checking for a new release" "Upgrading DMS (database dump, build, migrate)" "Performing health checks")
  FLOW_W=(5 85 10)
  prog_start "DMS UPGRADE"
  step
  DMSCTL="$DIR/repo/deploy/scripts/dmsctl"
  REPO="$(git -C "$DIR/repo" remote get-url origin 2>/dev/null || echo "$REPO")"
  local current latest
  current="v$(installed_version)"
  info "Asking $REPO for the newest release (up to 30 seconds)"
  latest="$(latest_release)"
  [[ -n "$latest" ]] || fail "No stable release found in $REPO within 30 seconds: GitHub not reachable from this server (check: curl -I https://github.com), a private repository, or no release yet."
  if [[ "$latest" == "$current" ]] || [[ "$(printf '%s\n%s\n' "$latest" "$current" | sort -V | tail -n 1)" == "$current" ]]; then
    prog_end; tui_message "Up to date" "DMS $current is installed. It is the newest stable release."; return 0
  fi
  ok "Installed $current, newest stable release $latest"
  tui_confirm "Upgrade DMS" "Upgrade from $current to $latest?"$'\n\n'"A database dump is made first, and the previous version comes back automatically if something fails. Read the changelog of $latest first, and try it on a test server." \
    || { prog_end; return 0; }
  step
  RUN_EXPECT=420 run_long "Upgrading to $latest" upgrade_to "$latest"
  health_check; trust_root_notice
  prog_end
  tui_message "Upgraded" "DMS $(installed_version) is running."
}

flow_repair() {
  tui_confirm "Repair installation" "Rebuild and restart DMS $(installed_version), fix file permissions and apply database migrations? A database dump is made first; nothing is downloaded." \
    || return 0
  FLOW_STEPS=("Checking the installation" "Rebuilding and restarting DMS" "Performing health checks")
  FLOW_W=(5 85 10)
  prog_start "DMS REPAIR"
  step
  DMSCTL="$DIR/repo/deploy/scripts/dmsctl"
  docker info >/dev/null 2>&1 || run "Starting the Docker service" systemctl start docker
  ok "Docker is running"
  step
  RUN_EXPECT=300 run_long "Rebuilding and restarting" "$DMSCTL" upgrade --no-pull
  health_check; trust_root_notice
  prog_end
  tui_message "Repaired" "DMS $(installed_version) is running again."
}

diagnostics() { # plain text report for the pager
  local mem_mb disk_gb
  mem_mb="$(awk '/^MemTotal:/ {print int($2 / 1024)}' /proc/meminfo 2>/dev/null || echo 0)"
  disk_gb="$(df -Pk "$DIR" 2>/dev/null | awk 'NR == 2 {print int($4 / 1048576)}' || df -Pk / | awk 'NR == 2 {print int($4 / 1048576)}')"
  echo "Server"
  echo "  $(. /etc/os-release 2>/dev/null; echo "${PRETTY_NAME:-unknown OS}"), $(uname -r), $(dpkg --print-architecture 2>/dev/null)"
  echo "  $(nproc) CPU, ${mem_mb} MB memory, ${disk_gb:-?} GB free disk"
  echo "  Clock synchronised: $(timedatectl show -p NTPSynchronized --value 2>/dev/null || echo unknown)"
  echo "  Addresses: $(hostname -I 2>/dev/null)"
  echo "  Docker: $(docker --version 2>/dev/null || echo 'not installed')"
  echo "  Firewall (ufw): $(ufw status 2>/dev/null | head -n1 || echo 'not installed')"
  echo
  echo "Internet"
  for u in https://github.com https://download.docker.com; do
    if curl -fsS --max-time 10 -o /dev/null "$u" 2>/dev/null; then echo "  ok      $u"; else echo "  FAILED  $u"; fi
  done
  echo
  if installed; then
    echo "DMS"
    APP_BASE="$DIR" "$DIR/repo/deploy/scripts/dmsctl" doctor || true
    echo
    APP_BASE="$DIR" "$DIR/repo/deploy/scripts/dmsctl" version || true
  else
    echo "DMS is not installed in $DIR."
  fi
}

backup_files() { ls -1t "$DIR/shared/backups"/dms-backup-* 2>/dev/null | grep -v '\.sha256$' | head -n 15 || true; }

choose_backup() { # -> CHOSEN (empty when cancelled)
  CHOSEN=""
  local files=() f
  while IFS= read -r f; do [[ -n "$f" ]] && files+=("$f"); done < <(backup_files)
  if ((${#files[@]} == 0)); then tui_message "No backups" "There is no backup in $DIR/shared/backups yet." warn; return 0; fi
  MENU_DESC=(); MENU_OFF=""
  for f in "${files[@]}"; do MENU_DESC+=("$f"); done
  local names=(); for f in "${files[@]}"; do names+=("$(basename "$f")  $(du -h "$f" | cut -f1)"); done
  menu_select "Choose a backup (newest first)" "" "${names[@]}"
  ((MENU_CHOICE >= 0)) && CHOSEN="${files[MENU_CHOICE]}"
  return 0
}

backup_key_env() { # asks for the key file that opens the chosen backup -> KEY_ENV (array of VAR=value), 1 on cancel
  KEY_ENV=()
  if [[ "$1" == *.dmsb ]]; then
    tui_input "Backup key" "Path of the dmsk1 key or passphrase file that opens in-app backups (copy it to this server only for the restore, then delete it)." "/root/dms-backup.key" || return 1
    KEY_ENV=("DMS_BACKUP_KEY_FILE=$TUI_VALUE")
  elif [[ "$1" == *.age ]]; then
    tui_input "Backup key" "Path of the age identity (private key) that opens this backup. Copy it to this server only for the check or restore, then delete it." "/root/dms-backup.key" || return 1
    KEY_ENV=("DMS_BACKUP_AGE_IDENTITY_FILE=$TUI_VALUE")
  else
    tui_input "Backup passphrase" "Path of the passphrase file of this backup." "/root/dms-backup.pass" || return 1
    KEY_ENV=("DMS_BACKUP_PASSPHRASE_FILE=$TUI_VALUE")
  fi
  [[ -r "${TUI_VALUE}" ]] || { tui_message "File not found" "Cannot read $TUI_VALUE." error; return 1; }
}

menu_backup() {
  local recipient_file="$DIR/shared/backup-recipient" recipient
  while :; do
    MENU_DESC=("Encrypted archive of the database, keys, certificates and settings." "Decrypt and check a backup without changing anything." "Replace this installation's database and keys with a backup." "Back to the main menu.")
    MENU_OFF=""
    menu_select "Backup & Restore" "Backups in $DIR/shared/backups" "Back up now" "Check a backup" "Restore a backup" "Back"
    case "$MENU_CHOICE" in
      0)
        recipient="$(cat "$recipient_file" 2>/dev/null || true)"
        if [[ -z "$recipient" ]]; then
          tui_input "Backup encryption key" "Backups are always encrypted. Paste the age PUBLIC key (age1...) made with age-keygen on your own PC. Keep the private key off this server: without it no backup can be opened." "" || continue
          recipient="$TUI_VALUE"
          [[ "$recipient" =~ ^age1[0-9a-z]{20,}$ ]] || { tui_message "Not an age public key" "An age public key starts with age1." error; continue; }
          printf '%s\n' "$recipient" >"$recipient_file"; chmod 644 "$recipient_file"
        fi
        tui_output "Backup" env "DMS_BACKUP_AGE_RECIPIENT=$recipient" APP_BASE="$DIR" "$DMSCTL" backup || true
        ;;
      1)
        choose_backup; [[ -n "$CHOSEN" ]] || continue
        backup_key_env "$CHOSEN" || continue
        tui_output "Check backup" env "${KEY_ENV[@]}" APP_BASE="$DIR" "$DMSCTL" restore "$CHOSEN" --verify || true
        ;;
      2)
        choose_backup; [[ -n "$CHOSEN" ]] || continue
        backup_key_env "$CHOSEN" || continue
        tui_input "Restore $(basename "$CHOSEN")" "This stops DMS and replaces its database, keys and settings with the backup. Changes made after the backup are lost. Type RESTORE to continue." "" || continue
        [[ "$TUI_VALUE" == "RESTORE" ]] || { tui_message "Not restored" "Nothing was changed." warn; continue; }
        tui_output "Restore" env "${KEY_ENV[@]}" APP_BASE="$DIR" "$DMSCTL" restore "$CHOSEN" --yes || true
        ;;
      *) return 0 ;;
    esac
  done
}

menu_services() {
  local svcs=(app queue scheduler nginx postgres valkey agent-backend auth-service)
  while :; do
    MENU_DESC=("Containers, health, certificates and the latest backup." "Start every DMS service." "Restart every DMS service (a short interruption)." "Stop DMS: PCs and people cannot reach it until it is started again." "Show the last lines a service wrote." "Back to the main menu.")
    MENU_OFF=""
    menu_select "Manage Services" "" "Status" "Start all services" "Restart all services" "Stop all services" "View logs" "Back"
    case "$MENU_CHOICE" in
      0) tui_output "Status" env APP_BASE="$DIR" "$DMSCTL" status || true ;;
      1) tui_output "Start" env APP_BASE="$DIR" "$DMSCTL" start || true ;;
      2) tui_confirm "Restart" "Restart every DMS service? The dashboard and the agents are unavailable for a moment." && { tui_output "Restart" env APP_BASE="$DIR" "$DMSCTL" restart || true; } ;;
      3) tui_confirm "Stop DMS" "Stop every DMS service? PCs and people cannot reach DMS until you start it again." no warn && { tui_output "Stop" env APP_BASE="$DIR" "$DMSCTL" stop || true; } ;;
      4)
        MENU_DESC=("The dashboard and API (PHP)." "Background jobs." "Timed tasks, renewals, policy checks." "Web server in front of DMS." "Database." "Cache and queue." "Helper service for the agents." "Windows sign-in service (only when turned on).")
        MENU_OFF=""
        menu_select "View logs: choose a service" "" "${svcs[@]}"
        ((MENU_CHOICE >= 0)) && { tui_output "Logs: ${svcs[MENU_CHOICE]}" env APP_BASE="$DIR" "$DMSCTL" logs "${svcs[MENU_CHOICE]}" --lines 400 || true; }
        ;;
      *) return 0 ;;
    esac
  done
}

# Testing mode = plain HTTP only (a test server); production mode = HTTPS only (HTTP is redirected, cookies are secure).
# dmsctl does the switch and goes back to the previous mode by itself when the dashboard does not answer afterwards.
menu_server_mode() {
  local mode url host port cert="$DIR/shared/storage/app/pki/deploy/fullchain.pem" new
  if ! dmsctl_has_modes; then
    tui_message "Server mode" "DMS $(installed_version) has no server modes yet. Choose Upgrade DMS in the main menu first, then come back here." warn
    return 0
  fi
  while :; do
    mode="$(current_mode)"; url="$(env_value "$DIR/shared/.env" APP_URL)"
    host="${url#*://}"; host="${host%%[:/]*}"
    MENU_DESC=(
      "Plain HTTP only, for a test server or a first look. Passwords and agent commands are not encrypted on the network."
      "HTTPS only: every HTTP request is redirected to HTTPS and sign-in cookies are secure. Needs the server certificate."
      "The mode, the address and whether the certificate names it (changes nothing)."
      "Back to Configure Integrations."
    )
    MENU_OFF=""
    menu_select "Server mode" "Now: $(mode_text "$mode")${url:+  ·  $url}" "Testing mode (HTTP only)" "Production mode (HTTPS forced)" "Show the current mode" "Back"
    case "$MENU_CHOICE" in
      0)
        if [[ "$mode" == testing ]]; then tui_message "Testing mode" "The server is already in testing mode${url:+ at $url}."; continue; fi
        tui_confirm "Testing mode" "Switch to testing mode? DMS then answers on plain HTTP only${host:+, at http://$host}. Passwords, sign-in cookies and agent commands cross the network unencrypted: use it on a test server only. PCs need the lab HTTP override, which the PC install script sets when plain HTTP is allowed." no warn || continue
        tui_output "Testing mode" env APP_BASE="$DIR" "$DMSCTL" mode testing || true
        ;;
      1)
        if [[ ! -f "$cert" ]]; then
          tui_message "No certificate yet" "Production mode needs the server certificate. Create it in the setup wizard (Certificates step) or in the dashboard under Settings > Certificates & trust, with the name PCs use. Then choose Production mode again." warn
          continue
        fi
        port="$(tls_port_value)"
        if [[ -z "$host" || "$host" == localhost || "$host" == 127.0.0.1 ]]; then new="https://"; else new="https://$host"; fi
        [[ "$port" == 443 || "$new" == "https://" ]] || new+=":$port"
        tui_input "Production mode" "Address PCs and people will use. It must be a name or IP address that the server certificate names." "$new" || continue
        new="${TUI_VALUE%/}"
        if [[ ! "$new" =~ ^https://[A-Za-z0-9.-]+(:[0-9]+)?$ ]]; then tui_message "Not an https address" "Enter the address like https://dms.example.org" error; continue; fi
        tui_confirm "Production mode" "Switch to production mode at $new? Plain HTTP is then redirected to HTTPS and sign-in cookies travel over HTTPS only. PCs need TCP $port. Agents installed with an http:// address stop checking in until they are installed again with the https address. If DMS does not answer afterwards, the previous mode comes back by itself." || continue
        if tui_output "Production mode" env APP_BASE="$DIR" "$DMSCTL" mode production --url "$new"; then
          open_firewall "$port/tcp"
        fi
        ;;
      2) tui_output "Server mode" env APP_BASE="$DIR" "$DMSCTL" mode || true ;;
      *) return 0 ;;
    esac
  done
}

menu_integrations() {
  while :; do
    MENU_DESC=("Testing: plain HTTP only, for a test server. Production: HTTPS only, HTTP is redirected to HTTPS." "Start the service Windows PCs use to sign people in with their directory accounts." "Issue a new one-time token for the setup wizard (only before setup is finished)." "Back to the main menu.")
    MENU_OFF=""
    menu_select "Configure Integrations" "Server mode: $(mode_text "$(current_mode)")" "Server mode (testing / production)" "Start the Windows sign-in service" "Show a new setup token" "Back"
    case "$MENU_CHOICE" in
      0) menu_server_mode ;;
      1)
        tui_input "Windows sign-in service" "TCP port the PCs use to reach the sign-in service. Turn the service on in the dashboard first (Identity > Windows sign-in): that creates its token." "${AUTH_PORT:-9443}" || continue
        [[ "$TUI_VALUE" =~ ^[0-9]+$ ]] || { tui_message "Not a port" "Enter a number such as 9443." error; continue; }
        tui_output "Windows sign-in service" env APP_BASE="$DIR" "$DMSCTL" enable-identity --port "$TUI_VALUE" || continue
        open_firewall "$TUI_VALUE/tcp"
        ;;
      2) tui_output "Setup token" env APP_BASE="$DIR" "$DMSCTL" setup-token || true ;;
      *) return 0 ;;
    esac
  done
}

menu_uninstall() {
  MENU_DESC=("Stop and remove the containers. The database, settings, keys and backups stay; installing again brings everything back." "Remove DMS and everything it put on this server: data, settings, backups, its Docker images and build cache, the install log. Cannot be undone." "Back to the main menu.")
  MENU_OFF=""
  menu_select "Uninstall DMS" "" "Remove DMS, keep all data" "Delete DMS and ALL its data" "Back"
  case "$MENU_CHOICE" in
    0) tui_confirm "Remove DMS" "Stop and remove the DMS containers? PCs and people cannot reach DMS afterwards. All data stays in $DIR and the database volume." no warn \
         && { tui_output "Remove DMS" env APP_BASE="$DIR" "$DMSCTL" uninstall || true; } ;;
    1)
      tui_message "Delete everything" "This deletes the database, settings, keys, certificates, uploaded files and the backups in $DIR, the DMS Docker images (also the rollback images, postgres and valkey unless another container uses them), the Docker build cache and the install log. Docker itself stays. Make a backup first and copy it OFF this server." warn
      tui_input "Delete everything" "Type the name of this server ($(hostname)) to delete DMS and all its data." "" || return 0
      [[ "$TUI_VALUE" == "$(hostname)" ]] || { tui_message "Not deleted" "The name did not match. Nothing was changed." warn; return 0; }
      tui_confirm "Last chance" "Delete DMS and ALL its data on $(hostname) now?" no warn || return 0
      # tui_output copies the command's output into the install log after it ends, so the log dmsctl removed is removed again.
      tui_output "Delete DMS" env APP_BASE="$DIR" DMS_INSTALL_LOG="$LOG_FILE" "$DMSCTL" uninstall --purge --confirm "$(hostname)" \
        && rm -f -- "$LOG_FILE" || true
      ;;
  esac
  return 0
}

# Each action runs in a subshell: an error shows its screen and returns to the menu instead of closing it.
menu_run() {
  local rc=0
  ("$@") || rc=$?
  if ((rc != 0 && rc != 3)); then
    tui_message "Stopped" "The action stopped unexpectedly (exit code $rc). Details are in $LOG_FILE." error
  fi
  return 0
}

menu_main() {  local status latest="" sel first_desc=""
  REPO_FROM_INSTALL="$(git -C "$DIR/repo" remote get-url origin 2>/dev/null || true)"
  [[ -n "$REPO_FROM_INSTALL" ]] && REPO="$REPO_FROM_INSTALL"
  latest="$(latest_release)"
  while :; do
    DMSCTL="$DIR/repo/deploy/scripts/dmsctl"
    if installed; then
      status="Installed: DMS $(installed_version) in $DIR"
      [[ -n "$latest" && "v$(installed_version)" != "$latest" ]] && status+="  ·  $latest available"
      # Install stays available: on an existing installation it finishes or updates it (newest stable release, then the
      # dmsctl of that release does the work).
      MENU_OFF=""
      if [[ "$REF" == latest ]]; then
        first_desc="DMS is installed: run this again to finish or update the installation to the newest stable release (safe)."
      else
        first_desc="DMS is installed: update the installation to $REF (DMS_REF; a test version, not a stable release). A database dump is made first."
      fi
    else
      status="Not installed on this server${latest:+  ·  newest release $latest}"
      MENU_OFF=" 1 2 3 4 6 7 "
      first_desc="Check the server, install every dependency and the newest stable release."
    fi
    MENU_DESC=(
      "$first_desc"
      "Install the newest stable release (database dump first, rollback on failure)."
      "Server mode (testing: HTTP only, production: HTTPS forced), Windows sign-in service, setup token."
      "Status, start, stop, restart, logs."
      "Encrypted backups, check a backup, restore."
      "Check the server and the installation (changes nothing)."
      "Rebuild and restart the current version and apply migrations."
      "Remove DMS from this server (keeps the data unless you choose otherwise)."
      "Leave this menu."
    )
    MENU_LOGO=1
    menu_select "Ubuntu Server Installer" "$status" "Install DMS Server" "Upgrade DMS" "Configure Integrations" "Manage Services" \
      "Backup & Restore" "System Diagnostics" "Repair Installation" "Uninstall DMS" "Exit"
    MENU_LOGO=0
    sel="$MENU_CHOICE"
    case "$sel" in
      0) menu_run flow_install; latest="$(latest_release)" ;;
      1) menu_run flow_upgrade ;;
      2) menu_run menu_integrations ;;
      3) menu_run menu_services ;;
      4) menu_run menu_backup ;;
      5) tui_output "System diagnostics" diagnostics || true ;;
      6) menu_run flow_repair ;;
      7) menu_run menu_uninstall
         # After "Delete everything" nothing is left to manage, and staying would write a new install log: close.
         if [[ ! -d "$DIR" && ! -e "$LOG_FILE" ]]; then DMS_REMOVED=1; return 0; fi ;;
      8 | -1) return 0 ;;
    esac
  done
}

# Output for the demo's result screen: longer than one screen, so scrolling and q can be tried (and tested).
demo_status() {
  local i
  printf '[dmsctl] DMS 0.9.0 in /opt/dms (demo)\n[dmsctl] Server mode: production (HTTPS only)\n\n'
  for i in $(seq 1 60); do printf 'demo line %02d  ·  container dms-demo-%02d  Up 4 hours (healthy)\n' "$i" "$i"; done
  printf '\n[dmsctl] HTTP health: OK\n'
}

# A tour of the screens with a simulated installation: no root, no network, nothing changed.
flow_demo() {
  LOG_FILE="$(mktemp)"
  sim() { sleep "$1"; }
  FLOW_STEPS=("${INSTALL_STEPS[@]}"); FLOW_W=("${INSTALL_WEIGHTS[@]}")
  MENU_OFF=""
  while :; do
    MENU_DESC=("Simulated installation." "A result screen like Status or Diagnostics, to try scrolling and leaving it." "Leave the demo.")
    menu_select "Ubuntu Server Installer (demo, changes nothing)" "Not installed on this server  ·  newest release v0.9.0" "Install DMS Server" "Show a result screen" "Exit"
    case "$MENU_CHOICE" in
      0) break ;;
      1) tui_output "Status (demo)" demo_status || true ;;
      *) return 0 ;;
    esac
  done
  prog_start "DMS INSTALLATION (DEMO)"
  step; for t in "System: Ubuntu 24.04 LTS, amd64" "4 CPU, 8 GB memory" "120 GB free disk" "Port 80 is free" "Clock is synchronised"; do ok "$t"; sim 0.4; done
  step; tui_input "Settings" "Server address people and PCs will use (http(s)://name-or-ip)." "https://dms.example.org" || return 0; URL="$TUI_VALUE"; prog_draw
  tui_confirm "Ready to install" "Install DMS (newest stable release) into /opt/dms for $URL. Docker and the other packages are installed if missing."$'\n\n'"Continue?" || return 0
  prog_draw
  step; run "Updating the package lists" sim 1; run "Installing ca-certificates curl git openssl tar gnupg age iproute2" sim 1
  step; RUN_EXPECT=4 run_long "Installing Docker Engine and the compose plugin" sim 3
  step; run "Downloading v0.9.0" sim 1
  step; RUN_EXPECT=10 run_long "Building the containers and starting them" sim 8
  step; run "Waiting for the dashboard to answer" sim 1
  step; run "Installing the dmsctl and dms-setup commands" sim 1
  prog_end
  TOKEN="dms-abc123-def456-ghi789-jkl012"; EXISTING=0; DIR=/opt/dms
  tui_message "Done (demo)" "DMS 0.9.0 is installed."$'\n\n'"Next: open http://192.0.2.10/setup in a browser and enter the setup token:"$'\n\n'"    $TOKEN"$'\n\n'"(This was a demo: nothing was installed.)"
}

main() {
  # `curl | bash` feeds this script on stdin: from here on nothing below may read it (questions use /dev/tty).
  exec </dev/null
  parse_args "$@"

  if [[ "$MODE" == "demo" ]]; then
    tui_init || fail "The demo needs a terminal of at least 70 x 22 characters."
    exec 2>/dev/null
    flow_demo
    exit 0
  fi

  if [[ "$MODE" == "menu" ]]; then
    require_root
    if tui_init; then
      ensure_log
      exec 2>>"$LOG_FILE"
      menu_main
      if [[ "${TUI_NO_INPUT:-0}" == 1 ]]; then
        logline "the menu got no keyboard input from the terminal and closed"
        tui_end
        printf '\nThe DMS menu got no keyboard input from this terminal and closed; nothing was changed.\n' >&4
        printf 'This happens with newer sudo versions when the installer is piped into sudo. Start it like this instead:\n\n' >&4
        printf '  sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh)"\n\n' >&4
        printf 'or as root without sudo:  curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | bash\n\n' >&4
        exit 1
      fi
      if [[ "${DMS_REMOVED:-0}" == 1 ]]; then
        tui_end
        printf '\nDMS and all its data were removed from this server. Docker itself stays installed.\n\n' >&4
      fi
      exit 0
    fi
    # No usable terminal: fall through to the plain installer.
  fi

  printf '\n%sDMS installer%s  %s(Ctrl+C to stop; nothing is changed before the confirmation)%s\n' "$B" "$OFF" "$DIM" "$OFF"
  FLOW_STEPS=("${INSTALL_STEPS[@]}"); FLOW_W=("${INSTALL_WEIGHTS[@]}")
  check_system
  choose_settings
  install_prerequisites
  install_docker
  fetch_repo
  start_dms
  health_check; trust_root_notice
  finish
  flow_done
  summary
}

# Tests load the functions without running anything: DMS_INSTALL_SOURCED=1 source install.sh
[[ "${DMS_INSTALL_SOURCED:-}" == 1 ]] || main "$@"
