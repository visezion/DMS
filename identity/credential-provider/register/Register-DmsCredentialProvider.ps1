<#
.SYNOPSIS
  Registers the DMS Credential Provider on a LAB PC.

.DESCRIPTION
  ###########################################################################################################
  #  WARNING - LAB PCs ONLY.  NEVER RUN THIS ON A PERSONAL WORKSTATION OR A PRODUCTION MACHINE.            #
  #                                                                                                         #
  #  This adds a COM class and a key under                                                                  #
  #    HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers                   #
  #  and the same for the filter (key "Credential Provider Filters"). The filter only acts when config.json  #
  #  has "university_only": true, and never in Safe Mode or in remote sessions.                             #
  #  which makes LogonUI load DmsCredentialProvider.dll on the next sign-in / lock screen.                   #
  #  Take a VM checkpoint first. The standard Windows tile is NOT hidden, and Unregister-DmsCredentialProvider.ps1 #
  #  or Safe Mode removes the provider again.                                                               #
  #                                                                                                         #
  #  In normal operation the DMS agent (identity_logon_install job) does this, not a person.                #
  ###########################################################################################################

  Safety checks (all must pass unless explicitly overridden):
    * -ConfirmLabPc must be passed.
    * The machine must look like a virtual machine (override: -AllowPhysicalMachine).
    * The service DmsLogonService must be running and the pipe \\.\pipe\DmsLogon.v1 must exist (override: -SkipServiceCheck).
    * The DLL must exist and be a 64-bit PE file.
  The previous state of the four registry keys is exported to %ProgramData%\DMS\Identity\backup before anything is changed.

.PARAMETER DllPath
  Full path of DmsCredentialProvider.dll (default: %ProgramFiles%\DMS\Identity\DmsCredentialProvider.dll).

.PARAMETER Clsid
  The provider CLSID (default: the value in src\Clsid.h).

.PARAMETER FilterClsid
  The credential provider filter CLSID (default: the value in src\Clsid.h).

.EXAMPLE
  .\Register-DmsCredentialProvider.ps1 -ConfirmLabPc
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string]$DllPath = (Join-Path $env:ProgramFiles 'DMS\Identity\DmsCredentialProvider.dll'),
    [string]$Clsid = '{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}',
    [string]$FilterClsid = '{E2BE36B5-6890-4C18-942E-6A6E58BA606F}',
    [switch]$ConfirmLabPc,
    [switch]$AllowPhysicalMachine,
    [switch]$SkipServiceCheck
)

$ErrorActionPreference = 'Stop'

if (-not $ConfirmLabPc) {
    throw 'Refusing to run: pass -ConfirmLabPc to confirm this is a LAB PC (a VM with a checkpoint). Read the warning at the top of this script.'
}
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this script from an elevated PowerShell.'
}
foreach ($id in @($Clsid, $FilterClsid)) {
    if ($id -notmatch '^\{[0-9A-Fa-f]{8}-([0-9A-Fa-f]{4}-){3}[0-9A-Fa-f]{12}\}$') {
        throw "Invalid CLSID '$id'."
    }
}

$model = (Get-CimInstance Win32_ComputerSystem).Model
$manufacturer = (Get-CimInstance Win32_ComputerSystem).Manufacturer
$looksVirtual = ("$manufacturer $model") -match 'Virtual|VMware|KVM|QEMU|Xen|Hyper-V|VirtualBox|Parallels|Bochs'
if (-not $looksVirtual -and -not $AllowPhysicalMachine) {
    throw "This machine ('$manufacturer $model') does not look like a virtual machine. Refusing. Use -AllowPhysicalMachine only on a dedicated lab PC."
}

if (-not (Test-Path -LiteralPath $DllPath -PathType Leaf)) { throw "DLL not found: $DllPath" }
$bytes = [IO.File]::ReadAllBytes($DllPath)
$peOffset = [BitConverter]::ToInt32($bytes, 0x3C)
$machine = [BitConverter]::ToUInt16($bytes, $peOffset + 4)
if ($bytes[0] -ne 0x4D -or $bytes[1] -ne 0x5A -or $machine -ne 0x8664) { throw "$DllPath is not a 64-bit (x64) DLL." }

if (-not $SkipServiceCheck) {
    $service = Get-Service -Name 'DmsLogonService' -ErrorAction SilentlyContinue
    if (-not $service -or $service.Status -ne 'Running') { throw 'The DmsLogonService service is not running. Start it first (or use -SkipServiceCheck).' }
    if (-not (Test-Path '\\.\pipe\DmsLogon.v1')) { throw 'The pipe \\.\pipe\DmsLogon.v1 does not exist yet.' }
}

$classKey = "HKLM\SOFTWARE\Classes\CLSID\$Clsid"
$providerKey = "HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\$Clsid"
$filterClassKey = "HKLM\SOFTWARE\Classes\CLSID\$FilterClsid"
$filterKey = "HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Provider Filters\$FilterClsid"

$backupDir = Join-Path $env:ProgramData 'DMS\Identity\backup'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
foreach ($key in @($classKey, $providerKey, $filterClassKey, $filterKey)) {
    $file = Join-Path $backupDir ("{0}-{1}.reg" -f $stamp, ($key -replace '[\\: ]', '_'))
    & reg.exe query $key *> $null
    if ($LASTEXITCODE -eq 0) { & reg.exe export $key $file /y | Out-Null }
}

if ($PSCmdlet.ShouldProcess($Clsid, 'Register DMS Credential Provider')) {
    & reg.exe add "$classKey" /ve /d 'DMS Credential Provider' /f /reg:64 | Out-Null
    & reg.exe add "$classKey\InprocServer32" /ve /d $DllPath /f /reg:64 | Out-Null
    & reg.exe add "$classKey\InprocServer32" /v ThreadingModel /d Apartment /f /reg:64 | Out-Null
    & reg.exe add "$providerKey" /ve /d 'DMS Credential Provider' /f /reg:64 | Out-Null
    & reg.exe add "$filterClassKey" /ve /d 'DMS Credential Provider Filter' /f /reg:64 | Out-Null
    & reg.exe add "$filterClassKey\InprocServer32" /ve /d $DllPath /f /reg:64 | Out-Null
    & reg.exe add "$filterClassKey\InprocServer32" /v ThreadingModel /d Apartment /f /reg:64 | Out-Null
    & reg.exe add "$filterKey" /ve /d 'DMS Credential Provider Filter' /f /reg:64 | Out-Null
    Write-Host "Registered $Clsid -> $DllPath"
    Write-Host "Registered filter $FilterClsid -> $DllPath (acts only with university_only=true in config.json)"
    Write-Host 'Lock the screen (Win+L) or sign out to see the "University sign-in" tile. The standard Windows tile is still there.'
    Write-Host 'To remove: .\Unregister-DmsCredentialProvider.ps1 -ConfirmLabPc'
}
