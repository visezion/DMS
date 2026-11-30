using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>
/// Directory operations of the state migration (PHASE6_DESIGN.md section 5). Real: System.IO plus <c>cmd /c mklink /J</c> for junctions;
/// tests use an in-memory fake.
/// </summary>
public interface IStateDirectoryOps
{
    bool DirectoryExists(string path);

    void CreateDirectory(string path);

    /// <summary>
    /// <c>true</c> when the path is a junction (or symbolic link); <paramref name="target"/> is its target, or <c>null</c> when it cannot be read.
    /// A path that does not exist or is a plain directory is not a junction.
    /// </summary>
    bool IsJunction(string path, out string? target);

    /// <summary>Copies every file of <paramref name="source"/> that is missing in <paramref name="destination"/> or newer there (recursively). Never deletes anything.</summary>
    void SyncTree(string source, string destination);

    /// <summary>Renames a directory (fails with <see cref="IOException"/> while a file inside is open).</summary>
    void Rename(string from, string to);

    void DeleteTree(string path);

    /// <summary>Creates a directory junction at <paramref name="link"/> pointing to <paramref name="target"/>. Returns an error text, or <c>null</c>.</summary>
    Task<string?> CreateJunctionAsync(string link, string target, CancellationToken cancellationToken);

    /// <summary>Removes only the junction (not its target): <c>rmdir</c> semantics.</summary>
    void RemoveJunction(string link);
}

/// <summary>The real directory operations.</summary>
public sealed class WindowsStateDirectoryOps : IStateDirectoryOps
{
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public WindowsStateDirectoryOps(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    public bool DirectoryExists(string path) => Directory.Exists(path);

    public void CreateDirectory(string path) => Directory.CreateDirectory(path);

    public bool IsJunction(string path, out string? target)
    {
        target = null;
        var info = new DirectoryInfo(path);
        if (!info.Exists || (info.Attributes & FileAttributes.ReparsePoint) == 0)
        {
            return false;
        }

        try
        {
            target = info.LinkTarget;
        }
        catch (IOException)
        {
        }

        return true;
    }

    public void SyncTree(string source, string destination)
    {
        Directory.CreateDirectory(destination);
        foreach (string file in Directory.EnumerateFiles(source))
        {
            string to = Path.Combine(destination, Path.GetFileName(file));
            if (!File.Exists(to) || File.GetLastWriteTimeUtc(file) > File.GetLastWriteTimeUtc(to) || new FileInfo(file).Length != new FileInfo(to).Length)
            {
                File.Copy(file, to, overwrite: true);
            }
        }

        foreach (string directory in Directory.EnumerateDirectories(source))
        {
            if ((File.GetAttributes(directory) & FileAttributes.ReparsePoint) != 0)
            {
                continue; // never follow a link out of the tree
            }

            SyncTree(directory, Path.Combine(destination, Path.GetFileName(directory)));
        }
    }

    public void Rename(string from, string to) => Directory.Move(from, to);

    public void DeleteTree(string path) => Directory.Delete(path, recursive: true);

    public async Task<string?> CreateJunctionAsync(string link, string target, CancellationToken cancellationToken)
    {
        string cmd = Path.Combine(_platform.SystemDirectory, "cmd.exe");
        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(cmd, ["/d", "/c", "mklink", "/J", link, target], TimeSpan.FromSeconds(30)), cancellationToken).ConfigureAwait(false);
        return result.Succeeded ? null : $"mklink /J failed (exit code {result.ExitCode}): {(result.StandardOutput + " " + result.StandardError + " " + result.StartError).Trim()}";
    }

    public void RemoveJunction(string link) => Directory.Delete(link, recursive: false);
}

/// <summary>One directory pair of the migration: the original path and where its content lives in the state space.</summary>
public sealed record StateLink(string Link, string Target, string Owner);

/// <summary>Outcome of <see cref="StateSpaceManager.FinalizeMigrationAsync"/>.</summary>
public sealed record MigrationResult(bool Complete, IReadOnlyList<string> Done, IReadOnlyList<string> Pending, IReadOnlyList<string> Problems);

