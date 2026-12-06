using System.IO.Compression;
using System.Security.Cryptography;
using System.Text.Json;
using Dms.Agent.Core.Security;

namespace Dms.Agent.Core.Identity.Logon;

/// <summary>
/// Install, configure, uninstall and crash recovery of the DMS Identity Agent (credential provider + logon service). Every effect on the machine goes through
/// <see cref="LogonPlatform"/>; one operation runs at a time. A failed install is rolled back to the previous version (or removed when there was none).
/// </summary>
public sealed partial class LogonLifecycle
{
    private static readonly JsonSerializerOptions Pretty = new() { WriteIndented = true };
    private const long MaxPackageBytes = 512L * 1024 * 1024;
    private const int MaxPackageEntries = 500;

    private readonly LogonPaths _paths;
    private readonly LogonPlatform _platform;
    private readonly LogonStateStore _state;
    private readonly Action<string, string>? _securityEvent;
    private readonly SemaphoreSlim _gate = new(1, 1);

    /// <param name="securityEvent">Receives (kind, detail) for events the dashboard should alert on (default: the agent's security event log).</param>
    public LogonLifecycle(LogonPaths paths, LogonPlatform platform, Action<string, string>? securityEvent = null)
    {
        _paths = paths;
        _platform = platform;
        _state = new LogonStateStore(paths);
        _securityEvent = securityEvent;
        Status = new LogonStatusCollector(paths, platform, _state);
    }

    /// <summary>How often and how long the install waits for the service and its pipe.</summary>
    public int HealthAttempts { get; init; } = 15;

    public TimeSpan HealthInterval { get; init; } = TimeSpan.FromSeconds(1);

    public LogonStatusCollector Status { get; }

    public LogonStateStore State => _state;

