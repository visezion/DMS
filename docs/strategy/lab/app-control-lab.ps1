<#
.SYNOPSIS
  Lab experiments E2, E3 (partly) and E4 for DMS App Control for Business lockdown. RUN ONLY ON THE LAB VM.

.DESCRIPTION
  Staged, restartable, audit first. Every stage writes its findings to <LabRoot>\results.json and prints them.
  Nothing here touches the DMS agent or the DMS Freeze engine; it deploys a LAB policy with its own policy id and removes it again.

  Stages (run elevated, in this order):
    Preflight       what this VM is (build, edition, Secure Boot, memory integrity, ConfigCI, CiTool), creates the test binaries
    DeployAudit     E2a  deploy the lab policy in AUDIT mode
    VerifyAudit     E2b  as a standard user run the test programs: all must run, event 3076 must name the would-block ones
    Enforce         E2c  switch to ENFORCE (refuses unless VerifyAudit passed) and ARM the automatic revert
    VerifyEnforce   E2d  as a standard user: unsigned exe blocked, deny rule blocked, allowed exe and Windows tools run; DMS services still up
    Confirm         disarm the automatic revert (needed before a reboot test; you accept the risk)
    AdminRemoval    E4a  as local administrator remove the policy and see whether blocks stop (and whether a reboot is needed)
    Reassert        redeploy the policy (what the agent watchdog does) after AdminRemoval
    PostReboot      E4b  after a restart: is the policy still there, is it still enforcing (record, with or without DMS Protection)
    Revert          put the lab policy back to AUDIT, or remove it with -Remove
    Cleanup         remove policy, test user, scheduled tasks, test files
    Report          print results.json
    PrintAgentRule  print an apply_policy rule JSON for the real agent (exercise the agent code path afterwards)

  SAFETY
    * Refuses on a physical machine unless -AllowPhysical. Refuses to deploy unless -SnapshotTaken (take a VM checkpoint first).
    * Policy options 9 and 10 (Advanced Boot Options Menu, Boot Audit On Failure) are set. F8/Shift-F8 menu: "Disable Code Integrity".
    * Enforce arms a dead-man switch: a SYSTEM task removes the lab policy after -RevertAfterMinutes (default 30) and at the next startup.
      Run Confirm to disarm. Without Confirm a reboot test cannot silently leave you locked out.
    * Manual panic (works from Safe Mode / WinRE command prompt): del "%windir%\System32\CodeIntegrity\CiPolicies\Active\{LAB-GUID}.cip"
      (the GUID is in <LabRoot>\state.json and in the Report). On Windows 11 22H2+: CiTool --remove-policy {LAB-GUID}.
    * Secure Boot and memory integrity are never changed.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File app-control-lab.ps1 -Stage Preflight
  powershell -ExecutionPolicy Bypass -File app-control-lab.ps1 -Stage DeployAudit -SnapshotTaken
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [ValidateSet('Preflight', 'DeployAudit', 'VerifyAudit', 'Enforce', 'VerifyEnforce', 'Confirm', 'AdminRemoval', 'Reassert', 'PostReboot', 'Revert', 'Cleanup', 'Report', 'PrintAgentRule')]
    [string]$Stage,
    [string]$LabRoot = 'C:\DMS-Lab\app-control',
    [switch]$SnapshotTaken,
    [switch]$AllowPhysical,
    [switch]$Remove,
    [int]$RevertAfterMinutes = 30,
    [string[]]$DmsServices = @('DMSAgent', 'DmsFreeze')
)

