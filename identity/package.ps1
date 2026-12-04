<#
.SYNOPSIS
  Builds the credential provider and the logon service and writes the install package for the DMS agent.
  BUILD ONLY: nothing is registered, installed or started.

.DESCRIPTION
  Output (identity\dist\):
    dms-identity-logon-<version>.zip   containing exactly
        DmsCredentialProvider.dll      (x64 Release, static CRT)
        DmsLogonService.exe            (self-contained single-file win-x64)
        identity-manifest.json         { "version", "clsid", "filter_clsid", "files": [ { "path", "sha256" } ] }
    identity-manifest.json             a copy next to the zip, for inspection
    dms-identity-logon-<version>.zip.sha256

  The CLSIDs (provider and filter) are read from credential-provider\src\Clsid.h.

.PARAMETER Version
  Package version x.y.z (default 0.2.2).
#>
[CmdletBinding()]
param(
    [ValidatePattern('^\d+\.\d+\.\d+$')]
    [string]$Version = '0.2.2',
    [string]$MSBuild = ''
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$cp = Join-Path $root 'credential-provider'
$svc = Join-Path $root 'logon-service'
$dist = Join-Path $root 'dist'
$stage = Join-Path $dist "stage-$Version"

if (-not $MSBuild) {
    $vswhere = Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer\vswhere.exe'
    $found = & $vswhere -latest -products '*' -requires Microsoft.VisualStudio.Component.VC.Tools.x86.x64 -find 'MSBuild\**\Bin\MSBuild.exe' | Select-Object -First 1
    if (-not $found) { throw 'MSBuild with the C++ toolset (VC.Tools.x86.x64) was not found. Install the "Desktop development with C++" workload.' }
    $MSBuild = $found
}

$clsidMatch = Select-String -Path (Join-Path $cp 'src\Clsid.h') -Pattern 'DMS_CLSID_STRING\s+L"(\{[0-9A-Fa-f\-]{36}\})"'
if (-not $clsidMatch) { throw 'Could not read the CLSID from src\Clsid.h' }
$clsid = $clsidMatch.Matches[0].Groups[1].Value
$filterMatch = Select-String -Path (Join-Path $cp 'src\Clsid.h') -Pattern 'DMS_FILTER_CLSID_STRING\s+L"(\{[0-9A-Fa-f\-]{36}\})"'
if (-not $filterMatch) { throw 'Could not read the filter CLSID from src\Clsid.h' }
$filterClsid = $filterMatch.Matches[0].Groups[1].Value

Write-Host '== Credential provider (x64 Release)'
& $MSBuild (Join-Path $cp 'DmsCredentialProvider.sln') -p:Configuration=Release -p:Platform=x64 -m -nologo -v:m
if ($LASTEXITCODE -ne 0) { throw 'C++ build failed.' }

Write-Host '== Logon service (self-contained single file, win-x64)'
$publishDir = Join-Path $dist "publish-$Version"
& dotnet publish (Join-Path $svc 'src\Dms.Identity.LogonService\Dms.Identity.LogonService.csproj') -c Release -r win-x64 --self-contained true `
    -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true -p:Version=$Version -o $publishDir
if ($LASTEXITCODE -ne 0) { throw 'dotnet publish failed.' }

if (Test-Path $stage) { Remove-Item -Recurse -Force $stage }
New-Item -ItemType Directory -Force -Path $stage | Out-Null
Copy-Item (Join-Path $cp 'build\Release\DmsCredentialProvider.dll') (Join-Path $stage 'DmsCredentialProvider.dll')
Copy-Item (Join-Path $publishDir 'DmsLogonService.exe') (Join-Path $stage 'DmsLogonService.exe')

$files = @()
foreach ($name in @('DmsCredentialProvider.dll', 'DmsLogonService.exe')) {
    $hash = (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $stage $name)).Hash.ToLowerInvariant()
    $files += [ordered]@{ path = $name; sha256 = $hash }
}
$manifest = [ordered]@{ version = $Version; clsid = $clsid; filter_clsid = $filterClsid; files = $files }
$json = $manifest | ConvertTo-Json -Depth 5
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[IO.File]::WriteAllText((Join-Path $stage 'identity-manifest.json'), $json, $utf8NoBom)

New-Item -ItemType Directory -Force -Path $dist | Out-Null
$zip = Join-Path $dist "dms-identity-logon-$Version.zip"
if (Test-Path $zip) { Remove-Item -Force $zip }
Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $zip
Copy-Item (Join-Path $stage 'identity-manifest.json') (Join-Path $dist 'identity-manifest.json') -Force
$zipHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $zip).Hash.ToLowerInvariant()
[IO.File]::WriteAllText("$zip.sha256", "$zipHash  $(Split-Path $zip -Leaf)`n", $utf8NoBom)

Remove-Item -Recurse -Force $stage, $publishDir
Write-Host "Package: $zip"
Write-Host "sha256 : $zipHash"
Write-Host 'Nothing was registered or installed. Registration is done by the DMS agent (or the lab scripts) on LAB PCs only.'
