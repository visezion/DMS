param(
  [Parameter(Mandatory = $true)][string]$AgentRoot,
  [Parameter(Mandatory = $true)][string]$OutputRoot,
  [Parameter(Mandatory = $false)][string]$FreezeRoot = "",
  [Parameter(Mandatory = $true)][string]$Version,
  [Parameter(Mandatory = $false)][string]$Runtime = "win-x64",
  [Parameter(Mandatory = $false)][string]$SelfContained = "true",
  [Parameter(Mandatory = $false)][int]$RetentionDays = 7,
  [Parameter(Mandatory = $false)][int]$RetentionCount = 10
)

$ErrorActionPreference = "Stop"
$ProgressPreference = "SilentlyContinue"

Add-Type -AssemblyName System.IO.Compression.FileSystem

$sdkVersion = "10.0.104"
$dotnetRoot = Join-Path $AgentRoot ".dotnet"
$dotnetExe = "dotnet"

function Ensure-LocalDotNet {
  param(
    [Parameter(Mandatory = $true)][string]$DotnetRoot,
    [Parameter(Mandatory = $true)][string]$SdkVersion
  )

  $exe = Join-Path $DotnetRoot "dotnet.exe"
  if (Test-Path $exe) {
    return $exe
  }

  New-Item -ItemType Directory -Path $DotnetRoot -Force | Out-Null
  $installer = Join-Path $DotnetRoot "dotnet-install.ps1"
  if (!(Test-Path $installer)) {
    try {
      [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
      Invoke-WebRequest -UseBasicParsing -Uri "https://dot.net/v1/dotnet-install.ps1" -OutFile $installer
    }
    catch {
      throw "Unable to download dotnet-install.ps1. Install .NET SDK $SdkVersion (x64) manually."
    }
  }

  & powershell -NoProfile -ExecutionPolicy Bypass -File $installer -Version $SdkVersion -InstallDir $DotnetRoot -Architecture "x64" -NoPath *> $null
  if ($LASTEXITCODE -ne 0) {
    throw "dotnet-install.ps1 failed with exit code $LASTEXITCODE. Install .NET SDK $SdkVersion (x64) manually."
  }

  if (!(Test-Path $exe)) {
    throw "Local .NET SDK install did not produce dotnet.exe at $exe"
  }

  return $exe
}

function Assert-PublishOutput {
  param(
    [Parameter(Mandatory = $true)][string]$PublishDir,
    [Parameter(Mandatory = $true)][bool]$SelfContained
  )

  $requiredFiles = @(
    "Dms.Agent.Service.exe",
    "Dms.Agent.Service.dll",
    "Dms.Agent.Core.dll",
    "Dms.Agent.Service.deps.json",
    "Dms.Freeze.Client.dll",
    "Dms.Freeze.Core.dll"
  )

  if ($SelfContained) {
    $requiredFiles += @(
      "hostfxr.dll",
      "hostpolicy.dll",
      "coreclr.dll"
    )
  }

  $missing = @()
  foreach ($name in $requiredFiles) {
    if (-not (Test-Path (Join-Path $PublishDir $name) -PathType Leaf)) {
      $missing += $name
    }
  }

  if ($missing.Count -gt 0) {
    throw "Publish output is incomplete. Missing files: $($missing -join ', ')"
  }
}

function Remove-OldArtifacts {
  param(
    [Parameter(Mandatory = $true)][string]$RootPath,
    [Parameter(Mandatory = $true)][string]$Pattern,
    [Parameter(Mandatory = $true)][int]$Days,
    [Parameter(Mandatory = $true)][int]$KeepCount
  )

  if (!(Test-Path $RootPath)) { return }

  $cutoff = (Get-Date).AddDays(-1 * [Math]::Abs($Days))
  $items = Get-ChildItem -Path $RootPath -Filter $Pattern -ErrorAction SilentlyContinue |
    Sort-Object LastWriteTime -Descending

  if ($null -eq $items) { return }

  $index = 0
  foreach ($item in $items) {
    $index++
    $shouldKeep = $index -le [Math]::Max(1, $KeepCount)
    $isOld = $item.LastWriteTime -lt $cutoff

    if (-not $shouldKeep -or $isOld) {
      try {
        if ($item.PSIsContainer) {
          Remove-Item $item.FullName -Recurse -Force -ErrorAction Stop
        }
        else {
          Remove-Item $item.FullName -Force -ErrorAction Stop
        }
      }
      catch {
        # Ignore locked artifacts; they will be retried on next run.
      }
    }
  }
}

function New-ZipWithRetry {
  param(
    [Parameter(Mandatory = $true)][string]$SourceDir,
    [Parameter(Mandatory = $true)][string]$DestinationZipPath,
    [Parameter(Mandatory = $false)][int]$MaxAttempts = 5
  )

  $tempZip = Join-Path ([System.IO.Path]::GetTempPath()) ("dms-agent-" + [Guid]::NewGuid().ToString("N") + ".zip")

  for ($attempt = 1; $attempt -le $MaxAttempts; $attempt++) {
    try {
      if (Test-Path $tempZip) {
        Remove-Item $tempZip -Force -ErrorAction SilentlyContinue
      }

      [System.IO.Compression.ZipFile]::CreateFromDirectory($SourceDir, $tempZip, [System.IO.Compression.CompressionLevel]::Optimal, $false)

      if (Test-Path $DestinationZipPath) {
        Remove-Item $DestinationZipPath -Force -ErrorAction SilentlyContinue
      }

      Move-Item -Path $tempZip -Destination $DestinationZipPath -Force
      return
    }
    catch {
      if ($attempt -ge $MaxAttempts) {
        throw
      }

      Start-Sleep -Milliseconds (1000 * $attempt)
    }
  }
}

if (!(Test-Path $AgentRoot)) {
  throw "AgentRoot does not exist: $AgentRoot"
}

# The agent project references the DMS Freeze client SDK (freeze\src\Dms.Freeze.Client) in the folder next to the agent folder.
if ([string]::IsNullOrWhiteSpace($FreezeRoot)) {
  $FreezeRoot = Join-Path (Split-Path -Path ([System.IO.Path]::GetFullPath($AgentRoot)) -Parent) "freeze"
}
$FreezeRoot = [System.IO.Path]::GetFullPath($FreezeRoot).TrimEnd('\', '/')
$freezeClientProject = Join-Path $FreezeRoot "src\Dms.Freeze.Client\Dms.Freeze.Client.csproj"
if (!(Test-Path $freezeClientProject)) {
  throw "DMS Freeze sources not found: $freezeClientProject (the agent references the freeze folder next to the agent folder; pass -FreezeRoot to use another location)"
}

if (!(Test-Path $OutputRoot)) {
  New-Item -ItemType Directory -Path $OutputRoot -Force | Out-Null
}

$safeVersion = ($Version -replace '[^0-9A-Za-z\.\-_]', '-').Trim('-')
if ([string]::IsNullOrWhiteSpace($safeVersion)) { $safeVersion = "build" }
$safeRuntime = ($Runtime -replace '[^0-9A-Za-z\.\-_]', '-').Trim('-')
if ([string]::IsNullOrWhiteSpace($safeRuntime)) { $safeRuntime = "win-x64" }
$buildId = ([Guid]::NewGuid().ToString("N").Substring(0,8))

$publishDir = Join-Path $AgentRoot "dist\agent-build-$safeVersion-$safeRuntime-$buildId"
$bundleDir = Join-Path $AgentRoot "dist\bundle-$safeVersion-$safeRuntime-$buildId"
$guiPublishDir = Join-Path $AgentRoot "dist\gui-installer-$safeRuntime-$buildId"
$guiTemplatePath = Join-Path $AgentRoot "dist\installer-gui-template.exe"
$installerDir = Join-Path $AgentRoot "installer"
$dotnetHome = Join-Path $AgentRoot ".dotnet-home"
$nugetPackages = Join-Path $dotnetHome ".nuget\packages"
$nugetHttpCache = Join-Path $dotnetHome ".nuget\http-cache"
$nugetPluginCache = Join-Path $dotnetHome ".nuget\plugins-cache"
$localAppData = Join-Path $dotnetHome "AppData\Local"
$appData = Join-Path $dotnetHome "AppData\Roaming"
$tempPath = Join-Path $dotnetHome "Temp"
$programData = "C:\ProgramData"
$programFiles = ${env:ProgramFiles}
$programFilesX86 = ${env:ProgramFiles(x86)}

if ([string]::IsNullOrWhiteSpace($programFiles)) { $programFiles = "C:\Program Files" }
if ([string]::IsNullOrWhiteSpace($programFilesX86)) { $programFilesX86 = "C:\Program Files (x86)" }

New-Item -ItemType Directory -Path $dotnetHome -Force | Out-Null
New-Item -ItemType Directory -Path $nugetPackages -Force | Out-Null
New-Item -ItemType Directory -Path $nugetHttpCache -Force | Out-Null
New-Item -ItemType Directory -Path $nugetPluginCache -Force | Out-Null
New-Item -ItemType Directory -Path $localAppData -Force | Out-Null
New-Item -ItemType Directory -Path $appData -Force | Out-Null
New-Item -ItemType Directory -Path $tempPath -Force | Out-Null
New-Item -ItemType Directory -Path $programData -Force | Out-Null

Remove-OldArtifacts -RootPath (Join-Path $AgentRoot "dist") -Pattern "agent-build-*" -Days $RetentionDays -KeepCount $RetentionCount
Remove-OldArtifacts -RootPath (Join-Path $AgentRoot "dist") -Pattern "bundle-*" -Days $RetentionDays -KeepCount $RetentionCount
Remove-OldArtifacts -RootPath $OutputRoot -Pattern "dms-agent-*.zip" -Days $RetentionDays -KeepCount $RetentionCount

$env:DOTNET_CLI_TELEMETRY_OPTOUT = "1"
$env:DOTNET_SKIP_FIRST_TIME_EXPERIENCE = "1"
$env:DOTNET_NOLOGO = "1"
# No MSBuild or compiler server left running after the build: on a small server they kept about 750 MB of memory.
$env:MSBUILDDISABLENODEREUSE = "1"
$env:DOTNET_CLI_USE_MSBUILD_SERVER = "0"
$env:UseSharedCompilation = "false"
$env:DOTNET_CLI_HOME = $dotnetHome
$env:MSBuildEnableWorkloadResolver = "false"
$env:NUGET_XMLDOC_MODE = "skip"
$env:HOME = $dotnetHome
$env:USERPROFILE = $dotnetHome
$env:LOCALAPPDATA = $localAppData
$env:APPDATA = $appData
$env:ALLUSERSPROFILE = $programData
$env:ProgramData = $programData
$env:ProgramFiles = $programFiles
Set-Item -Path 'Env:ProgramFiles(x86)' -Value $programFilesX86
$env:TEMP = $tempPath
$env:TMP = $tempPath
$env:NUGET_PACKAGES = $nugetPackages
$env:NUGET_HTTP_CACHE_PATH = $nugetHttpCache
$env:NUGET_PLUGINS_CACHE_PATH = $nugetPluginCache
$env:NUGET_COMMON_APPLICATION_DATA = $programData
$dotnetExe = Ensure-LocalDotNet -DotnetRoot $dotnetRoot -SdkVersion $sdkVersion
$env:DOTNET_ROOT = $dotnetRoot
$env:PATH = "$dotnetRoot;$env:PATH"

$sc = if ($SelfContained -eq "true") { "true" } else { "false" }
$publishSingleFile = "false"
$nugetConfigPath = Join-Path $dotnetHome "NuGet.Config"
$nugetConfigXml = @"
<?xml version="1.0" encoding="utf-8"?>
<configuration>
  <packageSources>
    <clear />
    <add key="nuget.org" value="https://api.nuget.org/v3/index.json" />
  </packageSources>
  <config>
    <add key="globalPackagesFolder" value="$nugetPackages" />
  </config>
</configuration>
"@
if (Test-Path $nugetConfigPath) { Remove-Item $nugetConfigPath -Force }
[System.IO.File]::WriteAllText($nugetConfigPath, $nugetConfigXml, [System.Text.UTF8Encoding]::new($false))

Push-Location $AgentRoot
try {
  $restoreTarget = ".\src\Dms.Agent.Service\Dms.Agent.Service.csproj"
  & $dotnetExe restore $restoreTarget -r $safeRuntime "-p:DmsFreezeRoot=$FreezeRoot" --nologo --configfile $nugetConfigPath --packages $nugetPackages
  if ($LASTEXITCODE -ne 0) { throw "dotnet restore failed with exit code $LASTEXITCODE" }

  $informationalVersion = "$safeVersion+$buildId"
  & $dotnetExe publish $restoreTarget -c Release -r $safeRuntime -p:PublishSingleFile=$publishSingleFile -p:SelfContained=$sc -p:InformationalVersion=$informationalVersion -p:Version=$safeVersion "-p:DmsFreezeRoot=$FreezeRoot" -p:TreatWarningsAsErrors=false --no-restore -o $publishDir --nologo
  if ($LASTEXITCODE -ne 0) { throw "dotnet publish failed with exit code $LASTEXITCODE" }

  if (!(Test-Path $publishDir)) {
    throw "Publish output folder missing: $publishDir"
  }

  Assert-PublishOutput -PublishDir $publishDir -SelfContained ($sc -eq "true")

  $guiProject = ".\src\Dms.Agent.GuiInstaller\Dms.Agent.GuiInstaller.csproj"
  if (Test-Path $guiProject) {
    & $dotnetExe restore $guiProject -r $safeRuntime --nologo --configfile $nugetConfigPath --packages $nugetPackages
    if ($LASTEXITCODE -ne 0) { throw "dotnet restore failed for GUI installer with exit code $LASTEXITCODE" }

    & $dotnetExe publish $guiProject -c Release -r $safeRuntime -p:PublishSingleFile=true -p:SelfContained=true --no-restore -o $guiPublishDir --nologo
    if ($LASTEXITCODE -ne 0) { throw "dotnet publish failed for GUI installer with exit code $LASTEXITCODE" }

    $guiExe = Join-Path $guiPublishDir "Dms.Agent.GuiInstaller.exe"
    if (Test-Path $guiExe) {
      Copy-Item $guiExe -Destination $guiTemplatePath -Force
    }
  }

  New-Item -ItemType Directory -Path $bundleDir -Force | Out-Null
  New-Item -ItemType Directory -Path (Join-Path $bundleDir "agent") -Force | Out-Null
  Copy-Item "$publishDir\*" -Destination (Join-Path $bundleDir "agent") -Recurse -Force

  if (Test-Path $installerDir) {
    Copy-Item $installerDir -Destination (Join-Path $bundleDir "installer") -Recurse -Force
  }

  $readme = @"
DMS Agent Bundle
Version: $safeVersion
Runtime: $safeRuntime
SelfContained: $sc
PublishSingleFile: $publishSingleFile
BuiltAt: $(Get-Date -Format o)
"@
  Set-Content -Path (Join-Path $bundleDir "README.txt") -Value $readme

  $zipName = "dms-agent-$safeVersion-$safeRuntime-$buildId.zip"
  $zipPath = Join-Path $OutputRoot $zipName
  New-ZipWithRetry -SourceDir $bundleDir -DestinationZipPath $zipPath

  Write-Output "Build completed. Artifact: $zipPath"
}
finally {
  Pop-Location
  # The zip holds everything; the publish and bundle folders (several hundred MB each) are not kept (they filled the disk).
  foreach ($dir in @($publishDir, $bundleDir, $guiPublishDir)) {
    if (Test-Path $dir) { Remove-Item $dir -Recurse -Force -ErrorAction SilentlyContinue }
  }
}
