using System.Diagnostics;
using System.IO.Compression;
using System.Net;
using System.Net.Http;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using System.Runtime.InteropServices;
using System.Security.Principal;
using Dms.Agent.Core.Pki;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

internal static class AgentUninstallAuthorization
{
    public static (bool Allowed, string? Error, Dictionary<string, object?>? Details) Validate(Dictionary<string, object?> payload)
    {
        bool enforcementEnabled = !string.Equals(
            Environment.GetEnvironmentVariable("DMS_AGENT_UNINSTALL_REQUIRE_CONFIRMATION"),
            "false",
            StringComparison.OrdinalIgnoreCase);

        if (!enforcementEnabled)
        {
            return (true, null, new Dictionary<string, object?>
            {
                ["enforcement_enabled"] = false,
            });
        }

        bool adminConfirmed = ReadBool(payload, "admin_confirmed");
        string authorizedAtRaw = ReadString(payload, "admin_confirmed_at");
        int ttlMinutes = ReadInt(payload, "admin_confirmation_ttl_minutes", 30);
        ttlMinutes = Math.Clamp(ttlMinutes, 1, 240);
        string confirmationNonce = ReadString(payload, "admin_confirmation_nonce");

        if (!adminConfirmed)
        {
            return (false, "agent uninstall blocked: admin_confirmed missing/false", null);
        }

        if (string.IsNullOrWhiteSpace(authorizedAtRaw) || !DateTimeOffset.TryParse(authorizedAtRaw, out var authorizedAt))
        {
            return (false, "agent uninstall blocked: admin_confirmed_at missing/invalid", null);
        }

        if (DateTimeOffset.UtcNow - authorizedAt.ToUniversalTime() > TimeSpan.FromMinutes(ttlMinutes))
        {
            return (false, "agent uninstall blocked: admin confirmation expired", new Dictionary<string, object?>
            {
                ["authorized_at"] = authorizedAtRaw,
                ["ttl_minutes"] = ttlMinutes,
            });
        }

        if (string.IsNullOrWhiteSpace(confirmationNonce))
        {
            return (false, "agent uninstall blocked: admin_confirmation_nonce missing", null);
        }

        return (true, null, new Dictionary<string, object?>
        {
            ["enforcement_enabled"] = true,
            ["authorized_at"] = authorizedAtRaw,
            ["ttl_minutes"] = ttlMinutes,
            ["confirmation_nonce"] = confirmationNonce,
        });
    }

    internal static bool ReadBool(Dictionary<string, object?> payload, string key)
    {
        if (!payload.TryGetValue(key, out var value) || value is null)
        {
            return false;
        }

        return value switch
        {
            bool b => b,
            JsonElement je when je.ValueKind is JsonValueKind.True or JsonValueKind.False => je.GetBoolean(),
            JsonElement je when je.ValueKind == JsonValueKind.String && bool.TryParse(je.GetString(), out bool parsed) => parsed,
            _ => bool.TryParse(value.ToString(), out bool parsed) && parsed,
        };
    }

    internal static string ReadString(Dictionary<string, object?> payload, string key)
    {
        if (!payload.TryGetValue(key, out var value) || value is null)
        {
            return string.Empty;
        }

        return value switch
        {
            string s => s,
            JsonElement je when je.ValueKind == JsonValueKind.String => je.GetString() ?? string.Empty,
            _ => value.ToString() ?? string.Empty,
        };
    }

    internal static int ReadInt(Dictionary<string, object?> payload, string key, int fallback)
    {
        if (!payload.TryGetValue(key, out var value) || value is null)
        {
            return fallback;
        }

        return value switch
        {
            int i => i,
            long l => (int)l,
            JsonElement je when je.ValueKind == JsonValueKind.Number && je.TryGetInt32(out int i) => i,
            JsonElement je when je.ValueKind == JsonValueKind.String && int.TryParse(je.GetString(), out int i) => i,
            _ when int.TryParse(value.ToString(), out int i) => i,
            _ => fallback,
        };
    }
}

/// <summary>Starts the detached clean-up script of <c>uninstall_agent</c>. Tests substitute a fake so that nothing is ever started.</summary>
public interface ISelfUninstallLauncher
{
    void Launch(string scriptPath, string workingDirectory);
}

internal sealed class CmdSelfUninstallLauncher : ISelfUninstallLauncher
{
    public void Launch(string scriptPath, string workingDirectory)
    {
        Process.Start(new ProcessStartInfo
        {
            FileName = "cmd.exe",
            Arguments = $"/c start \"\" /min \"{scriptPath}\"",
            UseShellExecute = false,
            CreateNoWindow = true,
            WindowStyle = ProcessWindowStyle.Hidden,
            WorkingDirectory = workingDirectory,
        });
    }
}