    public async Task<(string Status, int ExitCode, object? Result)> InstallAsync(string version, string url, string sha256, string? signature, string? fileName, CancellationToken cancellationToken)
    {
        if (!LogonText.VersionPattern().IsMatch(version))
        {
            return Fail("E_PAYLOAD", "'version' is not a valid version.");
        }

        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        string staging = Path.Combine(_paths.StagingRoot, Guid.NewGuid().ToString("N"));
        try
        {
            LogonInstallState previous = _state.Load();
            if (previous.Version == version && !previous.CrashUnregistered && previous.Clsid is { } installedClsid
                && _platform.Providers.IsRegistered(installedClsid) && _platform.Services.IsRunning())
            {
                if (EnsureInstalledFilter(previous))
                {
                    return ("success", 0, new Dictionary<string, object?> { ["message"] = "This version was already installed; its sign-in filter is now registered.", ["version"] = version, ["already_current"] = true, ["filter_registered"] = true });
                }

                return ("success", 0, new Dictionary<string, object?> { ["message"] = "This version is already installed and healthy.", ["version"] = version, ["already_current"] = true });
            }

            string safeName = string.IsNullOrWhiteSpace(fileName) ? $"dms-identity-{version}.zip" : Path.GetFileName(fileName);
            string packagePath = Path.Combine(staging, safeName);
            ArtifactFetcher.Result fetched;
            try
            {
                fetched = await _platform.Fetcher.FetchAsync(url, packagePath, sha256, safeName, signature, cancellationToken).ConfigureAwait(false);
            }
            catch (DownloadRefusedException ex)
            {
                return Fail(ex.Code, ex.Message);
            }

            if (!string.Equals(fetched.Sha256, sha256.Trim(), StringComparison.OrdinalIgnoreCase))
            {
                return Fail("E_SHA256_MISMATCH", "The downloaded package does not match the expected sha256.");
            }

            IdentityManifest manifest;
            string bundle = Path.Combine(staging, "bundle");
            try
            {
                Extract(fetched.Path, bundle);
                manifest = ReadAndVerify(bundle, version);
            }
            catch (LogonStepException ex)
            {
                return Fail(ex.Code, ex.Message);
            }

            string signatureState = fetched.Signature.ToString().ToLowerInvariant();
            return await InstallVerifiedAsync(manifest, bundle, previous, signatureState, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            TryDelete(staging);
            _gate.Release();
        }
    }

    private async Task<(string Status, int ExitCode, object? Result)> InstallVerifiedAsync(IdentityManifest manifest, string bundle, LogonInstallState previous, string signatureState, CancellationToken cancellationToken)
    {
        string newDir = _paths.VersionDirectory(manifest.Version);
        string? previousDir = previous.Version is null ? null : _paths.VersionDirectory(previous.Version);
        bool previousProviderWasRegistered = previous.Clsid is not null && _platform.Providers.IsRegistered(previous.Clsid);
        // A reinstall of the version that is on disk replaces its folder, so there is nothing to go back to.
        bool canRestore = previousDir is not null && !string.Equals(previousDir, newDir, StringComparison.OrdinalIgnoreCase) && Directory.Exists(previousDir);
        string step = "stop_service";
        try
        {
            await _platform.Services.StopAsync(cancellationToken).ConfigureAwait(false);

            step = "copy_files";
            if (Directory.Exists(newDir))
            {
                Directory.Delete(newDir, recursive: true);
            }

            foreach (ManifestFile file in manifest.Files.Append(new ManifestFile(LogonPaths.ManifestName, string.Empty)))
            {
                string target = Path.Combine(newDir, file.Path);
                Directory.CreateDirectory(Path.GetDirectoryName(target)!);
                File.Copy(Path.Combine(bundle, file.Path), target, overwrite: true);
            }

            step = "register_service";
            await _platform.Services.CreateOrUpdateAsync(Path.Combine(newDir, LogonPaths.ServiceExeName), cancellationToken).ConfigureAwait(false);
            WritePointer(manifest.Version, manifest.Clsid, newDir);

            step = "start_service";
            await _platform.Services.StartAsync(cancellationToken).ConfigureAwait(false);
            await WaitHealthyAsync(cancellationToken).ConfigureAwait(false);

            // The tile goes onto the sign-in screen only after the service behind it answers: a dead service never leaves a dead tile.
            step = "register_provider";
            string dll = Path.Combine(newDir, LogonPaths.ProviderDllName);
            _platform.Providers.Register(manifest.Clsid, dll);
            if (!_platform.Providers.IsRegistered(manifest.Clsid))
            {
                throw new LogonStepException("E_PROVIDER_REGISTER", "The credential provider is not registered after the registration.");
            }

            if (previous.Clsid is not null && !string.Equals(previous.Clsid, manifest.Clsid, StringComparison.OrdinalIgnoreCase))
            {
                _platform.Providers.Unregister(previous.Clsid);
            }

            // The filter is registered after the tile it keeps visible; it hides nothing until config.json turns university_only on.
            step = "register_filter";
            if (manifest.FilterClsid is not null)
            {
                _platform.Providers.RegisterFilter(manifest.FilterClsid, dll);
                if (!_platform.Providers.IsFilterRegistered(manifest.FilterClsid))
                {
                    throw new LogonStepException("E_PROVIDER_REGISTER", "The credential provider filter is not registered after the registration.");
                }
            }

            if (previous.FilterClsid is not null && !string.Equals(previous.FilterClsid, manifest.FilterClsid, StringComparison.OrdinalIgnoreCase))
            {
                _platform.Providers.UnregisterFilter(previous.FilterClsid);
            }
        }
        catch (Exception ex) when (ex is not OperationCanceledException || cancellationToken.IsCancellationRequested)
        {
            List<string> rollbackErrors = await RollbackAsync(manifest, previous, previousDir, newDir, canRestore, previousProviderWasRegistered).ConfigureAwait(false);
            string code = ex is LogonStepException step2 ? step2.Code : "E_INSTALL_FAILED";
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error"] = code,
                ["message"] = $"The install failed at '{step}': {ex.Message}",
                ["failed_step"] = step,
                ["rolled_back"] = true,
                ["restored_version"] = canRestore ? previous.Version : null,
                ["rollback_errors"] = rollbackErrors,
            });
        }

