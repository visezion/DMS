<#
.SYNOPSIS
    Builds, tests and packages a DMS Freeze engine release. Installs nothing and touches nothing outside the freeze folder.

.DESCRIPTION
    1. dotnet restore + build of Dms.Freeze.sln (warnings are errors) and, unless -SkipTests, dotnet test.
    2. dotnet publish of the service (Dms.Freeze.Service.exe) and the console (dmsfreeze.exe) for win-x64, self-contained so the
       target computer needs no .NET installation. Both go into one bin folder, so the .NET runtime files exist once.
    3. Assembles the release folder:
           dms-freeze-<version>-win-x64\
               bin\             the program files
               installer\       install-engine.ps1, uninstall-engine.ps1
               driver\          (only with -DriverPackage) DmsFreezeFlt.sys/.inf/.cat and driver.json
               VERSION          the version number
               INSTALL.txt      three lines on how to install
               dependencies.txt every NuGet package and runtime pack the binaries ship with (from the .deps.json files)
               SHA256SUMS       SHA-256 of every file in bin\, installer\ and driver\ (install-engine.ps1 verifies bin\ and driver\ against it)
    4. Zips it to freeze\dist\dms-freeze-<version>-win-x64.zip and writes the zip's SHA-256 next to it (.zip.sha256).

    The version comes from Directory.Build.props. Output goes to freeze\dist\ (ignored by git).

.PARAMETER Configuration
    Build configuration. Default Release.

.PARAMETER OutputDirectory
    Where the release folder and the zip are written. Default: freeze\dist (next to the scripts folder).

.PARAMETER SkipTests
    Do not run the unit tests (they are fakes-only and take under a minute; skip only when they were just run).

.PARAMETER DriverPackage
    Optional. The build output directory of the kernel driver (it must contain DmsFreezeFlt.sys, DmsFreezeFlt.inf and DmsFreezeFlt.cat, for
    example F:\DMS\tools\wdk\out\package\Release). It is copied to driver\ in the release, hashed in SHA256SUMS, and described by
    driver\driver.json ({ version, protocol_version, capabilities, signing, sys_sha256 }; capabilities are read from the DMSFZ_CAP_* defines of
    driver\include\DmsFreezeFltIoctl.h when the binary matches the sources). The package of this build is TEST-signed (signing = "test"):
    it loads only on a computer started with test signing. The installer copies driver\ next to the engine but never installs it;
    the engine installs it when a configuration asks for the native provider.

.PARAMETER KeepStaging
    Keep the assembled folder next to the zip (otherwise only the zip and its hash remain).

.NOTES
    Exit code 0 on success; any failing step stops the script with a non-zero exit code.
#>
[CmdletBinding()]
param(
    [string] $Configuration = 'Release',
    [string] $OutputDirectory,
    [switch] $SkipTests,
    [string] $DriverPackage,
    [switch] $KeepStaging
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

# (A $PSScriptRoot default inside param() is empty in Windows PowerShell 5.1, so the defaults are applied here.)
if ([string]::IsNullOrWhiteSpace($OutputDirectory)) { $OutputDirectory = Join-Path $PSScriptRoot '..\dist' }

$FreezeRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$Solution = Join-Path $FreezeRoot 'Dms.Freeze.sln'
$RuntimeId = 'win-x64'

function Write-Step([string] $Message) {
    Write-Host ("[release] " + $Message)
}

function Invoke-Dotnet([string[]] $Arguments) {
    Write-Step ("dotnet " + ($Arguments -join ' '))
    & dotnet @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "dotnet $($Arguments[0]) failed with exit code $LASTEXITCODE."
    }
}

function Get-ProductVersion {
    $props = Join-Path $FreezeRoot 'Directory.Build.props'
    $node = Select-Xml -Path $props -XPath '//Version' | Select-Object -First 1
    if ($null -eq $node -or [string]::IsNullOrWhiteSpace($node.Node.InnerText)) {
        throw "No <Version> found in $props."
    }
    return $node.Node.InnerText.Trim()
}

