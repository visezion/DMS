param(
  [Parameter(Mandatory = $false)][string]$Version = "",
  [Parameter(Mandatory = $false)][string]$Runtime = "win-x64",
  [Parameter(Mandatory = $false)][string]$OutputRoot = "",
  [Parameter(Mandatory = $false)][switch]$SkipTests
)

# Publishes DMS Desktop as one self-contained single-file exe (no .NET install needed on the user's PC).
# Output: desktop\dist\desktop-<version>-<runtime>\DMS Desktop.exe  (dist\ is gitignored)

$ErrorActionPreference = "Stop"
$ProgressPreference = "SilentlyContinue"

$root = $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($Version)) {
  $versionFile = Join-Path $root "..\VERSION"
  $Version = if (Test-Path $versionFile) { (Get-Content $versionFile -Raw).Trim() } else { "0.0.0" }
}
if ($Version -notmatch '^[0-9]+\.[0-9]+\.[0-9]+([\-+][0-9A-Za-z\.\-]+)?$') {
  throw "Version '$Version' is not a valid version (expected 1.2.3)."
}
if ([string]::IsNullOrWhiteSpace($OutputRoot)) { $OutputRoot = Join-Path $root "dist" }

$dotnet = "dotnet"
$env:DOTNET_CLI_TELEMETRY_OPTOUT = "1"
$env:DOTNET_NOLOGO = "1"

if (-not $SkipTests) {
  & $dotnet test (Join-Path $root "src\Dms.Desktop.Tests\Dms.Desktop.Tests.csproj") -c Release -p:Version=$Version
  if ($LASTEXITCODE -ne 0) { throw "Tests failed with exit code $LASTEXITCODE." }
}

$safeRuntime = $Runtime -replace '[^A-Za-z0-9\-]', ''
$publishDir = Join-Path $OutputRoot "desktop-$Version-$safeRuntime"
if (Test-Path $publishDir) { Remove-Item -Recurse -Force $publishDir }

& $dotnet publish (Join-Path $root "src\Dms.Desktop\Dms.Desktop.csproj") `
  -c Release -r $Runtime --self-contained true `
  -p:PublishSingleFile=true `
  -p:IncludeNativeLibrariesForSelfExtract=true `
  -p:EnableCompressionInSingleFile=true `
  -p:DebugType=None -p:DebugSymbols=false `
  -p:Version=$Version `
  -o $publishDir
if ($LASTEXITCODE -ne 0) { throw "dotnet publish failed with exit code $LASTEXITCODE." }

Get-ChildItem $publishDir -Filter *.xml -File | Remove-Item -Force  # reference docs from the WebView2 package, not needed at run time
$exe = Join-Path $publishDir "DMS Desktop.exe"
if (-not (Test-Path $exe -PathType Leaf)) { throw "Publish output is incomplete: $exe is missing." }

$size = [math]::Round((Get-Item $exe).Length / 1MB, 1)
Write-Host "Built DMS Desktop $Version ($Runtime)"
Write-Host "  $exe  ($size MB)"
Write-Host "Give users this one file. It needs the WebView2 Runtime (part of Windows 10/11)."
