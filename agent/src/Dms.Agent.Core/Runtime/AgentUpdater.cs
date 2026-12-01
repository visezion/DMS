using System.Diagnostics;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Security;

namespace Dms.Agent.Core.Runtime;

/// <summary>The canonical Windows service name of the agent and the name older installations may still use.</summary>
public static class AgentServiceNames
{
    public const string Canonical = "DMSAgent";

    /// <summary>The name <c>Program.cs</c> used to register (with a space). Installations created by the installer script use <see cref="Canonical"/>.</summary>
    public const string Legacy = "DMS Agent";

    /// <summary>Both names, canonical first (the watchdog and the updater act on whichever exists).</summary>
    public static readonly string[] All = [Canonical, Legacy];

    /// <summary>The configured name (<c>DMS_SERVICE_NAME</c>), else the canonical one.</summary>
    public static string Configured(Func<string, string?>? environment = null)
    {
        string? value = (environment ?? Environment.GetEnvironmentVariable).Invoke("DMS_SERVICE_NAME");
        return string.IsNullOrWhiteSpace(value) ? Canonical : value.Trim();
    }

    /// <summary>The installed name: the canonical one if it exists, else the legacy one, else the canonical one.</summary>
    public static string ResolveInstalled(Func<string, bool> exists) =>
        exists(Canonical) ? Canonical : exists(Legacy) ? Legacy : Canonical;
}

/// <summary>Everything the detached updater needs; written into the script and into <c>pending-update.json</c>.</summary>
public sealed class AgentUpdatePlan
{
    public required string PendingId { get; init; }

    public required string InstallDirectory { get; init; }

    /// <summary>The verified, extracted new files (the folder that holds <c>Dms.Agent.Service.exe</c>).</summary>
    public required string SourceDirectory { get; init; }

    /// <summary>A copy of the running version, kept so that the update can be undone.</summary>
    public required string BackupDirectory { get; init; }

    public required string HealthPath { get; init; }

    public required string ResultPath { get; init; }

    public int RollbackWindowMinutes { get; init; } = 10;

    public string TargetSha256 { get; init; } = string.Empty;
}

public interface IUpdateLauncher
{
    /// <summary>Starts the detached updater. <paramref name="encodedCommand"/> is the Base64 UTF-16 script for <c>powershell -EncodedCommand</c>.</summary>
    void Launch(string encodedCommand);
}

/// <summary>Starts PowerShell with <c>-EncodedCommand</c>: no script file on disk that could be replaced, and no execution policy to bypass.</summary>
public sealed class PowerShellUpdateLauncher : IUpdateLauncher
{
    public void Launch(string encodedCommand) => Process.Start(new ProcessStartInfo
    {
        FileName = "powershell.exe",
        ArgumentList = { "-NoProfile", "-NonInteractive", "-EncodedCommand", encodedCommand },
        UseShellExecute = false,
        CreateNoWindow = true,
        WindowStyle = ProcessWindowStyle.Hidden,
    });
}

/// <summary>Builds the updater: stop, back up, swap, start, wait for the new version to check in, roll back on any failure.</summary>
public static class AgentUpdateScript
{
    public static string Build(AgentUpdatePlan plan)
    {
        string Q(string value) => "'" + value.Replace("'", "''") + "'";
        string names = string.Join(",", AgentServiceNames.All.Select(Q));
        return string.Join("\n", new[]
        {
            "$ErrorActionPreference = 'Stop'",
            $"$install = {Q(plan.InstallDirectory)}",
            $"$source = {Q(plan.SourceDirectory)}",
            $"$backup = {Q(plan.BackupDirectory)}",
            $"$health = {Q(plan.HealthPath)}",
            $"$resultPath = {Q(plan.ResultPath)}",
            $"$pendingId = {Q(plan.PendingId)}",
            $"$windowMinutes = {Math.Clamp(plan.RollbackWindowMinutes, 3, 60)}",
            $"$names = @({names})",
            "$svc = $null",
            "foreach ($n in $names) { if (Get-Service -Name $n -ErrorAction SilentlyContinue) { $svc = $n; break } }",
            "if ($null -eq $svc) { $svc = $names[0] }",
            "function Write-Result([string]$status, [string]$detail) {",
            "  $o = [ordered]@{ pending_id = $pendingId; status = $status; detail = $detail; utc = [DateTimeOffset]::UtcNow.ToString('o') }",
            "  $o | ConvertTo-Json | Set-Content -Path $resultPath -Encoding UTF8",
            "}",
            "function Stop-Agent { Stop-Service -Name $svc -Force -ErrorAction SilentlyContinue; $d = (Get-Date).AddSeconds(60); while ((Get-Service -Name $svc -ErrorAction SilentlyContinue).Status -ne 'Stopped' -and (Get-Date) -lt $d) { Start-Sleep -Seconds 1 } }",
            "Start-Sleep -Seconds 3",
            "try {",
            "  Stop-Agent",
            "  if (Test-Path -LiteralPath $backup) { Remove-Item -LiteralPath $backup -Recurse -Force }",
            "  New-Item -ItemType Directory -Force -Path $backup | Out-Null",
            "  Copy-Item -Path (Join-Path $install '*') -Destination $backup -Recurse -Force",
            "  Copy-Item -Path (Join-Path $source '*') -Destination $install -Recurse -Force",
            "  Start-Service -Name $svc",
            "  $deadline = (Get-Date).AddMinutes($windowMinutes)",
            "  $ok = $false",
            "  while ((Get-Date) -lt $deadline) {",
            "    if (Test-Path -LiteralPath $health) { try { $h = Get-Content -LiteralPath $health -Raw | ConvertFrom-Json; if ($h.pending_id -eq $pendingId) { $ok = $true; break } } catch { } }",
            "    Start-Sleep -Seconds 5",
            "  }",
            "  if (-not $ok) { throw 'the new version did not check in within the rollback window' }",
            "  Write-Result 'committed' ''",
            "} catch {",
            "  $err = $_.Exception.Message",
            "  try {",
            "    Stop-Agent",
            "    if (Test-Path -LiteralPath $backup) { Copy-Item -Path (Join-Path $backup '*') -Destination $install -Recurse -Force }",
            "    Start-Service -Name $svc",
            "    Write-Result 'rolled_back' $err",
            "  } catch {",
            "    Write-Result 'rollback_failed' ($err + ' / ' + $_.Exception.Message)",
            "  }",
            "}",
        });
    }