/// <summary>
/// The state space (PHASE6_DESIGN.md section 5): attach <c>state.vhdx</c> first thing at engine start, check that its volume is mounted at
/// <c>C:\ProgramData\DMS\Persist</c>, and move the engine's and the agent's state directories there, leaving directory junctions at the old paths.
/// <para>
/// <b>Migration is two phase on purpose.</b> While the engine runs it has files open in its own directories, so they cannot be swapped for a
/// junction. Phase one (preparation, thawed) copies the content into the state space and records that a migration is pending. Phase two runs at
/// the next start, before anything else opens a file: it brings the copy up to date, renames the original directory aside, creates the junction,
/// verifies it, and only then deletes the renamed copy. A step that fails is rolled back and retried at the next start, so the engine never ends
/// up with neither the old directory nor the junction.
/// </para>
/// </summary>
public sealed class StateSpaceManager
{
    public const string SettingsKey = NativeProtectionProvider.EngineSettingsKey;
    public const string PathValue = "StateSpacePath";
    public const string MigrationPendingValue = "StateMigrationPending";
    public const string MarkerFile = ".dmsfz-state-space";

    private readonly IRegistryAccess _registry;
    private readonly IVirtualDiskService _disks;
    private readonly IPersistentAreaFiles _files;
    private readonly IStateDirectoryOps _directories;
    private readonly IPlatform _platform;
    private readonly string _engineRoot;
    private readonly TimeSpan _mountWait;
    private readonly TimeSpan _mountPoll;

    public StateSpaceManager(
        IRegistryAccess registry, IVirtualDiskService disks, IPersistentAreaFiles files, IStateDirectoryOps directories, IPlatform platform, string engineRoot,
        TimeSpan? mountWait = null, TimeSpan? mountPoll = null)
    {
        _registry = registry;
        _disks = disks;
        _files = files;
        _directories = directories;
        _platform = platform;
        _engineRoot = engineRoot;
        _mountWait = mountWait ?? TimeSpan.FromSeconds(60);
        _mountPoll = mountPoll ?? TimeSpan.FromSeconds(2);
    }

    /// <summary>The folder the state space is mounted at: <c>C:\ProgramData\DMS\Persist</c>.</summary>
    public string MountPath => Path.Combine(_platform.ProgramDataDirectory, "DMS", "Persist");

    /// <summary>The state space file as recorded when it was created; <c>null</c> when there is none.</summary>
    public string? ConfiguredPath => _registry.GetString(SettingsKey, PathValue);

    public bool MigrationPending => _registry.GetDword(SettingsKey, MigrationPendingValue) == 1;

    /// <summary>
    /// The directory pairs: the engine's four (<c>Freeze\state</c>, <c>events</c>, <c>logs</c>, <c>secrets</c>) and the agent's
    /// <c>Agent\state</c> (the maintenance and journal folders live below it).
    /// </summary>
    public IReadOnlyList<StateLink> Links()
    {
        string persist = MountPath;
        string dms = Path.Combine(_platform.ProgramDataDirectory, "DMS");
        return
        [
            new(Path.Combine(_engineRoot, "state"), Path.Combine(persist, "freeze", "state"), "engine"),
            new(Path.Combine(_engineRoot, "events"), Path.Combine(persist, "freeze", "events"), "engine"),
            new(Path.Combine(_engineRoot, "logs"), Path.Combine(persist, "freeze", "logs"), "engine"),
            new(Path.Combine(_engineRoot, "secrets"), Path.Combine(persist, "freeze", "secrets"), "engine"),
            new(Path.Combine(dms, "Agent", "state"), Path.Combine(persist, "agent", "state"), "agent"),
        ];
    }

