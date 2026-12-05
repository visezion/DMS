<#
    Shared helpers for the DMS Freeze volume filter test scripts. Dot-source it; it does nothing by itself.

    Everything here is for a DISPOSABLE TEST VM only. Assert-DmsfzTestVm refuses to go on unless all of these hold:
    - the session is elevated;
    - the machine reports itself as a virtual machine;
    - the operator created the marker file C:\DMS-FREEZE-TEST-VM.txt on that VM, stating that it may be broken and thrown away;
    - DMS_FREEZE_VM_TESTS=1 is set, the same opt-in the engine's machine-changing tests use.
#>

Set-StrictMode -Version Latest

$script:DmsfzServiceName = 'DmsFreezeFlt'
$script:DmsfzMarkerFile = 'C:\DMS-FREEZE-TEST-VM.txt'
$script:DmsfzStateDir = Join-Path $env:ProgramData 'DmsFreezeFltTest'
$script:DmsfzStateFile = Join-Path $script:DmsfzStateDir 'state.json'
# CTL_CODE(0x8F5A, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS), see include\DmsFreezeFltIoctl.h. Windows PowerShell reads a hex
# literal above 0x7FFFFFFF as a negative Int32, so the unsigned values are parsed from strings.
$script:DmsfzIoctlGetStatus = [Convert]::ToUInt32('8F5A6000', 16)
$script:DmsfzGenericRead = [Convert]::ToUInt32('80000000', 16)
$script:DmsfzStatusSize = 112