/// <summary>
/// The clean-up script of <c>uninstall_agent</c>. It removes the service, the install directory and what the agent itself keeps under
/// the DMS data directory, and <b>never</b> touches <c>C:\ProgramData\DMS\Freeze</c> (the protection engine's data: its identity, recovery
/// key, local password and events) nor any directory it does not know: the data directory is no longer deleted as a whole.
/// </summary>
internal static class AgentUninstallScript
{
    /// <summary>The watchdog scheduled task created by AgentTamperProtection (in the root task folder).</summary>
    public const string WatchdogTaskName = "DMSAgent-Watchdog";

    public const string RestartComment = "This PC was removed from DMS management and restarts to finish leaving the domain.";

    /// <summary>Directories under the data directory that the agent creates and owns. <c>Freeze</c> is deliberately not among them.</summary>
    public static readonly string[] AgentDataDirectories =
    [
        "Telemetry", "Restore", "Diagnostics", "PolicyCommand", "Packages", "Updates", "ConfigPush",
        "Security", "Uwf", "Logs", "State", "Agent", "Snapshots", "Interactive",
    ];

    /// <summary>The lines that remove the agent's data: its known directories, then the files at the top of the data directory.</summary>
    public static string[] BuildDataCleanupLines(string dataDir, string logPath)
    {
        string data = Escape(dataDir.TrimEnd('\\'));
        string log = Escape(logPath);
        var lines = new List<string> { $"echo [%date% %time%] removing agent data from {data}>>\"{log}\"" };
        foreach (string name in AgentDataDirectories)
        {
            lines.Add($"if exist \"{data}\\{name}\\\" rmdir /s /q \"{data}\\{name}\" >>\"{log}\" 2>&1");
        }

        // Files only (no recursion into directories): device id, tokens, keys and settings the agent wrote at the top level.
        lines.Add($"del /f /q \"{data}\\*\" >>\"{log}\" 2>&1");

        // Removes the data directory only when nothing else lives in it (rmdir without /s refuses a directory that still has content).
        lines.Add($"rmdir \"{data}\" >>\"{log}\" 2>&1");
        return lines.ToArray();
    }

    public static string Build(string serviceName, string installDir, string dataDir, string logPath, string scriptPath, string workDir, int restartAfterSeconds = 0)
    {
        string service = Escape(serviceName);
        string install = Escape(installDir);
        string log = Escape(logPath);

        var lines = new List<string>
        {
            "@echo off",
            "setlocal",
            "timeout /t 8 /nobreak >nul",
            $"echo [%date% %time%] removing scheduled task {WatchdogTaskName}>>\"{log}\"",
            $"schtasks /delete /tn \"{WatchdogTaskName}\" /f >>\"{log}\" 2>&1",
            $"echo [%date% %time%] stopping service {service}>>\"{log}\"",
            $"sc stop \"{service}\" >>\"{log}\" 2>&1",
            "timeout /t 3 /nobreak >nul",
            $"echo [%date% %time%] deleting service {service}>>\"{log}\"",
            $"sc delete \"{service}\" >>\"{log}\" 2>&1",
            $"echo [%date% %time%] deleting install dir {install}>>\"{log}\"",
            $"rmdir /s /q \"{install}\" >>\"{log}\" 2>&1",
        };
        lines.AddRange(BuildDataCleanupLines(dataDir, logPath));
        lines.Add($"echo [%date% %time%] done>>\"{log}\"");
        if (restartAfterSeconds > 0)
        {
            lines.Add($"shutdown /r /t {restartAfterSeconds} /c \"{RestartComment}\" /d p:4:1 >>\"{log}\" 2>&1");
        }

        lines.AddRange(BuildFinalCleanupLines(dataDir, scriptPath, workDir));
        return string.Join(Environment.NewLine, lines);
    }