function Get-RelativePath([string] $Root, [string] $Path) {
    $rootUri = New-Object System.Uri(($Root.TrimEnd('\') + '\'))
    $pathUri = New-Object System.Uri($Path)
    return [System.Uri]::UnescapeDataString($rootUri.MakeRelativeUri($pathUri).ToString())
}

# ----- 1. build and test ---------------------------------------------------------------------------------------------------

if (-not (Get-Command dotnet -ErrorAction SilentlyContinue)) {
    throw 'The .NET SDK (dotnet) is not on the PATH.'
}

$version = Get-ProductVersion
$releaseName = "dms-freeze-$version-$RuntimeId"
Write-Step "Building $releaseName ($Configuration)"

Push-Location $FreezeRoot
try {
    Invoke-Dotnet @('restore', $Solution)
    Invoke-Dotnet @('build', $Solution, '-c', $Configuration, '--no-restore', '--nologo', '-v', 'q')
    if (-not $SkipTests) {
        Invoke-Dotnet @('test', $Solution, '-c', $Configuration, '--no-build', '--nologo', '-v', 'q')
    }
    else {
        Write-Warning 'Tests were skipped (-SkipTests).'
    }

    # ----- 2. publish ----------------------------------------------------------------------------------------------------------

    $OutputDirectory = [IO.Path]::GetFullPath($OutputDirectory)
    $stageRoot = Join-Path $OutputDirectory 'stage'
    $stage = Join-Path $stageRoot $releaseName
    if (Test-Path -LiteralPath $stageRoot) { Remove-Item -LiteralPath $stageRoot -Recurse -Force }
    $bin = Join-Path $stage 'bin'
    $installer = Join-Path $stage 'installer'
    New-Item -ItemType Directory -Force -Path $bin, $installer | Out-Null

    foreach ($project in @('src\Dms.Freeze.Service\Dms.Freeze.Service.csproj', 'src\Dms.Freeze.Console\Dms.Freeze.Console.csproj')) {
        Invoke-Dotnet @('publish', (Join-Path $FreezeRoot $project), '-c', $Configuration, '-r', $RuntimeId, '--self-contained', 'true',
            '-p:PublishSingleFile=false', '-p:DebugType=none', '-p:DebugSymbols=false', '--nologo', '-v', 'q', '-o', $bin)
    }

    foreach ($required in @('Dms.Freeze.Service.exe', 'dmsfreeze.exe', 'Dms.Freeze.Core.dll', 'Dms.Freeze.Client.dll')) {
        if (-not (Test-Path -LiteralPath (Join-Path $bin $required))) { throw "The published output has no $required." }
    }

    # The optional kernel driver package (test-signed in this phase).
    $driverStage = $null
    if (-not [string]::IsNullOrWhiteSpace($DriverPackage)) {
        $DriverPackage = [IO.Path]::GetFullPath($DriverPackage)
        $driverFiles = @('DmsFreezeFlt.sys', 'DmsFreezeFlt.inf', 'DmsFreezeFlt.cat')
        foreach ($name in $driverFiles) {
            if (-not (Test-Path -LiteralPath (Join-Path $DriverPackage $name) -PathType Leaf)) {
                throw "The driver package '$DriverPackage' has no $name."
            }
        }

        $driverStage = Join-Path $stage 'driver'
        New-Item -ItemType Directory -Force -Path $driverStage | Out-Null
        foreach ($name in $driverFiles) { Copy-Item -LiteralPath (Join-Path $DriverPackage $name) -Destination $driverStage }

        # Version and protocol come from the driver sources so the manifest cannot drift from them.
        $driverVersion = '0.2.0-phase5'
        $driverHeader = Join-Path $FreezeRoot 'driver\src\DmsFreezeFlt.h'
        if (Test-Path -LiteralPath $driverHeader) {
            $m = Select-String -LiteralPath $driverHeader -Pattern 'define\s+DMSFZ_DRIVER_VERSION\s+L"([^"]+)"' | Select-Object -First 1
            if ($m) { $driverVersion = $m.Matches[0].Groups[1].Value }
        }
        $protocolVersion = 2
        $ioctlHeader = Join-Path $FreezeRoot 'driver\include\DmsFreezeFltIoctl.h'
        if (Test-Path -LiteralPath $ioctlHeader) {
            $m = Select-String -LiteralPath $ioctlHeader -Pattern 'define\s+DMSFZ_PROTOCOL_VERSION\s+(\d+)' | Select-Object -First 1
            if ($m) { $protocolVersion = [int] $m.Matches[0].Groups[1].Value }
        }

        # Capabilities come from the DMSFZ_CAP_* defines of the driver header (the driver sources are the one place that says what the driver can do),
        # PHASE6_DESIGN.md section 7 when the header is not there. DMSFZ_CAP_PASS_THROUGH_ONLY is a protocol 1 leftover that is no longer reported.
        $capabilities = @('ram_overlay', 'disk_overlay', 'system_volume', 'pass_through_ranges', 'control_block', 'overlay_encryption')
        if (Test-Path -LiteralPath $ioctlHeader) {
            $found = @(Select-String -LiteralPath $ioctlHeader -Pattern 'define\s+DMSFZ_CAP_([A-Z0-9_]+)\s+0x' |
                ForEach-Object { $_.Matches[0].Groups[1].Value.ToLowerInvariant() } |
                Where-Object { $_ -ne 'pass_through_only' })
            if ($found.Count -gt 0) { $capabilities = $found }
        }

        # The manifest must describe the BINARY, not the sources: the engine records these capabilities when it installs the package and then
        # provisions layouts accordingly. A .sys built from older sources (the version string it carries differs from the header's) would make the
        # engine believe in a protocol it does not speak, so such a package is described as the protocol 2 RAM overlay driver it is.
        $latin1 = [Text.Encoding]::GetEncoding(28591)
        $sysText = $latin1.GetString([IO.File]::ReadAllBytes((Join-Path $driverStage 'DmsFreezeFlt.sys')))
        $versionMarker = $latin1.GetString([Text.Encoding]::Unicode.GetBytes($driverVersion))
        $sysMatchesHeader = $sysText.Contains($versionMarker)
        $manifestNote = $null
        if (-not $sysMatchesHeader) {
            Write-Warning "DmsFreezeFlt.sys does not carry the version '$driverVersion' of the driver sources: it was built from older sources. driver.json describes it as protocol 2 with the RAM overlay only."
            $capabilities = @('ram_overlay')
            $protocolVersion = 2
            $manifestNote = "the binary does not match the driver sources ($driverVersion); capabilities limited to what protocol 2 offers"
        }

        $manifest = [ordered] @{
            version          = $driverVersion
            protocol_version = $protocolVersion
            capabilities     = @($capabilities)
            signing          = 'test'
            sys_sha256       = (Get-FileHash -LiteralPath (Join-Path $driverStage 'DmsFreezeFlt.sys') -Algorithm SHA256).Hash.ToLowerInvariant()
        }
        if ($manifestNote) { $manifest['note'] = $manifestNote }
        Set-Content -LiteralPath (Join-Path $driverStage 'driver.json') -Encoding Ascii -Value ($manifest | ConvertTo-Json)
        Write-Step "Driver package $driverVersion (protocol $protocolVersion, capabilities: $($capabilities -join ', '), test-signed) added from $DriverPackage"
    }

    # ----- 3. assemble ---------------------------------------------------------------------------------------------------------

    Copy-Item -LiteralPath (Join-Path $FreezeRoot 'installer\install-engine.ps1') -Destination $installer
    Copy-Item -LiteralPath (Join-Path $FreezeRoot 'installer\uninstall-engine.ps1') -Destination $installer

    # The WinPE-side runner template of the experimental recovery provider (next to dmsfreeze.exe: 'recovery build-winpe' copies it into the customer-built WinPE). WinPE itself is never shipped.
    $runnerDir = Join-Path $bin 'recovery\winpe'
    New-Item -ItemType Directory -Force -Path $runnerDir | Out-Null
    Copy-Item -LiteralPath (Join-Path $FreezeRoot 'recovery\winpe\dms-recovery-runner.ps1') -Destination $runnerDir
    # The loader goes into WinPE; the runner is also staged next to every request, so runner fixes ship with the engine.
    Copy-Item -LiteralPath (Join-Path $FreezeRoot 'recovery\winpe\dms-recovery-loader.ps1') -Destination $runnerDir

    Set-Content -LiteralPath (Join-Path $stage 'VERSION') -Value $version -Encoding Ascii
    Set-Content -LiteralPath (Join-Path $stage 'INSTALL.txt') -Encoding Ascii -Value @(
        "DMS Freeze engine $version ($RuntimeId)",
        'Install:   from an elevated PowerShell prompt, run  .\installer\install-engine.ps1   (add -Upgrade to replace an existing install).',
        'Uninstall: .\installer\uninstall-engine.ps1  (refuses while the computer is protected; see its help).',
        'vhdx:      the experimental certificate-free protection needs no driver. Plan the layout with  bin\dmsfreeze.exe vhdx provision --base <baseline.vhdx> --dry-run'
    )
    if ($null -ne $driverStage) {
        Add-Content -LiteralPath (Join-Path $stage 'INSTALL.txt') -Encoding Ascii -Value 'Driver:    driver\ holds the TEST-signed native volume filter. Installing the engine only copies it; the engine installs it when a native configuration is applied (needs test signing).'
    }

    # Every package and runtime pack the binaries ship with, from the deps.json files.
    $dependencies = New-Object System.Collections.Generic.SortedSet[string]
    foreach ($depsFile in Get-ChildItem -LiteralPath $bin -Filter '*.deps.json') {
        $deps = Get-Content -LiteralPath $depsFile.FullName -Raw | ConvertFrom-Json
        if ($null -eq $deps.PSObject.Properties['libraries']) { continue }
        foreach ($library in $deps.libraries.PSObject.Properties) {
            $type = [string] $library.Value.type
            if ($type -eq 'package' -or $type -eq 'runtimepack') {
                [void] $dependencies.Add(("{0}  [{1}]" -f $library.Name.Replace('/', ' '), $type))
            }
        }
    }
    Set-Content -LiteralPath (Join-Path $stage 'dependencies.txt') -Encoding Ascii -Value @($dependencies)
    Write-Step "$($dependencies.Count) third-party packages / runtime packs listed in dependencies.txt"

    $sumLines = New-Object System.Collections.Generic.List[string]
    $hashRoots = @($bin, $installer)
    if ($null -ne $driverStage) { $hashRoots += $driverStage }
    foreach ($file in Get-ChildItem -LiteralPath $hashRoots -Recurse -File | Sort-Object FullName) {
        $hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
        $relative = (Get-RelativePath $stage $file.FullName)
        [void] $sumLines.Add("$hash  $relative")
    }
    Set-Content -LiteralPath (Join-Path $stage 'SHA256SUMS') -Encoding Ascii -Value $sumLines.ToArray()
    Write-Step "$($sumLines.Count) files hashed in SHA256SUMS"

    # ----- 4. zip --------------------------------------------------------------------------------------------------------------

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null
    $zip = Join-Path $OutputDirectory "$releaseName.zip"
    if (Test-Path -LiteralPath $zip) { Remove-Item -LiteralPath $zip -Force }

    # Entries are written one by one so their names use forward slashes, as the zip format requires
    # (ZipFile.CreateFromDirectory on Windows PowerShell 5.1 writes backslashes).
    $zipStream = [System.IO.File]::Open($zip, [System.IO.FileMode]::Create)
    try {
        $archive = New-Object System.IO.Compression.ZipArchive($zipStream, [System.IO.Compression.ZipArchiveMode]::Create)
        try {
            foreach ($file in Get-ChildItem -LiteralPath $stage -Recurse -File | Sort-Object FullName) {
                $entryName = $releaseName + '/' + (Get-RelativePath $stage $file.FullName)
                [void] [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                    $archive, $file.FullName, $entryName, [System.IO.Compression.CompressionLevel]::Optimal)
            }
        }
        finally {
            $archive.Dispose()
        }
    }
    finally {
        $zipStream.Dispose()
    }

    $zipHash = (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash.ToLowerInvariant()
    Set-Content -LiteralPath "$zip.sha256" -Encoding Ascii -Value ("$zipHash  " + (Split-Path -Leaf $zip))

    if (-not $KeepStaging) { Remove-Item -LiteralPath $stageRoot -Recurse -Force }

    $size = [Math]::Round((Get-Item -LiteralPath $zip).Length / 1MB, 1)
    Write-Step "Release: $zip ($size MB)"
    Write-Step "SHA-256: $zipHash"
}
finally {
    Pop-Location
}