    /// <summary>Base64 of the UTF-16LE text, as <c>powershell -EncodedCommand</c> expects.</summary>
    public static string Encode(string script) => Convert.ToBase64String(Encoding.Unicode.GetBytes(script));
}

public static class AgentPackageLayout
{
    internal static readonly string[] RequiredFiles =
    [
        "Dms.Agent.Service.exe",
        "Dms.Agent.Service.dll",
        "Dms.Agent.Core.dll",
        "Dms.Freeze.Client.dll",
        "Dms.Freeze.Core.dll",
        "Dms.Agent.Service.deps.json",
        "Dms.Agent.Service.runtimeconfig.json",
    ];

    /// <summary>The folder inside the extracted package that holds the agent: <c>agent\</c> (the layout of the release zip) or the root itself.</summary>
    public static string? FindAgentRoot(string extractedDirectory)
    {
        foreach (string candidate in new[] { Path.Combine(extractedDirectory, "agent"), extractedDirectory })
        {
            if (File.Exists(Path.Combine(candidate, "Dms.Agent.Service.exe")))
            {
                return candidate;
            }
        }

        return null;
    }

    public static IReadOnlyList<string> Missing(string agentRoot) =>
        RequiredFiles.Where(file => !File.Exists(Path.Combine(agentRoot, file))).ToList();
}

/// <summary>The hand-over between the old and the new version during an update (all files in the SYSTEM-only update folder).</summary>
public sealed class AgentUpdateState
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };
    private readonly string _directory;

    public AgentUpdateState(string updatesDirectory)
    {
        _directory = updatesDirectory;
    }

    public string PendingPath => Path.Combine(_directory, "pending-update.json");

    public string HealthPath => Path.Combine(_directory, "update-health.json");

    public string ResultPath => Path.Combine(_directory, "update-result.json");

    public void WritePending(AgentUpdatePlan plan)
    {
        Directory.CreateDirectory(_directory);
        foreach (string stale in new[] { HealthPath, ResultPath })
        {
            if (File.Exists(stale))
            {
                File.Delete(stale);
            }
        }

        File.WriteAllText(PendingPath, JsonSerializer.Serialize(new PendingUpdate
        {
            PendingId = plan.PendingId,
            StartedAt = DateTimeOffset.UtcNow,
            DeadlineAt = DateTimeOffset.UtcNow.AddMinutes(plan.RollbackWindowMinutes),
            BackupDirectory = plan.BackupDirectory,
            TargetSha256 = plan.TargetSha256,
        }, Options));
    }

    /// <summary>
    /// Called by the running agent after a successful check-in: when an update is pending, the new version tells the updater that it is
    /// alive and in contact with the server (the updater then commits instead of rolling back).
    /// </summary>
    public bool MarkHealthyIfPending(string agentVersion)
    {
        PendingUpdate? pending = ReadPending();
        if (pending is null || File.Exists(HealthPath))
        {
            return false;
        }

        File.WriteAllText(HealthPath, JsonSerializer.Serialize(new { pending_id = pending.PendingId, version = agentVersion, at = DateTimeOffset.UtcNow.ToString("O") }));
        return true;
    }

    /// <summary>The outcome that the updater wrote (<c>committed</c>, <c>rolled_back</c>, <c>rollback_failed</c>); the state files are removed afterwards. <c>null</c> while nothing finished.</summary>
    public UpdateOutcome? CollectOutcome()
    {
        if (!File.Exists(ResultPath))
        {
            return null;
        }

        try
        {
            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(ResultPath));
            JsonElement root = document.RootElement;
            var outcome = new UpdateOutcome(
                root.TryGetProperty("pending_id", out JsonElement id) ? id.GetString() ?? string.Empty : string.Empty,
                root.TryGetProperty("status", out JsonElement status) ? status.GetString() ?? string.Empty : string.Empty,
                root.TryGetProperty("detail", out JsonElement detail) ? detail.GetString() ?? string.Empty : string.Empty);
            foreach (string path in new[] { PendingPath, HealthPath, ResultPath })
            {
                if (File.Exists(path))
                {
                    File.Delete(path);
                }
            }

            return outcome;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public PendingUpdate? ReadPending()
    {
        try
        {
            return File.Exists(PendingPath) ? JsonSerializer.Deserialize<PendingUpdate>(File.ReadAllText(PendingPath)) : null;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public sealed record UpdateOutcome(string PendingId, string Status, string Detail);

    public sealed class PendingUpdate
    {
        [JsonPropertyName("pending_id")]
        public string PendingId { get; set; } = string.Empty;

        [JsonPropertyName("started_at")]
        public DateTimeOffset StartedAt { get; set; }

        [JsonPropertyName("deadline_at")]
        public DateTimeOffset DeadlineAt { get; set; }

        [JsonPropertyName("backup_directory")]
        public string BackupDirectory { get; set; } = string.Empty;

        [JsonPropertyName("target_sha256")]
        public string TargetSha256 { get; set; } = string.Empty;
    }
}