    /// <summary>
    /// The last lines: remove this script and its work folder (which also holds the log, so nothing is written to it any more), then the data
    /// directory if nothing else lives in it. Two things about a running batch file decide the shape of this:
    /// the work folder is the current directory, which Windows does not let anybody remove, so the first line leaves it; and once the script's
    /// own file is gone <c>cmd</c> cannot read the next line and stops, so nothing may follow a deletion of the script on a line of its own.
    /// <c>(goto) 2&gt;nul &amp;</c> ends the batch run first, and the commands after it on the same line still execute, outside of the script.
    /// </summary>
    public static string[] BuildFinalCleanupLines(string dataDir, string scriptPath, string workDir) =>
    [
        "cd /d \"%SystemRoot%\"",
        $"(goto) 2>nul & del /f /q \"{Escape(scriptPath)}\" >nul 2>&1 & rmdir /s /q \"{Escape(workDir)}\" >nul 2>&1 & rmdir \"{Escape(dataDir.TrimEnd('\\'))}\" >nul 2>&1",
    ];

    /// <summary>Two paths are the same, or one contains the other (case-insensitive, separators normalised).</summary>
    public static bool Overlaps(string a, string b)
    {
        string x = Normalize(a);
        string y = Normalize(b);
        return x.Equals(y, StringComparison.OrdinalIgnoreCase)
            || x.StartsWith(y + "\\", StringComparison.OrdinalIgnoreCase)
            || y.StartsWith(x + "\\", StringComparison.OrdinalIgnoreCase);
    }

    /// <summary>True when <paramref name="path"/> is the same as <paramref name="inside"/> or lies within it.</summary>
    public static bool IsWithin(string path, string inside)
    {
        string x = Normalize(path);
        string y = Normalize(inside);
        return x.Equals(y, StringComparison.OrdinalIgnoreCase) || x.StartsWith(y + "\\", StringComparison.OrdinalIgnoreCase);
    }

    private static string Normalize(string path) => path.Replace('/', '\\').TrimEnd('\\');

    private static string Escape(string value) => value.Replace("\"", "\"\"");

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern uint GetLongPathNameW(string shortPath, StringBuilder longPath, uint bufferLength);

    /// <summary>The path with its 8.3 short names written out (as far as it exists), so that <c>PROGRA~1</c> cannot hide a folder from the comparisons.</summary>
    private static string ExpandShortNames(string path)
    {
        try
        {
            var buffer = new StringBuilder(1024);
            uint length = GetLongPathNameW(path, buffer, (uint)buffer.Capacity);
            return length > 0 && length < buffer.Capacity ? buffer.ToString() : path;
        }
        catch (Exception)
        {
            return path;
        }
    }

    /// <summary>
    /// Turns a path that came with the command into one that can be compared and put into the script: absolute on a local drive, no <c>..</c>,
    /// no <c>%</c> (which <c>cmd</c> expands even inside quotes), no quotes or control characters, no drive root, short names written out.
    /// </summary>
    public static bool TryCanonicalize(string raw, out string canonical, out string problem)
    {
        canonical = string.Empty;
        problem = string.Empty;
        string text = (raw ?? string.Empty).Trim();
        if (text.Length == 0)
        {
            problem = "is empty";
            return false;
        }

        if (text.Any(char.IsControl) || text.Contains('%') || text.Contains('"'))
        {
            problem = "contains a character that is not allowed (%, a quote or a control character)";
            return false;
        }

        if (!Regex.IsMatch(text, @"^[A-Za-z]:[\\/]"))
        {
            problem = "must be an absolute path on a local drive";
            return false;
        }

        string full;
        try
        {
            full = Path.GetFullPath(text);
        }
        catch (Exception ex) when (ex is ArgumentException or NotSupportedException or PathTooLongException)
        {
            problem = "is not a valid path";
            return false;
        }

        canonical = ExpandShortNames(full).TrimEnd('\\', '/');
        if (canonical.Length <= 2)
        {
            problem = "must not be a drive root";
            return false;
        }

        return true;
    }

