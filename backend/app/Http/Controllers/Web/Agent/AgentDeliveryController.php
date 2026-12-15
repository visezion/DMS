<?php

namespace App\Http\Controllers\Web\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentRelease;
use App\Models\Tenant;
use App\Services\Agent\AgentReleaseLinkService;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

class AgentDeliveryController extends Controller
{
    public function downloadAgentRelease(Request $request, string $releaseId)
    {
        $release = $this->signedRelease($request, $releaseId);
        $path = storage_path('app'.DIRECTORY_SEPARATOR.$release->storage_path);
        abort_unless(is_file($path), 404, 'Installer artifact not found');

        return response()->download($path, $release->file_name);
    }

    public function agentInstallScript(Request $request, string $releaseId): Response
    {
        $release = $this->signedRelease($request, $releaseId);
        // A link generated before the trust root existed: the script would install an agent without command keys (it could never run a job).
        abort_if(app(\App\Services\Trust\TrustRootService::class)->active() === null, 409, 'This server has no agent trust root yet, so an agent installed from this link could never run a job. Ask the administrator to create the trust root (Settings, Certificates and trust) and generate the installer again.');
        $publicBaseUrl = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $expiresAt = null;
        $expiresRaw = (string) $request->query('expires_at', '');
        if ($expiresRaw !== '') {
            try {
                $expiresAt = \Carbon\Carbon::parse($expiresRaw);
            } catch (\Throwable) {
                $expiresAt = null;
            }
        }
        $downloadUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.download', $expiresAt ?? now()->addMinutes(30), [
            'releaseId' => $release->id,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $token = (string) $request->query('token');
        $apiBaseUrl = (string) $request->query('api_base_url', rtrim(config('app.url'), '/').'/api/v1');
        $installMode = strtolower((string) $request->query('install_mode', 'silent'));
        if (! in_array($installMode, ['silent', 'gui'], true)) {
            $installMode = 'silent';
        }
        // Part of the signed URL, so it cannot be added by someone who only has the link.
        $labAllowHttp = (string) $request->query('lab_allow_http', '0') === '1';

        $script = <<<'PS1'
$ErrorActionPreference = "Stop"
$ProgressPreference = "SilentlyContinue"
# HTTPS: TLS 1.2, and the server must match its address and chain to the pinned DMS root (a new PC does not trust the DMS CA).
__TLS_PREAMBLE__

$DownloadUrl = "__DOWNLOAD_URL__"
$EnrollmentToken = "__ENROLLMENT_TOKEN__"
$ApiBaseUrl = "__API_BASE_URL__"
$InstallMode = "__INSTALL_MODE__"
$WorkDir = "$env:ProgramData\DMS"
$InstallerPath = Join-Path $WorkDir "__FILE_NAME__"
$ExtractPath = Join-Path $WorkDir "agent"
$TokenFile = Join-Path $WorkDir "enrollment-token.txt"
$ApiFile = Join-Path $WorkDir "api-base-url.txt"
$ExpectedSha256 = "__PACKAGE_SHA256__"
$TrustBundleB64 = "__TRUST_BUNDLE_B64__"
$LabAllowHttp = "__LAB_ALLOW_HTTP__" -eq "1"

# The agent refuses plain HTTP to a remote server (commands and tokens would cross the network unencrypted).
$ApiUri = [Uri]$ApiBaseUrl
$PlainHttpRemote = ($ApiUri.Scheme -eq "http") -and -not $ApiUri.IsLoopback
if ($PlainHttpRemote -and -not $LabAllowHttp) {
    Write-Host ""
    Write-Host "============================================================" -ForegroundColor Red
    Write-Host " DMS AGENT NOT INSTALLED: the server address is plain HTTP" -ForegroundColor Red
    Write-Host "   $ApiBaseUrl" -ForegroundColor Red
    Write-Host " The DMS agent refuses plain HTTP so that commands and tokens" -ForegroundColor Red
    Write-Host " are never sent unencrypted. It would install but never connect." -ForegroundColor Red
    Write-Host " Fix: use an https:// server address (Settings > Certificates" -ForegroundColor Red
    Write-Host " and trust), or for a LAB ONLY generate the installer again with" -ForegroundColor Red
    Write-Host " 'Lab only: allow plain HTTP' ticked." -ForegroundColor Red
    Write-Host "============================================================" -ForegroundColor Red
    Write-Host ""
    throw "Plain HTTP server address without the lab-only override; nothing was installed."
}

function Test-DmsAdmin {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

if (-not (Test-DmsAdmin)) {
    if ([string]::IsNullOrWhiteSpace($PSCommandPath)) {
        throw "Administrator rights are required. Save this script to disk and run it again so Windows can prompt for elevation."
    }

    Start-Process -FilePath "powershell.exe" -Verb RunAs -ArgumentList @(
        "-NoProfile",
        "-ExecutionPolicy", "Bypass",
        "-File", "`"$PSCommandPath`""
    )
    exit 0
}

New-Item -ItemType Directory -Force -Path $WorkDir | Out-Null
$StartedAt = Get-Date
$InnerText = ""
# A log of every run (no secrets are printed), so a failure can be read after the window closed.
$LogDir = Join-Path $WorkDir "Diagnostics"
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
$LogFile = Join-Path $LogDir ("agent-install-" + $StartedAt.ToString("yyyyMMdd-HHmmss") + ".log")
try { Start-Transcript -Path $LogFile -Force | Out-Null } catch { }

# What Microsoft Defender blocked during this install (or in DMS files during the last day). Read-only: nothing is changed or excluded.
function Show-DmsDefenderBlocks {
    try { $detections = @(Get-MpThreatDetection -ErrorAction Stop) } catch { return $false }
    $hits = @($detections | Where-Object {
        $files = ($_.Resources -join ";")
        ($_.InitialDetectionTime -ge $StartedAt.AddMinutes(-2)) -or (($_.InitialDetectionTime -ge $StartedAt.AddDays(-1)) -and ($files -match "(?i)\\DMS|Dms\.Agent|dms-agent|install-dms-agent"))
    })
    if ($hits.Count -eq 0) { return $false }
    Write-Host ""
    Write-Host " Microsoft Defender blocked part of the DMS agent:" -ForegroundColor Red
    foreach ($hit in $hits) {
        $threat = $null
        try { $threat = (Get-MpThreat -ThreatID $hit.ThreatID -ErrorAction Stop | Select-Object -First 1).ThreatName } catch { }
        if (-not $threat) { $threat = "Threat " + $hit.ThreatID }
        Write-Host ("   " + $threat + "  (" + $hit.InitialDetectionTime + ")") -ForegroundColor Red
        foreach ($resource in @($hit.Resources)) { Write-Host ("     " + $resource) -ForegroundColor Red }
    }
    Write-Host " Send these lines to your DMS administrator. Do not switch Defender off." -ForegroundColor Red
    return $true
}

# Smart App Control state: "On", "Evaluation", "Off", or $null when Windows does not have it. Read-only.
function Get-DmsSmartAppControlState {
    $value = $null
    try { $value = [string](Get-MpComputerStatus -ErrorAction Stop).SmartAppControlState } catch { }
    if (-not $value) {
        try {
            $state = (Get-ItemProperty "HKLM:\SYSTEM\CurrentControlSet\Control\CI\Policy" -ErrorAction Stop).VerifiedAndReputablePolicyState
            $value = @{ 0 = "Off"; 1 = "On"; 2 = "Evaluation" }[[int]$state]
        } catch { }
    }
    if ($value -match "(?i)^eval") { return "Evaluation" }
    if ($value -match "(?i)^on$") { return "On" }
    if ($value -match "(?i)^off$") { return "Off" }
    return $null
}

# Which Windows App Control policy refused to start the agent, from the Code Integrity log and the Smart App Control state.
# Read-only: no policy is changed or removed here; the lines say what an administrator can do.
function Show-DmsAppControlBlock {
    $sac = Get-DmsSmartAppControlState
    $policyName = $null
    $policyId = $null
    try {
        $events = @(Get-WinEvent -LogName "Microsoft-Windows-CodeIntegrity/Operational" -MaxEvents 300 -ErrorAction Stop |
            Where-Object { $_.Id -in 3077, 3033 -and $_.TimeCreated -ge $StartedAt.AddMinutes(-2) -and $_.Message -match "(?i)Dms\.Agent" })
        foreach ($event in $events) {
            $fields = @{}
            foreach ($data in ([xml]$event.ToXml()).Event.EventData.Data) { $fields[[string]$data.Name] = [string]$data.'#text' }
            $nameKey = @($fields.Keys | Where-Object { $_ -match "(?i)^Policy.?Name(Buffer)?$" }) | Select-Object -First 1
            $idKey = @($fields.Keys | Where-Object { $_ -match "(?i)^Policy.?(ID|GUID)(Buffer)?$" }) | Select-Object -First 1
            if ($nameKey -and $fields[$nameKey]) { $policyName = $fields[$nameKey] }
            if ($idKey -and $fields[$idKey]) { $policyId = $fields[$idKey] }
            if (-not $policyId -and $event.Message -match "\{([0-9A-Fa-f\-]{36})\}") { $policyId = $Matches[1] }
            if ($policyName -or $policyId) { break }
        }
    } catch { }

    Write-Host ""
    Write-Host " Windows App Control refused to start the DMS agent." -ForegroundColor Red
    if ($policyName -or $policyId) { Write-Host (" Blocking policy: " + $policyName + " " + $policyId) -ForegroundColor Red }
    if ($sac) { Write-Host (" Smart App Control: " + $sac) -ForegroundColor Red }
    if (($policyName -match "(?i)^DMS App Control") -or ($policyId -match "(?i)6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac0[12]")) {
        Write-Host " This is a DMS App Control (lockdown) policy, probably left by an earlier DMS server." -ForegroundColor Red
        Write-Host " Switch App Control off for this PC in the DMS that set it, or an administrator removes it:" -ForegroundColor Red
        Write-Host ("   CiTool --remove-policy `"{" + ($policyId -replace "[{}]", "") + "}`"   then restart Windows and run this installer again.") -ForegroundColor Red
    }
    elseif (($policyName -match "(?i)VerifiedAndReputable") -or ($sac -eq "On")) {
        Write-Host " This is Smart App Control: it starts only programs signed by a publicly trusted publisher, and the DMS agent is" -ForegroundColor Red
        Write-Host " not signed that way. Windows offers no exception for single programs. On a managed PC Smart App Control is" -ForegroundColor Red
        Write-Host " normally off; switching it off (Windows Security, App and browser control) is a decision for the PC's owner." -ForegroundColor Red
    }
    else {
        Write-Host " This policy belongs to the organization or another tool. Ask whoever manages it to allow the folder" -ForegroundColor Red
        Write-Host "   C:\Program Files\DMS Agent\" -ForegroundColor Red
        Write-Host " (for example with a supplemental policy), then run this installer again." -ForegroundColor Red
    }
}

try {
    # Smart App Control starts only publicly signed or reputable programs and has no exception for single programs: with it on, the
    # unsigned DMS agent cannot run. Stop before anything on this PC is changed (an installed agent is not stopped or removed).
    $SmartAppControl = Get-DmsSmartAppControlState
    if ($SmartAppControl -eq "On") {
        throw ("Smart App Control is on, and it blocks the DMS agent (Windows offers no exception for single programs). Nothing was installed and no running agent was stopped; only this log was written. " +
            "To install: Windows Security, App and browser control, Smart App Control settings, Off (Windows cannot switch it on again without a reinstall; " +
            "a managed PC uses the organization's App Control policy instead). Then run this installer again.")
    }
    if ($SmartAppControl -eq "Evaluation") {
        Write-Host ""
        Write-Host "============================================================" -ForegroundColor Yellow
        Write-Host " Smart App Control is in evaluation on this PC." -ForegroundColor Yellow
        Write-Host " Windows may switch it on later by itself; from the next restart it would then block the" -ForegroundColor Yellow
        Write-Host " DMS agent and the PC would stop reporting. To avoid that, switch it off now:" -ForegroundColor Yellow
        Write-Host " Windows Security, App and browser control, Smart App Control settings, Off." -ForegroundColor Yellow
        Write-Host "============================================================" -ForegroundColor Yellow
        Write-Host ""
    }
if ($PlainHttpRemote -and $LabAllowHttp) {
    Write-Host ""
    Write-Host "============================================================" -ForegroundColor Yellow
    Write-Host " LAB ONLY: plain HTTP to $ApiBaseUrl is allowed on this PC." -ForegroundColor Yellow
    Write-Host " Commands and tokens are NOT encrypted on the network." -ForegroundColor Yellow
    Write-Host " The dashboard flags this device. Do not use in production." -ForegroundColor Yellow
    Write-Host "============================================================" -ForegroundColor Yellow
    Write-Host ""
    [Environment]::SetEnvironmentVariable("DMS_ALLOW_INSECURE_HTTP", "true", "Machine")
}
[Environment]::SetEnvironmentVariable("DMS_API_BASE_URL", $ApiBaseUrl, "Machine")
[Environment]::SetEnvironmentVariable("DMS_ENROLLMENT_TOKEN", $EnrollmentToken, "Machine")
Set-Content -Path $TokenFile -Value $EnrollmentToken -Encoding UTF8
Set-Content -Path $ApiFile -Value $ApiBaseUrl -Encoding UTF8

if (-not [string]::IsNullOrWhiteSpace($TrustBundleB64)) {
    # Pinned trust root (and internal CA) for the agent: trust-bundle.json in the data folder (dms.trust.v1).
    [System.IO.File]::WriteAllBytes((Join-Path $WorkDir "trust-bundle.json"), [Convert]::FromBase64String($TrustBundleB64))
}

Invoke-WebRequest -Uri $DownloadUrl -OutFile $InstallerPath

if (-not [string]::IsNullOrWhiteSpace($ExpectedSha256)) {
    $ActualSha256 = (Get-FileHash -Path $InstallerPath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($ActualSha256 -ne $ExpectedSha256.ToLowerInvariant()) {
        Remove-Item -Path $InstallerPath -Force -ErrorAction SilentlyContinue
        throw "Installer SHA-256 mismatch (expected $ExpectedSha256, got $ActualSha256). Aborting."
    }
}

$InstallMode = $InstallMode.Trim().ToLowerInvariant()
if ($InstallMode -ne "gui" -and $InstallMode -ne "silent") {
    $InstallMode = "silent"
}

$ext = [System.IO.Path]::GetExtension($InstallerPath).ToLowerInvariant()
if ($ext -eq ".msi") {
    if ($InstallMode -eq "gui") {
        Start-Process -FilePath "msiexec.exe" -Wait -ArgumentList "/i `"$InstallerPath`" /norestart"
    }
    else {
        Start-Process -FilePath "msiexec.exe" -Wait -ArgumentList "/i `"$InstallerPath`" /qn /norestart"
    }
}
elseif ($ext -eq ".exe") {
    if ($InstallMode -eq "gui") {
        Start-Process -FilePath $InstallerPath -Wait
    }
    else {
        Start-Process -FilePath $InstallerPath -Wait -ArgumentList "/quiet /norestart"
    }
}
elseif ($ext -eq ".zip") {
    New-Item -ItemType Directory -Force -Path $ExtractPath | Out-Null
    Expand-Archive -Path $InstallerPath -DestinationPath $ExtractPath -Force
    # An antivirus can remove files right after they are unpacked: check before installing.
    if (-not (Get-ChildItem -Path $ExtractPath -Recurse -Filter "Dms.Agent.Service.exe" -ErrorAction SilentlyContinue | Select-Object -First 1)) {
        throw "The agent files are incomplete after unpacking (Dms.Agent.Service.exe is missing)."
    }
    $installScript = Join-Path $ExtractPath "installer\\windows-service-install.ps1"
    if (Test-Path $installScript) {
        # The output of the service install goes to the screen and into the log, and is kept to explain a failure.
        $previousPreference = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        $innerLines = @(powershell -NoProfile -ExecutionPolicy Bypass -File $installScript 2>&1 | ForEach-Object { $line = [string]$_; Write-Host $line; $line })
        $innerExit = $LASTEXITCODE
        $ErrorActionPreference = $previousPreference
        if ($innerExit -ne 0) {
            $InnerText = $innerLines -join " "
            throw "The agent service installation failed (exit code $innerExit). The lines above say why."
        }
    }
    else {
        throw "Installer zip does not contain installer\\windows-service-install.ps1"
    }
}
else {
    throw "Unsupported installer type: $ext"
}

Write-Host "DMS agent installer completed."
try { Stop-Transcript | Out-Null } catch { }
}
catch {
    Write-Host ""
    Write-Host "============================================================" -ForegroundColor Red
    Write-Host " DMS AGENT NOT INSTALLED" -ForegroundColor Red
    Write-Host (" " + $_.Exception.Message) -ForegroundColor Red
    $blocked = Show-DmsDefenderBlocks
    if (($_.Exception.Message + " " + $InnerText) -match "(?i)Application Control|0x800711C7|Device Guard") {
        Show-DmsAppControlBlock
        $blocked = $true
    }
    if (-not $blocked -and ($_.Exception.Message -match "(?i)virus|unwanted software|0x800700E1|missing")) {
        Write-Host " An antivirus may have blocked the agent files. Check its protection history." -ForegroundColor Red
    }
    Write-Host (" Log: " + $LogFile) -ForegroundColor Red
    Write-Host "============================================================" -ForegroundColor Red
    try { Stop-Transcript | Out-Null } catch { }
    # Keep the elevated window open so the reason can be read; never wait in an unattended run.
    if ([Environment]::UserInteractive -and -not ([Environment]::GetCommandLineArgs() -match "(?i)^-NonInteractive$")) {
        Read-Host " Press Enter to close" | Out-Null
    }
    exit 1
}
PS1;

        $script = str_replace(
            ['__DOWNLOAD_URL__', '__ENROLLMENT_TOKEN__', '__API_BASE_URL__', '__INSTALL_MODE__', '__FILE_NAME__', '__PACKAGE_SHA256__', '__TRUST_BUNDLE_B64__', '__LAB_ALLOW_HTTP__', '__TLS_PREAMBLE__'],
            [
                $downloadUrl, $token, $apiBaseUrl, $installMode, $release->file_name,
                strtolower((string) $release->sha256),
                ($trustBundle = app(\App\Services\Trust\TrustRootService::class)->trustBundle()) !== null
                    ? base64_encode((string) json_encode($trustBundle, JSON_UNESCAPED_SLASHES))
                    : '',
                $labAllowHttp ? '1' : '0',
                app(\App\Services\Agent\InstallerTls::class)->preamble(),
            ],
            $script
        );

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="install-dms-agent.ps1"',
        ]);
    }

