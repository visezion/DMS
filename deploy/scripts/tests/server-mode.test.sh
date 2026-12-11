#!/usr/bin/env bash
# Tests of the server mode (dmsctl mode testing|production and the install.sh menu helpers) without Docker: docker, curl and
# sleep are stubs, the certificates are real (openssl). Runs on Linux and in Git Bash:  bash deploy/scripts/tests/server-mode.test.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DMSCTL="$HERE/../dmsctl"
INSTALL="$HERE/../install.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

PASS=0 FAILED=0
ok() { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAILED=$((FAILED + 1)); printf '  FAIL  %s\n' "$1"; [[ -n "${2:-}" ]] && printf '        %s\n' "$2"; }
expect_eq() { if [[ "$2" == "$3" ]]; then ok "$1"; else bad "$1" "expected '$3', got '$2'"; fi; }
expect_has() { if grep -qF -- "$3" <<<"$2"; then ok "$1"; else bad "$1" "'$3' not found in: $(tail -n 5 <<<"$2")"; fi; }
expect_not() { if grep -qF -- "$3" <<<"$2"; then bad "$1" "'$3' should not be in the output"; else ok "$1"; fi; }

# --- stubs: docker records its arguments; curl answers unless FAKE_HEALTH=fail; sleep returns at once.
STUBS="$WORK/stubs"; mkdir -p "$STUBS"
cat >"$STUBS/docker" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$STUB_LOG"
# STUB_FAIL=<text>: any docker call whose arguments contain it fails (exit 1). pg_dump answers with a byte so the upgrade's dump is not empty.
[[ -n "${STUB_FAIL:-}" && "$*" == *"$STUB_FAIL"* ]] && exit 1
[[ "$*" == *pg_dump* ]] && printf 'PGDUMP'
[[ "$*" == *'config --images'* ]] && printf '%s\n' postgres:16-alpine valkey/valkey:8-alpine dms-app:latest dms-web:latest
exit 0
EOF
cat >"$STUBS/curl" <<'EOF'
#!/usr/bin/env bash
printf 'curl %s\n' "$*" >>"$STUB_LOG"
[[ "${FAKE_HEALTH:-ok}" == fail ]] && exit 7
exit 0
EOF
printf '#!/usr/bin/env bash\nexit 0\n' >"$STUBS/sleep"
chmod +x "$STUBS/docker" "$STUBS/curl" "$STUBS/sleep"
export PATH="$STUBS:$PATH" DOCKER_BIN="$STUBS/docker" STUB_LOG="$WORK/docker.log" NO_COLOR=1

# A certificate for dms.test and 10.0.0.5, one for other.test, and an expired one.
CERTS="$WORK/certs"; mkdir -p "$CERTS"
make_cert() { # make_cert NAME SAN DAYS
  # Relative paths: Git Bash must not rewrite "/CN=dms" as a path (MSYS_NO_PATHCONV), which also stops it converting paths.
  (cd "$CERTS" && MSYS_NO_PATHCONV=1 openssl req -x509 -newkey rsa:2048 -nodes -keyout "$1.key" -out "$1.pem" -days "$3" \
    -subj "/CN=dms" -addext "subjectAltName=$2" >/dev/null 2>&1) || { echo "openssl could not create the test certificate $1" >&2; exit 2; }
}
make_cert good "DNS:dms.test,IP:10.0.0.5" 30
make_cert other "DNS:other.test" 30

# new_base: an install base with the settings files of a fresh install in testing mode.
new_base() {
  BASE="$WORK/base$((++BASES))"
  mkdir -p "$BASE/shared/storage/app/pki/deploy"
  printf 'APP_ENV=production\nAPP_URL=http://dms.test\nSESSION_SECURE_COOKIE=false\nDMS_SERVER_MODE=testing\n' >"$BASE/shared/.env"
  printf 'APP_PORT=80\nAPP_SHARED_DIR=%s\n' "$BASE/shared" >"$BASE/shared/docker.env"
  : >"$STUB_LOG"
}
BASES=0
with_cert() { cp "$CERTS/$1.pem" "$BASE/shared/storage/app/pki/deploy/fullchain.pem"; cp "$CERTS/$1.key" "$BASE/shared/storage/app/pki/deploy/privkey.pem"; }
envv() { grep -E "^$1=" "$BASE/shared/.env" | head -n1 | cut -d= -f2-; }
ctl() { APP_BASE="$BASE" bash "$DMSCTL" "$@" 2>&1; }