    /// <summary>
    /// Checks the two folders a command names before a script is built around them. The engine's own folders are never touched
    /// (<c>install_dir</c> may not be, contain or lie inside either of them, and <c>data_dir</c> may not be or lie inside them); an
    /// <c>install_dir</c> may not be, or contain, a system folder; and <c>data_dir</c> has to be a folder called <c>DMS</c>, because the script
    /// removes folders by name inside it. On success both come back canonical.
    /// </summary>
    public static bool ValidateTargets(
        string installDir, string dataDir, ProtectionPaths paths, string programData,
        out string install, out string data, out string problem)
    {
        install = data = string.Empty;
        if (!TryCanonicalize(installDir, out install, out string why))
        {
            problem = $"install_dir {why}.";
            return false;
        }

        if (!TryCanonicalize(dataDir, out data, out why))
        {
            problem = $"data_dir {why}.";
            return false;
        }

        string engineProgram = Normalize(ExpandShortNames(Path.GetFullPath(paths.EngineInstallDirectory)));
        string engineData = Normalize(ExpandShortNames(Path.GetFullPath(paths.EngineDataDirectory)));
        if (Overlaps(install, engineProgram) || Overlaps(install, engineData))
        {
            problem = "install_dir must not include, or lie inside, the DMS Freeze engine's program or data directories.";
            return false;
        }

        if (IsWithin(data, engineData) || Overlaps(data, engineProgram))
        {
            problem = "data_dir must not be, or lie inside, the DMS Freeze engine's program or data directories.";
            return false;
        }

        string? windows = Path.GetDirectoryName(paths.SystemDirectory.TrimEnd('\\'));
        foreach (string root in new[] { programData, paths.ProgramFiles, windows ?? string.Empty })
        {
            if (root.Length > 0 && IsWithin(Normalize(Path.GetFullPath(root)), install))
            {
                problem = "install_dir must not be, or contain, a system folder (Windows, Program Files or ProgramData).";
                return false;
            }
        }

        // Nobody installs the agent below the Windows folder, and a recursive removal there would break the device.
        if (!string.IsNullOrEmpty(windows) && IsWithin(install, Normalize(Path.GetFullPath(windows))))
        {
            problem = "install_dir must not lie inside the Windows folder.";
            return false;
        }

        if (!string.Equals(Path.GetFileName(data), "DMS", StringComparison.OrdinalIgnoreCase))
        {
            problem = "data_dir must be a folder named DMS: the clean-up removes folders by name inside it.";
            return false;
        }

        problem = string.Empty;
        return true;
    }
}

public sealed class AgentUninstallHandler : IJobHandler
{
    private readonly IProtectionStateSource? _protectionState;
    private readonly ISelfUninstallLauncher _launcher;
    private readonly string? _programDataOverride;
    private readonly IDeviceCertificateStore? _certificateStore;
    private readonly Dms.Agent.Core.CodeSigning.ICodeSigningCertificateStore? _codeSigningStore;

    public AgentUninstallHandler()
        : this(null)
    {
    }

    /// <summary>Uses <paramref name="protectionState"/> to refuse the uninstall while a volume is protected (the default asks the real engine and probe).</summary>
    public AgentUninstallHandler(IProtectionStateSource? protectionState)
        : this(protectionState, new CmdSelfUninstallLauncher(), null)
    {
        _codeSigningStore = new Dms.Agent.Core.CodeSigning.WindowsCodeSigningCertificateStore();
    }

    public AgentUninstallHandler(IProtectionStateSource? protectionState, ISelfUninstallLauncher launcher, string? programData, IDeviceCertificateStore? certificateStore = null, Dms.Agent.Core.CodeSigning.ICodeSigningCertificateStore? codeSigningStore = null)
    {
        _codeSigningStore = codeSigningStore;
        _certificateStore = certificateStore;
        _protectionState = protectionState;
        _launcher = launcher;
        _programDataOverride = programData;
    }