    public function agentInstallLauncher(Request $request, string $releaseId): Response
    {
        $release = $this->signedRelease($request, $releaseId);
        $publicBaseUrl = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $installMode = strtolower((string) $request->query('install_mode', 'silent'));
        if (! in_array($installMode, ['silent', 'gui'], true)) {
            $installMode = 'silent';
        }
        $scriptUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.script', now()->addMinutes(30), [
            'releaseId' => $release->id,
            'token' => (string) $request->query('token'),
            'api_base_url' => (string) $request->query('api_base_url', rtrim(config('app.url'), '/').'/api/v1'),
            'install_mode' => $installMode,
            'lab_allow_http' => (string) $request->query('lab_allow_http', '0') === '1' ? 1 : 0,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $launcher = app(AgentReleaseLinkService::class)->buildAgentInstallLauncherScript($scriptUrl, app(\App\Services\Agent\InstallerTls::class)->preamble());

        return response($launcher, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="install-dms-agent.cmd"',
        ]);
    }

    /**
     * Signed (unauthenticated) agent delivery links: the signature protects the URL, the release decides the tenant.
     * The release is looked up as platform, then the request acts for the release's own tenant (if it has one).
     */
    private function signedRelease(Request $request, string $releaseId): AgentRelease
    {
        $release = Tenancy::runAsPlatform(fn () => AgentRelease::query()->findOrFail($releaseId));
        $this->assertSignedReleaseTenantScope($request, $release);
        if (! empty($release->tenant_id)) {
            app(TenantContext::class)->setTenantId((string) $release->tenant_id);
        }

        return $release;
    }

    private function assertSignedReleaseTenantScope(Request $request, AgentRelease $release): void
    {
        if ((bool) config('dms.standalone_mode', true)) {
            return;
        }

        $expected = app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release);
        $provided = trim((string) $request->query('tenant', ''));

        // Backward compatibility for existing platform links generated before tenant signing.
        if ($provided === '') {
            abort_if($expected !== 'platform', 403, 'Tenant-scoped release link is invalid or expired.');
            return;
        }

        abort_unless(hash_equals($expected, $provided), 403, 'Tenant-scoped release link is invalid or expired.');
    }
}
