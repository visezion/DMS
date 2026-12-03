using System.ServiceProcess;
using System.Text.Json;
using Dms.Agent.Updater.Baseline;

namespace Dms.Agent.Updater;

/// <summary>The service operations of the updater (tests substitute a fake).</summary>
public interface IServiceControl
{
    bool Exists(string name);
    void Stop(string name, TimeSpan timeout);
    void Start(string name, TimeSpan timeout);
}

public sealed class WindowsServiceControl : IServiceControl
{
    public bool Exists(string name)
    {
        try
        {
            using var controller = new ServiceController(name);
            _ = controller.Status;
            return true;
        }
        catch (InvalidOperationException)
        {
            return false;
        }
    }

    public void Stop(string name, TimeSpan timeout)
    {
        try
        {
            using var controller = new ServiceController(name);
            if (controller.Status != ServiceControllerStatus.Stopped)
            {
                if (controller.Status != ServiceControllerStatus.StopPending)
                {
                    controller.Stop();
                }

                controller.WaitForStatus(ServiceControllerStatus.Stopped, timeout);
            }
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.ServiceProcess.TimeoutException)
        {
            // Best effort, like the former Stop-Service -ErrorAction SilentlyContinue.
        }
    }

    public void Start(string name, TimeSpan timeout)
    {
        using var controller = new ServiceController(name);
        if (controller.Status != ServiceControllerStatus.Running)
        {
            controller.Start();
            controller.WaitForStatus(ServiceControllerStatus.Running, timeout);
        }
    }
}

/// <summary>Stop, back up, swap, start, wait for the new version to check in, roll back on any failure. Writes the outcome file.</summary>
public sealed class UpdaterEngine(IServiceControl services, Func<DateTimeOffset>? clock = null, Action<TimeSpan>? sleep = null)
{
    private readonly Func<DateTimeOffset> _now = clock ?? (() => DateTimeOffset.UtcNow);
    private readonly Action<TimeSpan> _sleep = sleep ?? Thread.Sleep;

    public TimeSpan ServiceTimeout { get; init; } = TimeSpan.FromSeconds(60);
    public TimeSpan PollInterval { get; init; } = TimeSpan.FromSeconds(5);
    /// <summary>Reads the version of an agent file (tests substitute it: their files are not PE files).</summary>
    public Func<string, Version?> ReadVersion { get; init; } = IntegrityBaseline.ReadFileVersion;

    /// <summary>The ACL applied to the Security folder and the update record. Tests pass <c>null</c>.</summary>
    public Action<string>? Restrict { get; init; } = IntegrityBaseline.RestrictAcl;

    public TimeSpan StartDelay { get; init; } = TimeSpan.FromSeconds(3);

    /// <returns>The status written to the result file: <c>committed</c>, <c>rolled_back</c> or <c>rollback_failed</c>.</returns>
    public string Run(UpdatePlan plan)
    {
        string svc = ResolveService(plan);
        int windowMinutes = Math.Clamp(plan.RollbackWindowMinutes, 3, 60);
        _sleep(StartDelay);
        Version? oldVersion = null;
        bool swapStarted = false;
        try
        {
            services.Stop(svc, ServiceTimeout);
            oldVersion = ReadVersion(Path.Combine(plan.InstallDirectory, "Dms.Agent.Service.dll"));
            if (Directory.Exists(plan.BackupDirectory))
            {
                Directory.Delete(plan.BackupDirectory, recursive: true);
            }

            Directory.CreateDirectory(plan.BackupDirectory);
            CopyTree(plan.InstallDirectory, plan.BackupDirectory);
            swapStarted = true;
            CopyTree(plan.SourceDirectory, plan.InstallDirectory);
            RefreshBaseline(plan, oldVersion);
            services.Start(svc, ServiceTimeout);

            DateTimeOffset deadline = _now().AddMinutes(windowMinutes);
            bool ok = false;
            while (_now() < deadline)
            {
                if (HealthMatches(plan))
                {
                    ok = true;
                    break;
                }

                _sleep(PollInterval);
            }

            if (!ok)
            {
                throw new InvalidOperationException("the new version did not check in within the rollback window");
            }

            WriteResult(plan, "committed", string.Empty);
            return "committed";
        }
        catch (Exception ex)
        {
            string error = ex.Message;
            try
            {
                services.Stop(svc, ServiceTimeout);
                // Only a backup made by THIS run may be put back: when the run failed before the swap (the service would not stop, the old backup
                // could not be replaced), the install folder is untouched and the folder at the backup path is the leftover of an earlier update.
                if (swapStarted && Directory.Exists(plan.BackupDirectory))
                {
                    CopyTree(plan.BackupDirectory, plan.InstallDirectory);
                    RestoreBaselineAfterRollback(plan, oldVersion);
                }

                services.Start(svc, ServiceTimeout);
                WriteResult(plan, "rolled_back", error);
                return "rolled_back";
            }
            catch (Exception rollbackError)
            {
                WriteResult(plan, "rollback_failed", error + " / " + rollbackError.Message);
                return "rollback_failed";
            }
        }
    }

