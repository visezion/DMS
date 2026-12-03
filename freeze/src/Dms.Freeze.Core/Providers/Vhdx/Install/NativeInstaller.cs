using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>
/// <c>dmsfreeze vhdx convert</c> and <c>vhdx build-baseline</c>: turns this PC into a DMS Native Protection device (NATIVE_INSTALL_DESIGN.md). Resumable by phase
/// through <c>\DMSNative\install-state.json</c>; every failure BEFORE the provisioning removes what it created (shadow copy, WIM, VHDX, state) and leaves the PC as
/// it was; after the provisioning nothing is rolled back automatically (the layout exists and works): the run can be repeated to continue, and
/// <c>vhdx provision --undo</c> (or the service-OS undo) takes it away. The original Windows is never modified except for the helper task and the disabled
/// DMS services, both done as the very last steps.
/// </summary>
public sealed class NativeInstaller
{
    /// <summary>The services that must not run in two copies (one identity): the agent and the engine of the physical Windows.</summary>
    public static readonly string[] IdentityServices = ["DMSAgent", "DmsFreeze"];

    /// <summary>After this many attempts that did not finish, a resumable installation is cleaned up instead of tried again.</summary>
    public const int MaxAttempts = 4;

    private readonly NativePreflight _preflight;
    private readonly VhdxProvisioner _provisioner;
    private readonly IVhdxHost _vhdxHost;
    private readonly IInstallHost _host;
    private readonly IShadowCopyService _shadow;
    private readonly IImagingService _imaging;
    private readonly IVhdxBuilder _builder;
    private readonly IOfflineImage _offline;
    private readonly IServiceOsHost _serviceOs;
    private readonly IHostSecurity? _security;
    private readonly ISystemInfo _systemInfo;
    private readonly IPlatform _platform;
    private readonly IClock _clock;

    public NativeInstaller(
        NativePreflight preflight, VhdxProvisioner provisioner, IVhdxHost vhdxHost, IInstallHost host, IShadowCopyService shadow, IImagingService imaging, IVhdxBuilder builder,
        IOfflineImage offline, IServiceOsHost serviceOs, ISystemInfo systemInfo, IPlatform platform, IClock clock, IHostSecurity? security = null)
    {
        _preflight = preflight;
        _provisioner = provisioner;
        _vhdxHost = vhdxHost;
        _host = host;
        _shadow = shadow;
        _imaging = imaging;
        _builder = builder;
        _offline = offline;
        _serviceOs = serviceOs;
        _systemInfo = systemInfo;
        _platform = platform;
        _clock = clock;
        _security = security;
    }

    /// <summary>The error code (the start of the error text) of convert, abort and rollback in a protected session.</summary>
    public const string ProtectedSessionCode = "running_in_protected_session";

    /// <summary>True when this Windows runs from a VHD / the DMS virtual disk (a baseline, a child, the thaw or transition disk). An unreadable boot location counts as physical, as in the preflight.</summary>
    private async Task<bool> InProtectedSessionAsync(CancellationToken cancellationToken)
    {
        VhdxBootFacts boot = await _vhdxHost.ReadBootFactsAsync(cancellationToken).ConfigureAwait(false);
        return boot.Readable && VhdxPaths.Classify(boot.RunningDiskLocation) != VhdxSlot.Other;
    }

    private const string ProtectedSessionDetail = ProtectedSessionCode + ": Windows runs from a VHD (a protected session); convert, abort and rollback only run from the original physical Windows, and nothing was changed";

    public Task<PreflightReport> PreflightAsync(InstallRequest request, CancellationToken cancellationToken) => _preflight.RunAsync(request, cancellationToken);

    private string HostLetter(InstallRequest request) => NativePreflight.NormalizeLetter(request.HostVolume) ?? NativePreflight.NormalizeLetter(_platform.SystemDrive) ?? "C:";

    private static string TmpDirectory(VhdxPaths paths) => Path.Combine(paths.Root, "tmp");

    private static string WimFile(VhdxPaths paths) => Path.Combine(TmpDirectory(paths), "capture.wim");

    private static string ShadowLink(VhdxPaths paths) => Path.Combine(TmpDirectory(paths), "shadow");

    private static string MountFolder(VhdxPaths paths) => Path.Combine(TmpDirectory(paths), "mnt");

    private static string BaseFile(VhdxPaths paths) => Path.Combine(paths.BaseDirectory, VhdxPaths.VersionFileName(1));

