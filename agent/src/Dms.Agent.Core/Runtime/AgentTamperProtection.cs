using System.Diagnostics;
using System.Security.Cryptography;
using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using System.Runtime.InteropServices;

namespace Dms.Agent.Core.Runtime;

public sealed class AgentTamperProtection
{
    private const string DefaultServiceName = AgentServiceNames.Canonical;
    private static readonly string ProgramData = Environment.GetEnvironmentVariable("ProgramData")
        ?? Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData)
        ?? @"C:\ProgramData";

    private readonly string _dmsRoot = Path.Combine(ProgramData, "DMS");
    private readonly string _securityRoot = Path.Combine(ProgramData, "DMS", "Security");
    private readonly string _manifestPath = Path.Combine(ProgramData, "DMS", "Security", "integrity-manifest.json");
    private readonly string _backupRoot = Path.Combine(ProgramData, "DMS", "Security", "backup");
    private readonly string _watchdogScriptPath = Path.Combine(ProgramData, "DMS", "Security", "watchdog-check.ps1");
    private readonly string _watchdogTaskName = "DMSAgent-Watchdog";

    public async Task<Dictionary<string, object?>> ApplyStartupHardeningAsync(CancellationToken cancellationToken)
    {
        if (string.Equals(Environment.GetEnvironmentVariable("DMS_TAMPER_PROTECTION_ENABLED"), "false", StringComparison.OrdinalIgnoreCase))
        {
            return new Dictionary<string, object?>
            {
                ["enabled"] = false,
                ["status"] = "disabled",
            };
        }

        if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return new Dictionary<string, object?>
            {
                ["enabled"] = true,
                ["status"] = "skipped_non_windows",
            };
        }

        Directory.CreateDirectory(_securityRoot);
        Directory.CreateDirectory(_backupRoot);

        var aclResult = await HardenSensitiveAclAsync(cancellationToken);
        var serviceResult = await HardenServiceAsync(cancellationToken);
        var watchdogResult = await EnsureWatchdogTaskAsync(cancellationToken);
        var integrityResult = await ValidateAndRepairCriticalFilesAsync(cancellationToken);

        return new Dictionary<string, object?>
        {
            ["enabled"] = true,
            ["status"] = "applied",
            ["acl"] = aclResult,
            ["service_acl"] = serviceResult,
            ["watchdog"] = watchdogResult,
            ["integrity"] = integrityResult,
        };
    }

    private async Task<Dictionary<string, object?>> HardenSensitiveAclAsync(CancellationToken cancellationToken)
    {
        var targets = new List<string>
        {
            Path.Combine(_dmsRoot, "enrollment-token.txt"),
            Path.Combine(_dmsRoot, "device-id.txt"),
            Path.Combine(_dmsRoot, "device-hmac-secret.txt"),
            Path.Combine(_dmsRoot, "api-base-url.txt"),
            Path.Combine(_dmsRoot, "behavior-ingest-token.txt"),
            Path.Combine(_dmsRoot, "device-request-signing.sk.b64"),
            Path.Combine(_dmsRoot, "last-error.txt"),
            Path.Combine(_dmsRoot, "Diagnostics", "last-error.txt"),
            Path.Combine(_dmsRoot, "Updates"),
            _securityRoot,
        };

        var entries = new List<object>();
        int failures = 0;

        foreach (string target in targets.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            bool exists = File.Exists(target) || Directory.Exists(target);
            if (!exists)
            {
                entries.Add(new { target, status = "missing" });
                continue;
            }

            // A folder passes its rights on to the files created in it; a file gets the plain rights.
            string args = Directory.Exists(target)
                ? $"\"{target}\" /inheritance:r /grant:r SYSTEM:(OI)(CI)(F) Administrators:(OI)(CI)(F)"
                : $"\"{target}\" /inheritance:r /grant:r SYSTEM:(F) Administrators:(F)";
            var result = await ProcessRunner.RunAsync("icacls.exe", args, cancellationToken);
            bool success = result.ExitCode == 0;
            if (!success)
            {
                failures++;
            }

            entries.Add(new
            {
                target,
                status = success ? "hardened" : "failed",
                exit_code = result.ExitCode,
                stderr = Truncate(result.StdErr, 512),
            });
        }

        return new Dictionary<string, object?>
        {
            ["targets"] = entries,
            ["failures"] = failures,
            ["success"] = failures == 0,
        };
    }

    /// <summary>
    /// Restricts the service itself: SYSTEM and Administrators keep full control, everybody else may only query it (see
    /// <see cref="ServiceSecurity"/>; a local administrator can still stop the service, which is detected and reported, not prevented).
    /// </summary>
    private async Task<Dictionary<string, object?>> HardenServiceAsync(CancellationToken cancellationToken)
    {
        string serviceName = Environment.GetEnvironmentVariable("DMS_SERVICE_NAME") ?? DefaultServiceName;
        try
        {
            return await ServiceSecurity.ApplyAsync(ProcessRunner.RunAsync, serviceName, cancellationToken);
        }
        catch (Exception ex) when (ex is System.ComponentModel.Win32Exception or InvalidOperationException)
        {
            return new Dictionary<string, object?> { ["service"] = serviceName, ["success"] = false, ["error"] = ex.Message };
        }
    }

    private async Task<Dictionary<string, object?>> EnsureWatchdogTaskAsync(CancellationToken cancellationToken)
    {
        string serviceName = Environment.GetEnvironmentVariable("DMS_SERVICE_NAME") ?? DefaultServiceName;
        // The watchdog starts whichever of the canonical name and the legacy name exists (installations from before the rename).
        // Preferred: the C# watchdog (Dms.Agent.Updater.exe --watchdog), in the agent folder that the App Control base policy allows by path rule.
        // A script under ProgramData would run in ConstrainedLanguage / be outside the allowed paths under an enforced policy.
        string updaterExe = Path.Combine(AppContext.BaseDirectory, ExeUpdateLauncher.UpdaterExeName);
        string taskCommand;
        string commandSource;
        if (File.Exists(updaterExe))
        {
            taskCommand = $"\"{updaterExe}\" --watchdog " + string.Join(" ", new[] { serviceName }.Concat(AgentServiceNames.All).Distinct(StringComparer.OrdinalIgnoreCase).Select(n => "\"" + n + "\""));
            commandSource = updaterExe;
        }
        else
        {
            // Development layout without the updater exe: the former script (cmdlets only).
            string names = string.Join(",", new[] { serviceName }.Concat(AgentServiceNames.All).Distinct(StringComparer.OrdinalIgnoreCase).Select(n => "'" + n.Replace("'", "''") + "'"));
            string scriptBody = string.Join(Environment.NewLine, new[]
            {
                "$ErrorActionPreference = 'SilentlyContinue'",
                $"foreach ($name in @({names})) {{",
                "  $svc = Get-Service -Name $name -ErrorAction SilentlyContinue",
                "  if ($null -eq $svc) { continue }",
                "  if ($svc.Status -ne 'Running') { Start-Service -Name $name -ErrorAction SilentlyContinue }",
                "  break",
                "}",
            });
            await File.WriteAllTextAsync(_watchdogScriptPath, scriptBody, cancellationToken);
            taskCommand = $"powershell.exe -NoProfile -ExecutionPolicy Bypass -File \"{_watchdogScriptPath}\"";
            commandSource = _watchdogScriptPath;
        }

        string escapedTaskCommand = ProcessRunner.EscapeForSchtasksTaskRun(taskCommand);
        string args = $"/Create /TN \"{_watchdogTaskName}\" /SC MINUTE /MO 2 /RU SYSTEM /RL HIGHEST /TR \"{escapedTaskCommand}\" /F";
        var result = await ProcessRunner.RunAsync("schtasks.exe", args, cancellationToken);

        return new Dictionary<string, object?>
        {
            ["task_name"] = _watchdogTaskName,
            ["script_path"] = commandSource,
            ["success"] = result.ExitCode == 0,
            ["exit_code"] = result.ExitCode,
            ["stderr"] = Truncate(result.StdErr, 512),
        };
    }

    private Task<Dictionary<string, object?>> ValidateAndRepairCriticalFilesAsync(CancellationToken cancellationToken)
    {
        string installRoot = AppContext.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
        Version? running = typeof(AgentTamperProtection).Assembly.GetName().Version;
        bool scheduleOnFailure = !string.Equals(Environment.GetEnvironmentVariable("DMS_TAMPER_SELF_HEAL_SCHEDULE_DISABLED"), "true", StringComparison.OrdinalIgnoreCase);

        var guard = new IntegrityGuard(
            installRoot,
            _securityRoot,
            running,
            (kind, detail) => Dms.Agent.Core.Security.AgentSecurityContext.Current.Events.Record(kind, detail),
            reparable => scheduleOnFailure ? ScheduleSelfHealScript(reparable) : null,
            restrictDirectory: IntegrityBaseline.RestrictAcl);
        return Task.FromResult(guard.Evaluate().Result);
    }

    /// <summary>The caller (<see cref="IntegrityGuard"/>) only passes files whose backup is of the SAME version as the running agent and matches the manifest.</summary>
    private string? ScheduleSelfHealScript(IReadOnlyList<(string File, string Backup)> reparable)
    {
        if (reparable.Count == 0)
        {
            return null;
        }

        string serviceName = Environment.GetEnvironmentVariable("DMS_SERVICE_NAME") ?? DefaultServiceName;
        string scriptPath = Path.Combine(_securityRoot, $"self-heal-{DateTimeOffset.UtcNow:yyyyMMddHHmmss}.cmd");
        var lines = new List<string>
        {
            "@echo off",
            "setlocal",
            "timeout /t 8 /nobreak >nul",
            $"sc stop \"{serviceName}\" >nul 2>&1",
            "timeout /t 3 /nobreak >nul",
        };

        foreach ((string target, string backupPath) in reparable)
        {
            lines.Add($"copy /y \"{backupPath}\" \"{target}\" >nul 2>&1");
        }

        lines.Add($"sc start \"{serviceName}\" >nul 2>&1");
        lines.Add("exit /b 0");

        File.WriteAllLines(scriptPath, lines);
        Process.Start(new ProcessStartInfo
        {
            FileName = "cmd.exe",
            Arguments = $"/c start \"\" /min \"{scriptPath}\"",
            UseShellExecute = false,
            CreateNoWindow = true,
            WindowStyle = ProcessWindowStyle.Hidden,
        });

        return scriptPath;
    }

    private static string Truncate(string? value, int maxLength = 1024)
    {
        string text = value ?? string.Empty;
        return text.Length <= maxLength ? text : text[..maxLength];
    }
}