        _state.Save(new LogonInstallState
        {
            Version = manifest.Version,
            Clsid = manifest.Clsid,
            PreviousVersion = canRestore ? previous.Version : null,
            PreviousClsid = canRestore ? previous.Clsid : null,
            FilterClsid = manifest.FilterClsid,
            InstalledAt = _platform.Clock(),
            CrashUnregistered = false,
            // An install must not forget that the agent owns the sign-in policy value.
            LastUserPolicyManaged = previous.LastUserPolicyManaged,
            PriorDontDisplayLastUserName = previous.PriorDontDisplayLastUserName,
        });
        PruneOldVersions(manifest.Version, canRestore ? previous.Version : null);
        return ("success", 0, new Dictionary<string, object?>
        {
            ["message"] = "The DMS Identity Agent is installed and healthy.",
            ["version"] = manifest.Version,
            ["previous_version"] = canRestore ? previous.Version : null,
            ["signature"] = signatureState,
            ["provider_registered"] = true,
            ["filter_registered"] = manifest.FilterClsid is not null,
            ["service_running"] = true,
        });
    }

    /// <summary>
    /// An agent without filter support could install a 0.2.0 package without registering its filter. For the version that is already installed,
    /// registers the filter its manifest names (from the files on disk, no reinstall: LogonUI may hold the DLL). Returns true when it registered one.
    /// </summary>
    private bool EnsureInstalledFilter(LogonInstallState state)
    {
        string dir = _paths.VersionDirectory(state.Version!);
        string? filterClsid;
        try
        {
            filterClsid = IdentityManifest.Parse(File.ReadAllText(Path.Combine(dir, LogonPaths.ManifestName))).FilterClsid;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or LogonStepException)
        {
            return false;
        }

        if (filterClsid is null || (string.Equals(state.FilterClsid, filterClsid, StringComparison.OrdinalIgnoreCase) && _platform.Providers.IsFilterRegistered(filterClsid)))
        {
            return false;
        }

        _platform.Providers.RegisterFilter(filterClsid, Path.Combine(dir, LogonPaths.ProviderDllName));
        state.FilterClsid = filterClsid;
        _state.Save(state);
        return true;
    }

    private async Task WaitHealthyAsync(CancellationToken cancellationToken)
    {
        for (int attempt = 1; ; attempt++)
        {
            if (_platform.Services.IsRunning() && _platform.PipeExists(LogonPaths.PipeName))
            {
                return;
            }

            if (attempt >= HealthAttempts)
            {
                throw new LogonStepException("E_HEALTH", "The logon service did not become healthy (service running and pipe present).");
            }

            await _platform.Delay(HealthInterval, cancellationToken).ConfigureAwait(false);
        }
    }

    /// <summary>Puts the machine back as it was before the install. Never throws; what could not be undone is reported.</summary>
    private async Task<List<string>> RollbackAsync(IdentityManifest manifest, LogonInstallState previous, string? previousDir, string newDir, bool canRestore, bool previousProviderWasRegistered)
    {
        var errors = new List<string>();
        async Task Attempt(string name, Func<Task> action)
        {
            try
            {
                await action().ConfigureAwait(false);
            }
            catch (Exception ex)
            {
                errors.Add($"{name}: {ex.Message}");
            }
        }

        bool sameFilter = string.Equals(previous.FilterClsid, manifest.FilterClsid, StringComparison.OrdinalIgnoreCase);
        if (manifest.FilterClsid is not null && (!sameFilter || !canRestore))
        {
            await Attempt("unregister_new_filter", () => { _platform.Providers.UnregisterFilter(manifest.FilterClsid); return Task.CompletedTask; }).ConfigureAwait(false);
        }

        bool sameClsid = string.Equals(previous.Clsid, manifest.Clsid, StringComparison.OrdinalIgnoreCase);
        if (!sameClsid || !canRestore)
        {
            await Attempt("unregister_new_provider", () => { _platform.Providers.Unregister(manifest.Clsid); return Task.CompletedTask; }).ConfigureAwait(false);
        }

        await Attempt("stop_service", () => _platform.Services.StopAsync(CancellationToken.None)).ConfigureAwait(false);
        if (canRestore && previous.Version is not null)
        {
            await Attempt("restore_service", () => _platform.Services.CreateOrUpdateAsync(Path.Combine(previousDir!, LogonPaths.ServiceExeName), CancellationToken.None)).ConfigureAwait(false);
            await Attempt("restore_pointer", () => { WritePointer(previous.Version, previous.Clsid ?? string.Empty, previousDir!); return Task.CompletedTask; }).ConfigureAwait(false);
            await Attempt("start_service", () => _platform.Services.StartAsync(CancellationToken.None)).ConfigureAwait(false);
            if (previous.Clsid is not null && previousProviderWasRegistered)
            {
                await Attempt("restore_provider", () => { _platform.Providers.Register(previous.Clsid, Path.Combine(previousDir!, LogonPaths.ProviderDllName)); return Task.CompletedTask; }).ConfigureAwait(false);
                if (previous.FilterClsid is not null)
                {
                    await Attempt("restore_filter", () => { _platform.Providers.RegisterFilter(previous.FilterClsid, Path.Combine(previousDir!, LogonPaths.ProviderDllName)); return Task.CompletedTask; }).ConfigureAwait(false);
                }
            }
        }
        else
        {
            await Attempt("delete_service", () => _platform.Services.DeleteAsync(CancellationToken.None)).ConfigureAwait(false);
            await Attempt("remove_pointer", () => { TryDeleteFile(_paths.CurrentPointer); return Task.CompletedTask; }).ConfigureAwait(false);
        }

        await Attempt("remove_new_files", () => { TryDelete(newDir); return Task.CompletedTask; }).ConfigureAwait(false);
        return errors;
    }

    public async Task<(string Status, int ExitCode, object? Result)> ConfigureAsync(LogonConfig config, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            config.UpdatedAt = _platform.Clock();
            Directory.CreateDirectory(_paths.DataRoot);
            _platform.Acl.RestrictDirectory(_paths.DataRoot);
            AtomicFile.Write(_paths.ConfigFile, JsonSerializer.Serialize(config, Pretty), _platform.Acl.RestrictFile);
            ApplyLastUserPolicy(config.UniversityOnly);
            return ("success", 0, new Dictionary<string, object?>
            {
                ["message"] = "The configuration was written. The logon service reloads it by itself.",
                ["path"] = _paths.ConfigFile,
                ["bridges"] = config.Bridges.Count,
                ["bridge_timeout_ms"] = config.BridgeTimeoutMs,
                ["on_bridge_unavailable"] = config.OnBridgeUnavailable,
                ["sign_in_availability"] = config.SignInAvailability,
                ["offline_grace_hours"] = config.OfflineGraceHours,
                ["university_only"] = config.UniversityOnly,
            });
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return Fail("E_CONFIG_WRITE", ex.Message);
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or InvalidOperationException)
        {
            return Fail("E_POLICY_WRITE", ex.Message);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>
    /// university_only on: sets <c>DontDisplayLastUserName=1</c> so LogonUI opens on the empty tile, remembering the prior value once. Off: puts the prior value back.
    /// The state is saved before the value is written, so a crash in between never loses the prior value. Caller holds the gate.
    /// </summary>
    private void ApplyLastUserPolicy(bool universityOnly)
    {
        LogonInstallState state = _state.Load();
        if (universityOnly)
        {
            if (!state.LastUserPolicyManaged)
            {
                state.PriorDontDisplayLastUserName = _platform.SignInPolicy.GetDontDisplayLastUserName();
                state.LastUserPolicyManaged = true;
                _state.Save(state);
            }

            _platform.SignInPolicy.SetDontDisplayLastUserName(1);
        }
        else if (state.LastUserPolicyManaged)
        {
            RestoreLastUserPolicy(state);
        }
    }

    private void RestoreLastUserPolicy(LogonInstallState state)
    {
        _platform.SignInPolicy.SetDontDisplayLastUserName(state.PriorDontDisplayLastUserName);
        state.LastUserPolicyManaged = false;
        state.PriorDontDisplayLastUserName = null;
        _state.Save(state);
    }

    /// <summary>Provider first (so LogonUI stops loading the DLL), then the service, then the files. The configuration stays unless <paramref name="removeConfig"/> is set.</summary>
    public async Task<(string Status, int ExitCode, object? Result)> UninstallAsync(bool removeConfig, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            LogonInstallState state = _state.Load();
            var errors = new List<string>();
            if (state.FilterClsid is not null)
            {
                try
                {
                    _platform.Providers.UnregisterFilter(state.FilterClsid);
                }
                catch (Exception ex)
                {
                    errors.Add($"unregister_filter: {ex.Message}");
                }
            }

            foreach (string? clsid in new[] { state.Clsid, state.PreviousClsid }.Where(c => !string.IsNullOrEmpty(c)).Distinct(StringComparer.OrdinalIgnoreCase))
            {
                try
                {
                    _platform.Providers.Unregister(clsid!);
                }
                catch (Exception ex)
                {
                    errors.Add($"unregister_provider: {ex.Message}");
                }
            }

            if (state.LastUserPolicyManaged)
            {
                try
                {
                    RestoreLastUserPolicy(state);
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException or InvalidOperationException)
                {
                    errors.Add($"restore_sign_in_policy: {ex.Message}");
                }
            }

            try
            {
                await _platform.Services.StopAsync(cancellationToken).ConfigureAwait(false);
                await _platform.Services.DeleteAsync(cancellationToken).ConfigureAwait(false);
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                errors.Add($"service: {ex.Message}");
            }

            try
            {
                if (Directory.Exists(_paths.InstallRoot))
                {
                    Directory.Delete(_paths.InstallRoot, recursive: true);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                errors.Add($"remove_files: {ex.Message}");
            }

            if (removeConfig)
            {
                TryDeleteFile(_paths.ConfigFile);
                TryDeleteFile(_paths.StatusFile);
            }

            if (errors.Count == 0)
            {
                TryDeleteFile(_paths.StateFile);
                return ("success", 0, new Dictionary<string, object?> { ["message"] = "The DMS Identity Agent was removed.", ["config_kept"] = !removeConfig });
            }

            return ("failed", 1, new Dictionary<string, object?> { ["error"] = "E_UNINSTALL_INCOMPLETE", ["message"] = "Part of the removal failed.", ["errors"] = errors });
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>
    /// Looks for LogonUI crashes in the credential provider since it was installed (within <see cref="CrashWindow"/>). At <see cref="CrashThreshold"/> or more
    /// the provider is unregistered (the service stays), <c>crash_unregistered</c> is set and a security event is recorded. The standard Windows provider is never touched.
    /// </summary>
    /// <returns>True when the provider was unregistered by this call.</returns>
    public async Task<bool> EvaluateCrashLoopAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            LogonInstallState state = _state.Load();
            if (state.Version is null || state.Clsid is null || state.CrashUnregistered)
            {
                return false;
            }

            DateTimeOffset now = _platform.Clock();
            DateTimeOffset since = now - CrashWindow;
            if (state.InstalledAt is { } installed && installed > since)
            {
                since = installed;
            }

            IReadOnlyList<DateTimeOffset> faults = _platform.Crashes.ReadFaults(since);
            if (faults.Count < CrashThreshold)
            {
                return false;
            }

            // The filter lives in the same DLL: it goes first, and with it the "tile only" screen, so the standard Windows sign-in comes back.
            if (state.FilterClsid is not null)
            {
                _platform.Providers.UnregisterFilter(state.FilterClsid);
            }

            foreach (string? clsid in new[] { state.Clsid, state.PreviousClsid }.Where(c => !string.IsNullOrEmpty(c)).Distinct(StringComparer.OrdinalIgnoreCase))
            {
                _platform.Providers.Unregister(clsid!);
            }

            state.CrashUnregistered = true;
            state.CrashUnregisteredAt = now;
            _state.Save(state);
            _securityEvent?.Invoke("identity_logon_crash_unregistered", $"LogonUI crashed {faults.Count} times in {LogonPaths.ProviderDllName} {state.Version}; the credential provider was unregistered");
            return true;
        }
        finally
        {
            _gate.Release();
        }
    }

    public int CrashThreshold { get; init; } = 2;

    public TimeSpan CrashWindow { get; init; } = TimeSpan.FromMinutes(60);

    private static (string Status, int ExitCode, object? Result) Fail(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error"] = code, ["message"] = message });

    private void WritePointer(string version, string clsid, string directory) =>
        AtomicFile.Write(_paths.CurrentPointer, JsonSerializer.Serialize(new { version, clsid, path = directory }, Pretty));

    private void PruneOldVersions(string current, string? previous)
    {
        try
        {
            foreach (string dir in Directory.EnumerateDirectories(_paths.InstallRoot))
            {
                string name = Path.GetFileName(dir);
                if (!string.Equals(name, current, StringComparison.OrdinalIgnoreCase) && !string.Equals(name, previous, StringComparison.OrdinalIgnoreCase))
                {
                    TryDelete(dir);
                }
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Old folders are only disk space.
        }
    }

    /// <summary>Extracts the zip with a path check on every entry (no entry may leave the folder) and size limits.</summary>
    private static void Extract(string zipPath, string destination)
    {
        Directory.CreateDirectory(destination);
        string root = Path.GetFullPath(destination).TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar;
        try
        {
            using ZipArchive archive = ZipFile.OpenRead(zipPath);
            if (archive.Entries.Count > MaxPackageEntries || archive.Entries.Sum(e => e.Length) > MaxPackageBytes)
            {
                throw new LogonStepException("E_PACKAGE", "The package is larger than allowed.");
            }

            foreach (ZipArchiveEntry entry in archive.Entries)
            {
                string target = Path.GetFullPath(Path.Combine(destination, entry.FullName));
                if (!target.StartsWith(root, StringComparison.OrdinalIgnoreCase))
                {
                    throw new LogonStepException("E_PACKAGE", "The package contains a path outside its folder.");
                }

                if (entry.FullName.EndsWith('/') || entry.FullName.EndsWith('\\'))
                {
                    Directory.CreateDirectory(target);
                    continue;
                }

                Directory.CreateDirectory(Path.GetDirectoryName(target)!);
                entry.ExtractToFile(target, overwrite: true);
            }
        }
        catch (InvalidDataException)
        {
            throw new LogonStepException("E_PACKAGE", "The package is not a valid zip file.");
        }
    }

    private static IdentityManifest ReadAndVerify(string bundle, string expectedVersion)
    {
        string manifestPath = Path.Combine(bundle, LogonPaths.ManifestName);
        if (!File.Exists(manifestPath))
        {
            throw new LogonStepException("E_MANIFEST", $"The package has no {LogonPaths.ManifestName}.");
        }

        IdentityManifest manifest = IdentityManifest.Parse(File.ReadAllText(manifestPath));
        if (!string.Equals(manifest.Version, expectedVersion, StringComparison.Ordinal))
        {
            throw new LogonStepException("E_MANIFEST", "The package version does not match the requested version.");
        }

        foreach (ManifestFile file in manifest.Files)
        {
            string path = Path.Combine(bundle, file.Path);
            if (!File.Exists(path))
            {
                throw new LogonStepException("E_MANIFEST", $"The package is missing '{file.Path}'.");
            }

            using FileStream stream = File.OpenRead(path);
            string actual = Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
            if (!string.Equals(actual, file.Sha256, StringComparison.Ordinal))
            {
                throw new LogonStepException("E_FILE_HASH_MISMATCH", $"The file '{file.Path}' does not match the sha256 in the manifest.");
            }
        }

        return manifest;
    }

    private static void TryDelete(string directory)
    {
        try
        {
            if (Directory.Exists(directory))
            {
                Directory.Delete(directory, recursive: true);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Left for the next cleanup.
        }
    }

    private static void TryDeleteFile(string path)
    {
        try
        {
            File.Delete(path);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Not critical.
        }
    }
}