    public string JobType => "uninstall_agent";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return ("failed", 1, new { error = "uninstall_agent currently supports Windows endpoints only" });
        }

        var authorization = AgentUninstallAuthorization.Validate(envelope.Payload);
        if (!authorization.Allowed)
        {
            return ("failed", 1, new { error = authorization.Error ?? "agent uninstall blocked", authorization = authorization.Details });
        }

        // While any volume is protected in the current session the removal would be reverted at the next restart (the agent would come
        // back), so it is refused. Only positive evidence of protection refuses; an undetermined state does not block an uninstall.
        IProtectionStateSource protectionState = _protectionState ?? ProtectionRuntime.Default.Reports;
        ProtectionSnapshot snapshot = await protectionState.GetSnapshotAsync(TimeSpan.Zero, cancellationToken);
        if (snapshot.SystemVolumeChangesDiscarded)
        {
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error_code"] = "state_conflict",
                ["message"] = "The device is protected in the current session: removing the agent would be reverted at the next restart. Thaw the device (and restart it) first.",
                ["effective_state"] = ProtectionStatusHandler.EffectiveStateName(snapshot.EffectiveState),
            });
        }

        // An engine that is installed but gave no usable answer is not "unprotected": the same removal could be reverted at the next restart,
        // and the server may already be about to forget the device. Restore the engine, or remove it first.
        if (snapshot.EngineInstalled && snapshot.Undetermined)
        {
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error_code"] = "state_conflict",
                ["message"] = "The protection state of this device cannot be determined (the engine is installed but gave no usable answer), so the removal of the agent might be reverted at the next restart. Restore the engine or remove it first.",
                ["effective_state"] = ProtectionStatusHandler.EffectiveStateName(snapshot.EffectiveState),
            });
        }

        string serviceName = envelope.Payload.TryGetValue("service_name", out var serviceObj)
            ? serviceObj?.ToString() ?? "DMSAgent"
            : "DMSAgent";
        if (string.IsNullOrWhiteSpace(serviceName))
        {
            serviceName = "DMSAgent";
        }

        string installDir = envelope.Payload.TryGetValue("install_dir", out var dirObj)
            ? dirObj?.ToString() ?? @"C:\Program Files\DMS Agent"
            : @"C:\Program Files\DMS Agent";
        if (string.IsNullOrWhiteSpace(installDir))
        {
            installDir = @"C:\Program Files\DMS Agent";
        }

        string programData = _programDataOverride ?? Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        string dataDir = envelope.Payload.TryGetValue("data_dir", out var dataObj)
            ? dataObj?.ToString() ?? Path.Combine(programData, "DMS")
            : Path.Combine(programData, "DMS");
        if (string.IsNullOrWhiteSpace(dataDir))
        {
            dataDir = Path.Combine(programData, "DMS");
        }

        // The protection engine is independent of the agent: its program files and its data directory are never part of an agent uninstall, and
        // a path that came with the command is canonical (no .., no %, no short names, no ancestor of the engine) before a script is built around it.
        ProtectionPaths paths = _programDataOverride is null
            ? ProtectionPaths.FromEnvironment()
            : new ProtectionPaths(_programDataOverride, Path.Combine(_programDataOverride, "Program Files"), Environment.SystemDirectory);
        if (!AgentUninstallScript.ValidateTargets(installDir, dataDir, paths, programData, out string canonicalInstall, out string canonicalData, out string targetProblem))
        {
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error_code"] = "invalid_request",
                ["message"] = targetProblem,
            });
        }

        installDir = canonicalInstall;
        dataDir = canonicalData;

        string workDir = Path.Combine(programData, "DMS", "SelfUninstall");
        Directory.CreateDirectory(workDir);

        string scriptPath = Path.Combine(workDir, $"uninstall-agent-{DateTimeOffset.UtcNow:yyyyMMddHHmmss}.cmd");
        string logPath = Path.Combine(workDir, "uninstall-agent.log");

        int restartAfterSeconds = AgentUninstallAuthorization.ReadInt(envelope.Payload, "restart_after_seconds", 0);
        restartAfterSeconds = restartAfterSeconds <= 0 ? 0 : Math.Clamp(restartAfterSeconds, 30, 600);

        // Only the DMS device certificate of this device (found by its subject through the store) is removed; failure is not fatal.
        bool certificateRemoved = false;
        if (AgentUninstallAuthorization.ReadBool(envelope.Payload, "remove_device_certificate"))
        {
            try
            {
                IDeviceCertificateStore store = _certificateStore ?? new WindowsDeviceCertificateStore();
                store.RemoveSuperseded(envelope.DeviceId, keepThumbprint: string.Empty);
                certificateRemoved = true;
            }
            catch (Exception)
            {
                certificateRemoved = false;
            }
        }

        // The DMS code-signing trust (public certificate, trusted publisher and root stores) goes with the agent; failure is not fatal.
        int codeSigningRemoved = 0;
        if (_codeSigningStore is not null)
        {
            try
            {
                foreach (string thumbprint in _codeSigningStore.InstalledThumbprints())
                {
                    codeSigningRemoved += _codeSigningStore.Remove(thumbprint) ? 1 : 0;
                }
            }
            catch (Exception)
            {
                // Reported as 0 removed.
            }
        }

        // Launch delayed cleanup so job result can be posted before service is stopped/deleted.
        string cmdBody = AgentUninstallScript.Build(serviceName, installDir, dataDir, logPath, scriptPath, workDir, restartAfterSeconds);
        await File.WriteAllTextAsync(scriptPath, cmdBody, cancellationToken);
        _launcher.Launch(scriptPath, workDir);

        return ("success", 0, new
        {
            message = "agent uninstall scheduled",
            service_name = serviceName,
            install_dir = installDir,
            data_dir = dataDir,
            script_path = scriptPath,
            log_path = logPath,
            engine_data_kept = true,
            device_certificate_removed = certificateRemoved,
            code_signing_certificates_removed = codeSigningRemoved,
            restart_after_seconds = restartAfterSeconds,
        });
    }
}
