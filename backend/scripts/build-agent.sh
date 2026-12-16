#!/usr/bin/env sh
set -eu

fail() {
  echo "$*" >&2
  exit 1
}

assert_publish_output() {
  publish_dir="$1"
  self_contained="$2"

  required_files="
Dms.Agent.Service.exe
Dms.Agent.Service.dll
Dms.Agent.Core.dll
Dms.Agent.Service.deps.json
Dms.Freeze.Client.dll
Dms.Freeze.Core.dll
"

  if [ "$self_contained" = "true" ]; then
    required_files="$required_files
hostfxr.dll
hostpolicy.dll
coreclr.dll
"
  fi

  missing=""
  printf '%s' "$required_files" | while IFS= read -r file_name; do
    [ -n "$file_name" ] || continue
    if [ ! -f "$publish_dir/$file_name" ]; then
      printf '%s\n' "$file_name"
    fi
  done > "$publish_dir/.missing-required-files"

  if [ -s "$publish_dir/.missing-required-files" ]; then
    missing="$(tr '\n' ',' < "$publish_dir/.missing-required-files" | sed 's/,$//')"
    rm -f "$publish_dir/.missing-required-files"
    fail "Publish output is incomplete. Missing files: $missing"
  fi

  rm -f "$publish_dir/.missing-required-files"
}

sanitize_token() {
  token="$(printf '%s' "$1" | tr -c '0-9A-Za-z._-' '-' | sed -e 's/^-*//' -e 's/-*$//')"
  if [ -n "$token" ]; then
    printf '%s' "$token"
  else
    printf '%s' "$2"
  fi
}

sanitize_int() {
  value="$1"
  fallback="$2"
  case "$value" in
    ''|*[!0-9]*)
      printf '%s' "$fallback"
      ;;
    *)
      printf '%s' "$value"
      ;;
  esac
}

cleanup_old_entries() {
  root="$1"
  pattern="$2"
  retention_days="$3"
  retention_count="$4"

  [ -d "$root" ] || return 0

  find "$root" -maxdepth 1 -mindepth 1 -name "$pattern" -mtime "+$retention_days" -exec rm -rf {} + 2>/dev/null || true

  if [ "$retention_count" -lt 1 ]; then
    return 0
  fi

  idx=0
  for entry in $(ls -1dt "$root"/$pattern 2>/dev/null); do
    idx=$((idx + 1))
    if [ "$idx" -gt "$retention_count" ]; then
      rm -rf "$entry" || true
    fi
  done
}

agent_root=""
freeze_root=""
output_root=""
version=""
runtime="win-x64"
self_contained="true"
retention_days="7"
retention_count="10"

while [ "$#" -gt 0 ]; do
  case "$1" in
    --agent-root)
      [ "$#" -ge 2 ] || fail "--agent-root requires a value"
      agent_root="$2"
      shift 2
      ;;
    --freeze-root)
      [ "$#" -ge 2 ] || fail "--freeze-root requires a value"
      freeze_root="$2"
      shift 2
      ;;
    --output-root)
      [ "$#" -ge 2 ] || fail "--output-root requires a value"
      output_root="$2"
      shift 2
      ;;
    --version)
      [ "$#" -ge 2 ] || fail "--version requires a value"
      version="$2"
      shift 2
      ;;
    --runtime)
      [ "$#" -ge 2 ] || fail "--runtime requires a value"
      runtime="$2"
      shift 2
      ;;
    --self-contained)
      [ "$#" -ge 2 ] || fail "--self-contained requires a value"
      self_contained="$2"
      shift 2
      ;;
    --retention-days)
      [ "$#" -ge 2 ] || fail "--retention-days requires a value"
      retention_days="$2"
      shift 2
      ;;
    --retention-count)
      [ "$#" -ge 2 ] || fail "--retention-count requires a value"
      retention_count="$2"
      shift 2
      ;;
    *)
      fail "Unknown argument: $1"
      ;;
  esac
done