    /// <summary>
    /// The first thing the engine does at start: attach the state space (permanent lifetime) and wait until its volume is mounted at the Persist
    /// folder. <c>not_configured</c> when no state space was ever created; <c>unavailable</c> (the engine fails closed) when it cannot be attached or
    /// mounted. Then finishes a pending migration.
    /// </summary>
    /// <param name="allowMigration">False while the system volume is frozen in this session: a junction made now would be reverted at the restart.</param>
    public async Task<StateSpaceInfo> BootstrapAsync(CancellationToken cancellationToken, bool allowMigration = true)
    {
        string? path = ConfiguredPath;
        if (string.IsNullOrWhiteSpace(path))
        {
            return StateSpaceInfo.None;
        }

        double sizeMb = PersistentAreaPaths.StateSpaceBytes / (double)PersistentAreaPaths.Mib;
        if (!_files.FileExists(path))
        {
            return new StateSpaceInfo(StateSpaceInfo.Unavailable, path, MountPath, sizeMb, $"the state space file {path} does not exist", MigrationPending);
        }

        VirtualDiskStatus attach = _disks.Attach(path);
        if (!attach.IsAttached)
        {
            return new StateSpaceInfo(StateSpaceInfo.Unavailable, path, MountPath, sizeMb, "the state space could not be attached: " + attach.Detail, MigrationPending);
        }

        string marker = Path.Combine(MountPath, MarkerFile);
        DateTime started = DateTime.UtcNow;
        bool remounted = false;
        while (!_files.FileExists(marker))
        {
            DateTime now = DateTime.UtcNow;
            if (!remounted && now - started >= _mountWait / 2)
            {
                // The access path is part of the baseline and normally comes back with the permanent attachment; if it did not, add it again once.
                remounted = true;
                await _disks.MountAsync(path, new MountSpec(null, MountPath), cancellationToken).ConfigureAwait(false);
                continue;
            }

            if (now - started >= _mountWait)
            {
                return new StateSpaceInfo(StateSpaceInfo.Unavailable, path, MountPath, sizeMb,
                    $"the state space is attached but its volume is not mounted at {MountPath} (no {MarkerFile} found)", MigrationPending);
            }

            await Task.Delay(_mountPoll, cancellationToken).ConfigureAwait(false);
        }

        if (MigrationPending && !allowMigration)
        {
            return new StateSpaceInfo(StateSpaceInfo.Attached, path, MountPath, sizeMb,
                "the state migration is pending but the system volume is frozen in this session, so it is left for a thawed session", true);
        }

        if (MigrationPending)
        {
            MigrationResult migration = await FinalizeMigrationAsync(cancellationToken).ConfigureAwait(false);
            return new StateSpaceInfo(StateSpaceInfo.Attached, path, MountPath, sizeMb,
                migration.Problems.Count == 0 ? null : string.Join("; ", migration.Problems), !migration.Complete);
        }

        return new StateSpaceInfo(StateSpaceInfo.Attached, path, MountPath, sizeMb, null, false);
    }

    /// <summary>Phase one (thawed): creates the folders in the state space and copies the current content of every directory into it. Safe to repeat.</summary>
    public void PrepareMigration()
    {
        string persist = MountPath;
        _directories.CreateDirectory(Path.Combine(persist, "freeze"));
        _directories.CreateDirectory(Path.Combine(persist, "agent"));
        _files.WriteAll(Path.Combine(persist, MarkerFile), "DMS Freeze state space. Do not delete.\r\n"u8.ToArray());
        foreach (StateLink link in Links())
        {
            _directories.CreateDirectory(link.Target);
            if (_directories.DirectoryExists(link.Link) && !_directories.IsJunction(link.Link, out _))
            {
                _directories.SyncTree(link.Link, link.Target);
            }
        }

        _registry.SetValue(SettingsKey, MigrationPendingValue, 1, RegistryValueType.DWord);
    }

    /// <summary>
    /// True when some directory is not yet a junction into the state space (so a migration has something to do). An agent that is not installed has
    /// nothing to move. Used to avoid asking for a new migration (and a restart) when only the overlay of an already migrated volume changed.
    /// </summary>
    public bool NeedsMigration() =>
        Links().Any(link =>
        {
            if (_directories.IsJunction(link.Link, out string? target))
            {
                return target is not null && !SamePath(target, link.Target);
            }

            return !(link.Owner == "agent" && !_directories.DirectoryExists(Path.GetDirectoryName(link.Link)!));
        });