    // ------------------------------------------------------------------------------------------------------------------------
    // convert / build-baseline
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<InstallResult> RunAsync(InstallRequest request, Action<InstallProgress>? progress, CancellationToken cancellationToken)
    {
        bool imagePath = request.Mode == InstallState.ModeImage;
        string letter = HostLetter(request);
        var paths = new VhdxPaths(letter + @"\");
        var store = new InstallStateStore(_vhdxHost, paths);
        var steps = new List<ProvisionStep>();

        InstallResult Fail(string phase, string detail, bool rolledBack = false, PreflightReport? report = null)
        {
            steps.Add(new ProvisionStep(phase, "failed", detail));
            var failed = new InstallResult { Error = detail, Phase = phase, RolledBack = rolledBack, DryRun = request.DryRun, Preflight = report };
            failed.Steps.AddRange(steps);
            return failed;
        }

        // First of all, before anything that can modify or delete: the protected Windows is never converted, rolled back or cleaned up from inside.
        if (await InProtectedSessionAsync(cancellationToken).ConfigureAwait(false))
        {
            return Fail(InstallPhases.Preflight, ProtectedSessionDetail);
        }

        if (!request.DryRun && !_systemInfo.IsProcessElevated())
        {
            return Fail(InstallPhases.Preflight, "this command needs an elevated prompt");
        }

        // ---- image path input ----
        IReadOnlyList<WimImageInfo>? images = null;
        if (imagePath)
        {
            if (request.WimPath is not { Length: > 0 } wim || !Path.IsPathRooted(wim) || !_host.FileExists(wim))
            {
                return Fail(InstallPhases.Preflight, "--wim must be the full path of an existing .wim (or .esd) file");
            }

            if (request.UnattendPath is { Length: > 0 } unattend && !_host.FileExists(unattend))
            {
                return Fail(InstallPhases.Preflight, $"the unattend file {unattend} does not exist");
            }

            if (request.StageDirectory is { Length: > 0 } stage && !_host.DirectoryExists(stage))
            {
                return Fail(InstallPhases.Preflight, $"the stage folder {stage} does not exist");
            }

            (images, string? infoError) = await _imaging.GetInfoAsync(wim, cancellationToken).ConfigureAwait(false);
            if (images is null)
            {
                return Fail(InstallPhases.Preflight, "the WIM could not be read: " + infoError);
            }

            if (images.All(i => i.Index != request.WimIndex))
            {
                return Fail(InstallPhases.Preflight, $"the WIM has no image {request.WimIndex} (it has: {string.Join(", ", images.Select(i => $"{i.Index} {i.Name}"))})");
            }
        }

        // ---- 1. preflight (read only) ----
        Report(progress, InstallPhases.Preflight, 0);
        (InstallState? existing, string? stateProblem) = store.Load();
        if (stateProblem is not null)
        {
            return Fail(InstallPhases.Preflight, stateProblem + "; remove " + store.Path + " (or run 'convert --abort') and try again");
        }

        PreflightReport report = await _preflight.RunAsync(request, cancellationToken).ConfigureAwait(false);
        bool resuming = existing is { Phase: not InstallPhases.Done } && existing.Mode == request.Mode;
        if (existing is not null && !resuming)
        {
            return Fail(InstallPhases.Preflight, existing.Phase == InstallPhases.Done
                ? "DMS Native Protection is already installed on this PC"
                : $"an earlier {existing.Mode} installation is unfinished; run that mode again to continue it or 'convert --abort' to clean it up", report: report);
        }

        // Resuming: the space the earlier attempt took is already gone, so the space check is not repeated.
        InstallCheck[] blockers = report.Checks.Where(c => c.Status == "fail" && !(resuming && c.Id == "free_space")).ToArray();
        if (blockers.Length > 0)
        {
            return Fail(InstallPhases.Preflight, string.Join("; ", blockers.Select(c => $"{c.Id}: {c.Detail}")), report: report);
        }

        steps.Add(new ProvisionStep(InstallPhases.Preflight, "done", $"{report.Checks.Count(c => c.Status == "pass")} passed, {report.Checks.Count(c => c.Status == "warn")} warning(s); about {report.Estimate.Minutes} min, {report.Estimate.RequiredFreeMb / 1024.0:F1} GB free needed"));
        Report(progress, InstallPhases.Preflight, 100);

        if (request.DryRun)
        {
            AddPlan(steps, request, report, paths, resuming ? existing : null);
            var dry = new InstallResult { DryRun = true, Phase = InstallPhases.Preflight, Preflight = report };
            dry.Steps.AddRange(steps);
            return dry;
        }

        // ---- state: new or resumed ----
        InstallState state;
        if (resuming)
        {
            state = existing!;
            state.Attempts++;
            if (state.Attempts > MaxAttempts && !state.Provisioned)
            {
                bool cleaned = await RollbackAsync(state, paths, steps, cancellationToken).ConfigureAwait(false);
                return Fail(state.Phase, cleaned
                    ? $"the installation was interrupted {state.Attempts - 1} times; it was cleaned up and the PC is unchanged. Run it again to start over"
                    : $"the installation was interrupted {state.Attempts - 1} times and could not be cleaned up completely; see the steps", rolledBack: cleaned, report: report);
            }
        }
        else
        {
            state = new InstallState
            {
                Mode = request.Mode,
                HostVolume = letter,
                Fixed = request.Fixed,
                StartedAt = _clock.UtcNow,
                KeepVersions = request.KeepVersions,
                WimIndex = request.WimIndex,
                Unattend = request.UnattendPath,
                Stage = request.StageDirectory,
                ConsolePath = request.ConsolePath,
                Attempts = 1,
                WimPath = imagePath ? request.WimPath : WimFile(paths),
                WimIsTemporary = !imagePath,
                WimComplete = imagePath,
                VhdxPath = BaseFile(paths),
                VhdxSizeMb = NativePreflight.VirtualSizeMb(report.Estimate.UsedMb, null, request.Fixed, imagePath ? (request.SizeGb ?? 64) * 1024 : null),
            };
            if (!imagePath)
            {
                long? volumeMb = _systemInfo.GetVolumeFacts(NativePreflight.NormalizeLetter(_platform.SystemDrive) ?? "C:").SizeBytes / (1024 * 1024);
                state.VhdxSizeMb = NativePreflight.VirtualSizeMb(report.Estimate.UsedMb, volumeMb, request.Fixed);
            }
        }

        state.ConsolePath ??= request.ConsolePath;
        string? saveError = PrepareFolders(paths, store, state);
        if (saveError is not null)
        {
            // Nothing was done yet apart from the empty folder: remove it again.
            if (!resuming)
            {
                await RollbackAsync(state, paths, steps, cancellationToken).ConfigureAwait(false);
            }

            return Fail(InstallPhases.Preflight, saveError, rolledBack: !resuming, report: report);
        }

        string phaseNow = InstallPhases.Preflight;
        try
        {
            // ---- 2/3. snapshot and capture (convert only) ----
            if (!imagePath && !state.WimComplete)
            {
                phaseNow = InstallPhases.Snapshot;
                string? error = await SnapshotAndCaptureAsync(state, paths, store, progress, steps, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    return await FailAndMaybeRollbackAsync(state, paths, steps, request, report, phaseNow, error, cancellationToken).ConfigureAwait(false);
                }
            }
            else if (!imagePath)
            {
                steps.Add(new ProvisionStep(InstallPhases.Capture, "done", "the WIM was captured by an earlier run"));
            }

            // ---- 4/5. create the VHDX and apply the image ----
            if (!state.VhdxApplied)
            {
                phaseNow = InstallPhases.CreateVhdx;
                string? error = await CreateAndApplyAsync(state, paths, store, progress, steps, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    return await FailAndMaybeRollbackAsync(state, paths, steps, request, report, phaseNow, error, cancellationToken).ConfigureAwait(false);
                }
            }
            else
            {
                steps.Add(new ProvisionStep(InstallPhases.Apply, "done", "the image was applied by an earlier run"));
            }

            // ---- 6. bcd-ready offline fixes ----
            if (!state.OfflineFixed)
            {
                phaseNow = InstallPhases.BcdReady;
                string? error = await OfflineFixesAsync(state, store, progress, steps, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    return await FailAndMaybeRollbackAsync(state, paths, steps, request, report, phaseNow, error, cancellationToken).ConfigureAwait(false);
                }
            }

            // ---- 7. provision ----
            if (!state.Provisioned)
            {
                phaseNow = InstallPhases.Provision;
                string? error = await ProvisionAsync(state, paths, store, progress, steps, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    return await FailAndMaybeRollbackAsync(state, paths, steps, request, report, phaseNow, error, cancellationToken).ConfigureAwait(false);
                }
            }
            else
            {
                steps.Add(new ProvisionStep(InstallPhases.Provision, "done", "the layout was provisioned by an earlier run"));
            }

            // ---- 8. the service OS: helper task, then the services ----
            phaseNow = InstallPhases.ServiceOs;
            string? serviceError = await ServiceOsAsync(state, store, progress, steps, cancellationToken).ConfigureAwait(false);
            if (serviceError is not null)
            {
                return Fail(InstallPhases.ServiceOs, serviceError + " (the layout is provisioned and works; run the command again to finish, or undo with 'dmsfreeze vhdx provision --undo --host-volume " + letter + "')", report: report);
            }

            // ---- 9. cleanup ----
            phaseNow = InstallPhases.Cleanup;
            await CleanupAsync(state, paths, store, progress, steps, cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            if (!state.Provisioned)
            {
                await RollbackAsync(state, paths, steps, CancellationToken.None).ConfigureAwait(false);
                return Fail(phaseNow, "cancelled; the temporary files were removed and the PC is unchanged", rolledBack: true, report: report);
            }

            return Fail(phaseNow, "cancelled after the layout was provisioned; run the command again to finish, or undo it", report: report);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            return await FailAndMaybeRollbackAsync(state, paths, steps, request, report, phaseNow, $"{ex.GetType().Name}: {ex.Message}", cancellationToken).ConfigureAwait(false);
        }

        var ok = new InstallResult { Phase = InstallPhases.Done, RestartNeeded = true, Preflight = report, DomainPasswordChangeDisabled = state.DomainPasswordChangeDisabled };
        ok.Steps.AddRange(steps);
        return ok;
    }

    private string? PrepareFolders(VhdxPaths paths, InstallStateStore store, InstallState state)
    {
        if (_host.CreateDirectory(paths.Root) is { } rootError)
        {
            return rootError;
        }

        if (_security is not null && _security.LockDirectoryAsync(paths.Root, CancellationToken.None).GetAwaiter().GetResult() is { } lockError)
        {
            return "the \\DMSNative folder could not be locked to SYSTEM and Administrators: " + lockError;
        }

        if (_host.CreateDirectory(TmpDirectory(paths)) is { } tmpError)
        {
            return tmpError;
        }

        return store.Save(state, _clock.UtcNow);
    }

    private async Task<InstallResult> FailAndMaybeRollbackAsync(
        InstallState state, VhdxPaths paths, List<ProvisionStep> steps, InstallRequest request, PreflightReport report, string phase, string error, CancellationToken cancellationToken)
    {
        bool rolledBack = false;
        if (!state.Provisioned)
        {
            rolledBack = await RollbackAsync(state, paths, steps, CancellationToken.None).ConfigureAwait(false);
        }
        else
        {
            state.LastError = error;
            new InstallStateStore(_vhdxHost, paths).Save(state, _clock.UtcNow);
        }

        steps.Add(new ProvisionStep(phase, "failed", error));
        var failed = new InstallResult
        {
            Error = error, Phase = phase, RolledBack = rolledBack, DryRun = request.DryRun, Preflight = report,
        };
        failed.Steps.AddRange(steps);
        return failed;
    }

    private void Report(Action<InstallProgress>? progress, string phase, int share, string? detail = null) =>
        progress?.Invoke(new InstallProgress(phase, InstallPhases.Overall(phase, share), detail));

    private string? EnterPhase(InstallState state, InstallStateStore store, string phase, Action<InstallProgress>? progress)
    {
        state.Phase = phase;
        state.Percent = InstallPhases.Overall(phase, 0);
        Report(progress, phase, 0);
        return store.Save(state, _clock.UtcNow);
    }

    private async Task<string?> SnapshotAndCaptureAsync(
        InstallState state, VhdxPaths paths, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        if (EnterPhase(state, store, InstallPhases.Snapshot, progress) is { } enterError)
        {
            return enterError;
        }

        // An interrupted run may have left a shadow copy and a partial WIM: they are not trusted.
        await RemoveCaptureArtifactsAsync(state, paths, cancellationToken).ConfigureAwait(false);

        string system = NativePreflight.NormalizeLetter(_platform.SystemDrive) ?? "C:";

        // The link is written down BEFORE the snapshot exists: an interrupted run can then find (and remove) a snapshot whose id was never recorded.
        state.ShadowLink = ShadowLink(paths);
        if (store.Save(state, _clock.UtcNow) is { } intentError)
        {
            return intentError;
        }

        (ShadowCopy? copy, string? shadowError) = await _shadow.CreateAsync(system + @"\", ShadowLink(paths), cancellationToken).ConfigureAwait(false);
        if (copy is null)
        {
            return "the snapshot (VSS shadow copy) of " + system + " could not be created: " + shadowError;
        }

        state.ShadowId = copy.Id;
        state.ShadowLink = copy.CapturePath;
        if (store.Save(state, _clock.UtcNow) is { } saveError)
        {
            return saveError;
        }

        steps.Add(new ProvisionStep(InstallPhases.Snapshot, "performed", $"shadow copy {copy.Id} of {system} at {copy.CapturePath}"));
        Report(progress, InstallPhases.Snapshot, 100);

        state.Phase = InstallPhases.Capture;
        store.Save(state, _clock.UtcNow);
        int last = -1;
        string? captureError = await _imaging.CaptureAsync(copy.CapturePath, state.WimPath!, "DMS Native baseline", percent =>
        {
            if (percent != last)
            {
                last = percent;
                Report(progress, InstallPhases.Capture, percent);
            }
        }, cancellationToken).ConfigureAwait(false);
        if (captureError is not null)
        {
            return "DISM could not capture the system volume: " + captureError;
        }

        if (!_host.FileExists(state.WimPath!))
        {
            return "DISM reported success but the WIM is missing";
        }

        state.WimComplete = true;
        if (store.Save(state, _clock.UtcNow) is { } error)
        {
            return error;
        }

        steps.Add(new ProvisionStep(InstallPhases.Capture, "performed", $"{system} captured into {state.WimPath}"));

        // The snapshot's diff area is not needed any more.
        if (await _shadow.DeleteAsync(copy.Id, copy.CapturePath, cancellationToken).ConfigureAwait(false) is null)
        {
            state.ShadowId = null;
            state.ShadowLink = null;
            store.Save(state, _clock.UtcNow);
        }

        Report(progress, InstallPhases.Capture, 100);
        return null;
    }

    private async Task<string?> CreateAndApplyAsync(
        InstallState state, VhdxPaths paths, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        if (EnterPhase(state, store, InstallPhases.CreateVhdx, progress) is { } enterError)
        {
            return enterError;
        }

        string vhdx = state.VhdxPath ?? BaseFile(paths);
        string mount = MountFolder(paths);

        // A disk from an interrupted run is not trusted (it may be half applied): it is detached and removed.
        await _builder.UnmountAsync(vhdx, mount, cancellationToken).ConfigureAwait(false);
        if (_vhdxHost.FileExists(vhdx) && _vhdxHost.DeleteFile(vhdx) is { } deleteError)
        {
            return $"the unfinished disk {vhdx} could not be removed: {deleteError}";
        }

        if (_host.CreateDirectory(paths.BaseDirectory) is { } baseError)
        {
            return baseError;
        }

        if (_host.CreateDirectory(mount) is { } mountError)
        {
            return mountError;
        }

        long sizeBytes = state.VhdxSizeMb * 1024 * 1024;
        BuilderMount mounted = await _builder.CreateAndMountAsync(vhdx, sizeBytes, state.Fixed, mount, cancellationToken).ConfigureAwait(false);
        if (!mounted.Ok)
        {
            await _builder.UnmountAsync(vhdx, mount, CancellationToken.None).ConfigureAwait(false);
            return "the baseline disk could not be created: " + mounted.Error;
        }

        steps.Add(new ProvisionStep(InstallPhases.CreateVhdx, "performed", $"{vhdx} ({state.VhdxSizeMb / 1024.0:F0} GB {(state.Fixed ? "fixed" : "dynamic")}, GPT, NTFS)"));
        Report(progress, InstallPhases.CreateVhdx, 100);

        string? error = null;
        try
        {
            state.Phase = InstallPhases.Apply;
            store.Save(state, _clock.UtcNow);
            int last = -1;
            error = await _imaging.ApplyAsync(state.WimPath!, state.WimIndex, mounted.Folder!, percent =>
            {
                if (percent != last)
                {
                    last = percent;
                    Report(progress, InstallPhases.Apply, percent);
                }
            }, cancellationToken).ConfigureAwait(false);
            if (error is not null)
            {
                error = "DISM could not apply the image: " + error;
            }
            else if (state.Unattend is { Length: > 0 } unattend)
            {
                string target = Path.Combine(mounted.Folder!, "Windows", "Panther", "unattend.xml");
                if (_host.CopyFile(unattend, target) is { } copyError)
                {
                    error = "the unattend file could not be copied into the image: " + copyError;
                }
                else
                {
                    steps.Add(new ProvisionStep("unattend", "performed", $"{unattend} -> Windows\\Panther\\unattend.xml"));
                }
            }
        }
        finally
        {
            string? unmountError = await _builder.UnmountAsync(vhdx, mount, CancellationToken.None).ConfigureAwait(false);
            if (error is null && unmountError is not null)
            {
                error = "the baseline disk could not be detached after the image was applied: " + unmountError;
            }
        }

        if (error is not null)
        {
            return error;
        }

        state.VhdxApplied = true;
        if (store.Save(state, _clock.UtcNow) is { } saveError)
        {
            return saveError;
        }

        steps.Add(new ProvisionStep(InstallPhases.Apply, "performed", $"image {state.WimIndex} of {state.WimPath} applied"));
        Report(progress, InstallPhases.Apply, 100);
        return null;
    }

    private async Task<string?> OfflineFixesAsync(InstallState state, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        if (EnterPhase(state, store, InstallPhases.BcdReady, progress) is { } enterError)
        {
            return enterError;
        }

        string vhdx = state.VhdxPath!;
        OfflineSession session = await _offline.OpenAsync(vhdx, cancellationToken).ConfigureAwait(false);
        string? error = null;
        string? fastStartupWarning = null;
        try
        {
            if (!session.Ok)
            {
                error = "the new baseline could not be opened offline: " + (session.Error ?? "unknown error");
            }
            else
            {
                // Hibernation off is required: a hibernated VHDX would resume stale state, and the vhdx readiness refuses to freeze with it on.
                // Fast Startup is a hybrid shutdown that needs hibernation, so with HibernateEnabled = 0 it cannot run; HiberbootEnabled = 0 is
                // belt and braces and only warns (lab E-lab-5: its read-back failed on CIU and threw away a 40-minute capture).
                error = await _offline.SetSystemDwordAsync(session, @"Control\Power", "HibernateEnabled", 0, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    error = $"HibernateEnabled could not be set in the new baseline: {error}";
                }
                else if (await _offline.SetSystemDwordAsync(session, @"Control\Session Manager\Power", "HiberbootEnabled", 0, cancellationToken).ConfigureAwait(false) is { } hiberboot)
                {
                    fastStartupWarning = $"HiberbootEnabled could not be confirmed in the new baseline ({hiberboot}); Fast Startup cannot run anyway because hibernation is off";
                }
            }
        }
        finally
        {
            string? close = await _offline.CloseAsync(session, vhdx, CancellationToken.None).ConfigureAwait(false);
            if (error is null && close is not null)
            {
                error = "the new baseline could not be closed: " + close;
            }
        }

        if (error is not null)
        {
            return error;
        }

        state.OfflineFixed = true;
        if (store.Save(state, _clock.UtcNow) is { } saveError)
        {
            return saveError;
        }

        steps.Add(new ProvisionStep(InstallPhases.BcdReady, "performed", fastStartupWarning is null
            ? "Fast Startup and hibernation turned off in the baseline"
            : "hibernation turned off in the baseline; warning: " + fastStartupWarning));
        Report(progress, InstallPhases.BcdReady, 100);
        return null;
    }

    private async Task<string?> ProvisionAsync(InstallState state, VhdxPaths paths, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        if (EnterPhase(state, store, InstallPhases.Provision, progress) is { } enterError)
        {
            return enterError;
        }

        ProvisionResult result = await _provisioner.ProvisionAsync(new ProvisionRequest
        {
            BasePath = state.VhdxPath!,
            HostVolume = state.HostVolume,
            KeepVersions = state.KeepVersions,
            StageDirectory = state.Stage,
            DomainJoined = state.Mode == InstallState.ModeImage ? false : null, // an image baseline is not joined yet; a converted one is this PC
        }, cancellationToken).ConfigureAwait(false);
        foreach (ProvisionStep step in result.Steps)
        {
            steps.Add(new ProvisionStep("provision." + step.Name, step.Status, step.Detail));
        }

        if (!result.Ok)
        {
            // Put the boot configuration back before the files are removed (undo never touches the base).
            ProvisionResult undo = await _provisioner.UndoAsync(state.HostVolume, false, CancellationToken.None).ConfigureAwait(false);
            steps.Add(new ProvisionStep("provision.undo", undo.Ok ? "performed" : "failed", undo.Ok ? "the boot configuration was restored" : undo.Error ?? "undo failed"));
            return "the provisioning failed: " + result.Error + (undo.Ok ? string.Empty : "; the automatic undo failed too: " + undo.Error);
        }

        state.Provisioned = true;
        state.DomainPasswordChangeDisabled = result.DomainPasswordChangeDisabled;
        if (store.Save(state, _clock.UtcNow) is { } saveError)
        {
            return saveError;
        }

        Report(progress, InstallPhases.Provision, 100);
        return null;
    }

    private async Task<string?> ServiceOsAsync(InstallState state, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        if (EnterPhase(state, store, InstallPhases.ServiceOs, progress) is { } enterError)
        {
            return enterError;
        }

        if (!state.HelperInstalled)
        {
            string console = state.ConsolePath ?? Path.Combine(Environment.ProcessPath is { } p ? Path.GetDirectoryName(p) ?? string.Empty : string.Empty, "dmsfreeze.exe");
            if (await _serviceOs.InstallHelperTaskAsync(console, cancellationToken).ConfigureAwait(false) is { } taskError)
            {
                return "the service-OS helper task could not be installed: " + taskError;
            }

            state.HelperInstalled = true;
            store.Save(state, _clock.UtcNow);
            steps.Add(new ProvisionStep("helper_task", "performed", $"startup task (SYSTEM) runs \"{console}\" vhdx service-op"));
        }

        Report(progress, InstallPhases.ServiceOs, 50);
        if (!state.ServicesDisabled)
        {
            // Last: from here the physical Windows cannot start a second copy of this device's agent or engine.
            foreach (string service in IdentityServices)
            {
                if (await _serviceOs.SetServiceEnabledAsync(service, false, cancellationToken).ConfigureAwait(false) is { } error)
                {
                    return $"the service {service} could not be disabled in the service OS: {error}";
                }
            }

            state.ServicesDisabled = true;
            store.Save(state, _clock.UtcNow);
            steps.Add(new ProvisionStep("disable_services", "performed", $"{string.Join(", ", IdentityServices)} disabled in the service OS (they run in the protected Windows only)"));
        }

        Report(progress, InstallPhases.ServiceOs, 100);
        return null;
    }

    private async Task CleanupAsync(InstallState state, VhdxPaths paths, InstallStateStore store, Action<InstallProgress>? progress, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        EnterPhase(state, store, InstallPhases.Cleanup, progress);
        var notes = new List<string>();
        await RemoveCaptureArtifactsAsync(state, paths, cancellationToken, notes).ConfigureAwait(false);
        _host.DeleteDirectoryIfEmpty(MountFolder(paths));
        if (_host.DeleteDirectoryIfEmpty(TmpDirectory(paths)) is { } tmpNote)
        {
            notes.Add(tmpNote);
        }

        steps.Add(new ProvisionStep(InstallPhases.Cleanup, notes.Count == 0 ? "performed" : "warning", notes.Count == 0 ? "the temporary WIM and the snapshot were removed" : string.Join("; ", notes)));
        state.Phase = InstallPhases.Done;
        state.Percent = 100;
        state.LastError = null;
        store.Save(state, _clock.UtcNow);
        Report(progress, InstallPhases.Done, 100);
    }

    /// <summary>Removes the shadow copy, its link and a temporary WIM. Never the operator's own WIM.</summary>
    private async Task RemoveCaptureArtifactsAsync(InstallState state, VhdxPaths paths, CancellationToken cancellationToken, List<string>? notes = null)
    {
        if (state.ShadowId is not null || state.ShadowLink is not null)
        {
            string id = state.ShadowId ?? string.Empty; // empty: the snapshot behind the link is looked up
            if (await _shadow.DeleteAsync(id, state.ShadowLink ?? ShadowLink(paths), cancellationToken).ConfigureAwait(false) is { } shadowError)
            {
                notes?.Add($"shadow copy {id} could not be removed: {shadowError}");
            }
            else
            {
                state.ShadowId = null;
                state.ShadowLink = null;
            }
        }

        if (state.WimIsTemporary && state.WimPath is { } wim && _vhdxHost.FileExists(wim) && _vhdxHost.DeleteFile(wim) is { } wimError)
        {
            notes?.Add($"{wim} could not be removed: {wimError}");
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // rollback / abort
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>Removes everything a not-yet-provisioned installation created: snapshot, WIM, disk, state, empty folders. Returns whether nothing was left behind.</summary>
    private async Task<bool> RollbackAsync(InstallState state, VhdxPaths paths, List<ProvisionStep> steps, CancellationToken cancellationToken)
    {
        // Re-checked here whatever the caller did: the rollback deletes, and in a protected session it would delete the disk Windows is running from.
        if (await InProtectedSessionAsync(CancellationToken.None).ConfigureAwait(false))
        {
            steps.Add(new ProvisionStep("rollback", "refused", ProtectedSessionDetail));
            return false;
        }

        // A provisioning record means boot entries, children and a control record may exist and depend on the baseline: deleting it would break the layout
        // (a torn install-state.json, an interrupted save right after the provisioning, an undo that failed). That is the undo's job, never the rollback's.
        if (_vhdxHost.FileExists(Path.Combine(paths.Root, "provision.json")))
        {
            steps.Add(new ProvisionStep("rollback", "refused", $"{paths.Root} holds a provisioned layout (provision.json); the baseline is not deleted. Remove the layout with 'dmsfreeze vhdx provision --undo --host-volume {paths.HostRoot.TrimEnd('\\')}'"));
            return false;
        }

        var notes = new List<string>();
        await RemoveCaptureArtifactsAsync(state, paths, cancellationToken, notes).ConfigureAwait(false);

        string vhdx = state.VhdxPath ?? BaseFile(paths);
        string? detach = await _builder.UnmountAsync(vhdx, MountFolder(paths), cancellationToken).ConfigureAwait(false);
        if (detach is not null)
        {
            notes.Add("the new disk could not be detached: " + detach);
        }
        else if (_vhdxHost.FileExists(vhdx) && _vhdxHost.DeleteFile(vhdx) is { } vhdxError)
        {
            notes.Add($"{vhdx} could not be removed: {vhdxError}");
        }

        new InstallStateStore(_vhdxHost, paths).Delete();
        foreach (string folder in new[] { MountFolder(paths), TmpDirectory(paths), paths.BaseDirectory, paths.PersistDirectory, paths.Root })
        {
            _host.DeleteDirectoryIfEmpty(folder);
        }

        steps.Add(new ProvisionStep("rollback", notes.Count == 0 ? "performed" : "warning", notes.Count == 0 ? "the temporary files, the snapshot and the new disk were removed; the PC is as it was" : string.Join("; ", notes)));
        return notes.Count == 0;
    }

    /// <summary><c>convert --abort</c>: cleans up an interrupted installation that did not reach the provisioning.</summary>
    public async Task<InstallResult> AbortAsync(string? hostVolume, CancellationToken cancellationToken)
    {
        string letter = NativePreflight.NormalizeLetter(hostVolume) ?? NativePreflight.NormalizeLetter(_platform.SystemDrive) ?? "C:";
        var paths = new VhdxPaths(letter + @"\");
        var store = new InstallStateStore(_vhdxHost, paths);
        var steps = new List<ProvisionStep>();
        if (await InProtectedSessionAsync(cancellationToken).ConfigureAwait(false))
        {
            return Failed(ProtectedSessionDetail);
        }

        if (!_systemInfo.IsProcessElevated())
        {
            return Failed("this command needs an elevated prompt");
        }

        (InstallState? state, string? problem) = store.Load();
        if (state is null)
        {
            if (problem is not null)
            {
                // Torn state: only the known temporary names can be cleaned.
                state = new InstallState { HostVolume = letter, WimIsTemporary = true, WimPath = WimFile(paths) };
            }
            else
            {
                steps.Add(new ProvisionStep("abort", "skipped", "no unfinished installation on " + letter));
                return Finished();
            }
        }

        if (state.Provisioned)
        {
            return Failed($"the layout was already provisioned (phase {state.Phase}); remove it with 'dmsfreeze vhdx provision --undo --host-volume {letter}', or run convert again to finish");
        }

        bool clean = await RollbackAsync(state, paths, steps, cancellationToken).ConfigureAwait(false);
        return clean ? Finished() : Failed("the cleanup left something behind; see the steps", rolledBack: false);

        InstallResult Failed(string error, bool rolledBack = false)
        {
            steps.Add(new ProvisionStep("abort", "failed", error));
            var failed = new InstallResult { Error = error, Phase = InstallPhases.Preflight, RolledBack = rolledBack };
            failed.Steps.AddRange(steps);
            return failed;
        }

        InstallResult Finished()
        {
            var done = new InstallResult { Phase = InstallPhases.Preflight, RolledBack = true };
            done.Steps.AddRange(steps);
            return done;
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // uninstall --request
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// <c>vhdx uninstall --request</c>, from the protected Windows: writes <c>\DMSNative\pending-service-op.json</c> (<c>undo</c>) and sets the one-time boot into the
    /// service OS, where the helper task performs the undo. Does not restart (the agent or the operator does).
    /// </summary>
    public async Task<InstallResult> RequestUninstallAsync(string? requestedBy, CancellationToken cancellationToken)
    {
        var steps = new List<ProvisionStep>();
        InstallResult Failed(string error)
        {
            steps.Add(new ProvisionStep("uninstall_request", "failed", error));
            var failed = new InstallResult { Error = error, Phase = "uninstall_request" };
            failed.Steps.AddRange(steps);
            return failed;
        }

        if (!_systemInfo.IsProcessElevated())
        {
            return Failed("this command needs an elevated prompt");
        }

        VhdxStatus status = await _provisioner.StatusAsync(cancellationToken).ConfigureAwait(false);
        if (status.HostRoot is null || status.Control is null)
        {
            return Failed("DMS Native Protection is not installed on this PC (no layout with a control record was found)");
        }

        if (status.Running is null or "other")
        {
            return Failed("this Windows is not running from the protected VHDX; from the original Windows run 'dmsfreeze vhdx provision --undo --host-volume <letter>' directly");
        }

        var paths = new VhdxPaths(status.HostRoot);
        string requestPath = Path.Combine(paths.Root, "pending-service-op.json");
        var request = new ServiceOpRequest { Op = ServiceOpRequest.OpUndo, RequestedAt = _clock.UtcNow, RequestedBy = requestedBy ?? _systemInfo.CurrentIdentityName() };
        if (_vhdxHost.WriteAllBytes(requestPath, Encoding.UTF8.GetBytes(JsonSerializer.Serialize(request))) is { } writeError)
        {
            return Failed("the request could not be written: " + writeError);
        }

        steps.Add(new ProvisionStep("uninstall_request", "performed", requestPath));
        ProviderOpResult boot = await _provisioner.BootOnceAsync("service-os", cancellationToken).ConfigureAwait(false);
        if (!boot.Success)
        {
            _vhdxHost.DeleteFile(requestPath);
            return Failed("the one-time boot into the service OS could not be set: " + boot.Message);
        }

        steps.Add(new ProvisionStep("boot_once", "performed", "the next restart boots the service OS once; its helper removes the layout"));
        var ok = new InstallResult { Phase = "uninstall_request", RestartNeeded = true };
        ok.Steps.AddRange(steps);
        return ok;
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // plan
    // ------------------------------------------------------------------------------------------------------------------------

    private static void AddPlan(List<ProvisionStep> steps, InstallRequest request, PreflightReport report, VhdxPaths paths, InstallState? resume)
    {
        bool image = request.Mode == InstallState.ModeImage;
        string vhdx = BaseFile(paths);
        if (resume is not null)
        {
            steps.Add(new ProvisionStep("resume", "planned", $"continues the unfinished installation after phase '{resume.Phase}'"));
        }

        if (!image && resume is not { WimComplete: true })
        {
            steps.Add(new ProvisionStep(InstallPhases.Snapshot, "planned", $"VSS shadow copy of the system volume, exposed at {ShadowLink(paths)}"));
            steps.Add(new ProvisionStep(InstallPhases.Capture, "planned", $"DISM /Capture-Image into {WimFile(paths)} (about {report.Estimate.TempMb / 1024.0:F1} GB, removed at the end)"));
        }

        if (resume is not { VhdxApplied: true })
        {
            steps.Add(new ProvisionStep(InstallPhases.CreateVhdx, "planned", $"{vhdx}: {report.Estimate.VhdxMb / 1024.0:F0} GB {(request.Fixed ? "fixed" : "dynamic")}, GPT, NTFS"));
            steps.Add(new ProvisionStep(InstallPhases.Apply, "planned", image ? $"DISM /Apply-Image {request.WimPath} index {request.WimIndex}{(request.UnattendPath is null ? string.Empty : " + unattend")}" : "DISM /Apply-Image of the captured WIM"));
        }

        steps.Add(new ProvisionStep(InstallPhases.BcdReady, "planned", "offline: Fast Startup and hibernation off in the baseline"));
        steps.Add(new ProvisionStep(InstallPhases.Provision, "planned", "dmsfreeze vhdx provision (move check, offline preparation, seal, child-a, three boot entries, control, default entry)"));
        steps.Add(new ProvisionStep(InstallPhases.ServiceOs, "planned", $"service-OS helper task; disable {string.Join(", ", IdentityServices)} in this Windows"));
        steps.Add(new ProvisionStep(InstallPhases.Cleanup, "planned", "remove the temporary WIM and the snapshot; a restart boots the protected Windows"));
    }
}