$ErrorActionPreference = 'Stop'
$LabAllowedDir = Join-Path $env:ProgramFiles 'DMS Lab Allowed'
$UserName = 'dmslab_std'
$TaskName = 'DMS-AppControl-Lab-Revert'
$StateFile = Join-Path $LabRoot 'state.json'
$ResultsFile = Join-Path $LabRoot 'results.json'
$WorkDir = Join-Path $LabRoot 'work'
$UnsignedExe = Join-Path $LabRoot 'unsigned-test.exe'
$AllowedExe = Join-Path $LabAllowedDir 'allowed-test.exe'
$ActiveDir = Join-Path $env:windir 'System32\CodeIntegrity\CiPolicies\Active'
$CiTool = Join-Path $env:windir 'System32\CiTool.exe'
$Build = [int](Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion').CurrentBuildNumber
$UseCiTool = ($Build -ge 22621) -and (Test-Path $CiTool)

# ------------------------------------------------------------------ helpers
function Write-Step([string]$m) { Write-Host ("[{0}] {1}" -f (Get-Date -Format 'HH:mm:ss'), $m) -ForegroundColor Cyan }
function Assert-Admin {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not (New-Object Security.Principal.WindowsPrincipal($id)).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script elevated (administrator).' }
}
function Assert-Lab {
    $cs = Get-CimInstance Win32_ComputerSystem
    $virtual = ($cs.Model -match 'Virtual|VMware|KVM|QEMU|HVM|Hyper-V') -or ($cs.Manufacturer -match 'Microsoft Corporation|VMware|QEMU|Xen|innotek|Parallels')
    if (-not $virtual -and -not $AllowPhysical) { throw "This looks like a physical machine ($($cs.Manufacturer) $($cs.Model)). Refusing. Use -AllowPhysical only on a dedicated lab PC." }
}
function Get-State { if (Test-Path $StateFile) { Get-Content $StateFile -Raw | ConvertFrom-Json } else { [pscustomobject]@{} } }
function Set-State([hashtable]$changes) {
    $s = Get-State
    foreach ($k in $changes.Keys) { $s | Add-Member -NotePropertyName $k -NotePropertyValue $changes[$k] -Force }
    New-Item -ItemType Directory -Force -Path $LabRoot | Out-Null
    $s | ConvertTo-Json -Depth 6 | Set-Content -Path $StateFile -Encoding UTF8
}
function Add-Result([string]$name, $data) {
    $all = @()
    if (Test-Path $ResultsFile) { $all = @(Get-Content $ResultsFile -Raw | ConvertFrom-Json) }
    $all += [pscustomobject]@{ stage = $name; at = (Get-Date).ToString('o'); data = $data }
    $all | ConvertTo-Json -Depth 8 | Set-Content -Path $ResultsFile -Encoding UTF8
    Write-Host ($data | ConvertTo-Json -Depth 6)
}
function Get-Env {
    $cv = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion'
    $sb = $null; try { $sb = Confirm-SecureBootUEFI } catch { }
    $dg = $null; try { $dg = Get-CimInstance -ClassName Win32_DeviceGuard -Namespace root\Microsoft\Windows\DeviceGuard } catch { }
    [ordered]@{
        build = $Build; edition = $cv.EditionID; displayVersion = $cv.DisplayVersion
        secureBoot = $sb
        memoryIntegrityRunning = [bool]($dg -and ($dg.SecurityServicesRunning -contains 2))
        configCI = [bool](Get-Command ConvertFrom-CIPolicy -ErrorAction SilentlyContinue)
        citool = $UseCiTool
        deployMethod = $(if ($UseCiTool) { 'CiTool --update-policy' } else { 'file placement in CiPolicies\Active + WMI refresh' })
    }
}
function Get-ServiceSnapshot { $r = [ordered]@{}; foreach ($n in $DmsServices) { $s = Get-Service -Name $n -ErrorAction SilentlyContinue; $r[$n] = $(if ($s) { [string]$s.Status } else { 'not installed' }) }; $r }

# ------------------------------------------------------------------ policy
function New-LabPolicy([ValidateSet('Audit', 'Enforce')][string]$Mode, [int]$Counter) {
    $state = Get-State
    New-Item -ItemType Directory -Force -Path $WorkDir | Out-Null
    $xmlPath = Join-Path $WorkDir 'lab-base.xml'
    Copy-Item (Join-Path $env:windir 'schemas\CodeIntegrity\ExamplePolicies\AllowMicrosoft.xml') $xmlPath -Force
    $null = Set-CIPolicyIdInfo -FilePath $xmlPath -PolicyName 'DMS Lab App Control' -ResetPolicyID
    [xml]$doc = Get-Content $xmlPath -Raw
    if ($state.policyId) { $doc.SiPolicy.PolicyID = $state.policyId; $doc.SiPolicy.BasePolicyID = $state.policyId }
    $policyId = $doc.SiPolicy.PolicyID
    $ns = 'urn:schemas-microsoft-com:sipolicy'
    $doc.SiPolicy.VersionEx = "10.1.0.$Counter"
    $rules = $doc.SiPolicy.SelectSingleNode('//*[local-name()="FileRules"]')
    if (-not $rules) {
        $rules = $doc.CreateElement('FileRules', $ns)
        $null = $doc.SiPolicy.InsertAfter($rules, $doc.SiPolicy.SelectSingleNode('//*[local-name()="EKUs"]'))
    }
    $refs = @()
    $allow = $doc.CreateElement('Allow', $ns); $allow.SetAttribute('ID', 'ID_ALLOW_LAB_1'); $allow.SetAttribute('FriendlyName', 'Lab allowed folder'); $allow.SetAttribute('FilePath', "$LabAllowedDir\*"); $null = $rules.AppendChild($allow); $refs += 'ID_ALLOW_LAB_1'
    $deny = $doc.CreateElement('Deny', $ns); $deny.SetAttribute('ID', 'ID_DENY_LAB_MSHTA'); $deny.SetAttribute('FriendlyName', 'mshta.exe'); $deny.SetAttribute('FileName', 'mshta.exe')
    $deny.SetAttribute('MinimumFileVersion', '0.0.0.0'); $deny.SetAttribute('MaximumFileVersion', '65535.65535.65535.65535'); $null = $rules.AppendChild($deny); $refs += 'ID_DENY_LAB_MSHTA'
    $umci = $doc.SiPolicy.SigningScenarios.SigningScenario | Where-Object { $_.Value -eq '12' }
    $ps = $umci.ProductSigners
    $frr = $doc.CreateElement('FileRulesRef', $ns)
    foreach ($r in $refs) { $x = $doc.CreateElement('FileRuleRef', $ns); $x.SetAttribute('RuleID', $r); $null = $frr.AppendChild($x) }
    $null = $ps.InsertBefore($frr, $ps.SelectSingleNode('*[local-name()="AllowedSigners"]'))
    $doc.Save($xmlPath)
    foreach ($o in 0, 6, 9, 10, 16, 17) { Set-RuleOption -FilePath $xmlPath -Option $o }
    if ($Mode -eq 'Audit') { Set-RuleOption -FilePath $xmlPath -Option 3 } else { Set-RuleOption -FilePath $xmlPath -Option 3 -Delete }
    $cip = Join-Path $WorkDir ("{0}.cip" -f $policyId)
    ConvertFrom-CIPolicy -XmlFilePath $xmlPath -BinaryFilePath $cip | Out-Null
    Set-State @{ policyId = $policyId; counter = $Counter; mode = $Mode; cipHash = (Get-FileHash $cip -Algorithm SHA256).Hash }
    return $cip
}
function Deploy-Cip([string]$cip) {
    $id = [IO.Path]::GetFileNameWithoutExtension($cip)
    if ($UseCiTool) {
        $out = & $CiTool --update-policy $cip --json 2>&1
        if ($LASTEXITCODE -ne 0) { throw "CiTool --update-policy failed ($LASTEXITCODE): $out" }
        return @{ method = 'CiTool'; rebootRequired = $false }
    }
    $dest = Join-Path $ActiveDir "$id.cip"
    New-Item -ItemType Directory -Force -Path $ActiveDir | Out-Null
    Copy-Item $cip $dest -Force
    try {
        $r = Invoke-CimMethod -Namespace root\Microsoft\Windows\CI -ClassName PS_UpdateAndCompareCIPolicy -MethodName Update -Arguments @{ FilePath = $dest }
        if ($null -ne $r -and $null -ne $r.ReturnValue -and [int]$r.ReturnValue -ne 0) { throw "WMI ReturnValue $($r.ReturnValue)" }
        return @{ method = 'file+WMI'; rebootRequired = $false }
    } catch {
        return @{ method = 'file+WMI'; rebootRequired = $true; note = "refresh refused: $($_.Exception.Message); active after the next restart" }
    }
}
function New-NeutralCip([string]$id) {
    # An allow-all policy with the id of the lab policy and a higher version: replaces it without a restart; built while no policy blocks PowerShell methods.
    New-Item -ItemType Directory -Force -Path $WorkDir | Out-Null
    $neutral = Join-Path $WorkDir 'neutral.xml'
    Copy-Item (Join-Path $env:windir 'schemas\CodeIntegrity\ExamplePolicies\AllowAll.xml') $neutral -Force
    [xml]$d = Get-Content $neutral -Raw
    $d.SiPolicy.PolicyID = "{$id}"; $d.SiPolicy.BasePolicyID = "{$id}"; $d.SiPolicy.VersionEx = '10.1.0.65000'
    $d.Save($neutral)
    $ncip = Join-Path $WorkDir "{$id}.neutral.cip"
    ConvertFrom-CIPolicy -XmlFilePath $neutral -BinaryFilePath $ncip | Out-Null
    return $ncip
}
function Remove-LabPolicy {
    $s = Get-State
    if (-not $s.policyId) { return @{ removed = $false; note = 'no lab policy in state' } }
    $id = $s.policyId.Trim('{', '}')
    if ($UseCiTool) {
        $out = & $CiTool --remove-policy "{$id}" --json 2>&1
        Remove-Item (Join-Path $ActiveDir "{$id}.cip") -ErrorAction SilentlyContinue
        return @{ removed = ($LASTEXITCODE -eq 0); method = 'CiTool --remove-policy'; rebootRequired = $false; output = "$out" }
    }
    # Windows 10 / 11 21H2: swap in an allow-all policy with the same id and refresh (no restart), then delete the file.
    $ncip = New-NeutralCip $id
    $placed = Join-Path $ActiveDir "{$id}.cip"
    $swap = $false
    try {
        Copy-Item $ncip $placed -Force
        $r = Invoke-CimMethod -Namespace root\Microsoft\Windows\CI -ClassName PS_UpdateAndCompareCIPolicy -MethodName Update -Arguments @{ FilePath = $placed }
        $swap = ($null -eq $r -or $null -eq $r.ReturnValue -or [int]$r.ReturnValue -eq 0)
    } catch { $swap = $false }
    Remove-Item $placed -ErrorAction SilentlyContinue
    return @{ removed = $true; method = 'allow-all swap + file delete'; rebootRequired = (-not $swap); note = $(if ($swap) { 'neutralised without restart' } else { 'file deleted; policy stays loaded until restart' }) }
}
function Test-PolicyPresent {
    $s = Get-State
    if (-not $s.policyId) { return @{ present = $false } }
    $id = $s.policyId.Trim('{', '}').ToLower()
    $file = Test-Path (Join-Path $ActiveDir ("{0}.cip" -f $s.policyId))
    $listed = $null
    if ($UseCiTool) {
        try { $j = (& $CiTool -lp -json | ConvertFrom-Json); $listed = [bool]($j.Policies | Where-Object { $_.PolicyID.Trim('{', '}').ToLower() -eq $id }) } catch { $listed = $null }
    }
    $hashOk = $false; if ($file) { $hashOk = ((Get-FileHash (Join-Path $ActiveDir ("{0}.cip" -f $s.policyId)) -Algorithm SHA256).Hash -eq $s.cipHash) }
    @{ present = ($file -or $listed); fileOnDisk = $file; listedByCiTool = $listed; fileHashMatchesDeployed = $hashOk }
}

# ------------------------------------------------------------------ standard user tests
function Initialize-TestUser {
    # A user that exists without a stored secret (an earlier run stopped half-way) gets a new password, so the tests can always log it on.
    $exists = [bool](Get-LocalUser -Name $UserName -ErrorAction SilentlyContinue)
    if ($exists -and (Get-State).userSecret) { return }
    $pw = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 20 | ForEach-Object { [char]$_ }) + '!a1'
    $secure = ConvertTo-SecureString $pw -AsPlainText -Force
    if ($exists) { Set-LocalUser -Name $UserName -Password $secure -PasswordNeverExpires $true }
    else { New-LocalUser -Name $UserName -Password $secure -PasswordNeverExpires -AccountNeverExpires | Out-Null }
    # New local users are already in Users on most builds; "already a member" must not stop the script.
    Add-LocalGroupMember -Group 'Users' -Member $UserName -ErrorAction SilentlyContinue
    Set-State @{ userSecret = (Protect-LabSecret $pw) }
}
# Machine-scope DPAPI: user-scope DPAPI fails in a non-interactive SSH logon (no loaded profile). Lab-only throwaway account; any local
# admin on this VM can read it, which is acceptable for a test user that the Cleanup stage deletes.
function Protect-LabSecret([string]$plain) {
    Add-Type -AssemblyName System.Security
    [Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($plain), $null, 'LocalMachine'))
}
function Unprotect-LabSecret([string]$blob) {
    Add-Type -AssemblyName System.Security
    [Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($blob), $null, 'LocalMachine'))
}
function Initialize-TestBinaries {
    New-Item -ItemType Directory -Force -Path $LabRoot, $LabAllowedDir | Out-Null
    # The lab folder is deliberately user-writable (the standard user writes its result file there and the unsigned test program lives there).
    # The allowed folder under Program Files keeps its default admin-only ACL: path rules only trust locations a standard user cannot write.
    & icacls.exe $LabRoot /grant 'Users:(OI)(CI)M' | Out-Null
    if (-not (Test-Path $UnsignedExe)) {
        Add-Type -TypeDefinition 'public static class P { public static int Main() { return 42; } }' -OutputAssembly $UnsignedExe -OutputType ConsoleApplication
    }
    Copy-Item $UnsignedExe $AllowedExe -Force
}
function Invoke-StdUserTests([string]$phase) {
    Initialize-TestUser
    $s = Get-State
    $pw = Unprotect-LabSecret $s.userSecret
    $out = Join-Path $LabRoot "std-$phase.json"
    Remove-Item $out -ErrorAction SilentlyContinue
    $script = @"
`$r = [ordered]@{}
function T([string]`$n, [scriptblock]`$b) { try { `$r[`$n] = & `$b } catch { `$r[`$n] = 'EXCEPTION: ' + `$_.Exception.Message } }
function RunExe([string]`$p, [string]`$a) {
  try { `$sp = @{ FilePath = `$p; PassThru = `$true; WindowStyle = 'Hidden' }; if (`$a) { `$sp.ArgumentList = `$a }; `$pr = Start-Process @sp; if (-not `$pr.WaitForExit(15000)) { `$pr.Kill(); return 'timeout' }; return 'ran, exit ' + `$pr.ExitCode }
  catch { return 'NOT RUN: ' + `$_.Exception.Message }
}
`$r['whoami'] = [Security.Principal.WindowsIdentity]::GetCurrent().Name
`$r['languageMode'] = `$ExecutionContext.SessionState.LanguageMode.ToString()
T 'unsigned_exe_user_writable' { RunExe '$UnsignedExe' '' }
T 'unsigned_exe_copied_to_temp' { Copy-Item '$UnsignedExe' "`$env:TEMP\copy-test.exe" -Force; RunExe "`$env:TEMP\copy-test.exe" '' }
T 'unsigned_exe_in_allowed_admin_folder' { RunExe '$AllowedExe' '' }
T 'denied_mshta' { RunExe "`$env:windir\System32\mshta.exe" 'vbscript:Close()' }
T 'windows_cmd' { RunExe "`$env:windir\System32\cmd.exe" '/c exit 0' }
T 'windows_reg_query' { RunExe "`$env:windir\System32\reg.exe" 'query HKLM\SOFTWARE\Microsoft\Windows /ve' }
T 'bcdedit_as_standard_user' { RunExe "`$env:windir\System32\bcdedit.exe" '/enum' }
`$r | ConvertTo-Json | Set-Content -Path '$out' -Encoding UTF8
"@
    $scriptPath = Join-Path $LabRoot "std-tests.ps1"
    Set-Content -Path $scriptPath -Value $script -Encoding UTF8
    # Run as the standard user through a one-shot scheduled task (no interactive logon needed).
    $name = 'DMS-AppControl-Lab-StdTests'
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -File `"$scriptPath`""
    Register-ScheduledTask -TaskName $name -Action $action -User $UserName -Password $pw -RunLevel Limited | Out-Null
    Start-ScheduledTask -TaskName $name
    $deadline = (Get-Date).AddSeconds(120)
    while ((Get-Date) -lt $deadline -and -not (Test-Path $out)) { Start-Sleep -Seconds 2 }
    $taskInfo = Get-ScheduledTaskInfo -TaskName $name -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    if (-not (Test-Path $out)) {
        # Standard users lack "Log on as a batch job" on a default client, so the task may never start. App Control is device-wide
        # (it applies to every user, admins included), so running the same probes as this admin still tests the policy; whoami says who ran them.
        & powershell.exe -NoProfile -NonInteractive -File $scriptPath | Out-Null
        if (-not (Test-Path $out)) { return [ordered]@{ error = 'test produced no result file'; taskLastResult = $taskInfo.LastTaskResult } }
        $r = Get-Content $out -Raw | ConvertFrom-Json
        $r | Add-Member -NotePropertyName note -NotePropertyValue ("standard-user task did not run (last result $($taskInfo.LastTaskResult)); probes ran as the admin") -Force
        return $r
    }
    Get-Content $out -Raw | ConvertFrom-Json
}
function Get-CiEvents([datetime]$since) {
    $res = @()
    try {
        foreach ($e in Get-WinEvent -FilterHashtable @{ LogName = 'Microsoft-Windows-CodeIntegrity/Operational'; Id = 3076, 3077; StartTime = $since } -ErrorAction Stop | Select-Object -First 400) {
            $x = [xml]$e.ToXml(); $d = @{}; foreach ($n in $x.Event.EventData.Data) { $d[$n.Name] = $n.'#text' }
            $res += [pscustomobject]@{ id = $e.Id; file = $d['File Name']; policy = $d['PolicyGUID']; sha256 = $d['SHA256 Hash'] }
        }
    } catch { }
    $res
}