echo "dmsctl mode"

new_base
out="$(ctl mode)"
expect_has "shows the mode" "$out" "Server mode: testing (plain HTTP only"
expect_has "says there is no certificate yet" "$out" "Server certificate: none yet"

new_base
out="$(ctl mode production)"; rc=$?
expect_eq "production without a certificate is refused" "$rc" 1
expect_has "and says where to create it" "$out" "No server certificate yet"
expect_eq "nothing is changed" "$(envv DMS_SERVER_MODE)" testing
expect_eq "docker is not touched" "$(cat "$STUB_LOG")" ""

new_base; with_cert other
out="$(ctl mode production)"; rc=$?
expect_eq "a certificate that does not name the address is refused" "$rc" 1
expect_has "with the name in the message" "$out" "does not name dms.test"
expect_eq "nothing is changed (certificate)" "$(envv DMS_SERVER_MODE)" testing

new_base; with_cert good
out="$(ctl mode production --url http://dms.test)"; rc=$?
expect_eq "production with an http:// address is refused" "$rc" 1

new_base; with_cert good
out="$(ctl mode production)"; rc=$?
expect_eq "production with a fitting certificate works" "$rc" 0
expect_eq "mode written" "$(envv DMS_SERVER_MODE)" production
expect_eq "address becomes https" "$(envv APP_URL)" "https://dms.test"
expect_eq "secure cookies on" "$(envv SESSION_SECURE_COOKIE)" true
log="$(cat "$STUB_LOG")"
expect_has "nginx gets the HTTPS configuration" "$log" "docker-compose.tls.yml"
expect_has "nginx is recreated" "$log" "up -d --no-build nginx"
expect_has "app, queue and scheduler restart" "$log" "restart app queue scheduler"
expect_has "configuration cache rebuilt" "$log" "artisan config:cache"
expect_has "health checked over HTTPS" "$log" "curl -fsSkL --max-time 10 -o /dev/null https://127.0.0.1:443/up"
expect_has "status shows production" "$(ctl status)" "Server mode: production (HTTPS only"

# Back to testing: plain HTTP, the HTTPS configuration is dropped even though the certificate stays.
: >"$STUB_LOG"
out="$(ctl mode testing)"; rc=$?
expect_eq "testing works" "$rc" 0
expect_eq "mode testing written" "$(envv DMS_SERVER_MODE)" testing
expect_eq "address becomes http" "$(envv APP_URL)" "http://dms.test"
expect_eq "secure cookies off" "$(envv SESSION_SECURE_COOKIE)" false
log="$(cat "$STUB_LOG")"
expect_not "no HTTPS configuration in testing mode" "$log" "docker-compose.tls.yml"
expect_has "health checked over HTTP" "$log" "http://127.0.0.1:80/up"
expect_has "testing warns about plain HTTP" "$out" "unencrypted"

new_base; with_cert good
printf 'APP_PORT=8080\nAPP_TLS_PORT=8443\nAPP_SHARED_DIR=%s\n' "$BASE/shared" >"$BASE/shared/docker.env"
ctl mode production >/dev/null
expect_eq "a non-standard HTTPS port goes into the address" "$(envv APP_URL)" "https://dms.test:8443"
ctl mode testing >/dev/null
expect_eq "a non-standard HTTP port goes into the address" "$(envv APP_URL)" "http://dms.test:8080"

new_base; with_cert good
printf 'APP_URL=http://10.0.0.5\nDMS_SERVER_MODE=testing\n' >"$BASE/shared/.env"
ctl mode production >/dev/null; rc=$?
expect_eq "an IP address named in the certificate works" "$rc" 0
expect_eq "https IP address" "$(envv APP_URL)" "https://10.0.0.5"