    /// <summary>Records where the state space file is (written when it is created, while thawed).</summary>
    public void Record(string stateFilePath) => _registry.SetValue(SettingsKey, PathValue, stateFilePath, RegistryValueType.String);

    /// <summary>
    /// Phase two: for each directory not yet a junction to its target, sync, rename aside, create the junction, verify, delete the renamed copy.
    /// Rolls back a directory whose junction cannot be made or verified. Complete only when every junction is in place.
    /// </summary>
    public async Task<MigrationResult> FinalizeMigrationAsync(CancellationToken cancellationToken)
    {
        var done = new List<string>();
        var pending = new List<string>();
        var problems = new List<string>();

        foreach (StateLink link in Links())
        {
            if (_directories.IsJunction(link.Link, out string? current))
            {
                if (current is not null && !SamePath(current, link.Target))
                {
                    problems.Add($"{link.Link} is a junction to {current}, not to {link.Target}");
                    pending.Add(link.Link);
                }
                else
                {
                    done.Add(link.Link);
                }

                continue;
            }

            if (link.Owner == "agent" && !_directories.DirectoryExists(Path.GetDirectoryName(link.Link)!))
            {
                // The agent is not installed: nothing to move. The junction is created later by the agent's own first start of the engine, or never needed.
                done.Add(link.Link);
                continue;
            }

            string aside = link.Link + ".premigrate";
            bool existed = _directories.DirectoryExists(link.Link);
            try
            {
                _directories.CreateDirectory(link.Target);
                if (existed)
                {
                    _directories.SyncTree(link.Link, link.Target);
                    if (_directories.DirectoryExists(aside))
                    {
                        _directories.DeleteTree(aside);
                    }

                    _directories.Rename(link.Link, aside);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                pending.Add(link.Link);
                problems.Add($"{link.Link} could not be moved now ({ex.Message}); it is retried at the next start");
                continue;
            }

            string? error = await _directories.CreateJunctionAsync(link.Link, link.Target, cancellationToken).ConfigureAwait(false);
            bool verified = error is null && _directories.IsJunction(link.Link, out string? made) && (made is null || SamePath(made, link.Target));
            if (!verified)
            {
                // Roll back: the old directory returns and keeps being used.
                try
                {
                    if (_directories.IsJunction(link.Link, out _))
                    {
                        _directories.RemoveJunction(link.Link);
                    }

                    if (existed)
                    {
                        _directories.Rename(aside, link.Link);
                    }
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    problems.Add($"{link.Link} could not be restored after a failed junction: {ex.Message}");
                }

                pending.Add(link.Link);
                problems.Add($"{link.Link}: the junction to {link.Target} could not be created or verified" + (error is null ? string.Empty : ": " + error));
                continue;
            }

            if (existed)
            {
                try
                {
                    _directories.DeleteTree(aside);
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    problems.Add($"the old copy {aside} could not be deleted ({ex.Message}); it can be removed by hand");
                }
            }

            done.Add(link.Link);
        }

        bool complete = pending.Count == 0;
        if (complete)
        {
            _registry.DeleteValue(SettingsKey, MigrationPendingValue);
        }

        return new MigrationResult(complete, done, pending, problems);
    }

    /// <summary>
    /// True when the engine's directory is reached through a junction into the state space that this process verified at start (the data is durable
    /// in a frozen session).
    /// </summary>
    public bool IsMigrated(string directory) =>
        _directories.IsJunction(directory, out string? target) && target is not null && Links().Any(l => SamePath(l.Link, directory) && SamePath(l.Target, target));

    /// <summary>The paths that are durable across restores while the state space is attached: the targets of every verified junction, as seen from the original paths.</summary>
    public IReadOnlyList<string> DurablePaths() => Links().Where(l => IsMigrated(l.Link)).Select(l => l.Link).ToList();

    private static bool SamePath(string a, string b) =>
        string.Equals(Normalize(a), Normalize(b), StringComparison.OrdinalIgnoreCase);

    private static string Normalize(string path)
    {
        string text = path.Trim();
        if (text.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            text = text[4..];
        }

        return text.TrimEnd('\\');
    }
}