[ -n "$agent_root" ] || fail "--agent-root is required"
[ -n "$output_root" ] || fail "--output-root is required"
[ -n "$version" ] || fail "--version is required"
[ -d "$agent_root" ] || fail "AgentRoot does not exist: $agent_root"

# The agent project references the DMS Freeze client SDK (freeze/src/Dms.Freeze.Client) in the folder next to the agent folder
# (/var/www/agent and /var/www/freeze in the production containers).
if [ -z "$freeze_root" ]; then
  freeze_root="$(cd "$agent_root/.." && pwd)/freeze"
fi
freeze_client_project="$freeze_root/src/Dms.Freeze.Client/Dms.Freeze.Client.csproj"
[ -f "$freeze_client_project" ] || fail "DMS Freeze sources not found: $freeze_client_project (the agent references the freeze folder next to the agent folder; mount it there or pass --freeze-root)"

if ! command -v dotnet >/dev/null 2>&1; then
  fail ".NET SDK was not found in the app runtime. Install dotnet SDK in the app container image."
fi

safe_version="$(sanitize_token "$version" "build")"
safe_runtime="$(sanitize_token "$runtime" "win-x64")"
self_contained="$(printf '%s' "$self_contained" | tr '[:upper:]' '[:lower:]')"
if [ "$self_contained" != "true" ] && [ "$self_contained" != "false" ]; then
  self_contained="true"
fi
publish_single_file="false"

retention_days="$(sanitize_int "$retention_days" "7")"
retention_count="$(sanitize_int "$retention_count" "10")"

build_id="$(cat /proc/sys/kernel/random/uuid 2>/dev/null | tr -d '-' | cut -c1-8 || true)"
if [ -z "$build_id" ] && command -v uuidgen >/dev/null 2>&1; then
  build_id="$(uuidgen | tr -d '-' | cut -c1-8 || true)"
fi
if [ -z "$build_id" ]; then
  build_id="$(date +%s)$$"
  build_id="$(printf '%s' "$build_id" | tr -cd '0-9A-Fa-f' | cut -c1-8)"
fi
if [ -z "$build_id" ]; then
  build_id="00000000"
fi

mkdir -p "$output_root"

work_root="$output_root/.work"
publish_dir="$work_root/agent-build-$safe_version-$safe_runtime-$build_id"
bundle_dir="$work_root/bundle-$safe_version-$safe_runtime-$build_id"
dotnet_home="$work_root/dotnet-home"
nuget_packages="$dotnet_home/.nuget/packages"
nuget_http_cache="$dotnet_home/.nuget/http-cache"
nuget_plugins_cache="$dotnet_home/.nuget/plugins-cache"
tmp_path="$dotnet_home/tmp"
nuget_config_path="$dotnet_home/NuGet.Config"
zip_name="dms-agent-$safe_version-$safe_runtime-$build_id.zip"
zip_path="$output_root/$zip_name"

mkdir -p "$publish_dir" "$bundle_dir/agent" "$nuget_packages" "$nuget_http_cache" "$nuget_plugins_cache" "$tmp_path"

# MSBuild writes obj/ and bin/ next to every project it builds, and the freeze folder is mounted read-only in production: build against
# a writable copy of the two projects the agent needs (Core and Client) in the work folder, which is removed again when the script ends.
freeze_stage="$work_root/freeze-src-$safe_version-$safe_runtime-$build_id"
cleanup_freeze_stage() {
  # The zip holds everything; the publish and bundle folders (several hundred MB each) are not kept either.
  rm -rf "$freeze_stage" "$publish_dir" "$bundle_dir"
}
trap cleanup_freeze_stage EXIT
rm -rf "$freeze_stage"
mkdir -p "$freeze_stage/src"
[ -f "$freeze_root/Directory.Build.props" ] && cp "$freeze_root/Directory.Build.props" "$freeze_stage/"
cp -R "$freeze_root/src/Dms.Freeze.Core" "$freeze_root/src/Dms.Freeze.Client" "$freeze_stage/src/"
find "$freeze_stage" -type d \( -name bin -o -name obj \) -prune -exec rm -rf {} + 2>/dev/null || true

