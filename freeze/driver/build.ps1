<#
.SYNOPSIS
    Builds the DMS Freeze volume filter (Phase 4 pass-through prototype) and checks the driver package.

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
    [string] $TestSignPassword
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$WdkVersion = '10.0.26100.6584'
$KitVersion = '10.0.26100.0'
$DriverVersion = '0.1.0.4'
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

# The copy-on-write core is the storage-engine reference itself (freeze/storage-engine), compiled into the driver unchanged. Only the
# parts the RAM overlay needs are linked: no control block and no disk overlay (decision OQ-D4).
$engineRoot = Join-Path (Split-Path $PSScriptRoot -Parent) 'storage-engine'
$engineSources = 'dmsfz_blockmap.c', 'dmsfz_engine.c', 'dmsfz_overlay_ram.c', 'dmsfz_slots.c', 'dmsfz_status.c' |
    ForEach-Object { Join-Path $engineRoot "src\$_" }
$driverSources = 'DmsFreezeFlt.c', 'DmsFreezeFltProtect.c', 'DmsFreezeFltPlatform.c' | ForEach-Object { Join-Path $src $_ }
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
    @('BufferOverflowFastFailK.lib', 'ntoskrnl.lib', 'hal.lib', 'wdmsec.lib'))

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
foreach ($section in ($text -split 'SECTION HEADER #') | Select-Object -Skip 1) {
    if ($section -match 'Execute' -and $section -match 'Write') {
        $name = ($section -split "`n")[0].Trim()
        Fail "section $name is both writable and executable"
    }
}
Write-Host 'ok'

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

Step 'Done'
Get-ChildItem $package | Select-Object Name, Length | Format-Table -AutoSize | Out-String | Write-Host
(Get-FileHash $sys -Algorithm SHA256).Hash | ForEach-Object { Write-Host "DmsFreezeFlt.sys SHA-256 $_" }
