<#
.SYNOPSIS
  Removes the DMS Windows services, firewall rules and scheduled task created by install.ps1. Keeps your data unless -RemoveData.

.DESCRIPTION
  Without -RemoveData: stops and removes DmsAuthService, DmsWeb, DmsScheduler, DmsQueue and DmsPhp, deletes the "DMS" firewall rules
  and the "DMS TLS reload" task, and stops (but does not remove) the DmsPostgres service. Everything under the install folder
  (repo, shared\.env, shared\storage, shared\backups, pgdata, tools, logs) stays, so running install.ps1 again brings DMS back with the
  same data and the same APP_KEY.

  With -RemoveData: additionally uninstalls the PostgreSQL that install.ps1 put there and DELETES the whole install folder,
  including the database, APP_KEY, the internal CA keys and all backups. This cannot be undone.

.PARAMETER Dir
  Installation folder (default C:\DMS).
.PARAMETER RemoveData
  Also delete all data and the install folder.
.PARAMETER Yes
  Do not ask for confirmation of -RemoveData (for scripts).

.EXAMPLE
  C:\DMS\repo\deploy\windows\uninstall.ps1
.EXAMPLE
  C:\DMS\repo\deploy\windows\uninstall.ps1 -RemoveData
#>
[CmdletBinding()]
param(
    [string]$Dir = 'C:\DMS',
    [switch]$RemoveData,
    [switch]$Yes,
    [switch]$LoadOnly
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$ServiceIds = @('DmsAuthService', 'DmsWeb', 'DmsScheduler', 'DmsQueue', 'DmsPhp')
$FirewallNames = @('DMS Web (HTTP)', 'DMS Web (HTTPS)', 'DMS Authentication Service')
$TaskName = 'DMS TLS reload'

function Write-Step([string]$Text) { Write-Host ''; Write-Host "==> $Text" -ForegroundColor Cyan }
function Write-Info([string]$Text) { Write-Host "    $Text" }

function Assert-Elevated {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($id)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this script as Administrator (right-click Windows PowerShell, Run as administrator).'
    }
}

function Test-SafeInstallDir {
    # Deleting is only allowed for a real DMS folder: absolute, not a drive root or system folder, and carrying install.ps1's marker.
    param([string]$Path)
    if ($Path -notmatch '^[A-Za-z]:\\.+') { return $false }
    $full = $Path.TrimEnd('\')
    foreach ($bad in @($env:SystemRoot, $env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:ProgramData, $env:USERPROFILE)) {
        if ($bad -and ($full -ieq $bad.TrimEnd('\'))) { return $false }
    }
    return (Test-Path -LiteralPath (Join-Path $full '.dms-install'))
}

function Remove-DmsServiceById {
    param([string]$Id, [string]$Root)
    $svc = Get-Service -Name $Id -ErrorAction SilentlyContinue
    if (-not $svc) { return }
    if ($svc.Status -ne 'Stopped') {
        try { Stop-Service -Name $Id -Force -ErrorAction Stop } catch { Write-Info "could not stop $Id cleanly: $($_.Exception.Message)" }
        try { (Get-Service -Name $Id).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(45)) } catch { }
    }
    $wrapper = Join-Path $Root ('services\' + $Id + '.exe')
    if (Test-Path -LiteralPath $wrapper) { & $wrapper uninstall | Out-Null } else { & sc.exe delete $Id | Out-Null }
    Write-Info "removed service $Id"
}

function Invoke-DmsUninstall {
    Assert-Elevated
    $root = $Dir.TrimEnd('\')

    Write-Step 'Stopping and removing DMS services'
    foreach ($id in $ServiceIds) { Remove-DmsServiceById -Id $id -Root $root }

    Write-Step 'Removing firewall rules'
    foreach ($name in $FirewallNames) {
        $rules = Get-NetFirewallRule -DisplayName $name -ErrorAction SilentlyContinue
        if ($rules) { $rules | Remove-NetFirewallRule; Write-Info "removed rule '$name'" }
    }
    Get-NetFirewallRule -Group 'DMS' -ErrorAction SilentlyContinue | Remove-NetFirewallRule

    Write-Step 'Removing the scheduled task'
    if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
        Write-Info "removed task '$TaskName'"
    }

    $pgService = Get-Service -Name 'DmsPostgres' -ErrorAction SilentlyContinue
    if (-not $RemoveData) {
        if ($pgService -and $pgService.Status -ne 'Stopped') {
            Stop-Service -Name 'DmsPostgres' -Force
            Write-Info 'stopped DmsPostgres (still installed; your database is untouched)'
        }
        Write-Host ''
        Write-Host 'DMS services and firewall rules are removed. Your data is kept in:' -ForegroundColor Green
        Write-Host "  $root   (shared\.env, shared\storage, shared\backups, pgdata, repo, tools, logs)"
        Write-Host '  Run install.ps1 again to bring DMS back with the same data. Use -RemoveData to delete everything.'
        return
    }

    if (-not (Test-SafeInstallDir -Path $root)) {
        throw "Refusing to delete '$root': it is not a DMS install folder (missing .dms-install marker) or it is a protected location."
    }
    if (-not $Yes) {
        Write-Host ''
        Write-Host "-RemoveData will permanently delete $root including the database, APP_KEY, the CA keys and every backup." -ForegroundColor Yellow
        $answer = Read-Host 'Type DELETE to continue'
        if ($answer -cne 'DELETE') { Write-Host 'Cancelled. Services and firewall rules were already removed; data is untouched.'; return }
    }

    Write-Step 'Removing PostgreSQL and all DMS data'
    $pgUninstaller = Join-Path $root 'tools\pgsql\uninstall-postgresql.exe'
    if ($pgService -or (Test-Path -LiteralPath $pgUninstaller)) {
        if ($pgService -and $pgService.Status -ne 'Stopped') { Stop-Service -Name 'DmsPostgres' -Force }
        if (Test-Path -LiteralPath $pgUninstaller) {
            $p = Start-Process -FilePath $pgUninstaller -ArgumentList '--mode', 'unattended' -Wait -PassThru
            Write-Info "PostgreSQL uninstaller exit code $($p.ExitCode)"
        }
    }
    # cmd's rd does not follow the storage symbolic link/junction, unlike Remove-Item on Windows PowerShell 5.1.
    & cmd.exe /c rd /s /q "`"$root`""
    if (Test-Path -LiteralPath $root) {
        Write-Host "Some files in $root could not be deleted (in use?). Restart Windows and delete the folder by hand." -ForegroundColor Yellow
    }
    else { Write-Host "Removed $root." -ForegroundColor Green }
}

if ($LoadOnly) { return }

try { Invoke-DmsUninstall }
catch {
    Write-Host ''
    Write-Host "ERROR: $($_.Exception.Message)" -ForegroundColor Red
    if ($PSCommandPath) { exit 1 }
    $global:LASTEXITCODE = 1
    return
}
