<#
.SYNOPSIS
    Builds the DMS Freeze volume filter (Phase 6, protocol 3) and checks the driver package.

.DESCRIPTION
    Compiles and links DmsFreezeFlt.sys with the Visual Studio 2022 C compiler and the Windows Driver Kit 10.0.26100 headers and
    libraries taken from the extracted WDK NuGet packages (nothing is installed on this machine). Then it stamps the INF, runs
    InfVerif, creates the catalog with Inf2Cat, checks the PE layout the HVCI rules ask for, and optionally test-signs the package.

    Building is safe on any machine: nothing is loaded, installed or registered. Installing the result is done only in a disposable
    test VM with scripts\Install-TestFilter.ps1.

.PARAMETER WdkPackages
    Folder that holds the extracted NuGet packages microsoft.windows.wdk.x64.10.0.26100.6584 and
    microsoft.windows.sdk.buildtools.10.0.26100.6584 (a folder per package, named <id>.<version>). Default: $env:DMSFZ_WDK_PACKAGES.

.PARAMETER OutDir
    Output folder. Default: freeze\driver\build (gitignored).

.PARAMETER Configuration
    Release (default) or Debug.

.PARAMETER Analyze
    Also run the compiler's code analysis with the WDK driver rules (/analyze with WindowsPrefast).

.PARAMETER SubmissionCab
    Also builds the Partner Center attestation submission CAB (DmsFreezeFlt.sys, DmsFreezeFlt.inf and DmsFreezeFlt.pdb in the folder
    DmsFreezeFlt inside the cabinet, made with makecab and a generated .ddf) in <OutDir>\submission. See SIGNING.md for what to do with it.

.PARAMETER ReleaseSignThumbprint
    SHA-1 thumbprint of the EV code-signing certificate (in the certificate store, or on its hardware token) to sign the driver with:
    signtool sign /sha1 <thumbprint> /fd sha256 /tr <TimestampUrl> /td sha256 over the .sys, the .cat and, with -SubmissionCab, the
    CAB. Cannot be combined with -TestSignPfx. The signature of a Microsoft-signed release comes from Partner Center, not from here
    (SIGNING.md).

.PARAMETER TimestampUrl
    RFC 3161 timestamp server for -ReleaseSignThumbprint. Default: http://timestamp.digicert.com.

.PARAMETER SkipHostTests
    Skips the user-mode tests: the layout parser and request splitting (tests\test_layout.c), and the overlay I/O chain (tests\test_overlay_io.c: encrypting backend, raw-extent medium, disk backend and engine over a fake device).

.PARAMETER TestSignPfx
    A test-signing certificate (.pfx) for development VMs only. The .sys and the .cat are signed with it. A test signature loads
    only on a machine with test signing on, which needs Secure Boot off: a disposable development VM, never a real computer.

.EXAMPLE
    .\build.ps1 -WdkPackages F:\wdk\packages -OutDir F:\wdk\out -Analyze