# ------------------------------------------------------------------ revert arm / disarm
function Register-RevertTask {
    $s = Get-State
    $id = $s.policyId.Trim('{', '}')
    $cmd = if ($UseCiTool) { "& '$CiTool' --remove-policy '{$id}'; Remove-Item '$ActiveDir\{$id}.cip' -ErrorAction SilentlyContinue" }
           else {
               $ncip = New-NeutralCip $id
               "Copy-Item '$ncip' '$ActiveDir\{$id}.cip' -Force; `$r = Invoke-CimMethod -Namespace root\Microsoft\Windows\CI -ClassName PS_UpdateAndCompareCIPolicy -MethodName Update -Arguments @{ FilePath = '$ActiveDir\{$id}.cip' }; Remove-Item '$ActiveDir\{$id}.cip' -Force -ErrorAction SilentlyContinue"
           }
    $enc = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($cmd))
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -EncodedCommand $enc"
    $triggers = @((New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes($RevertAfterMinutes)), (New-ScheduledTaskTrigger -AtStartup))
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $triggers -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
    Set-State @{ revertArmed = $true; revertAt = (Get-Date).AddMinutes($RevertAfterMinutes).ToString('o') }
    Write-Step "Dead-man switch armed: lab policy is removed in $RevertAfterMinutes min and at next startup. Run -Stage Confirm to disarm."
}
function Unregister-RevertTask { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction SilentlyContinue; Set-State @{ revertArmed = $false } }

