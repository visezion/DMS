# 08 - Licence verification against primary sources

Date: 2026-12-01. Author role: software licensing analyst (NOT a lawyer). **Every AMBER/RED call and every "not verified" row must go to legal review before any shipping decision.** No code changed, nothing committed.

## 0. Method and legend

- "File@tag" = I fetched the project's LICENSE/COPYING file from `raw.githubusercontent.com` at the **latest GitHub release tag** (found via the `/releases/latest` redirect) and read the header/parameters. Tag shown in the table. Where there is no release tag the default branch (HEAD/master/main) was used.
- "Pkg meta" = registry metadata (NuGet nuspec, Packagist, Hugging Face model card API). "Site" = official project/vendor page. "Mirror" = a third-party copy of an official text (weaker). "Search" = search-result snippet only (weak). "NO" = could not be verified; the claim is carried over from the report and flagged.
- Dates/tags are as served on 2026-12-01 (some are newer than my training knowledge; I report what the sources say).
- Verification was of the licence *statement*, not a legal analysis of linking/derivative-work questions.

Classification for DMS (proprietary-capable, zero mandatory paid third-party components):
- **GREEN** = can be embedded/linked/shipped inside the proprietary product (obligations: attribution/NOTICE only).
- **AMBER** = ship only as a separate, unmodified program (arm's-length: process/network boundary, no linking, no code copying), or with listed obligations; or optional/never-mandatory.
- **RED** = do not ship, do not depend on (or only "customer installs it themselves").

## 1. Repo's own dependencies (checked from lockfiles / csproj)

| Component | Version checked | Licence (SPDX) | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| `backend/composer.lock` prod packages (77) | lockfile as of today | MIT 68, BSD-3-Clause 5, ISC 1, Apache-2.0 1, **2x (BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only)** | `backend/composer.lock` `license` fields (scripted count) | YES (lockfile metadata) | GREEN | The 2 tri-licensed are `nette/schema` v1.3.5 and `nette/utils` v4.1.3. Tri-licence is an **OR** election: elect BSD-3-Clause and record the election in THIRD-PARTY-NOTICES. Do not state "GPL" for the product. |
| composer dev packages (38) | same | MIT 12, BSD-3-Clause 26 | same | YES | GREEN (not shipped) | dev-only. |
| `backend/package-lock.json` (all entries flagged `dev`) | same | MIT 118, ISC 7, Apache-2.0 4, BSD-3-Clause 1, 0BSD 1, CC-BY-4.0 1 (`caniuse-lite`, data), **MPL-2.0 12** (`lightningcss` + 11 platform binaries) | `package-lock.json` `license` fields | YES (lockfile metadata) | GREEN | MPL-2.0 pieces are build tools, not in the output bundle; if the Vite/Tailwind output ever embeds lightningcss code that would still be file-level copyleft only. Nothing GPL/AGPL/SSPL/BUSL. Confirms report 01. |
| .NET agent/freeze NuGet: BouncyCastle.Cryptography 2.5.1; System.Diagnostics.EventLog 8.0.0; Microsoft.Extensions.Hosting.WindowsServices 8.0.1 | as pinned in csproj | MIT (all four; BouncyCastle declared as `MIT` in nuspec) | NuGet nuspec `<license type="expression">` | YES (Pkg meta) | GREEN | Runtime deps of agent. Keep BouncyCastle copyright notice (NOTICE). Transitive deps not enumerated here: CI must run a transitive scan (see section 6). |
| Test-only: Microsoft.NET.Test.Sdk 17.11.1 (MIT), xunit 2.9.0 (Apache-2.0), xunit.runner.visualstudio 2.8.2 (Apache-2.0) | as pinned | MIT / Apache-2.0 | NuGet nuspec | YES | GREEN (not shipped) | Not part of shipped artefacts. |
| Docker base images in repo: `nginx:1.27-alpine`, `postgres:16-alpine`, **`redis:7-alpine`**, `php:8.3-fpm-alpine` | tags in compose/Dockerfile | nginx BSD-2-Clause; PostgreSQL licence; PHP licence; **Redis 7.4+ = RSALv2 / SSPLv1; 7.2 and older BSD-3** | Redis LICENSE@8.12.0 states "Redis Open Source 7.2 and prior releases remain subject to the BSD 3 clause"; 8.x tri-licence | YES for Redis (file@tag); NO for nginx/php (not fetched) | Redis 7-alpine: **RED** (floating tag resolves to 7.4.x = source-available) | Pin to Valkey (BSD-3) or `redis:7.2.x` (BSD-3, but unmaintained) or Postgres-only queue/cache. Alpine/musl/apk packages have their own licences: image scan required. `agent-backend/` contains only `app/` (no dependency manifest found; nothing to scan). |

## 2. Identity and access

| Component | Version / tag | Licence (SPDX) | Source URL | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| Keycloak | 26.8.2 | Apache-2.0 | raw.githubusercontent.com/keycloak/keycloak/26.8.2/LICENSE.txt | YES file@tag | GREEN (AMBER if only run as separate service; Java stack heavy) | Keep NOTICE/licence. No patent surprises (Apache s.3). |
| Kanidm | v1.12.2 | MPL-2.0 | github.com/kanidm/kanidm `LICENSE.md` | YES file@tag | AMBER (separate unmodified service) | File-level copyleft; modified MPL files must be published; unmodified bundling needs licence text + source pointer. |
| Authelia | v4.39.28 | Apache-2.0 | github.com/authelia/authelia LICENSE | YES file@tag | GREEN/AMBER (separate service) | Forward-auth focus. |
| LLDAP | v0.6.3 | GPL-3.0 (file is GPLv3 text; "-only vs -or-later" not stated in the file) | github.com/lldap/lldap LICENSE | YES file@tag | AMBER (separate service, unmodified, source offer) | Never link. |
| 389 Directory Server | 389-ds-base-3.3.1 | GPL-3.0-or-later **with OpenSSL linking exception** (+ `LICENSE.mit`, `LICENSE.openssl` for parts) | github.com/389ds/389-ds-base LICENSE | YES file@tag | AMBER (separate service) | Report 04 said "Code GPLv3, docs CC BY-SA 4.0": the code licence is verified (plus exception and MIT parts); docs licence not re-checked. |
| OpenLDAP | master | OpenLDAP Public License 2.8 (OLDAP-2.8) | github.com/openldap/openldap LICENSE | YES file (master; no release redirect) | GREEN | BSD-like; must reproduce verbatim copy of the licence with binaries/source (cond. 3). |
| Zitadel | v4.20.7 | **AGPL-3.0-only** (Apache-2.0: `proto/`, `apps/docs/`; MIT: `apps/login/`, `packages/zitadel-client`, `packages/zitadel-proto`) | LICENSE + LICENSING.md @v4.20.7; zitadel.com/blog/apache-to-agpl | YES file@tag + vendor blog | RED to embed; AMBER only as unmodified separate service | **Change date: announced 2025-03-13; effective with v3.0 (scheduled 2025-03-31); earlier versions keep Apache-2.0.** Vendor offers a commercial licence. Contributions to the repo must be Apache-2.0 (per LICENSING.md). Network clause s.13 applies if modified. |
| authentik | version/2026.8.7 | **MIT** for everything outside carve-outs; **`authentik/enterprise/` = proprietary EE licence** (production use only under Authentik Subscription ToS + paid seat count); JS client-side MIT; `website/` CC BY-SA 4.0 | LICENSE and `authentik/enterprise/LICENSE` @tag | YES file@tag | AMBER (separate service; do not enable/ship `enterprise/`) | Report 04 "MIT core [A, not confirmed]" is now confirmed. Which features sit in `enterprise/` (Windows local login, PAM etc.) I did NOT re-verify; treat vendor claim as unverified. A bundle that includes the `enterprise/` directory without subscription is a licence breach: strip it or do not redistribute. |
| Casdoor | v4.33.0 | **Apache-2.0 except directories named `ee` (`ee/`, `web/src/ee/`) = "Casdoor Enterprise License" (proprietary, (c) 2026 Casdoor Inc.)** | README License section + `ee/LICENSE` @v4.33.0 | YES file@tag | AMBER/RED | README states builds **include** the `ee` code (gated by licence key). Redistributing a stock binary therefore ships proprietary code; you would have to build without `ee/` yourself. Do not depend on. |
| Samba | master (no release redirect) | **GPL-3.0-or-later** (file headers: "either version 3 ... or (at your option) any later version"); some libs LGPL-3.0-or-later (e.g. ldb header says "LGPL applies to ldb library; this does NOT imply all of Samba is LGPL") | raw COPYING + source headers (samdb.c, ldb_tdb.c) | YES (COPYING + headers) | AMBER (separate process, admin installs from distro; if DMS ships it: licence text, source offer, anti-tivoization on "User Products") | Confirms report 04's "[A] v3". GPLv3 s.6 installation-information duty matters only if shipped in an appliance. |
| FreeIPA | master | GPL-3.0 (COPYING is GPLv3 text; per-file "or later" not checked) | github.com/freeipa/freeipa COPYING | YES file (master) | AMBER (separate, distro-installed) | Report 04 had "GPL [A]". |
| Windows LAPS | n/a | Microsoft component | - | NO (not in scope of this pass) | n/a | Carried from report 04. |

## 3. Remote access, remote control, classroom

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| MeshCentral | 1.3.2 | Apache-2.0 | github.com/Ylianst/MeshCentral LICENSE | YES file@tag | GREEN for the server code; AMBER for npm tree and for agent binaries | The agent binaries are built from Apache code but Ylianst's builds are signed by them; npm dependency tree not scanned (run scanner). |
| Apache Guacamole server (guacd) / client | main | Apache-2.0 (both repos) | raw LICENSE of guacamole-server, guacamole-client | YES file (main) | AMBER | guacd's **configure.ac / README** list optional libs: **FreeRDP** (Apache-2.0, verified at 3.34.0), **libvncclient/libVNCserver** (GPL-2.0, COPYING verified), libssh2 (BSD), libtelnet (public domain-ish, not fetched), Pango/Cairo (LGPL/MPL, not fetched). **Report 05 "libvncserver GPL - VERIFY": confirmed as the VNC plugin dependency (libvncclient from LibVNC/libvncserver, GPL-2.0).** A guacd binary built with `--with-vnc` that links libvncclient is a combined work with GPL implications; ASF distributes source only. Safe model: customer/distro installs guacd; DMS never redistributes a built guacd with VNC support. RDP/SSH-only builds avoid the GPL lib. |
| FreeRDP | 3.34.0 | Apache-2.0 | github.com/FreeRDP/FreeRDP LICENSE | YES file@tag | GREEN | |
| LibVNCServer / libvncclient | 0.9.15 | GPL-2.0 (README states it must be GPL because of included GPL code) | COPYING + README@tag | YES | RED to link; AMBER as separate program | |
| RustDesk client | 1.5.3 | **AGPL-3.0** | github.com/rustdesk/rustdesk `LICENCE` | YES file@tag | AMBER (separate unmodified program) | Network clause only bites modified versions offered over a network; trademark/branding restrictions not read. |
| RustDesk server (hbbs/hbbr) | 1.1.16 | **AGPL-3.0** | LICENSE@tag | YES | AMBER (separate) | "Pro" server is closed/paid (not verified here). |
| Veyon | v4.11.6 | GPL-2.0 (COPYING; README badge GPLv2) | github.com/veyon/veyon | YES file@tag | AMBER (separate installer, drive via CLI/network protocol) | Whether files say "-only" or "-or-later" not checked. |
| TightVNC | 2.x vs 4 | **TightVNC 2: GPL-2.0; TightVNC 4: closed-source, free for personal and commercial use**, paid Pro | tightvnc.com/licensing.php | YES (site) | AMBER (2.x, separate) / RED to redistribute 4.x without checking vendor terms | Correction to report 05 (only GPL-2.0 was stated). |
| UltraVNC | main | **GPL-3.0** (LICENSE is GPLv3; source header SPDX `GPL-3.0-or-later`) | github.com/ultravnc/UltraVNC | YES file + SPDX header | AMBER (separate) | Not in the reports; added. |
| noVNC | v1.7.0 | **Core `core/**`, `app/*.js` = MPL-2.0**; `*.html` + `app/styles/*.css` = BSD-2-Clause; fonts (Orbitron) OFL-1.1; `app/images/` **CC BY-SA 3.0**; `core/des.js` various BSD; `vendor/pako` MIT | LICENSE.txt@tag | YES file@tag | AMBER (MPL file-level) | Report 05 said "MPL-2.0 (core) with some MIT parts": the non-core mix is BSD-2/OFL/**CC-BY-SA (images: do not ship them, or comply with SA)**; MIT is only pako. Unmodified redistribution ok with MPL text; modified MPL files must be published. |

## 4. Packaging, patching, network discovery and monitoring

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| winget-cli | v1.29.380 | MIT | github.com/microsoft/winget-cli LICENSE | YES file@tag | GREEN (tool itself) | The packages it installs carry vendor licences (report 05 already says so; correct). |
| winget-pkgs (manifests) | master | MIT (repo LICENSE: "MIT License, Copyright (c) Microsoft Corporation") | raw LICENSE | YES file | GREEN for manifest YAML | MIT covers the repo content; it does not license the installers they point to. Manifest metadata for 3rd-party packages (names, descriptions) is vendor-authored: treat as data, keep Microsoft notice if copied. winget-cli-restsource not re-fetched (NO). |
| Chocolatey client (choco) | 2.7.5 | Apache-2.0 | github.com/chocolatey/choco LICENSE | YES file@tag | GREEN (client) | **Community repository ToS not verified** (docs URL 404 for me): carry report 05's caution; do not depend on community repo. Licensed (paid) editions are separate: RED if a feature needs them. |
| SharpSnmpLib (NuGet `Lextm.SharpSnmpLib`) | **12.5.8 latest stable** (13.0.0-beta.1-3 pre-release); also a legacy `lextudio` pkg ID does not exist | **MIT** (nuspec `license expression MIT`; repo LICENSE "MIT, (c) Malcolm Crowe, Lex Li, LeXtudio") | NuGet flat container + repo LICENSE@12.5.8 | YES (Pkg meta + file@tag) | GREEN | Resolves the report 05 "VERIFY": MIT confirmed for 12.5.8. Notice duty: include copyright/permission text. |
| net-snmp | master | BSD-style multi-part (CMU/UCD, UC Regents, etc. "Various copyrights apply ... Part 1..n") | raw COPYING | YES file (master; read only first parts) | GREEN/AMBER (attribution for every part; some parts have advertising-like clauses in older parts) | Use only as a separate tool; do not copy code without reading each part. |
| LibreNMS | 26.11.0 | **GPL-3.0** with documented exceptions for bundled third-party code | LICENSE.txt + README@tag | YES file@tag | AMBER (separate system, integrate over API/SNMP) | |
| Zabbix | master | **AGPL-3.0-only** (headers: "AGPL as published by the FSF, version 3"); **versions up to 6.4 were GPLv2; AGPL from 7.0** | COPYING, source header, zabbix.com/license | YES file + site | RED to embed; AMBER separate (unmodified) | Closes the "AGPL from which version" question: 7.0. |
| Prometheus | v3.16.0 | Apache-2.0 | LICENSE@tag | YES | GREEN | |
| NetBox | v4.7.6 | Apache-2.0 | LICENSE.txt@tag | YES | GREEN/AMBER (Django app; separate) | |
| nmap | master | **NPSL 0.95** (derived from GPLv2 with extra terms; project goal to prohibit use/redistribution in proprietary products; OEM licence sold) | raw LICENSE; nmap.org/npsl/ | YES file + site | RED to bundle | Detect-if-installed or run customer-installed copy only; CLI-exec-only arm's length is *customer's* installation. |
| Npcap | n/a | Free licence: **max five installs** (with exceptions); silent installer and redistribution need paid **Npcap OEM** | npcap.com/oem/ | YES (site; full EULA text not read) | RED to redistribute | Matches report 05. |
| FreeRADIUS | release_3_2_11 | GPL-2.0 (LICENSE = GPLv2 text) | LICENSE@tag | YES | AMBER (separate) | |
| OpenSCAP | 1.4.6 | LGPL-2.1 | COPYING@tag | YES | AMBER (library; dynamic link only if ever; prefer exec) | |
| Mosquitto | master | **EPL-2.0 OR BSD-3-Clause** (LICENSE.txt states "dual licensed EPL-2.0 OR EDL-1.0" and SPDX `EPL-2.0 OR BSD-3-Clause`) | LICENSE.txt | YES file (master) | GREEN (elect BSD-3-Clause/EDL) / AMBER | Matches report 07. |

## 5. Security tooling and content

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| osquery | 5.24.1 | **Apache-2.0 OR GPL-2.0** (user chooses; LICENSE: "free to choose one of the provided licenses") | LICENSE@tag | YES | GREEN (elect Apache-2.0) | Bundled third-party libs in the osquery binary have their own licences: use release SBOM/notice. |
| Wazuh | v4.14.11 | GPL-2.0 (header "version 2 ... Based on work Copyright Trend Micro" - OSSEC lineage) | LICENSE@tag | YES | AMBER (separate system, integrate via API) | Some Wazuh subcomponents/rulesets have separate licences: not reviewed. |
| Sysmon (Sysinternals) | n/a | **Sysinternals Software License Terms**: no "publish the software for others to copy", no "transfer", no commercial hosting; "use any number of copies on your devices" | learn.microsoft.com/sysinternals/license-terms (fetched) | YES site | RED to bundle | Customer downloads it themselves; DMS may link to Microsoft. |
| SIGMA rules | r2026-07-01 | **DRL 1.1** (rules); spec + logo public domain; pySigma (v2.2.0) **LGPL-2.1** | LICENSE of SigmaHQ/sigma and pySigma | YES file@tag (DRL 1.1 text itself not read) | AMBER | DRL: attribution to rule author, keep notices; allows commercial use. Carry author attribution in notices. |
| CIS Benchmarks | n/a | Benchmark PDFs **CC BY-NC-SA 4.0**; CIS Controls CC BY-NC-ND; non-member terms: no sell/sublicense/exploit, no posting/hosting, no derivative works based directly, no claims of compliance level; commercial use needs SecureSuite **Product Vendor** membership | cisecurity.org/terms-of-use-for-non-member-cis-products | YES site | RED | Matches report 05 (and sharpens it: licence is NC-SA, not just "non-commercial"). Write DMS's own baseline; do not claim "CIS compliant". |
| NVD API | n/a | ToU: free public service; ask to display **"This product uses the NVD API but is not endorsed or certified by the NVD."**; no endorsement implication; do not attribute modified content to NVD; rate limit 5 req/30 s without key, 50 with key; keys not to be shared | NVD terms of use (read via Wind River mirror of the official text; nvd.nist.gov page itself returned no body to my fetch) | PARTIAL (mirror + search snippet) | GREEN with duties | One key per requester: a product shipped to many customers must have each tenant/customer use its own key or use DMS-hosted proxy with caching. Legal check on "enterprise scale" guidance. |
| CISA KEV | develop | **CC0-1.0**; third-party links in the data bound by their own policies; no CISA logo/DHS seal, no implied endorsement | cisagov/kev-data LICENSE + README | YES (official CISA repo; cisa.gov returned 403) | GREEN | |
| MSRC Security Update Guide / CVRF API | n/a | No standalone ToU found; MSRC states API is open without key since 2021; sample repo MIT (code only) | search only | **NO** | AMBER until legal reads Microsoft site terms | Treat data as Microsoft content; cache and attribute; do not redistribute in bulk. |

## 6. Imaging, backup, boot

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| Clonezilla | site | GPL-2.0 (the Clonezilla scripts; it needs Linux kernel etc.) | clonezilla.org (site) | YES site | AMBER (separate ISO, unmodified, source offer) | |
| wimlib | master | **GPL-3.0-or-later for the whole project; libwim alone also dual-licensed LGPL-2.1-or-later** ("when not prohibited by a third-party licence") | COPYING | YES file (master) | AMBER (use `wimlib-imagex` as separate exec; libwim LGPL option usable via dynamic link only if no GPL third-party part is built in, e.g. NTFS-3G support is GPL) | |
| restic | v0.20.0 | BSD-2-Clause | LICENSE@tag | YES | GREEN | |
| BorgBackup | 1.4.5 | BSD-style (BSD-3-Clause text expected; I did not count clauses) | LICENSE@tag | YES (licence family) | GREEN | |
| iPXE | v2.0.0 | **GPL-2.0-or-later for the majority; some files GPL-2.0-only; some GPL-compatible BSD-2 files; per-build licence via `make bin/x.licence`**; commercial licence offered | repo `COPYING` + ipxe.org/licensing | YES (repo file + site) | AMBER (separate binary, source offer) | **Correction to report 05**: not "GPL-2.0 with UEFI exception"; no UEFI exception found. Secure-Boot signing guidance page not retrievable: **NO** on shim/signing notes (keep report 05's caution). |
| Windows ADK / WinPE | n/a | Governed by the ADK/WinPE EULA shipped with the ADK; Microsoft page did not render a licence section for my fetch | search only; forum noise | **NO** | RED to redistribute; customer builds locally | Read the EULA file in the ADK installer (`%ProgramFiles(x86)%\Windows Kits\10\...`) and get legal sign-off. |

## 7. AI runtimes and models

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| Ollama | v0.40.19 | MIT | LICENSE@tag | YES | GREEN | |
| llama.cpp | tag v1.1.0 | MIT | LICENSE@tag | YES | GREEN | |
| vLLM | v0.34.0 | Apache-2.0 | LICENSE@tag | YES | GREEN (separate service) | |
| Llama 3.1 / 3.3 | HF cards | **Llama Community Licence** (`llama3.1`, `llama3.3`; gated "manual") | HF API + licence page (dev.meta.ai/llama/llama3_3/license) | YES | AMBER; field-of-use/branding restrictions | Key terms read: provide licence copy; **display "Built with Llama"** on website/UI/docs if distributing the Materials or a product containing them; model derivatives named with "Llama" prefix (Mark license); **>700 million MAU as of release date => must request licence from Meta**; Acceptable Use Policy incorporated by reference; outputs not to improve non-Llama models (clause read in earlier version, not re-quoted here); patent-suit termination. Llama 3.2 vision EU limit and other versions not checked. |
| Qwen2.5 | HF cards | **Per size**: 7B, 14B (and other mid sizes) **Apache-2.0**; **3B = Qwen Research licence**; **72B = Qwen licence** (>100M MAU => must request licence; "Qwen is licensed under the Qwen LICENSE AGREEMENT" notice file; "Built with Qwen" if used to create another model) | HF model API; 72B LICENSE text | YES (cards for 3B/7B/14B/72B only; other sizes not checked) | 7B/14B GREEN; 3B RED (research); 72B AMBER | Check each size before listing. |
| Qwen3 (8B, 32B) | HF cards | Apache-2.0 | HF API | YES (two sizes) | GREEN | Other sizes not checked. |
| Mistral | HF cards | Mistral-7B-Instruct-v0.3, Mistral-Small-24B-Instruct-2501, Mistral-Nemo-Instruct-2407, Mixtral-8x7B-Instruct: **Apache-2.0**; **Ministral-8B-Instruct-2410: Mistral Research Licence (MRL)** | HF API; MRL text (mistral.ai/static/licenses/MRL-0.1.md) | YES | Apache ones GREEN; MRL RED | MRL: "only use ... for Research Purposes" (sec 3.2), notice file required. Report 05 grouping "Mistral Apache vs research" is correct. |
| Phi-3-mini, Phi-4 | HF cards | MIT | HF API | YES (two models) | GREEN | |
| Gemma | HF cards (gated), Terms of Use at gemma.ai | **Gemma Terms of Use + Prohibited Use Policy**; must include use restrictions as enforceable terms in any agreement for Gemma/derivatives; notice to recipients; Google may restrict remote usage of Gemma Services; Outputs are not Model Derivatives | gemma.ai/resources/terms (ai.google.dev/gemma/terms redirects there; Terms page "dateModified 2026-09-10" - this is a **newer Gemma Terms version**, verify which models it covers) | YES (terms page read in part) | AMBER; do not make mandatory | Downstream flow-down obligation to customers. |

## 8. Orchestration, CA/TLS, data, secrets, observability

| Component | Version | Licence | Source | Verified | Class | Notes |
|---|---|---|---|---|---|---|
| Temporal | v1.32.2 | MIT | LICENSE@tag | YES | GREEN | |
| n8n | n8n@2.49.9 | **Sustainable Use License 1.0** (internal business use, non-commercial/personal; distribution only free of charge for non-commercial purposes); files with `.ee.` need paid Enterprise licence | LICENSE.md@tag | YES | RED | Cannot be embedded in or resold with DMS. Customer self-use only; do not depend. |
| Node-RED | 5.0.10 | Apache-2.0 | LICENSE@tag | YES | GREEN | |
| Ansible (ansible-core) | v2.22.1 | **GPL-3.0** (COPYING) | COPYING@tag | YES | AMBER (separate tool; collections have own licences) | |
| step-ca (smallstep/certificates) | v0.30.2 | Apache-2.0 | LICENSE@tag | YES | GREEN | Closes report 07 "not re-verified". |
| Caddy | v2.11.9 | Apache-2.0 | LICENSE@tag | YES | GREEN | |
| Let's Encrypt | Subscriber Agreement v1.5 (Feb 2025) | Service terms, not software licence | letsencrypt.org PDF was unreadable to my fetcher | **NO** (agreement text not read) | n/a | Read SA before DMS automates issuance on customers' behalf; rate limits are separate. |
| PostgreSQL | master | PostgreSQL Licence (permissive, MIT/BSD-like) | raw COPYRIGHT | YES | GREEN | |
| TimescaleDB | 2.32.1 | **Apache-2.0 outside `tsl/`; Timescale License (TSL) inside `tsl/`; built binaries with `-tsl` in name are TSL** | LICENSE@tag | YES (TSL terms text not read) | AMBER (Apache build only) / RED for TSL features | Confirms report 07. |
| ClickHouse | v26.3.76.2-lts | Apache-2.0 | LICENSE@tag | YES | GREEN (optional) | |
| Valkey | 9.2.1 | BSD-3-Clause | COPYING@tag | YES | GREEN | |
| Redis | 8.12.0 (and 7.2.4) | 8.x: **RSALv2 or SSPLv1 or AGPLv3 (user's choice)**; 7.2.x and older BSD-3-Clause; 7.4 per report = RSAL/SSPL | LICENSE.txt@8.12.0, COPYING@7.2.4 | YES | RED (RSAL/SSPL); AMBER (AGPL option, separate unmodified) | Use Valkey. |
| EMQX | 6.3.3 | **BSL-1.1** ("Licensed Work: EMQX 5.9.0 or later"), Additional Use Grant: **single-node production use only, not "hosted or embedded"** (integrating into a product offered to third parties); educational/non-profit non-commercial ok; Change Date +4 y to Apache-2.0 | LICENSE@tag | YES | RED | Report 07 "clustering needs paid licence": LICENSE grants only "single node" production use - consistent but the **embedded/hosted prohibition is the harder blocker** for DMS. |
| HashiCorp Vault | v2.2.2 | **BSL-1.1**, licensor now **IBM**; "Licensed Work: Vault Version 1.15.0 or later" at v2.2.2, but LICENSE at tag **v1.14.10 reads "Vault Version 1.14.9 or later"**; use grant forbids "competitive offering" (paid product that significantly overlaps), embedded/hosted; internal use ok; Change License MPL-2.0 (4 y) | LICENSE@v2.2.2, @v1.14.10 | YES | RED | See corrections: BSL starts at 1.14.9 not 1.15. |
| OpenBao | v2.7.3 | MPL-2.0 | LICENSE@tag | YES (licence); foundation/OpenSSF claim not checked | AMBER (separate unmodified service) | |
| Grafana | v13.3.2 | **AGPL-3.0** | LICENSE@tag | YES | AMBER (separate optional compose profile, unmodified) / RED to embed | |
| Loki | v3.7.11 | **AGPL-3.0** | LICENSE@tag | YES | same as Grafana | |
| MinIO | RELEASE.2025-10-15 | **AGPL-3.0**; **README: "THIS REPOSITORY IS NO LONGER MAINTAINED"**, points to AIStor Free (free licence) / Enterprise (paid) | LICENSE + README | YES | RED (unmaintained + AGPL) | New fact not in reports. |
| Meilisearch | v1.59.0 | **SPDX `MIT AND OpenLDAP AND BUSL-1.1`**: MIT for most; `enterprise_editions` parts BUSL-1.1 (production use needs commercial licence); LMDB connector (heed) OpenLDAP | LICENSE + LICENSE-EE @tag | YES | AMBER (use community build; verify no EE code compiled in; separate service) | Answers "MIT + enterprise?": yes. |
| deptrac | 4.7.2 (Packagist) | MIT | repo.packagist.org (repo moved to opensoftwareconsulting/deptrac; GitHub LICENSE path 404 on old org) | YES (Pkg meta only) | GREEN (dev tool) | |
| cosign | v3.1.6 | Apache-2.0 | LICENSE@tag | YES | GREEN | |

## 9. Corrections to claims in reports 01 / 04 / 05 / 07

Format: **Report:line - claim** -> verified fact.

**Report 01**
1. `01:157` - "`redis:7-alpine` ... Redis 7.4+ switched to RSALv2/SSPLv1 and 8.x added AGPLv3" -> **Correct** (Redis LICENSE@8.12.0). Upgrade the (ASSUMPTION): `7-alpine` floats to the newest 7.x which is >=7.4, i.e. **source-available**; treat as RED unless pinned to 7.2.x (BSD) or replaced by Valkey 9.x (BSD-3).
2. `01:15,152` - nette tri-licence BSD-3/GPL-2.0-only/GPL-3.0-only for `nette/schema`, `nette/utils`; MPL-2.0 `lightningcss` dev-only -> **Confirmed** from lockfiles. Counts differ trivially (lockfile: 68 MIT, 5 BSD-3, 2 tri, 1 ISC, 1 Apache). The `caniuse-lite` CC-BY-4.0 entry is data and dev-only.
3. `01:162` - "ship a THIRD-PARTY-NOTICES file" -> still right; add Docker image licences and transitive NuGet (see section 10).

**Report 04**
4. `04:75,175` - "authentik MIT core [A, not confirmed]" -> **Confirmed**: MIT except `authentik/enterprise/` (proprietary EE licence, production use requires subscription), JS client MIT, website CC BY-SA 4.0. Feature-to-directory mapping (Windows login/PAM) remains unverified.
5. `04:77,177` - "Zitadel AGPL-3.0" -> **Confirmed**; add: change announced 2025-03-13, effective v3.0 (scheduled 2025-03-31); Apache-2.0 stays for `proto/`, docs; MIT for `apps/login`, client packages; contributions Apache-2.0 only.
6. `04:79,179` - "Casdoor Apache-2.0 except `ee/` ... off without key" -> **Confirmed and sharper**: `ee/` and `web/src/ee/` are under a proprietary "Casdoor Enterprise License"; README says **builds include them**. Treat redistribution of stock binaries as shipping proprietary code.
7. `04:83,173` - "Samba GNU GPL (v3 [A])" -> **GPL-3.0-or-later** (COPYING GPLv3; source headers "version 3 ... or (at your option) any later version"); libs such as ldb are LGPL. Remove the [A].
8. `04:84` - "FreeIPA GPL [A]" -> **GPLv3 text in COPYING** (per-file "or later" not read).
9. `04:82,182` - "389 DS code GPLv3, docs CC BY-SA 4.0" -> code is **GPL-3.0-or-later with OpenSSL exception** (+ MIT part file); docs licence not verified.
10. `04:76,176` Kanidm MPL-2.0; `04:74,174` Keycloak Apache-2.0; `04:78,178` Authelia Apache-2.0; `04:80,180` LLDAP GPL-3.0; `04:81,181` OpenLDAP OLDAP-2.8 -> **all confirmed** at release tags.

**Report 05**
11. `05:8` - "I did not re-fetch these pages ... re-verify licence file/tag" -> done in this report; see tables.
12. `05:32` - RustDesk AGPL-3.0 client + server -> **Confirmed** (client 1.5.3 `LICENCE`, server 1.1.16 `LICENSE`).
13. `05:33` - MeshCentral Apache-2.0 -> **Confirmed** (1.3.2).
14. `05:34` - "guacd (C, uses FreeRDP Apache-2.0, libvncserver GPL - VERIFY)" -> **Verified**: guacamole-server and client are Apache-2.0; guacd's VNC plugin depends on libvncclient from LibVNCServer (GPL-2.0), FreeRDP 3.x is Apache-2.0. A distributed guacd binary linking libvncclient is GPL-affected; ship RDP/SSH-only or let distro/customer install it.
15. `05:35` - "noVNC MPL-2.0 (core) with some MIT parts" -> **MPL-2.0 core; HTML/CSS BSD-2-Clause; Orbitron font OFL-1.1; `app/images/` CC BY-SA 3.0; pako MIT; des.js BSD-style**. The images are share-alike: do not bundle them.
16. `05:36` - "TightVNC GPL-2.0 (free edition; commercial licence sold)" -> **TightVNC 2.x is GPL-2.0; TightVNC 4.x is closed-source, free for personal and commercial use, with paid Pro** (tightvnc.com/licensing.php).
17. `05:60` - Veyon GPL-2.0 "(VERIFY current tag)" -> **Confirmed at v4.11.6** (COPYING GPLv2).
18. `05:82` - winget MIT and winget-pkgs MIT -> **Confirmed** (v1.29.380; winget-pkgs LICENSE MIT, Microsoft). winget-cli-restsource not re-checked.
19. `05:83` - Chocolatey client Apache-2.0 -> **Confirmed** (2.7.5). Community-repo ToS claim **still unverified** (docs page 404).
20. `05:104` - nmap NPSL; Npcap OEM -> **Confirmed** (NPSL 0.95; Npcap free licence = 5 installs, OEM for redistribution/silent install). The NPSL stated aim is to "prohibit redistribution and use of Nmap within proprietary hardware and software products".
21. `05:110` - "SharpSnmpLib if MIT confirmed in the version used" -> **MIT confirmed**: NuGet `Lextm.SharpSnmpLib` 12.5.8 (latest stable; 13.0.0-beta.x pre-release), nuspec `MIT`. VERIFY closed.
22. `05:118` - osquery Apache-2.0 or GPL-2.0 -> **Confirmed** (LICENSE: "free to choose one").
23. `05:120` - Sysmon no redistribution right -> **Confirmed** (terms forbid publishing for others to copy and transferring; no OEM/redistribution grant on that page).
24. `05:122` - CIS "non-commercial/internal ... VERIFY" -> **Verified**: Benchmarks under **CC BY-NC-SA 4.0**, Controls under NC-ND variant; non-member terms prohibit sell/rent/sublicense/exploit, posting/hosting, derivative works based directly on a product, claiming compliance levels; commercial use needs SecureSuite Product Vendor membership.
25. `05:127` - SIGMA DRL 1.1; pySigma LGPL-2.1 -> **Confirmed** (DRL 1.1 text not read; attribution duty from SigmaHQ licence note).
26. `05:143` - "iPXE GPL-2.0 w/ UEFI exception? VERIFY" -> **No UEFI exception**. "Majority GPL-2.0-or-later; some GPL-2.0-only; some GPL-compatible BSD files; licence is per-build." Secure-Boot signing notes not verified.
27. `05:145` - ADK/WinPE -> **still unverified**; keep RED (customer builds locally) pending legal read of the ADK EULA.
28. `05:174` - "Ollama or llama-server, both MIT" -> **Confirmed**. Model classes: Apache/MIT green is right but see model table: **Qwen2.5-3B is research-only, Qwen2.5-72B has an MAU-gated Qwen licence, Ministral-8B is MRL research-only**; Llama is >700M MAU + "Built with Llama" + AUP; Gemma Terms require flow-down of the Prohibited Use Policy.
29. `05` Windows OS/other items outside scope (SmartScreen, WSUS status) not examined.

**Report 07**
30. `07:12,18,327` - "EMQX >= 5.9 (BSL), clustering needs paid licence" -> BSL-1.1 from 5.9.0 **confirmed**; the Additional Use Grant covers **a single node, production, not offered "on a hosted or embedded basis ... integrating it into a product offered to third parties"**. The embedded ban is the decisive blocker. Clustering is not mentioned in the LICENSE text (claim unverified).
31. `07:18,282,329` - "Vault >= 1.15 (BSL)" and "BSL since Aug 2023" -> LICENSE@v1.14.10 says **"Vault Version 1.14.9 or later"**; at v2.2.2 it says "1.15.0 or later" and the licensor is now **IBM**. Also "OpenBao forked from the last MPL release (1.14.x)" is consistent. OpenBao MPL-2.0 **confirmed**; LF/OpenSSF affiliation **not verified**.
32. `07:225` - TimescaleDB Apache + TSL -> **Confirmed** (binaries with `-tsl` in the name are TSL).
33. `07:226` - ClickHouse Apache-2.0 -> **Confirmed**.
34. `07:266` - Grafana and Loki AGPL -> **Confirmed**. Add: **MinIO is AGPL-3.0 and the repo is "no longer maintained"** (relevant if MinIO appears in any plan).
35. `07:328` - Mosquitto "EPL-2.0 or BSD-3-Clause; EDL-1.0 on older" -> **Confirmed** (LICENSE.txt: "EPL-2.0 OR EDL-1.0", SPDX `EPL-2.0 OR BSD-3-Clause`).
36. `07:331-335` - step-ca, Caddy, cosign, restic, Prometheus "not re-verified" -> now verified: Apache-2.0 / Apache-2.0 / Apache-2.0 / BSD-2-Clause / Apache-2.0. Docker Engine/Compose and age **not checked**.
37. `07:398` - Valkey, Meilisearch, MinIO, Grafana licences "not re-fetched" -> Valkey BSD-3; Meilisearch **MIT AND OpenLDAP AND BUSL-1.1 (EE parts)**; MinIO AGPL-3.0 and unmaintained; Grafana AGPL-3.0.
38. `07:11` and others mentioning Redis -> Redis 8.x AGPL option exists but the 7.4+ default is RSAL/SSPL; prefer Valkey (confirmed).

### Still NOT verified (needs legal or a later pass)
Windows ADK/WinPE EULA; Let's Encrypt Subscriber Agreement body; Chocolatey community repository ToS; MSRC API terms; nvd.nist.gov ToU read from the official page (I used a mirror); iPXE UEFI/Secure Boot signing; Docker Engine/Compose/age; Authentik EE feature list; Npcap full EULA; Wazuh sub-component licences; DRL 1.1 and TSL full texts; Llama 3.2 / other versions of Llama; other sizes of Qwen/Gemma; each package's own licence in winget-pkgs.

## 10. Draft THIRD-PARTY-NOTICES policy (what CI must generate)

1. **Scope**: every artefact DMS distributes: Laravel app (vendor + compiled front end), agent installer/service, freeze components, Docker images, and any optional bundled tool. Not dev/test-only dependencies (but they must still be scanned and recorded as dev-only).
2. **Generation (blocking CI job, run on every release candidate)**:
   - PHP: `composer licenses --no-dev --format=json`.
   - JS: `license-checker --production --json` (or `npm ls --all --json` + `license-checker-rseidelsohn`).
   - .NET: `dotnet-project-licenses` or CycloneDX .NET against published output **including transitive packages** (restore `--runtime win-x64` before scanning).
   - Containers: Syft SBOM (CycloneDX/SPDX) for each shipped image; ScanCode for OS packages and vendored C code.
   - Merge into `THIRD-PARTY-NOTICES.txt` (human-readable: name, version, SPDX, copyright holder, full licence text for MIT/BSD/ISC/Apache/MPL/GPL/LGPL, NOTICE contents for Apache) and `sbom.cdx.json` (machine-readable). Ship both in the installer and the web admin "About".
3. **Policy gate** (`allowlist`, fail the build otherwise):
   - Allowed in shipped binaries: MIT, BSD-2/3, ISC, 0BSD, Apache-2.0, PostgreSQL, Zlib, Unlicense/CC0, OFL-1.1 (fonts), CC-BY-4.0 (data, with attribution), PSF, Python-2.0.
   - Needs written exception (AMBER): MPL-2.0, LGPL-2.1/3.0 (dynamic link only, replaceable), EPL-2.0, GPL/AGPL **only** as separate program with source offer, CC-BY-SA.
   - Blocked (RED): AGPL/GPL linked into DMS code, SSPL, RSAL, BUSL/BSL, Sustainable Use, Elastic, Timescale/TSL, Commons Clause, CC-NC/ND, Llama/Qwen/Gemma/MRL weights bundled, any "unknown/UNLICENSED".
4. **Multi-licence elections**: store an explicit election file `licences/elections.yaml` (e.g. `nette/utils: BSD-3-Clause`, `nette/schema: BSD-3-Clause`, `osquery: Apache-2.0`, `Mosquitto: BSD-3-Clause`); CI checks that every OR-expression dependency has an entry and prints the elected licence in the notices.
5. **Obligation handling**: Apache-2.0 -> include licence + each `NOTICE`; MIT/BSD/ISC -> keep copyright + permission text; MPL-2.0 -> include licence + offer of covered source for any modified files; GPL/LGPL/AGPL bundled programs -> licence text, written source offer (or source tarball) valid at least 3 years, version-pinned, plus "installation information" if distributed in a consumer/appliance context; Redis/Valkey/image bases -> list pinned digest.
6. **Models**: DMS ships no weights. If it lists models, keep a `models-licences.json` (name, size, SPDX/licence name, URL, MAU limit, naming/notice duty, field-of-use) and surface the class (GREEN/AMBER/RED) in the UI; require the admin to accept the model licence themselves.
7. **Data feeds**: display "This product uses the NVD API but is not endorsed or certified by the NVD."; KEV (CC0) no duty; SIGMA rules keep DRL attribution; MSRC pending legal. Per-customer NVD keys.
8. **Optional bundled/external services** (Keycloak, Kanidm, Samba, Grafana, etc.): never in the default installer; installed from upstream/distro by the admin; DMS docs list their licences; no modification; no linking; DMS code talks to them only over network/CLI/files.
9. **Records and cadence**: archive each release's SBOM + notices with the release tag; re-run the licence scan on dependency bumps (Renovate/Dependabot PRs fail on policy violation); quarterly re-verification of the RED/AMBER list in this report (relicensing events: Zitadel 2025, EMQX 5.9, Vault 1.14.9, Redis 7.4, MinIO maintenance mode).
10. **Legal review triggers**: any AMBER bundled in an installer/appliance; any AGPL component in a hosted offering; any change of repository default licence of a dependency; the first time DMS ships a signed installer containing third-party binaries.