#>
[CmdletBinding()]
param(
    [string] $WdkPackages = $env:DMSFZ_WDK_PACKAGES,
    [string] $OutDir = (Join-Path $PSScriptRoot 'build'),
    [ValidateSet('Release', 'Debug')] [string] $Configuration = 'Release',
    [switch] $Analyze,
    [string] $TestSignPfx,
    [string] $TestSignPassword,
    [switch] $SubmissionCab,
    [ValidatePattern('^[0-9A-Fa-f]{40}$')] [string] $ReleaseSignThumbprint,
    [string] $TimestampUrl = 'http://timestamp.digicert.com',
    [switch] $SkipHostTests
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$WdkVersion = '10.0.26100.6584'
$KitVersion = '10.0.26100.0'
# The INF DriverVer comes from DMSFZ_DRIVER_VERSION in src\DmsFreezeFlt.h ("0.3.1-phase6" -> 0.3.1.0). pnputil keeps the package already
# in the driver store when DriverVer is unchanged, so a stale hard-coded value left the lab VM on the previous build (2026-11-30).
$versionLine = Select-String -LiteralPath (Join-Path $PSScriptRoot 'src\DmsFreezeFlt.h') -Pattern 'DMSFZ_DRIVER_VERSION\s+L"(\d+)\.(\d+)\.(\d+)' | Select-Object -First 1
if (-not $versionLine) {
    throw 'DMSFZ_DRIVER_VERSION (L"major.minor.patch...") was not found in src\DmsFreezeFlt.h.'
}
$DriverVersion = '{0}.{1}.{2}.0' -f $versionLine.Matches[0].Groups[1].Value, $versionLine.Matches[0].Groups[2].Value, $versionLine.Matches[0].Groups[3].Value
# Windows 10 2004 and later (ExAllocatePool2), Windows 11 21H2, 22H2 and 24H2.
$CatalogOs = '10_VB_X64,10_CO_X64,10_NI_X64,10_GE_X64'

function Fail([string] $message) {
    Write-Host "FAILED: $message" -ForegroundColor Red
    exit 1
}

function Step([string] $message) {
    Write-Host "== $message" -ForegroundColor Cyan
}

function Invoke-Tool([string] $file, [string[]] $arguments) {
    & $file @arguments
    if ($LASTEXITCODE -ne 0) {
        Fail "$([System.IO.Path]::GetFileName($file)) exited with $LASTEXITCODE"
    }
}

if ($TestSignPfx -and $ReleaseSignThumbprint) {
    Fail 'use either -TestSignPfx (development VMs) or -ReleaseSignThumbprint (release), not both'
}
if (-not $WdkPackages) {
    Fail 'pass -WdkPackages or set DMSFZ_WDK_PACKAGES (see freeze/driver/BUILD.md for how to get the packages)'
}

$wdk = Join-Path $WdkPackages "microsoft.windows.wdk.x64.$WdkVersion\c"
$buildTools = Join-Path $WdkPackages "microsoft.windows.sdk.buildtools.$WdkVersion\bin\$KitVersion\x64"
# The WDK package carries the kernel headers (km, km\crt); the shared storage and device-property headers come from the SDK package.
$sharedInclude = Join-Path $WdkPackages "microsoft.windows.sdk.cpp.$WdkVersion\c\Include\$KitVersion\shared"
foreach ($path in @($wdk, $buildTools, $sharedInclude)) {
    if (-not (Test-Path $path)) {
        Fail "not found: $path"
    }
}

$include = Join-Path $wdk "Include\$KitVersion"
$kmLib = Join-Path $wdk "Lib\$KitVersion\km\x64"
$wdkBin = Join-Path $wdk "bin\$KitVersion"
$wdkTools = Join-Path $wdk "tools\$KitVersion\x64"

# The WDK 26100 kit pairs with Visual Studio 2022 (freeze/driver/README.md, "Build toolchain").
$vswhere = Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer\vswhere.exe'
$vsRoot = & $vswhere -version '[17.0,18.0)' -products * -requires Microsoft.VisualStudio.Component.VC.Tools.x86.x64 -property installationPath | Select-Object -First 1
if (-not $vsRoot) {
    Fail 'Visual Studio 2022 with the C++ x64 tools was not found'
}

Step "Visual Studio: $vsRoot"
$env:PATH = "$(Split-Path $vswhere);$env:PATH"
$vcvars = Join-Path $vsRoot 'VC\Auxiliary\Build\vcvars64.bat'
foreach ($line in (cmd /c "`"$vcvars`" >nul && set")) {
    if ($line -match '^([^=]+)=(.*)$') {
        Set-Item -Path "env:$($Matches[1])" -Value $Matches[2]
    }
}

$src = Join-Path $PSScriptRoot 'src'
$obj = Join-Path $OutDir "obj\$Configuration"
$package = Join-Path $OutDir "package\$Configuration"
foreach ($dir in @($obj, $package)) {
    if (Test-Path $dir) {
        Remove-Item -Recurse -Force $dir
    }
    New-Item -ItemType Directory -Force $dir | Out-Null
}

$optimize = if ($Configuration -eq 'Release') { @('/O2', '/Oi-') } else { @('/Od') }
$defines = @(
    '/D_WIN64', '/D_AMD64_', '/DAMD64', '/D_NT_TARGET_VERSION=0xA000000', '/DNTDDI_VERSION=0x0A000008', '/D_WIN32_WINNT=0x0A00',
    '/DWINVER=0x0A00', '/DWINNT=1', '/DPOOL_NX_OPTIN=1', '/DDEPRECATE_DDK_FUNCTIONS=1', '/DMSC_NOOPT'
)
if ($Configuration -eq 'Debug') {
    $defines += @('/DDBG=1')
}

$compile = @('/nologo', '/c', '/kernel', '/std:c17', '/W4', '/WX', '/GS', '/Gy', '/guard:cf', '/Zi', '/Zp8', '/GF', '/GR-',
    '/Zc:wchar_t', '/Zc:inline', '/FS', "/Fo$obj\", "/Fd$obj\DmsFreezeFlt.pdb",
    # /X: ignore the INCLUDE variable that vcvars fills with the installed user-mode SDK. stdint.h comes from the compiler's own folder.
    '/X', "/external:I$include\km\crt", "/external:I$include\km", "/external:I$sharedInclude",
    "/external:I$($env:VCToolsInstallDir)include", '/external:W0') + $optimize + $defines

# The copy-on-write core is the storage-engine reference itself (freeze/storage-engine), compiled into the driver unchanged: the engine,
# both overlay backends (RAM and disk), the block map and slot map, the CRC32C and the control block.
$engineRoot = Join-Path (Split-Path $PSScriptRoot -Parent) 'storage-engine'
$engineSources = 'dmsfz_blockmap.c', 'dmsfz_crc32c.c', 'dmsfz_ctl.c', 'dmsfz_engine.c', 'dmsfz_overlay_disk.c', 'dmsfz_overlay_ram.c',
    'dmsfz_slots.c', 'dmsfz_status.c' | ForEach-Object { Join-Path $engineRoot "src\$_" }
$driverSources = 'DmsFreezeFlt.c', 'DmsFreezeFltProtect.c', 'DmsFreezeFltPlatform.c', 'DmsFreezeFltIo.c', 'DmsFreezeFltRaw.c', 'DmsFreezeFltCrypto.c', 'DmsFreezeFltXts.c',
    'DmsFreezeFltLayout.c' | ForEach-Object { Join-Path $src $_ }
$compile += @("/I$engineRoot\include", "/I$engineRoot\src")

$driverCompile = $compile
$engineCompile = $compile
if ($Analyze) {
    # The kit headers are external: only this project's code is analysed, and with /WX a finding in it fails the build. The driver files
    # get the WDK driver rules; the portable engine gets the compiler's own analysis, as in its own build (storage-engine/build.cmd).
    $driverCompile += @('/analyze', "/analyze:plugin$wdkBin\x64\WindowsPrefast.dll", '/analyze:external-')
    $engineCompile += @('/analyze', '/analyze:external-')
}

Step "Compile ($Configuration)"
Invoke-Tool 'cl.exe' ($driverCompile + $driverSources)
Invoke-Tool 'cl.exe' ($engineCompile + $engineSources)

Step 'Link'
$sys = Join-Path $package 'DmsFreezeFlt.sys'
$objects = @($driverSources + $engineSources) | ForEach-Object { Join-Path $obj ([IO.Path]::GetFileNameWithoutExtension($_) + '.obj') }
Invoke-Tool 'link.exe' (@('/nologo', '/DRIVER', '/SUBSYSTEM:NATIVE,10.00', '/ENTRY:GsDriverEntry', '/NODEFAULTLIB', '/RELEASE',
    '/DEBUG', '/OPT:REF', '/OPT:ICF', '/GUARD:CF', '/DYNAMICBASE', '/NXCOMPAT', '/MANIFEST:NO', '/SECTION:INIT,d',
    "/OUT:$sys", "/PDB:$package\DmsFreezeFlt.pdb", "/LIBPATH:$kmLib") + $objects +
    @('BufferOverflowFastFailK.lib', 'ntoskrnl.lib', 'hal.lib', 'wdmsec.lib', 'cng.lib'))

Step 'PE layout (HVCI rules: no section both writable and executable, 0x1000 alignment, NX compatible)'
$headers = & dumpbin.exe /nologo /headers $sys
if ($LASTEXITCODE -ne 0) {
    Fail 'dumpbin failed'
}
$text = $headers -join "`n"
if ($text -notmatch '1000 section alignment') {
    Fail 'section alignment is not 0x1000'
}
if ($text -notmatch 'NX compatible') {
    Fail 'the image is not marked NX compatible'
}
# A frozen system volume is served by a worker that must never page-fault on that volume: none of this driver's own code or data may
# be pageable. Checked on every object file (the driver and the storage engine); the linked image may still carry a PAGE section from
# wdmsec.lib (the static IoCreateDeviceSecure helper, run only when the control device is created, never by the worker).
foreach ($objectFile in $objects) {
    $objHeaders = (& dumpbin.exe /nologo /headers $objectFile) -join "`n"
    if ($objHeaders -match '(?m)^\s*(PAGE\S*) name') {
        Fail "$([IO.Path]::GetFileName($objectFile)) has a pageable section ($($Matches[1])): the data path of a frozen system volume must be non-paged"
    }
}
if ($text -match '(?m)^\s*(PAGE\S*) name') {
    Write-Host "note: the image has a $($Matches[1]) section; it comes from wdmsec.lib only (all of this driver's own objects are non-paged)"
}
foreach ($section in ($text -split 'SECTION HEADER #') | Select-Object -Skip 1) {
    if ($section -match 'Execute' -and $section -match 'Write') {
        $name = ($section -split "`n")[0].Trim()
        Fail "section $name is both writable and executable"
    }
}
Write-Host 'ok'

if (-not $SkipHostTests) {
    Step 'Host tests: layout parser and request splitting (user mode, nothing is loaded)'
    $hostOut = Join-Path $OutDir "hosttests\$Configuration"
    New-Item -ItemType Directory -Force $hostOut | Out-Null
    $testExe = Join-Path $hostOut 'test_layout.exe'
    # The user-mode INCLUDE and LIB of vcvars are wanted here (no /X), unlike the kernel compile.
    Invoke-Tool 'cl.exe' @('/nologo', '/std:c17', '/W4', '/WX', '/D_CRT_SECURE_NO_WARNINGS', "/I$src", "/I$engineRoot\include",
        "/Fo$hostOut\", "/Fe$testExe", (Join-Path $PSScriptRoot 'tests\test_layout.c'), (Join-Path $src 'DmsFreezeFltLayout.c'),
        (Join-Path $engineRoot 'src\dmsfz_crc32c.c'))
    Invoke-Tool $testExe @()

    # The overlay I/O chain exactly as the driver builds it (encrypting backend, raw-extent medium, the engine's disk backend and engine), compiled
    # from the driver's own sources against a user-mode shim of the kernel APIs (tests\kshim.h) and a fake lower device, with user-mode CNG.
    $chainExe = Join-Path $hostOut 'test_overlay_io.exe'
    $chainSources = @((Join-Path $PSScriptRoot 'tests\test_overlay_io.c'), (Join-Path $src 'DmsFreezeFltIo.c'), (Join-Path $src 'DmsFreezeFltCrypto.c'),
        (Join-Path $src 'DmsFreezeFltXts.c'), (Join-Path $src 'DmsFreezeFltLayout.c')) + @('dmsfz_blockmap.c', 'dmsfz_crc32c.c', 'dmsfz_ctl.c', 'dmsfz_engine.c', 'dmsfz_overlay_disk.c',
        'dmsfz_overlay_ram.c', 'dmsfz_slots.c', 'dmsfz_status.c' | ForEach-Object { Join-Path $engineRoot "src\$_" })
    Invoke-Tool 'cl.exe' (@('/nologo', '/std:c17', '/W4', '/WX', '/wd4324', '/D_CRT_SECURE_NO_WARNINGS', '/DDMSFZ_HOST_TEST', "/I$src", "/I$engineRoot\include",
        "/I$engineRoot\src", "/Fo$hostOut\", "/Fe$chainExe") + $chainSources + @('/link', 'bcrypt.lib'))
    Invoke-Tool $chainExe @()
}

Step 'Driver package: INF stamp, InfVerif, catalog'
$inf = Join-Path $package 'DmsFreezeFlt.inf'
Copy-Item (Join-Path $PSScriptRoot 'inf\DmsFreezeFlt.inf') $inf
Invoke-Tool (Join-Path $wdkBin 'x64\stampinf.exe') @('-f', $inf, '-d', '*', '-a', 'amd64', '-v', $DriverVersion)
Invoke-Tool (Join-Path $wdkTools 'infverif.exe') @('/w', '/v', $inf)
Invoke-Tool (Join-Path $wdkBin 'x86\Inf2Cat.exe') @("/driver:$package", "/os:$CatalogOs", '/uselocaltime')

if ($TestSignPfx) {
    Step 'Test signature (development VMs only)'
    $signtool = Join-Path $buildTools 'signtool.exe'
    $pfxArgs = @('/f', $TestSignPfx)
    if ($TestSignPassword) {
        $pfxArgs += @('/p', $TestSignPassword)
    }
    foreach ($file in @($sys, (Join-Path $package 'DmsFreezeFlt.cat'))) {
        Invoke-Tool $signtool (@('sign', '/fd', 'SHA256') + $pfxArgs + @($file))
    }
}

$signtoolPath = Join-Path $buildTools 'signtool.exe'
$package = (Resolve-Path $package).Path
$cat = Join-Path $package 'DmsFreezeFlt.cat'
$pdb = Join-Path $package 'DmsFreezeFlt.pdb'

if ($ReleaseSignThumbprint) {
    Step 'Release signature (EV certificate from the certificate store or token; the signature that counts for production comes from Partner Center, see SIGNING.md)'
    foreach ($file in @($sys, $cat)) {
        Invoke-Tool $signtoolPath @('sign', '/sha1', $ReleaseSignThumbprint, '/fd', 'SHA256', '/tr', $TimestampUrl, '/td', 'SHA256', $file)
    }
}

if ($SubmissionCab) {
    Step 'Partner Center attestation submission CAB'
    # Layout: one folder inside the cabinet that holds the driver package files and the symbols. No catalog: Microsoft creates and signs it.
    $submission = Join-Path $OutDir 'submission'
    if (Test-Path $submission) {
        Remove-Item -Recurse -Force $submission
    }
    New-Item -ItemType Directory -Force $submission | Out-Null
    $cabName = "DmsFreezeFlt-$DriverVersion.cab"
    $ddf = Join-Path $submission 'DmsFreezeFlt.ddf'
    @(
        '.OPTION EXPLICIT',
        '.Set CabinetFileCountThreshold=0',
        '.Set FolderFileCountThreshold=0',
        '.Set FolderSizeThreshold=0',
        '.Set MaxCabinetSize=0',
        '.Set MaxDiskFileCount=0',
        '.Set MaxDiskSize=0',
        '.Set CompressionType=MSZIP',
        '.Set Cabinet=on',
        '.Set Compress=on',
        ".Set CabinetNameTemplate=$cabName",
        '.Set DiskDirectoryTemplate=.',
        '.Set DestinationDir=DmsFreezeFlt',
        "`"$sys`"",
        "`"$inf`"",
        "`"$pdb`""
    ) | Set-Content -Path $ddf -Encoding ASCII
    Push-Location $submission
    try {
        Invoke-Tool 'makecab.exe' @('/F', $ddf)
    } finally {
        Pop-Location
    }
    $cabPath = Join-Path $submission $cabName
    if (-not (Test-Path $cabPath)) {
        Fail "makecab did not produce $cabPath"
    }
    Write-Host 'Cabinet contents:'
    & expand.exe -D $cabPath | ForEach-Object { Write-Host "  $_" }
    if ($ReleaseSignThumbprint) {
        Invoke-Tool $signtoolPath @('sign', '/sha1', $ReleaseSignThumbprint, '/fd', 'SHA256', '/tr', $TimestampUrl, '/td', 'SHA256', $cabPath)
    }
    Write-Host "Submission CAB: $cabPath (sign it with the EV certificate if it is not signed yet, then submit it: SIGNING.md)"
}

Step 'Done'
Get-ChildItem $package | Select-Object Name, Length | Format-Table -AutoSize | Out-String | Write-Host
(Get-FileHash $sys -Algorithm SHA256).Hash | ForEach-Object { Write-Host "DmsFreezeFlt.sys SHA-256 $_" }