    /// <summary>
    /// The commit of the integrity baseline, BEFORE the new version starts (finding E-lab-1): the installed files must be exactly the files
    /// of the verified package, then manifest, backup and update record are rewritten for the new version. Any failure aborts the update
    /// (rollback), so the baseline never lags behind the installed files. No security folder in the plan (older agent): nothing to do.
    /// </summary>
    private void RefreshBaseline(UpdatePlan plan, Version? oldVersion)
    {
        if (string.IsNullOrWhiteSpace(plan.SecurityDirectory))
        {
            return;
        }

        Dictionary<string, string> source = IntegrityBaseline.HashCriticalFiles(plan.SourceDirectory);
        Dictionary<string, string> installed = IntegrityBaseline.HashCriticalFiles(plan.InstallDirectory);
        foreach ((string name, string hash) in source)
        {
            if (!installed.TryGetValue(name, out string? now) || !string.Equals(now, hash, StringComparison.OrdinalIgnoreCase))
            {
                throw new InvalidOperationException($"{name} in the install folder is not the file of the verified package");
            }
        }

        Version newVersion = ReadVersion(Path.Combine(plan.SourceDirectory, "Dms.Agent.Service.dll"))
            ?? throw new InvalidOperationException("the new package has no readable agent version");
        if (oldVersion is not null && newVersion < oldVersion)
        {
            throw new InvalidOperationException($"refusing to install {newVersion} over {oldVersion}: downgrades are not supported");
        }

        IntegrityBaseline.Refresh(plan.InstallDirectory, plan.SecurityDirectory, newVersion, plan.TargetSha256, _now(),
            Restrict, Restrict);
    }

    private void RestoreBaselineAfterRollback(UpdatePlan plan, Version? oldVersion)
    {
        if (string.IsNullOrWhiteSpace(plan.SecurityDirectory) || oldVersion is null)
        {
            return;
        }

        // The old files are back: the baseline must describe them again, or the old agent would see the new manifest as tampering.
        IntegrityBaseline.Refresh(plan.InstallDirectory, plan.SecurityDirectory, oldVersion, string.Empty, _now(),
            Restrict, Restrict, allowOlder: true);
    }

    private string ResolveService(UpdatePlan plan)
    {
        List<string> names = plan.ServiceNames.Count > 0 ? plan.ServiceNames : ["DMSAgent", "DMS Agent"];
        return names.FirstOrDefault(services.Exists) ?? names[0];
    }

    private static bool HealthMatches(UpdatePlan plan)
    {
        try
        {
            if (!File.Exists(plan.HealthPath))
            {
                return false;
            }

            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(plan.HealthPath));
            return document.RootElement.TryGetProperty("pending_id", out JsonElement id) && id.GetString() == plan.PendingId;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return false;
        }
    }

    private void WriteResult(UpdatePlan plan, string status, string detail)
    {
        string? folder = Path.GetDirectoryName(plan.ResultPath);
        if (!string.IsNullOrEmpty(folder))
        {
            Directory.CreateDirectory(folder);
        }

        File.WriteAllText(plan.ResultPath, JsonSerializer.Serialize(new Dictionary<string, string>
        {
            ["pending_id"] = plan.PendingId,
            ["status"] = status,
            ["detail"] = detail,
            ["utc"] = _now().ToString("o"),
        }));
    }

    /// <summary>
    /// Copies a folder tree over another. A file that is locked (the running updater itself, DLLs still mapped) is renamed aside first:
    /// NTFS allows renaming a file that is in use, and the old copy is deleted by a later update.
    /// </summary>
    internal static void CopyTree(string from, string to)
    {
        Directory.CreateDirectory(to);
        foreach (string file in Directory.EnumerateFiles(from))
        {
            CopyFile(file, Path.Combine(to, Path.GetFileName(file)));
        }

        foreach (string directory in Directory.EnumerateDirectories(from))
        {
            CopyTree(directory, Path.Combine(to, Path.GetFileName(directory)));
        }
    }

    private static void CopyFile(string source, string target)
    {
        try
        {
            File.Copy(source, target, overwrite: true);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            if (!File.Exists(target))
            {
                throw;
            }

            string aside = target + ".old-" + Guid.NewGuid().ToString("N")[..8];
            File.Move(target, aside);
            File.Copy(source, target, overwrite: true);
        }
    }

    /// <summary>Removes leftovers of earlier renames (best effort).</summary>
    internal static void CleanupOldFiles(string installDirectory)
    {
        try
        {
            foreach (string file in Directory.EnumerateFiles(installDirectory, "*.old-*", SearchOption.AllDirectories))
            {
                try
                {
                    File.Delete(file);
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    // Still in use: the next update removes it.
                }
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Nothing to clean.
        }
    }
}