cleanup_old_entries "$work_root" "agent-build-*" "$retention_days" "$retention_count"
cleanup_old_entries "$work_root" "bundle-*" "$retention_days" "$retention_count"
cleanup_old_entries "$output_root" "dms-agent-*.zip" "$retention_days" "$retention_count"

cat > "$nuget_config_path" <<EOF
<?xml version="1.0" encoding="utf-8"?>
<configuration>
  <packageSources>
    <clear />
    <add key="nuget.org" value="https://api.nuget.org/v3/index.json" />
  </packageSources>
  <config>
    <add key="globalPackagesFolder" value="$nuget_packages" />
  </config>
</configuration>
EOF

export DOTNET_CLI_TELEMETRY_OPTOUT=1
export DOTNET_SKIP_FIRST_TIME_EXPERIENCE=1
export DOTNET_NOLOGO=1
# No MSBuild or compiler server left running after the build: on a small server they kept about 750 MB of memory.
export MSBUILDDISABLENODEREUSE=1
export DOTNET_CLI_USE_MSBUILD_SERVER=0
export UseSharedCompilation=false
export DOTNET_CLI_HOME="$dotnet_home"
export HOME="$dotnet_home"
export TMPDIR="$tmp_path"
export NUGET_PACKAGES="$nuget_packages"
export NUGET_HTTP_CACHE_PATH="$nuget_http_cache"
export NUGET_PLUGINS_CACHE_PATH="$nuget_plugins_cache"
export NUGET_COMMON_APPLICATION_DATA="$dotnet_home"

restore_target="$agent_root/src/Dms.Agent.Service/Dms.Agent.Service.csproj"
[ -f "$restore_target" ] || fail "Agent project file not found: $restore_target"

dotnet restore "$restore_target" \
  -r "$safe_runtime" \
  -p:DmsFreezeRoot="$freeze_stage" \
  --nologo \
  --configfile "$nuget_config_path" \
  --packages "$nuget_packages"

dotnet publish "$restore_target" \
  -c Release \
  -r "$safe_runtime" \
  -p:PublishSingleFile="$publish_single_file" \
  -p:SelfContained="$self_contained" \
  -p:InformationalVersion="$safe_version+$build_id" \
  -p:Version="$safe_version" \
  -p:DmsFreezeRoot="$freeze_stage" \
  -p:TreatWarningsAsErrors=false \
  --no-restore \
  -o "$publish_dir" \
  --nologo

[ -d "$publish_dir" ] || fail "Publish output folder missing: $publish_dir"
assert_publish_output "$publish_dir" "$self_contained"
cp -R "$publish_dir"/. "$bundle_dir/agent/"

installer_dir="$agent_root/installer"
if [ -d "$installer_dir" ]; then
  cp -R "$installer_dir" "$bundle_dir/installer"
fi

cat > "$bundle_dir/README.txt" <<EOF
DMS Agent Bundle
Version: $safe_version
Runtime: $safe_runtime
SelfContained: $self_contained
PublishSingleFile: $publish_single_file
BuiltAt: $(date -u +"%Y-%m-%dT%H:%M:%SZ")
EOF

rm -f "$zip_path"
python3 - "$bundle_dir" "$zip_path" <<'PY'
import os
import sys
import zipfile

bundle_dir = sys.argv[1]
zip_path = sys.argv[2]

with zipfile.ZipFile(zip_path, "w", compression=zipfile.ZIP_DEFLATED) as archive:
    for root, _, files in os.walk(bundle_dir):
        for file_name in files:
            full_path = os.path.join(root, file_name)
            relative_path = os.path.relpath(full_path, bundle_dir)
            archive.write(full_path, relative_path)
PY

[ -f "$zip_path" ] || fail "ZIP artifact was not created: $zip_path"

echo "Build completed. Artifact: $zip_path"
