#!/usr/bin/env python3
"""Generate THIRD-PARTY-NOTICES.md and fail on disallowed licences in production dependencies.

Sources (free tooling only):
  * Composer  : `composer licenses --no-dev --format=json` in backend/ (needs `composer install --no-dev` first)
  * NuGet     : `dotnet list <sln> package --include-transitive --format json` (needs `dotnet restore`), licence read
                from the restored package's .nuspec (SPDX expression, or licenseUrl as a fallback)
  * npm       : `npx license-checker --production` ONLY when backend/package.json declares "dependencies"

Policy: every package must offer at least one licence that is not GPL/AGPL/SSPL/BUSL and is known. For dual/multi-licensed
packages (SPDX "A OR B", or composer's list) the first permissible alternative is the recorded election; this is how
nette/* (BSD-3-Clause / GPL-2.0 / GPL-3.0) is elected as BSD-3-Clause. Manual overrides live in
.github/licence-overrides.json ({"<ecosystem>:<name>": {"license": "MIT", "reason": "..."}}).

Usage: python licences.py [--out THIRD-PARTY-NOTICES.md] [--skip composer|nuget|npm ...]
"""
import argparse
import glob
import json
import os
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
DENY = re.compile(r"(?<![A-Za-z])(A?GPL|SSPL|BUSL|BUSINESS[-_ ]SOURCE)", re.I)
UNKNOWN = re.compile(r"^(|unknown|proprietary|other|none|see license.*)$", re.I)


def run(cmd, cwd=None):
    r = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, shell=(os.name == "nt"))
    if r.returncode != 0:
        sys.stderr.write(r.stdout + r.stderr)
        raise SystemExit(f"command failed: {cmd}")
    return r.stdout


def alternatives(expr):
    expr = expr.replace("(", " ").replace(")", " ")
    return [a.strip() for a in re.split(r"\s+OR\s+|\|", expr, flags=re.I) if a.strip()]


def elect(alts):
    """Return (elected_licence or None, reason)."""
    ok = [a for a in alts if not DENY.search(a) and not UNKNOWN.match(a)]
    if ok:
        return ok[0], ""
    if not alts or all(UNKNOWN.match(a) for a in alts):
        return None, "unknown licence"
    return None, "only copyleft/source-available alternatives: " + ", ".join(alts)


def composer():
    out = json.loads(run(["composer", "licenses", "--no-dev", "--format=json"], cwd=os.path.join(ROOT, "backend")))
    for name, meta in sorted(out.get("dependencies", {}).items()):
        yield ("composer", name, meta.get("version", ""), list(meta.get("license") or []))


def nuspec_licence(pkg_dir):
    for f in glob.glob(os.path.join(pkg_dir, "*.nuspec")):
        root = ET.parse(f).getroot()
        ns = root.tag.split("}")[0] + "}" if root.tag.startswith("{") else ""
        meta = root.find(f"{ns}metadata")
        if meta is None:
            continue
        lic = meta.find(f"{ns}license")
        if lic is not None and (lic.text or "").strip():
            if lic.get("type") == "file":
                return ["see license file: " + lic.text.strip()]
            return alternatives(lic.text.strip())
        url = meta.find(f"{ns}licenseUrl")
        if url is not None and url.text:
            u = url.text.lower()
            for key, spdx in (("mit", "MIT"), ("apache", "Apache-2.0"), ("bsd", "BSD-3-Clause")):
                if key in u:
                    return [spdx + " (inferred from licenseUrl)"]
            return ["unknown (licenseUrl: " + url.text.strip() + ")"]
    return []


def nuget():
    roots = [os.path.join(ROOT, d, ".nuget", "packages") for d in ("agent", "freeze")]
    roots.append(os.path.join(os.path.expanduser("~"), ".nuget", "packages"))
    seen = set()
    for sln in ("agent/Dms.Agent.sln", "freeze/Dms.Freeze.sln"):
        sln_path = os.path.join(ROOT, sln)
        base = os.path.dirname(sln_path)
        data = json.loads(run(["dotnet", "list", sln_path, "package", "--include-transitive", "--format", "json"], cwd=base))
        for proj in data.get("projects", []):
            if re.search(r"tests?\.csproj$", proj.get("path", ""), re.I):
                continue  # test-only projects are not shipped
            for fw in proj.get("frameworks", []):
                for kind in ("topLevelPackages", "transitivePackages"):
                    for p in fw.get(kind, []):
                        pid, ver = p["id"], p.get("resolvedVersion", "")
                        if (pid.lower(), ver) in seen:
                            continue
                        seen.add((pid.lower(), ver))
                        lic = []
                        for r in roots:
                            d = os.path.join(r, pid.lower(), ver)
                            if os.path.isdir(d):
                                lic = nuspec_licence(d)
                                break
                        yield ("nuget", pid, ver, lic)


def npm():
    pj = os.path.join(ROOT, "backend", "package.json")
    if not os.path.isfile(pj) or not json.load(open(pj)).get("dependencies"):
        return  # only devDependencies (build tooling, not shipped)
    out = json.loads(run(["npx", "--yes", "license-checker@25.0.1", "--production", "--json"], cwd=os.path.join(ROOT, "backend")))
    for name, meta in sorted(out.items()):
        n, _, v = name.rpartition("@")
        lic = meta.get("licenses", "")
        yield ("npm", n, v, lic if isinstance(lic, list) else alternatives(str(lic)))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--out", default=os.path.join(ROOT, "THIRD-PARTY-NOTICES.md"))
    ap.add_argument("--skip", nargs="*", default=[])
    args = ap.parse_args()

    ov_path = os.path.join(ROOT, ".github", "licence-overrides.json")
    overrides = json.load(open(ov_path)) if os.path.isfile(ov_path) else {}

    rows, failures = [], []
    for eco, gen in (("composer", composer), ("nuget", nuget), ("npm", npm)):
        if eco in args.skip:
            continue
        for e, name, ver, alts in gen():
            key = f"{e}:{name}"
            note = ""
            if key in overrides:
                elected, note = overrides[key]["license"], "override: " + overrides[key].get("reason", "")
            else:
                elected, why = elect(alts)
                if elected is None:
                    failures.append(f"{key} {ver}: {why}")
                    elected = "NOT ALLOWED"
                elif len(alts) > 1:
                    note = "elected from: " + " / ".join(alts)
            rows.append((e, name, ver, elected, note))

    with open(args.out, "w", encoding="utf-8", newline="\n") as f:
        f.write("# Third-Party Notices\n\nGenerated by `.github/scripts/licences.py` from composer.lock, NuGet restore data "
                "and (if applicable) package-lock.json. Production dependencies only. Do not edit by hand.\n\n")
        f.write("| Ecosystem | Package | Version | Licence | Note |\n|---|---|---|---|---|\n")
        for r in sorted(rows):
            f.write("| " + " | ".join(str(x).replace("|", "/") for x in r) + " |\n")
    print(f"{len(rows)} packages written to {args.out}")

    if failures:
        print("\nDISALLOWED / UNKNOWN LICENCES:", file=sys.stderr)
        for x in failures:
            print("  " + x, file=sys.stderr)
        raise SystemExit(1)


if __name__ == "__main__":
    main()