new_base; with_cert good
ctl mode production --url https://other.test >/dev/null; rc=$?
expect_eq "--url with a name the certificate lacks is refused" "$rc" 1

# A switch after which the dashboard does not answer is undone.
new_base; with_cert good
out="$(FAKE_HEALTH=fail ctl mode production)"; rc=$?
expect_eq "a failed switch exits 1" "$rc" 1
expect_has "and says the previous mode is back" "$out" "the previous mode is back"
expect_eq "previous mode restored" "$(envv DMS_SERVER_MODE)" testing
expect_eq "previous address restored" "$(envv APP_URL)" "http://dms.test"
expect_eq "previous cookie setting restored" "$(envv SESSION_SECURE_COOKIE)" false

new_base; with_cert good
ctl enable-tls >/dev/null; rc=$?
expect_eq "enable-tls is production mode" "$(envv DMS_SERVER_MODE)" production

# Older installations without a mode keep the old rule: HTTPS as soon as a certificate exists.
new_base; with_cert good
printf 'APP_URL=https://dms.test\n' >"$BASE/shared/.env"
ctl status >/dev/null
expect_has "no mode + certificate: HTTPS as before" "$(cat "$STUB_LOG")" "docker-compose.tls.yml"
expect_has "status says no mode was chosen" "$(ctl status)" "not chosen"

new_base; with_cert good
ctl status >/dev/null
expect_not "testing mode + certificate: still plain HTTP" "$(cat "$STUB_LOG")" "docker-compose.tls.yml"

out="$(ctl mode staging)"; rc=$?
expect_eq "an unknown mode is refused" "$rc" 1

echo "install.sh menu helpers"
new_base; with_cert good
# shellcheck disable=SC1090
helpers="$(DMS_INSTALL_SOURCED=1 DIR="$BASE" bash -c '
  source "$1"; DIR="$2"
  mkdir -p "$DIR/repo/deploy/scripts"; cp "$3" "$DIR/repo/deploy/scripts/dmsctl"
  printf "mode=%s|text=%s|https=%s|modes=%s\n" "$(current_mode)" "$(mode_text "$(current_mode)")" "$(https_served && echo yes || echo no)" "$(dmsctl_has_modes && echo yes || echo no)"
  sed -i "s/^DMS_SERVER_MODE=.*/DMS_SERVER_MODE=production/" "$DIR/shared/.env"
  printf "mode=%s|https=%s\n" "$(current_mode)" "$(https_served && echo yes || echo no)"
  printf "#!/bin/bash\ncmd_enable_tls() { :; }\n" >"$DIR/repo/deploy/scripts/dmsctl"
  printf "old=%s\n" "$(dmsctl_has_modes && echo yes || echo no)"
' _ "$INSTALL" "$BASE" "$DMSCTL" 2>&1)"
expect_has "menu reads testing mode" "$helpers" "mode=testing|text=Testing (HTTP only)|https=no|modes=yes"
expect_has "menu reads production mode" "$helpers" "mode=production|https=yes"
expect_has "an older dmsctl without modes is recognised" "$helpers" "old=no"

