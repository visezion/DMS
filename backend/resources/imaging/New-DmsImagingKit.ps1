<#
.SYNOPSIS
  Builds a DMS USB imaging kit: a stick that puts an approved Windows image on new, empty or broken PCs and enrols them into DMS.

.DESCRIPTION
  Run elevated on a Windows PC that has the Microsoft ADK and its WinPE add-on (free from Microsoft; DMS never ships WinPE).
  It downloads the files named in the kit configuration (image, the organisation's WinPE, driver packs, the DMS agent), checks every
  SHA-256, ERASES the chosen USB disk and writes:
    partition 1 (FAT32, 2 GB, "DMSBOOT"): the WinPE boot files of your ADK with the DMS WinPE as sources\boot.wim
    partition 2 (NTFS, the rest, "DMSKIT"): \DMSKit\kit.json, the image, driver packs and the first-boot bootstrap with the agent
  A PC booted from the stick asks which internal disk to erase (or, for an unattended kit with exactly one internal disk, does it),
  applies the image, names the PC from the pattern, and the PC enrols into the kit's group; DMS then joins it to the domain.

  The kit configuration contains an enrolment token: keep the file and the stick like a password, revoke the kit in DMS when lost.

.EXAMPLE
  .\New-DmsImagingKit.ps1 -Config .\dms-kit.json -DiskNumber 3
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $Config,
    [Parameter(Mandatory)] [int] $DiskNumber,
    [string] $AdkRoot = (Join-Path ${env:ProgramFiles(x86)} 'Windows Kits\10\Assessment and Deployment Kit'),
    [string] $WorkDir = (Join-Path $env:TEMP 'dms-kit')
)

$ErrorActionPreference = 'Stop'
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this tool from an elevated PowerShell (Run as administrator).' }

$kit = Get-Content -LiteralPath $Config -Raw | ConvertFrom-Json
if ($kit.format -ne 'dms.imaging-kit.v1') { throw 'This is not a DMS kit configuration (format dms.imaging-kit.v1).' }
if ([datetime]$kit.expires_at -lt (Get-Date)) { throw "This kit expired on $($kit.expires_at). Download a new configuration in DMS." }

$media = Join-Path $AdkRoot 'Windows Preinstallation Environment\amd64\Media'
if (-not (Test-Path -LiteralPath (Join-Path $media 'EFI\Boot\bootx64.efi'))) {
    throw "The ADK WinPE add-on was not found ($media). Install the Windows ADK and the WinPE add-on from Microsoft."
}

New-Item -ItemType Directory -Force -Path $WorkDir | Out-Null

