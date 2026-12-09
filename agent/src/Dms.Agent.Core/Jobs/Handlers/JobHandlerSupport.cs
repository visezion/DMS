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
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

internal static class JobHandlerSupport
{
    public static async Task<(bool Attempted, int ExitCode, string StdOut, string StdErr)> TryRunRollbackAsync(Dictionary<string, object?> payload, CancellationToken cancellationToken)
    {
        string rollbackCommand = payload.TryGetValue("rollback_command", out var rollbackObj) ? rollbackObj?.ToString() ?? string.Empty : string.Empty;
        if (string.IsNullOrWhiteSpace(rollbackCommand))
        {
            return (false, 0, string.Empty, string.Empty);
        }

        var rollback = await ProcessRunner.RunShellCommandAsync(rollbackCommand, cancellationToken);
        return (true, rollback.ExitCode, rollback.StdOut, rollback.StdErr);
    }

    public static bool TryRemoveDownloadedArtifact(string path)
    {
        try
        {
            if (string.IsNullOrWhiteSpace(path) || !File.Exists(path))
            {
                return false;
            }

            string? dir = Path.GetDirectoryName(path);
            File.Delete(path);
            if (!string.IsNullOrWhiteSpace(dir) && Directory.Exists(dir))
            {
                try
                {
                    if (!Directory.EnumerateFileSystemEntries(dir).Any())
                    {
                        Directory.Delete(dir, false);
                    }
                }
                catch
                {
                    // Ignore non-critical directory cleanup issues.
                }
            }

            return true;
        }
        catch
        {
            return false;
        }
    }

    public static async Task<Dictionary<string, object?>> CollectDeepSoftwareInventoryAsync(CancellationToken cancellationToken)
    {
        var result = new Dictionary<string, object?>
        {
            ["collected_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["platform"] = RuntimeInformation.OSDescription,
            ["sources"] = new Dictionary<string, object?>(),
        };
        var sources = (Dictionary<string, object?>) result["sources"]!;

        if (RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            sources["registry_uninstall"] = CollectWindowsRegistrySoftware();
            // As SYSTEM winget is usually not on PATH: the same lookup as the install handlers (App Installer folder under WindowsApps).
            string? wingetPath = WingetCommand.Resolve();
            if (wingetPath is not null)
            {
                WingetCommand.RunEnvironment environment = WingetCommand.StartEnvironment(wingetPath);
                var winget = await ProcessRunner.RunAsync(wingetPath, "list --accept-source-agreements --disable-interactivity", cancellationToken, environment.WorkingDirectory, environment.PathPrefix);
                sources["winget_list"] = ParseLineInventory(winget.StdOut);
            }
        }
        else if (RuntimeInformation.IsOSPlatform(OSPlatform.OSX))
        {
            if (await ProcessRunner.CommandExistsAsync("brew", cancellationToken))
            {
                var brew = await ProcessRunner.RunShellCommandAsync("brew list --versions", cancellationToken);
                sources["brew_list"] = ParseLineInventory(brew.StdOut);
            }
        }
        else
        {
            if (await ProcessRunner.CommandExistsAsync("dpkg-query", cancellationToken))
            {
                var dpkg = await ProcessRunner.RunShellCommandAsync("dpkg-query -W -f='${binary:Package} ${Version}\\n'", cancellationToken);
                sources["dpkg_list"] = ParseLineInventory(dpkg.StdOut);
            }
            if (await ProcessRunner.CommandExistsAsync("rpm", cancellationToken))
            {
                var rpm = await ProcessRunner.RunShellCommandAsync("rpm -qa", cancellationToken);
                sources["rpm_list"] = ParseLineInventory(rpm.StdOut);
            }
            if (await ProcessRunner.CommandExistsAsync("snap", cancellationToken))
            {
                var snap = await ProcessRunner.RunShellCommandAsync("snap list", cancellationToken);
                sources["snap_list"] = ParseLineInventory(snap.StdOut);
            }
        }

        int total = 0;
        foreach (var item in sources.Values)
        {
            if (item is List<Dictionary<string, object?>> rows)
            {
                total += rows.Count;
            }
        }
        result["total_packages"] = total;
        return result;
    }

    private static List<Dictionary<string, object?>> ParseLineInventory(string stdout)
    {
        return stdout.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries)
            .Select(x => x.Trim())
            .Where(x => x.Length > 0 && !x.StartsWith("Name", StringComparison.OrdinalIgnoreCase) && !x.StartsWith("---", StringComparison.Ordinal))
            .Take(1500)
            .Select(line => new Dictionary<string, object?> { ["entry"] = line })
            .ToList();
    }

    private static List<Dictionary<string, object?>> CollectWindowsRegistrySoftware()
    {
        var result = new List<Dictionary<string, object?>>();
        var seen = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        string[] roots =
        {
            @"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall",
            @"SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall",
        };

        foreach (var root in roots)
        {
            using var key = Registry.LocalMachine.OpenSubKey(root);
            if (key is null)
            {
                continue;
            }
            foreach (var subName in key.GetSubKeyNames())
            {
                using var sub = key.OpenSubKey(subName);
                string name = sub?.GetValue("DisplayName")?.ToString() ?? string.Empty;
                if (string.IsNullOrWhiteSpace(name) || !seen.Add(name))
                {
                    continue;
                }
                result.Add(new Dictionary<string, object?>
                {
                    ["name"] = name,
                    ["version"] = sub?.GetValue("DisplayVersion")?.ToString(),
                    ["publisher"] = sub?.GetValue("Publisher")?.ToString(),
                    ["uninstall"] = sub?.GetValue("UninstallString")?.ToString(),
                });
                if (result.Count >= 2000)
                {
                    return result;
                }
            }
        }
        return result;
    }
}