if (-not ('Dmsfz.Native' -as [type])) {
    Add-Type -Namespace Dmsfz -Name Native -MemberDefinition @'
[DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
public static extern uint QueryDosDevice(string lpDeviceName, System.Text.StringBuilder lpTargetPath, uint ucchMax);

[DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
public static extern Microsoft.Win32.SafeHandles.SafeFileHandle CreateFile(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);

[DllImport("kernel32.dll", SetLastError = true)]
public static extern bool DeviceIoControl(Microsoft.Win32.SafeHandles.SafeFileHandle device, uint code, IntPtr inBuffer, uint inSize, byte[] outBuffer, uint outSize, out uint returned, IntPtr overlapped);

[DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
public static extern uint CM_Locate_DevNodeW(out uint devInst, string deviceId, uint flags);

[DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
public static extern uint CM_Set_DevNode_Registry_PropertyW(uint devInst, uint property, byte[] buffer, uint length, uint flags);
'@
}

function Assert-DmsfzTestVm {
    $identity = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not $identity.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this from an elevated PowerShell inside the test VM.'
    }

    $computer = Get-CimInstance Win32_ComputerSystem
    $isVm = $computer.HypervisorPresent -and ("$($computer.Manufacturer) $($computer.Model)" -match 'VMware|Virtual Machine|VirtualBox|KVM|QEMU|Xen|Parallels')
    if (-not $isVm) {
        throw "This machine does not report itself as a virtual machine ($($computer.Manufacturer) $($computer.Model)). The test filter is for disposable VMs only."
    }

    if (-not (Test-Path $script:DmsfzMarkerFile)) {
        throw "Marker file $script:DmsfzMarkerFile not found. Create it only on a VM that may be broken and thrown away (restore its snapshot afterwards)."
    }

    if ($env:DMS_FREEZE_VM_TESTS -ne '1') {
        throw 'Set DMS_FREEZE_VM_TESTS=1 in this session to confirm that this is a disposable test VM.'
    }
}

# The value of a device property, or $null when the device does not have it.
function Get-DmsfzDeviceProperty([string] $instanceId, [string] $key) {
    $property = Get-PnpDeviceProperty -InstanceId $instanceId -KeyName $key -ErrorAction SilentlyContinue
    if ($null -eq $property -or $null -eq $property.PSObject.Properties['Data']) {
        return $null
    }
    return $property.Data
}

function Get-DmsfzVolumeDevice([string] $volume) {
    $letter = $volume.TrimEnd('\').ToUpperInvariant()
    if ($letter -notmatch '^[A-Z]:$') {
        throw "Give the volume as a drive letter, for example D:. Got '$volume'."
    }

    $target = New-Object System.Text.StringBuilder 1024
    if ([Dmsfz.Native]::QueryDosDevice($letter, $target, 1024) -eq 0) {
        throw "No volume is mounted at $letter."
    }
    $ntName = $target.ToString()

    foreach ($device in Get-PnpDevice -Class Volume -ErrorAction SilentlyContinue) {
        if ((Get-DmsfzDeviceProperty $device.InstanceId 'DEVPKEY_Device_PDOName') -eq $ntName) {
            return [pscustomobject]@{ Letter = $letter; NtName = $ntName; InstanceId = $device.InstanceId }
        }
    }

    throw "No volume device was found for $letter ($ntName)."
}

function Assert-DmsfzSecondaryVolume([string] $letter) {
    $systemDrive = $env:SystemDrive.ToUpperInvariant()
    if ($letter -eq $systemDrive) {
        throw "$letter is the system volume. Phase 4 attaches only to a secondary test volume."
    }

    foreach ($pageFile in Get-CimInstance Win32_PageFileUsage -ErrorAction SilentlyContinue) {
        if ($pageFile.Name.ToUpperInvariant().StartsWith($letter)) {
            throw "$letter holds a paging file ($($pageFile.Name)). Choose a volume without one."
        }
    }

    $windowsDir = [Environment]::GetFolderPath('Windows').Substring(0, 2).ToUpperInvariant()
    if ($letter -eq $windowsDir) {
        throw "$letter holds Windows. Choose a secondary test volume."
    }
}

function Get-DmsfzUpperFilters([string] $instanceId) {
    $data = Get-DmsfzDeviceProperty $instanceId 'DEVPKEY_Device_UpperFilters'
    if ($null -eq $data) {
        return @()
    }
    return @($data)
}

function Set-DmsfzUpperFilters([string] $instanceId, [string[]] $filters) {
    $devInst = [uint32]0
    $result = [Dmsfz.Native]::CM_Locate_DevNodeW([ref] $devInst, $instanceId, 0)
    if ($result -ne 0) {
        throw "CM_Locate_DevNode failed for $instanceId (CONFIGRET $result)."
    }

    # CM_DRP_UPPERFILTERS (0x12) is a REG_MULTI_SZ; an empty list removes the value.
    $text = if ($filters.Count -gt 0) { ($filters -join "`0") + "`0`0" } else { '' }
    $bytes = [Text.Encoding]::Unicode.GetBytes($text)
    $buffer = if ($bytes.Length -gt 0) { $bytes } else { $null }
    $result = [Dmsfz.Native]::CM_Set_DevNode_Registry_PropertyW($devInst, 0x12, $buffer, [uint32]$bytes.Length, 0)
    if ($result -ne 0) {
        throw "CM_Set_DevNode_Registry_Property failed for $instanceId (CONFIGRET $result)."
    }
}

function Restart-DmsfzDevice([string] $instanceId) {
    $output = & pnputil.exe /restart-device "$instanceId" 2>&1
    $text = $output -join "`n"
    if ($LASTEXITCODE -ne 0 -or $text -match 'reboot|restart.*required') {
        Write-Warning "pnputil could not restart the volume without a reboot:`n$text`nRestart the VM, then run the script again with -SkipInstall (or check the state with Test-PassThrough.ps1)."
        return $false
    }
    return $true
}

function Get-DmsfzDriverStatus {
    $handle = [Dmsfz.Native]::CreateFile('\\.\DmsFreezeFlt', $script:DmsfzGenericRead, 3, [IntPtr]::Zero, 3, 0, [IntPtr]::Zero)
    if ($handle.IsInvalid) {
        $code = [Runtime.InteropServices.Marshal]::GetLastWin32Error()
        return [pscustomobject]@{ Reachable = $false; Error = "cannot open \\.\DmsFreezeFlt (Win32 error $code): no volume is filtered, or the driver is not loaded" }
    }

    try {
        $buffer = New-Object byte[] $script:DmsfzStatusSize
        $returned = [uint32]0
        if (-not [Dmsfz.Native]::DeviceIoControl($handle, $script:DmsfzIoctlGetStatus, [IntPtr]::Zero, 0, $buffer, $buffer.Length, [ref] $returned, [IntPtr]::Zero)) {
            $code = [Runtime.InteropServices.Marshal]::GetLastWin32Error()
            return [pscustomobject]@{ Reachable = $false; Error = "IOCTL_DMSFZ_GET_STATUS failed (Win32 error $code)" }
        }

        return [pscustomobject]@{
            Reachable = $true
            StructSize = [BitConverter]::ToUInt32($buffer, 0)
            ProtocolVersion = [BitConverter]::ToUInt32($buffer, 4)
            PassThroughOnly = ([BitConverter]::ToUInt32($buffer, 8) -band 1) -eq 1
            AttachedVolumes = [BitConverter]::ToUInt32($buffer, 12)
            AttachFailures = [BitConverter]::ToUInt32($buffer, 16)
            ReadsPassed = [BitConverter]::ToUInt64($buffer, 24)
            WritesPassed = [BitConverter]::ToUInt64($buffer, 32)
            OtherRequestsPassed = [BitConverter]::ToUInt64($buffer, 40)
            DriverVersion = [Text.Encoding]::Unicode.GetString($buffer, 48, 64).TrimEnd([char]0)
        }
    } finally {
        $handle.Dispose()
    }
}

function Get-DmsfzDeviceStack([string] $instanceId) {
    # The driver stack of the devnode, top first (Windows 10 and later). Lab evidence for DRIVER_DESIGN.md section 3.2.
    $stack = Get-DmsfzDeviceProperty $instanceId 'DEVPKEY_Device_Stack'
    if ($null -eq $stack) {
        return @()
    }
    return @($stack)
}

function Read-DmsfzState {
    if (-not (Test-Path $script:DmsfzStateFile)) {
        return $null
    }
    return Get-Content $script:DmsfzStateFile -Raw | ConvertFrom-Json
}

function Write-DmsfzState($state) {
    New-Item -ItemType Directory -Force $script:DmsfzStateDir | Out-Null
    $state | ConvertTo-Json -Depth 5 | Set-Content -Path $script:DmsfzStateFile -Encoding UTF8
}