function Get-KitFile($spec, [string] $name) {
    if (-not $spec) { return $null }
    $target = Join-Path $WorkDir $name
    if (-not (Test-Path -LiteralPath $target) -or (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant() -ne $spec.sha256) {
        Write-Host "Downloading $name ($([math]::Round($spec.size_bytes / 1MB)) MB)..."
        if (Get-Command Start-BitsTransfer -ErrorAction SilentlyContinue) {
            Start-BitsTransfer -Source $spec.url -Destination $target -Priority Foreground
        } else {
            Invoke-WebRequest -UseBasicParsing -Uri $spec.url -OutFile $target
        }
    }
    $actual = (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actual -ne ([string]$spec.sha256).ToLowerInvariant()) { Remove-Item -LiteralPath $target -Force; throw "$name has the wrong SHA-256 ($actual): download it again." }
    return $target
}

$imagePath = Get-KitFile $kit.image 'install.wim'
$bootWim = Get-KitFile $kit.winpe.wim 'boot.wim'
$driverFiles = @()
$i = 0
foreach ($pack in @($kit.drivers)) {
    if (-not $pack) { continue }
    $i++
    $driverFiles += [pscustomobject]@{ file = (Get-KitFile $pack ("driver-$i.zip")); name = "driver-$i.zip"; manufacturer = $pack.manufacturer; model = $pack.model; sku = $pack.sku }
}
$agentPath = if ($kit.agent_package) { Get-KitFile $kit.agent_package ([string]$kit.agent_package.file_name) } else { throw 'The kit has no DMS agent package (activate an agent release in DMS).' }

# The stick
$disk = Get-Disk -Number $DiskNumber
if ($disk.BusType -ne 'USB') { throw "Disk $DiskNumber is not a USB disk ($($disk.BusType)). Choose the stick." }
if ($disk.IsSystem -or $disk.IsBoot) { throw "Disk $DiskNumber holds the running Windows (system or boot disk). It is never erased." }
$needed = (Get-Item -LiteralPath $imagePath).Length + 3GB
if ($disk.Size -lt $needed) { throw "The stick is too small: $([math]::Round($disk.Size / 1GB)) GB, at least $([math]::Ceiling($needed / 1GB)) GB are needed." }
Write-Host ''
Write-Host "Disk $DiskNumber : $($disk.FriendlyName), $([math]::Round($disk.Size / 1GB, 1)) GB. EVERYTHING ON IT IS ERASED." -ForegroundColor Yellow
Write-Host 'It holds these partitions now:'
$existing = @(Get-Partition -DiskNumber $DiskNumber -ErrorAction SilentlyContinue)
if ($existing.Count -eq 0) { Write-Host '  (none)' }
foreach ($p in $existing) {
    $vol = if ($p.DriveLetter -match '^[A-Za-z]$') { Get-Volume -DriveLetter $p.DriveLetter -ErrorAction SilentlyContinue } else { $null }
    Write-Host ("  partition {0}: {1} GB, {2}{3}" -f $p.PartitionNumber, [math]::Round($p.Size / 1GB, 1), $p.Type, $(if ($vol) { ", $($p.DriveLetter): '$($vol.FileSystemLabel)' $($vol.FileSystem)" } else { '' }))
}
if ((Read-Host 'Type the disk number again to erase it') -ne [string]$DiskNumber) { throw 'Cancelled: nothing was changed.' }

Clear-Disk -Number $DiskNumber -RemoveData -RemoveOEM -Confirm:$false
# Let the disk settle (the partition table is re-read asynchronously) before it is initialized.
for ($i = 0; $i -lt 15; $i++) {
    Start-Sleep -Seconds 1
    $d = Get-Disk -Number $DiskNumber
    if ($d.PartitionStyle -eq 'RAW' -and -not $d.IsOffline) { break }
}
if ($d.IsOffline) { Set-Disk -Number $DiskNumber -IsOffline $false }
Initialize-Disk -Number $DiskNumber -PartitionStyle MBR
$bootPart = New-Partition -DiskNumber $DiskNumber -Size 2GB -IsActive -AssignDriveLetter
Format-Volume -Partition $bootPart -FileSystem FAT32 -NewFileSystemLabel 'DMSBOOT' -Confirm:$false | Out-Null
$dataPart = New-Partition -DiskNumber $DiskNumber -UseMaximumSize -AssignDriveLetter
Format-Volume -Partition $dataPart -FileSystem NTFS -NewFileSystemLabel 'DMSKIT' -Confirm:$false | Out-Null
# The letters are assigned asynchronously too: read them back from the partitions.
for ($i = 0; $i -lt 15; $i++) {
    $bootLetter = (Get-Partition -DiskNumber $DiskNumber -PartitionNumber $bootPart.PartitionNumber).DriveLetter
    $dataLetter = (Get-Partition -DiskNumber $DiskNumber -PartitionNumber $dataPart.PartitionNumber).DriveLetter
    if ("$bootLetter" -match '^[A-Za-z]$' -and "$dataLetter" -match '^[A-Za-z]$') { break }
    Start-Sleep -Seconds 1
}
if ("$bootLetter" -notmatch '^[A-Za-z]$' -or "$dataLetter" -notmatch '^[A-Za-z]$') { throw "Windows did not assign drive letters to the new partitions of disk $DiskNumber. Unplug the stick, plug it in again and run the tool again." }
$boot = "${bootLetter}:"
$data = "${dataLetter}:"
$free = (Get-Volume -DriveLetter $dataLetter).SizeRemaining
$wimSize = (Get-Item -LiteralPath $imagePath).Length
if ($free -lt $wimSize + 1GB) { throw "The data partition has $([math]::Round($free / 1GB, 1)) GB free, the image needs $([math]::Round($wimSize / 1GB, 1)) GB plus 1 GB for the drivers and the agent." }

Write-Host 'Writing the WinPE boot files...'
& robocopy.exe $media "$boot\" /E /NFL /NDL /NJH /NJS | Out-Null
if ($LASTEXITCODE -ge 8) { throw "Copying the WinPE media failed (robocopy $LASTEXITCODE)." }
if ($kit.winpe.boot_signer -eq 'uefi2023' -and (Test-Path -LiteralPath (Join-Path $media 'EFI_EX\Boot\bootx64_EX.efi'))) {
    # PCs that revoke the 2011 boot manager need the Windows UEFI CA 2023 boot files (ADK 10.1.26100.2454 or later).
    Copy-Item -LiteralPath (Join-Path $media 'EFI_EX\Boot\bootx64_EX.efi') -Destination "$boot\EFI\Boot\bootx64.efi" -Force
}
New-Item -ItemType Directory -Force -Path "$boot\sources" | Out-Null
Copy-Item -LiteralPath $bootWim -Destination "$boot\sources\boot.wim" -Force

Write-Host 'Writing the image, drivers and the first-boot bootstrap...'
$root = "$data\DMSKit"
New-Item -ItemType Directory -Force -Path "$root\image", "$root\drivers", "$root\bootstrap" | Out-Null
Copy-Item -LiteralPath $imagePath -Destination "$root\image\install.wim"
$manifest = @()
foreach ($d in $driverFiles) {
    Copy-Item -LiteralPath $d.file -Destination "$root\drivers\$($d.name)"
    $manifest += [ordered]@{ file = $d.name; manufacturer = $d.manufacturer; model = $d.model; sku = $d.sku }
}
($manifest | ConvertTo-Json -Depth 3) | Set-Content -LiteralPath "$root\drivers\drivers.json" -Encoding UTF8
Copy-Item -LiteralPath $agentPath -Destination "$root\bootstrap\$($kit.agent_package.file_name)"
[System.IO.File]::WriteAllText("$root\bootstrap\imaging-bootstrap.ps1", [string]$kit.bootstrap_script, (New-Object System.Text.UTF8Encoding($false)))
$bootstrapConfig = [ordered]@{
    deployment_id    = $null
    kit_id           = $kit.kit_id
    api_base_url     = $kit.api_base_url
    enrollment_token = $kit.enrollment_token
    trust_bundle_b64 = $kit.trust_bundle_b64
    package_file     = $kit.agent_package.file_name
    package_sha256   = $kit.agent_package.sha256
    lab_allow_http   = ([string]$kit.api_base_url).StartsWith('http://')
}
($bootstrapConfig | ConvertTo-Json -Depth 3) | Set-Content -LiteralPath "$root\bootstrap\bootstrap-config.json" -Encoding UTF8
Copy-Item -LiteralPath $Config -Destination "$root\kit.json"
Set-Content -LiteralPath "$root\counter.txt" -Value '1' -Encoding ASCII

Write-Host ''
Write-Host "Done. Boot a PC from this stick (UEFI). Kit '$($kit.name)': $($kit.image.image_name) v$($kit.image.version), names $($kit.name_pattern)." -ForegroundColor Green
Write-Host 'Keep the stick safe: it can enrol PCs into DMS until the kit expires or is revoked.'
