<#
.SYNOPSIS
  Removes the registration of the DMS Credential Provider (LAB PCs).

.DESCRIPTION
  ###########################################################################################################
  #  LAB PCs ONLY. Removes the COM class and the Credential Providers key of the DMS provider.             #
  #  Files stay on disk. Safe to run any time; the standard Windows sign-in is untouched.                  #
  #  In normal operation the DMS agent does this (identity_logon_uninstall, or automatically after a       #
  #  LogonUI crash loop: crash_unregistered=true).                                                          #
  ###########################################################################################################

  If you cannot sign in at all: start Windows in Safe Mode (only Microsoft providers load) or use the
  Windows recovery command prompt and run:
    reg delete "HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}" /f
    reg delete "HKLM\SOFTWARE\Classes\CLSID\{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}" /f
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string]$Clsid = '{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}',
    [switch]$ConfirmLabPc
)

$ErrorActionPreference = 'Stop'

if (-not $ConfirmLabPc) {
    throw 'Pass -ConfirmLabPc to confirm this is a LAB PC.'
}
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this script from an elevated PowerShell.'
}
if ($Clsid -notmatch '^\{[0-9A-Fa-f]{8}-([0-9A-Fa-f]{4}-){3}[0-9A-Fa-f]{12}\}$') {
    throw "Invalid CLSID '$Clsid'."
}

$providerKey = "HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\$Clsid"
$classKey = "HKLM\SOFTWARE\Classes\CLSID\$Clsid"

if ($PSCmdlet.ShouldProcess($Clsid, 'Unregister DMS Credential Provider')) {
    foreach ($key in @($providerKey, $classKey)) {
        & reg.exe query $key /reg:64 *> $null
        if ($LASTEXITCODE -eq 0) {
            & reg.exe delete $key /f /reg:64 | Out-Null
            Write-Host "Removed $key"
        } else {
            Write-Host "Not present: $key"
        }
    }
}
