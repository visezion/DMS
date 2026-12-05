<#
  DMS on Windows: php-cgi FastCGI pool supervisor.
  Run by the "DmsPhp" Windows service (WinSW). php-cgi on Windows serves one request at a time per process, so this script keeps
  N php-cgi processes alive on consecutive loopback ports; Caddy balances across them. A process that exits (PHP_FCGI_MAX_REQUESTS
  recycling or a crash) is restarted within two seconds. Not meant to be run by hand.
#>
param(
    [Parameter(Mandatory = $true)][string]$PhpDir,
    [Parameter(Mandatory = $true)][string]$WorkDir,
    [ValidateRange(1, 64)][int]$Workers = 8,
    [ValidateRange(1024, 65000)][int]$BasePort = 9000
)

$ErrorActionPreference = 'Stop'
$phpCgi = Join-Path $PhpDir 'php-cgi.exe'
$ini = Join-Path $PhpDir 'php.ini'
if (-not (Test-Path -LiteralPath $phpCgi)) { throw "php-cgi.exe not found: $phpCgi" }

function Write-Log([string]$Message) {
    Write-Output ('{0:u} {1}' -f (Get-Date), $Message)
}

function Start-Worker([int]$Port) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $phpCgi
    $psi.Arguments = '-c "' + $ini + '" -b 127.0.0.1:' + $Port
    $psi.WorkingDirectory = $WorkDir
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.EnvironmentVariables['PHP_FCGI_MAX_REQUESTS'] = '500'
    return [System.Diagnostics.Process]::Start($psi)
}

$slots = @{}
Write-Log "Starting $Workers php-cgi workers on 127.0.0.1:$BasePort-$($BasePort + $Workers - 1)"
try {
    while ($true) {
        for ($i = 0; $i -lt $Workers; $i++) {
            $port = $BasePort + $i
            $proc = $slots[$port]
            if (($null -eq $proc) -or $proc.HasExited) {
                if ($null -ne $proc) { Write-Log "worker on port $port exited with code $($proc.ExitCode); restarting" }
                try {
                    $slots[$port] = Start-Worker -Port $port
                }
                catch {
                    Write-Log "could not start worker on port ${port}: $($_.Exception.Message)"
                }
            }
        }
        Start-Sleep -Seconds 2
    }
}
finally {
    foreach ($proc in $slots.Values) {
        try { if ($null -ne $proc -and -not $proc.HasExited) { $proc.Kill() } } catch { }
    }
}