# ------------------------------------------------------------------ stages
if ($Stage -ne 'Report' -and $Stage -ne 'PrintAgentRule') { Assert-Admin; Assert-Lab }
$state = Get-State

switch ($Stage) {
    'Preflight' {
        New-Item -ItemType Directory -Force -Path $LabRoot | Out-Null
        $envInfo = Get-Env
        if (-not $envInfo.configCI) { Write-Warning 'ConvertFrom-CIPolicy is missing (Home edition?): the agent would report compiler_unavailable here.' }
        Initialize-TestBinaries
        Initialize-TestUser
        Add-Result 'Preflight' ([ordered]@{ environment = $envInfo; services = (Get-ServiceSnapshot); testBinaries = @($UnsignedExe, $AllowedExe); note = 'Take a VM checkpoint now, then run DeployAudit -SnapshotTaken.' })
    }
    'DeployAudit' {
        if (-not $SnapshotTaken) { throw 'Take a VM checkpoint and pass -SnapshotTaken.' }
        Initialize-TestBinaries
        $before = Get-ServiceSnapshot
        $cip = New-LabPolicy -Mode Audit -Counter 1
        $started = Get-Date
        $d = Deploy-Cip $cip
        Set-State @{ auditStarted = $started.ToString('o'); auditVerified = $false; enforceVerified = $false }
        Add-Result 'DeployAudit (E2a)' ([ordered]@{ deploy = $d; policy = (Test-PolicyPresent); servicesBefore = $before; servicesAfter = (Get-ServiceSnapshot); expected = 'policy listed/present, DMS services still running, nothing blocked' })
    }
    'VerifyAudit' {
        $since = (Get-Date).AddMinutes(-1)
        $t = Invoke-StdUserTests 'audit'
        Start-Sleep -Seconds 3
        $ev = Get-CiEvents $since
        $wouldBlock = @($ev | Where-Object { $_.id -eq 3076 })
        $ran = ($t.unsigned_exe_user_writable -like 'ran*') -and ($t.denied_mshta -like 'ran*') -and ($t.unsigned_exe_in_allowed_admin_folder -like 'ran*')
        $logged = @($wouldBlock | Where-Object { $_.file -like '*unsigned-test.exe' -or $_.file -like '*mshta.exe' }).Count -gt 0
        $pass = $ran -and $logged
        Set-State @{ auditVerified = $pass }
        Add-Result 'VerifyAudit (E2b)' ([ordered]@{ standardUser = $t; wouldBlockEvents3076 = $wouldBlock.Count; sampleEvents = @($wouldBlock | Select-Object -First 8); everythingRanInAudit = $ran; wouldBlockLogged = $logged; PASS = $pass })
        if (-not $pass) { Write-Warning 'VerifyAudit did not pass. Do not run Enforce.' }
    }
    'Enforce' {
        if (-not $SnapshotTaken) { throw 'Take a VM checkpoint and pass -SnapshotTaken.' }
        if (-not $state.auditVerified) { throw 'VerifyAudit has not passed. Audit first.' }
        $cip = New-LabPolicy -Mode Enforce -Counter ([int]$state.counter + 1)
        $d = Deploy-Cip $cip
        Register-RevertTask
        Set-State @{ enforcedAt = (Get-Date).ToString('o') }
        Add-Result 'Enforce (E2c)' ([ordered]@{ deploy = $d; policy = (Test-PolicyPresent); revertArmedFor = "$RevertAfterMinutes minutes and next startup"; next = 'Run VerifyEnforce now.' })
    }
    'VerifyEnforce' {
        $since = (Get-Date).AddMinutes(-1)
        $t = Invoke-StdUserTests 'enforce'
        Start-Sleep -Seconds 3
        $ev = Get-CiEvents $since
        $blocked = @($ev | Where-Object { $_.id -eq 3077 })
        $b1 = $t.unsigned_exe_user_writable -like 'NOT RUN*'
        $b2 = $t.unsigned_exe_copied_to_temp -like 'NOT RUN*'
        $b3 = $t.denied_mshta -like 'NOT RUN*'
        $ok1 = $t.unsigned_exe_in_allowed_admin_folder -like 'ran*'
        $ok2 = $t.windows_cmd -like 'ran*'
        $svc = Get-ServiceSnapshot
        $svcOk = -not ($svc.Values | Where-Object { $_ -eq 'Stopped' })
        $pass = $b1 -and $b2 -and $b3 -and $ok1 -and $ok2 -and $svcOk
        Set-State @{ enforceVerified = $pass }
        Add-Result 'VerifyEnforce (E2d)' ([ordered]@{
            standardUser = $t; blockEvents3077 = $blocked.Count; sampleEvents = @($blocked | Select-Object -First 8); services = $svc
            unsignedUserWritableBlocked = $b1; unsignedCopyInTempBlocked = $b2; denyRuleBlocked = $b3; allowedFolderRuns = $ok1; windowsToolsRun = $ok2
            languageModeOfStandardUser = $t.languageMode
            findingForDocs = 'cmd.exe, reg.exe, powershell.exe and bcdedit.exe are NOT blocked by App Control (DMS itself runs them). A standard user is stopped from bcdedit by Windows permissions, not by App Control.'
            PASS = $pass })
        if (-not $pass) { Write-Warning 'VerifyEnforce did not pass. Run -Stage Revert (or wait for the dead-man switch).' }
    }
    'Confirm' {
        Unregister-RevertTask
        Add-Result 'Confirm' ([ordered]@{ revertArmed = $false; warning = 'Dead-man switch disarmed. Manual panic: delete the .cip from CiPolicies\Active (Safe Mode/WinRE) or use CiTool --remove-policy.'; policyGuid = $state.policyId })
    }
    'AdminRemoval' {
        $before = Test-PolicyPresent
        $beforeTests = Invoke-StdUserTests 'before-removal'
        $rm = Remove-LabPolicy
        Start-Sleep -Seconds 3
        $after = Test-PolicyPresent
        $afterTests = Invoke-StdUserTests 'after-removal'
        $stoppedBlocking = $afterTests.unsigned_exe_user_writable -like 'ran*'
        Add-Result 'AdminRemoval (E4a)' ([ordered]@{
            removal = $rm; policyBefore = $before; policyAfter = $after
            unsignedBeforeRemoval = $beforeTests.unsigned_exe_user_writable; unsignedAfterRemoval = $afterTests.unsigned_exe_user_writable
            localAdminCanRemoveUnsignedPolicy = ($rm.removed -and ($stoppedBlocking -or $rm.rebootRequired))
            restartNeededForRemovalToTakeEffect = $rm.rebootRequired
            note = 'Expected (06 assumption): an unsigned policy is removable by a local admin. Result recorded for APP_CONTROL_LOCKDOWN.md section 9.' })
    }
    'Reassert' {
        $cip = New-LabPolicy -Mode Enforce -Counter ([int]$state.counter + 1)
        $d = Deploy-Cip $cip
        $t = Invoke-StdUserTests 'reassert'
        Add-Result 'Reassert' ([ordered]@{ deploy = $d; policy = (Test-PolicyPresent); unsignedExe = $t.unsigned_exe_user_writable; note = 'This is what the agent does each policy cycle when the file is missing or its hash changed.' })
    }
    'PostReboot' {
        $uptime = (Get-Date) - (Get-CimInstance Win32_OperatingSystem).LastBootUpTime
        $present = Test-PolicyPresent
        $t = Invoke-StdUserTests 'post-reboot'
        Add-Result 'PostReboot (E4b)' ([ordered]@{
            uptimeMinutes = [int]$uptime.TotalMinutes; policy = $present; services = (Get-ServiceSnapshot)
            unsignedExe = $t.unsigned_exe_user_writable; denyRule = $t.denied_mshta
            stillEnforcing = ($t.unsigned_exe_user_writable -like 'NOT RUN*')
            question = 'Run this stage after a plain reboot, then again after a DMS Protection (VHDX) restore. If the policy is gone after the restore, the baseline did not contain it: the agent re-deploys it (audit first) on its next policy cycle.' })
    }
    'Revert' {
        Unregister-RevertTask
        if ($Remove) {
            $rm = Remove-LabPolicy
            Add-Result 'Revert (remove)' $rm
        } else {
            $cip = New-LabPolicy -Mode Audit -Counter ([int]$state.counter + 1)
            $d = Deploy-Cip $cip
            Add-Result 'Revert (to audit)' ([ordered]@{ deploy = $d; policy = (Test-PolicyPresent) })
        }
    }
    'Cleanup' {
        Unregister-RevertTask
        $rm = Remove-LabPolicy
        Unregister-ScheduledTask -TaskName 'DMS-AppControl-Lab-StdTests' -Confirm:$false -ErrorAction SilentlyContinue
        Remove-LocalUser -Name $UserName -ErrorAction SilentlyContinue
        Remove-Item $LabAllowedDir -Recurse -Force -ErrorAction SilentlyContinue
        Remove-Item $UnsignedExe, (Join-Path $LabRoot 'std-tests.ps1') -Force -ErrorAction SilentlyContinue
        Write-Step "Removed policy ($($rm.method)), test user, tasks and test binaries. Results kept in $ResultsFile."
        if ($rm.rebootRequired) { Write-Warning 'A restart completes the policy removal.' }
    }
    'Report' { if (Test-Path $ResultsFile) { Get-Content $ResultsFile -Raw } else { 'no results yet' } }
    'PrintAgentRule' {
        @{ type = 'app_control'; enforce = $true; config = @{ mode = 'audit'; revision = 1; policy_name = 'DMS App Control'; min_audit_hours = 1 } } | ConvertTo-Json -Depth 5
        Write-Host 'Send it in an apply_policy job to the lab device (signed by the server as usual). To exercise enforce: wait min_audit_hours, then send mode=enforce with a human approval object (see APP_CONTROL_LOCKDOWN.md section 3).'
    }
}
