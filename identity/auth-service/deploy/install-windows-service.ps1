<#
  Windows service definition for the DMS Authentication Service, for a DMS server that runs on Windows.
  DMS's own deployment runs this script; it is not meant to be run by hand on a workstation.
  The service runs as a dedicated low-privilege account that can read the token file and the TLS files and nothing else.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallDir,        # folder with the published Dms.Identity.AuthService.exe
    [Parameter(Mandatory = $true)][string]$DmsStorageDir,     # the DMS storage folder (holds app\pki\deploy and app\identity)
    [string]$BackendUrl = 'http://127.0.0.1:8000',
    [string]$ServiceName = 'DmsAuthService',
    [string]$ServiceAccount = 'NT SERVICE\DmsAuthService'      # virtual service account, no password to manage
)

$ErrorActionPreference = 'Stop'
$exe = Join-Path $InstallDir 'Dms.Identity.AuthService.exe'
if (-not (Test-Path $exe)) { throw "Not found: $exe" }

$env = @(
    "AuthService__Server__TlsCertificatePath=$DmsStorageDir\app\pki\deploy\fullchain.pem",
    "AuthService__Server__TlsKeyPath=$DmsStorageDir\app\pki\deploy\privkey.pem",
    "AuthService__Backend__BaseUrl=$BackendUrl",
    "AuthService__Backend__TokenFile=$DmsStorageDir\app\identity\service.token"
)

if (-not (Get-Service -Name $ServiceName -ErrorAction SilentlyContinue)) {
    New-Service -Name $ServiceName -BinaryPathName "`"$exe`"" -DisplayName 'DMS Authentication Service' `
        -Description 'Verifies Windows sign-ins against OpenLDAP and aligns Samba AD (part of DMS).' -StartupType Automatic | Out-Null
}

# Per-service environment (REG_MULTI_SZ), so no secret or path lives in a shared place.
Set-ItemProperty -Path "HKLM:\SYSTEM\CurrentControlSet\Services\$ServiceName" -Name Environment -Type MultiString -Value $env

# Restart automatically after a crash: 5 s, 5 s, 30 s; reset the failure counter after a day.
sc.exe failure $ServiceName reset= 86400 actions= restart/5000/restart/5000/restart/30000 | Out-Null
# Also when it stops itself with an error code (the directory watchdog exits with 75 when LDAP calls are stuck).
sc.exe failureflag $ServiceName 1 | Out-Null
sc.exe config $ServiceName obj= $ServiceAccount | Out-Null

# Read-only access to exactly the two folders it needs.
foreach ($dir in @("$DmsStorageDir\app\pki\deploy", "$DmsStorageDir\app\identity")) {
    icacls $dir /grant "${ServiceAccount}:(OI)(CI)R" | Out-Null
}

# Windows Firewall: the PC-facing port only (default 9443). The backend channel is loopback and needs no rule.
if (-not (Get-NetFirewallRule -DisplayName 'DMS Authentication Service' -ErrorAction SilentlyContinue)) {
    New-NetFirewallRule -DisplayName 'DMS Authentication Service' -Direction Inbound -Protocol TCP -LocalPort 9443 -Action Allow | Out-Null
}

Start-Service -Name $ServiceName
Write-Host "Installed and started $ServiceName."