echo "install.sh menu, driven with keys"
# The full-screen menu reads keys on fd 3 and draws on fd 4: feed it a key file and keep what it drew.
drive_menu() { # drive_menu KEYS [MENU FUNCTION, default menu_integrations] -> SCREEN (what was drawn)
  printf "$1" >"$WORK/keys"
  DMS_INSTALL_SOURCED=1 DMS_INSTALL_LOG="$WORK/install.log" bash -c '
    source "$1"; DIR="$2"; DMSCTL="$DIR/repo/deploy/scripts/dmsctl"; export APP_BASE="$DIR"
    tui_glyphs; FR=""; TUI=1; TTY_OK=1
    exec 3<"$3" 4>"$4"
    "$5"
  ' _ "$INSTALL" "$BASE" "$WORK/keys" "$WORK/screen" "${2:-menu_integrations}" >/dev/null 2>&1
  SCREEN="$(sed 's/\x1b\[[0-9;?]*[a-zA-Z]//g' "$WORK/screen")"
}
install_copy() { mkdir -p "$BASE/repo/deploy/scripts" "$BASE/repo/deploy/docker"; cp "$DMSCTL" "$BASE/repo/deploy/scripts/dmsctl"; cp "$HERE"/../../docker/*.yml "$BASE/repo/deploy/docker/"; }

# Enter = Server mode; Down, Enter = Production mode; no certificate -> message, Enter; q back; q back.
new_base; install_copy
drive_menu '\n\e[B\n\nqq'
expect_has "Configure Integrations shows the server mode" "$SCREEN" "Server mode: Testing (HTTP only)"
expect_has "the Server mode item" "$SCREEN" "Server mode (testing / production)"
expect_has "the testing choice" "$SCREEN" "Testing mode (HTTP only)"
expect_has "the production choice" "$SCREEN" "Production mode (HTTPS forced)"
expect_has "production without a certificate explains what to do" "$SCREEN" "No certificate yet"
expect_eq "and changes nothing" "$(envv DMS_SERVER_MODE)" testing

# With the certificate: Production mode, accept the proposed address (Enter), confirm (y), then q q.
new_base; install_copy; with_cert good
drive_menu '\n\e[B\n\nyqq'
expect_has "the address is proposed from the current one" "$SCREEN" "https://dms.test"
expect_has "the confirmation warns about http agents" "$SCREEN" "Agents installed with an http://"
expect_eq "the menu switched the server to production" "$(envv DMS_SERVER_MODE)" production
expect_eq "with the https address" "$(envv APP_URL)" "https://dms.test"
expect_has "the menu then shows production" "$SCREEN" "Now: Production (HTTPS only)"

# Back to testing: Enter = Server mode, Enter = Testing mode, confirm (y; the default is No), q q.
drive_menu '\n\nyqq'
expect_has "testing asks with a warning" "$SCREEN" "cross the network unencrypted"
expect_eq "the menu switched the server to testing" "$(envv DMS_SERVER_MODE)" testing

# Answering No changes nothing.
drive_menu '\n\e[B\n\nnqq'
expect_eq "No at the confirmation changes nothing" "$(envv DMS_SERVER_MODE)" testing

# Uninstall > Delete everything: Down, Enter; the warning (Enter); a wrong host name changes nothing.
new_base; install_copy; echo log >"$WORK/install.log"
drive_menu '\e[B\n\nnot-this-host\n' menu_uninstall
expect_has "the warning names the images and the build cache" "$SCREEN" "Docker build cache"
expect_has "a wrong host name changes nothing" "$SCREEN" "The name did not match"
expect_eq "the install base stays" "$([[ -d "$BASE/shared" ]] && echo yes)" yes
# The right host name, confirm (y; the default is No), q leaves the result screen.
drive_menu "\e[B\n\n$(hostname)\nyq" menu_uninstall
expect_eq "the menu deletes the install base" "$([[ -e "$BASE" ]] && echo still-there)" ""
expect_has "and removes the images" "$(cat "$STUB_LOG")" "image rm dms-app:rollback"
expect_eq "the install log is gone, also after the result was copied into it" "$([[ -e "$WORK/install.log" ]] && echo still-there)" ""
expect_has "the main menu closes after the purge" "$(sed -n '/^menu_main()/,/^}/p' "$INSTALL")" 'DMS_REMOVED=1; return 0'

# An older release without server modes: the menu says to upgrade first.
new_base; install_copy
printf '#!/bin/bash\ncmd_enable_tls() { :; }\n' >"$BASE/repo/deploy/scripts/dmsctl"
drive_menu '\n\nq'
expect_has "an older release is told to upgrade first" "$SCREEN" "has no server modes yet"

# A terminal that gives no keys at all (end of input, seen with `curl | sudo bash` on some systems): every screen closes, a
# confirmation counts as No and a text field as cancelled, never as accepted; nothing hangs.
new_base; install_copy; with_cert good
: >"$WORK/keys"
noinput="$(DMS_INSTALL_SOURCED=1 LOG_FILE="$WORK/install.log" timeout 20 bash -c '
  source "$1"; DIR="$2"; DMSCTL="$DIR/repo/deploy/scripts/dmsctl"; export APP_BASE="$DIR"
  tui_glyphs; FR=""; TUI=1; TTY_OK=1
  exec 3<"$3" 4>/dev/null
  tui_confirm "t" "q" && echo confirm=yes || echo confirm=no
  TUI_NO_INPUT=0; tui_input "t" "q" "default" && echo input=accepted || echo input=cancelled
  TUI_NO_INPUT=0; menu_integrations; echo "menu=closed flag=$TUI_NO_INPUT"
' _ "$INSTALL" "$BASE" "$WORK/keys" 2>&1)"; rc=$?
expect_eq "no keyboard input never hangs" "$rc" 0
expect_has "a confirmation without input is No" "$noinput" "confirm=no"
expect_has "a text field without input is cancelled" "$noinput" "input=cancelled"
expect_has "the menu closes and remembers why" "$noinput" "menu=closed flag=1"
expect_eq "and nothing was changed" "$(envv DMS_SERVER_MODE)" testing
expect_has "the installer explains it instead of closing silently" "$(sed -n '/^      menu_main$/,/exit 0/p' "$INSTALL")" "got no keyboard input"

# Release lookups never wait for a hidden prompt: git prompts are off, ssh is in batch mode, the lookup has a time limit.
gitenv="$(DMS_INSTALL_SOURCED=1 bash -c 'source "$1"; echo "prompt=$GIT_TERMINAL_PROMPT ssh=$GIT_SSH_COMMAND"; declare -f latest_release' _ "$INSTALL" 2>&1)"
expect_has "install.sh turns git prompts off" "$gitenv" "prompt=0"
expect_has "install.sh runs ssh in batch mode" "$gitenv" "BatchMode=yes"
expect_has "the release lookup has a time limit" "$gitenv" "timeout 30 git ls-remote"
expect_has "dmsctl turns git prompts off too" "$(sed -n '1,30p' "$DMSCTL")" "GIT_TERMINAL_PROMPT=0"

# curl | sudo bash on sudo 1.9.14+: the script is a background group of the terminal; it takes the foreground (perl) so keys
# arrive. In the foreground already, nothing is done.
FG="$WORK/fg"; mkdir -p "$FG"
printf '#!/usr/bin/env bash\necho "$FAKE_PS"\n' >"$FG/ps"
printf '#!/usr/bin/env bash\necho perl-called >>"$FG_LOG"\nexit 0\n' >"$FG/perl"
chmod +x "$FG/ps" "$FG/perl"
fg_run() { FAKE_PS="$1" FG_LOG="$WORK/fg.log" PATH="$FG:$PATH" DMS_INSTALL_SOURCED=1 LOG_FILE="$WORK/install.log" bash -c 'source "$1"; tty_take_foreground; echo rc=$?' _ "$INSTALL" 2>&1; }
: >"$WORK/fg.log"; out="$(fg_run '  4242  4300')"
expect_has "a background group takes the terminal foreground" "$(cat "$WORK/fg.log")" "perl-called"
expect_has "and carries on" "$out" "rc=0"
: >"$WORK/fg.log"; fg_run '  4300  4300' >/dev/null
expect_eq "the foreground group leaves the terminal alone" "$(cat "$WORK/fg.log")" ""
: >"$WORK/fg.log"; fg_run '' >/dev/null
expect_eq "no terminal information: nothing is done" "$(cat "$WORK/fg.log")" ""
expect_has "the no-input message gives the sudo bash -c form" "$(cat "$INSTALL")" 'sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh)"'

# The user's terminal is only changed in that pipeline case, and tui_end puts it back.
keys="$(DMS_INSTALL_SOURCED=1 LOG_FILE="$WORK/install.log" PATH="$FG:$PATH" FAKE_PS='pts/9' bash -c 'source "$1"; TTY_TOOK=0; user_tty_keys; echo "untouched=[$USER_TTY]"; declare -f tui_end' _ "$INSTALL" 2>&1)"
expect_has "a normal start leaves the user's terminal alone" "$keys" "untouched=[]"
expect_has "tui_end restores the user's terminal" "$keys" 'stty "$USER_TTY_STTY" < "$USER_TTY"'
desc="$(sed -n '/first_desc=/p' "$INSTALL")"
expect_has "the menu names a test version given with DMS_REF" "$desc" 'update the installation to $REF (DMS_REF'



# The agent trust root: install, upgrade and restore make sure one exists (a server without it makes every new agent fail every
# job with E_SIG_UNKNOWN_KID). A failure of the step is loud and never undoes the install or upgrade.
echo "agent trust root"
new_base; rm -rf "$BASE"
inst="$WORK/inst1"; mkdir -p "$inst"
out="$(APP_BASE="$inst" bash "$DMSCTL" install --dir "$inst" --url http://dms.test 2>&1)"; rc=$?
expect_eq "install succeeds" "$rc" 0
log="$(cat "$STUB_LOG")"
expect_has "install ensures the trust root" "$log" "artisan dms:trust-root ensure --no-interaction"
order="$(grep -nE 'artisan migrate|dms:trust-root ensure|dms:setup' "$STUB_LOG" | sed -E 's/.*(artisan migrate|dms:trust-root ensure|dms:setup).*/\1/' | tr '\n' ',')"
expect_eq "after the migration and before the setup token" "$order" "artisan migrate,dms:trust-root ensure,dms:setup,"

: >"$STUB_LOG"; inst="$WORK/inst2"; mkdir -p "$inst"
out="$(STUB_FAIL='dms:trust-root ensure' APP_BASE="$inst" bash "$DMSCTL" install --dir "$inst" --url http://dms.test 2>&1)"; rc=$?
expect_eq "a failing ensure does not fail the install" "$rc" 0
expect_has "but is shown loudly" "$out" "The agent trust root is missing or unusable"
expect_has "and the setup token is still issued" "$(cat "$STUB_LOG")" "dms:setup --web"

: >"$STUB_LOG"
out="$(APP_BASE="$inst" bash "$DMSCTL" upgrade --no-pull 2>&1)"; rc=$?
expect_eq "upgrade succeeds" "$rc" 0
expect_has "upgrade ensures the trust root after the migration" "$(grep -nE 'artisan migrate|dms:trust-root ensure' "$STUB_LOG" | tr '\n' ' ')" "artisan migrate"
expect_has "upgrade runs the ensure step" "$(cat "$STUB_LOG")" "dms:trust-root ensure --no-interaction"
expect_eq "the ensure step comes after the migration" "$(grep -nE 'artisan migrate|dms:trust-root ensure' "$STUB_LOG" | sed -E 's/.*(artisan migrate|dms:trust-root ensure).*/\1/' | tr '\n' ',')" "artisan migrate,dms:trust-root ensure,"

: >"$STUB_LOG"
out="$(STUB_FAIL='dms:trust-root ensure' APP_BASE="$inst" bash "$DMSCTL" upgrade --no-pull 2>&1)"; rc=$?
expect_eq "a failing ensure does not roll back a good upgrade" "$rc" 0
expect_has "the upgrade is reported as succeeded" "$out" "Upgrade succeeded."
expect_not "no rollback happened" "$out" "Rolling back"
expect_has "the failure is shown loudly" "$out" "The agent trust root is missing or unusable"

expect_has "restore ensures the trust root as well" "$(sed -n '/^cmd_restore()/,/^}/p' "$DMSCTL")" "ensure_trust_root"
expect_has "docker-deploy.sh ensures it after the migration" "$(cat "$HERE/../docker-deploy.sh")" "dms:trust-root ensure --no-interaction"
expect_has "deploy.sh ensures it after the migration" "$(cat "$HERE/../deploy.sh")" "dms:trust-root ensure --no-interaction"
expect_has "the Windows installer ensures it after the migration" "$(cat "$HERE/../../windows/install.ps1")" "'dms:trust-root', 'ensure'"

# Uninstall: "keep the data" removes only the containers; --purge removes everything DMS put on the server.
echo "dmsctl uninstall"
new_base
out="$(ctl uninstall)"; rc=$?
expect_eq "uninstall keeping the data succeeds" "$rc" 0
expect_not "keeps the images" "$(cat "$STUB_LOG")" "image rm"
expect_eq "keeps the install base" "$([[ -d "$BASE/shared" ]] && echo yes)" yes

new_base
out="$(ctl uninstall --purge --confirm wrong-host)"; rc=$?
expect_eq "purge with the wrong host name is refused" "$rc" 1
expect_eq "and changes nothing" "$(cat "$STUB_LOG")" ""

new_base
cwd="$WORK/cwd1"; mkdir -p "$cwd"; sed -n 1,3p "$INSTALL" >"$cwd/dms-install.sh"
ilog="$WORK/dms-install.log"; echo old >"$ilog"; echo older >"$ilog.1"
out="$(cd "$cwd" && DMS_INSTALL_LOG="$ilog" APP_BASE="$BASE" bash "$DMSCTL" uninstall --purge --confirm "$(hostname)" 2>&1)"; rc=$?
log="$(cat "$STUB_LOG")"
expect_eq "purge succeeds" "$rc" 0
expect_eq "the install base is gone" "$([[ -e "$BASE" ]] && echo still-there)" ""
expect_has "the database volume is removed" "$log" "down --volumes --remove-orphans"
for img in dms-app:latest dms-app:rollback dms-web:latest dms-web:rollback dms-auth-service:latest postgres:16-alpine valkey/valkey:8-alpine; do
  expect_has "image $img is removed" "$log" "image rm $img"
done
expect_eq "the image list is read before the compose files are deleted" \
  "$(grep -nE 'config --images|down --volumes' "$STUB_LOG" | head -n1 | grep -c 'config --images')" 1
expect_not "an image is never force-removed" "$log" "image rm -f"
expect_has "untagged layers are pruned" "$log" "image prune --force"
expect_has "the build cache is pruned" "$log" "builder prune --all --force"
expect_eq "the install log is gone" "$(ls "$ilog" "$ilog.1" 2>/dev/null)" ""
expect_eq "a downloaded copy of the installer is gone" "$([[ -e "$cwd/dms-install.sh" ]] && echo still-there)" ""

new_base
cwd="$WORK/cwd2"; mkdir -p "$cwd"; printf '#!/bin/sh\n# something else\n' >"$cwd/dms-install.sh"
out="$(cd "$cwd" && STUB_FAIL='image rm postgres:16-alpine' DMS_INSTALL_LOG="$WORK/none.log" APP_BASE="$BASE" bash "$DMSCTL" uninstall --purge --confirm "$(hostname)" 2>&1)"; rc=$?
expect_eq "an image another container uses does not fail the purge" "$rc" 0
expect_has "it is kept and named" "$out" "still uses them: postgres:16-alpine"
expect_eq "a dms-install.sh that is not the DMS installer stays" "$([[ -e "$cwd/dms-install.sh" ]] && echo yes)" yes
expect_has "the menu passes its install log to the purge" "$(cat "$INSTALL")" 'DMS_INSTALL_LOG="$LOG_FILE" "$DMSCTL" uninstall --purge'

# Production mode's HTTP-to-HTTPS redirect must be temporary: browsers keep a 301/308 for good, so pages visited in production
# mode kept jumping to HTTPS after the server was switched back to testing mode (field report, 0.10.4).
echo "nginx redirect"
tlsconf="$(cat "$HERE/../../docker/nginx/tls.conf")"
expect_has "plain HTTP is redirected with a 307" "$tlsconf" 'return 307 https://$host$request_uri;'
expect_not "never with a permanent 301" "$tlsconf" "return 301"
expect_not "or 308" "$tlsconf" "return 308"

printf '\n%d passed, %d failed\n' "$PASS" "$FAILED"
((FAILED == 0))
