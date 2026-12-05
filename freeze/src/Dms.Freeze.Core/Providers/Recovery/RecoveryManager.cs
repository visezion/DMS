using System.Security.Cryptography;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;

namespace Dms.Freeze.Core.Providers.Recovery;

/// <summary>
/// The re-image recovery provider's logic: preflight, WinPE build, baseline capture, re-image request (one-time WinPE boot + pending-operation file + BitLocker one-reboot suspension), boot-once and status.
/// EXPERIMENTAL, lab only. Everything it touches on the machine goes through interfaces (file host, BCD store, BitLocker controller, imaging, VSS), so it runs over fakes; it has never run against a real
/// BCD, DISM or manage-bde. Design: docs/native-protection/RECOVERY_PROVIDER_DESIGN.md. Contract: RECOVERY_PROVIDER_CONTRACT.md.
/// </summary>
public sealed class RecoveryManager
{
    private readonly IRecoveryHost _host;
    private readonly IBootConfigurationStore _bcd;
    private readonly IRecoveryBootEntryWriter _entryWriter;
    private readonly IBitLockerController _bitLocker;
    private readonly ISystemInfo _systemInfo;
    private readonly IPlatform _platform;
    private readonly IClock _clock;
    private readonly WinPeBuilder _builder;
    private readonly IShadowCopyService? _shadow;
    private readonly IImagingService? _imaging;
    private readonly RecoveryOptions _options;
    private readonly string _engineVersion;
    private readonly SemaphoreSlim _gate = new(1, 1);

    public RecoveryManager(IRecoveryHost host, IBootConfigurationStore bcd, IRecoveryBootEntryWriter entryWriter, IBitLockerController bitLocker, ISystemInfo systemInfo,
        IPlatform platform, IClock clock, IProcessRunner runner, IShadowCopyService? shadow, IImagingService? imaging, RecoveryOptions? options = null, string engineVersion = "")
    {
        _host = host;
        _bcd = bcd;
        _entryWriter = entryWriter;
        _bitLocker = bitLocker;
        _systemInfo = systemInfo;
        _platform = platform;
        _clock = clock;
        _shadow = shadow;
        _imaging = imaging;
        _options = options ?? new RecoveryOptions();
        _engineVersion = engineVersion;
        _builder = new WinPeBuilder(host, runner, platform, clock);
        _runner = runner;
    }

    private readonly IProcessRunner _runner;

    /// <summary>The serial number of a volume (lower case hex) from <c>fsutil fsinfo volumeinfo</c>, or null when it cannot be read. The text is parsed language independently (the <c>0x...</c> value).</summary>
    private async Task<string?> VolumeSerialAsync(string volume, CancellationToken cancellationToken)
    {
        try
        {
            ProcessResult r = await _runner.RunAsync(new ProcessRequest("fsutil.exe", ["fsinfo", "volumeinfo", volume], TimeSpan.FromSeconds(20)), cancellationToken).ConfigureAwait(false);
            if (!r.Succeeded)
            {
                return null;
            }

            System.Text.RegularExpressions.Match m = System.Text.RegularExpressions.Regex.Match(r.StandardOutput ?? string.Empty, @"0x([0-9a-fA-F]{4,16})");
            return m.Success ? m.Groups[1].Value.ToLowerInvariant() : null;
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return null;
        }
    }

    private string? _resolvedHostVolume;

    public RecoveryPaths Paths => new(_options.HostVolume ?? (_resolvedHostVolume ??= ResolveHostVolume()));

    /// <summary>
    /// The physical volume that holds <c>\DMSRecovery</c>. Normally the system drive; on a PC that boots DMS Native Protection, Windows runs
    /// from a VHDX whose C: is virtual (WinPE could not see a request written inside it), so the volume that holds
    /// <c>\DMSNative\provision.json</c> is used instead.
    /// </summary>
    private string ResolveHostVolume()
    {
        for (char letter = 'C'; letter <= 'Z'; letter++)
        {
            if (_host.FileExists(letter + @":\DMSNative\provision.json"))
            {
                return letter + ":";
            }
        }

        return _platform.SystemDrive;
    }

    private string PinsPath => _options.PinsPath ?? Path.Combine(_platform.ProgramDataDirectory, "DMS", "Freeze", "recovery-pins.json");

    /// <summary>The hashes pinned from signed requests (empty when nothing was imported through the server).</summary>
    public RecoveryPins ReadPins() => ReadJson<RecoveryPins>(PinsPath) ?? new RecoveryPins();

    private string? WritePins(RecoveryPins pins) => _host.WriteText(PinsPath, JsonSerializer.Serialize(pins, Indented));

    /// <summary>The hash a file must have: the pin when there is one (it must then also equal the manifest), otherwise the manifest.</summary>
    private static (string Expected, string? Conflict) Expected(string? pin, string manifest) =>
        pin is null ? (manifest, null)
        : string.Equals(pin, manifest, StringComparison.OrdinalIgnoreCase) ? (pin, null)
        : (pin, "the manifest next to the file does not match the hash pinned from the signed request: the folder was changed");

    private static readonly JsonSerializerOptions Indented = FreezeJson.Indented;

    // ------------------------------------------------------------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------------------------------------------------------------

    private T? ReadJson<T>(string path)
        where T : class
    {
        string? text = _host.ReadText(path);
        if (text is null)
        {
            return null;
        }

        try
        {
            return FreezeJson.Deserialize<T>(text);
        }
        catch (JsonException)
        {
            return null;
        }
    }

    public WinPeManifest? ReadWinPeManifest() => ReadJson<WinPeManifest>(Paths.WinPeManifest);

    public PendingOp? ReadPending() => ReadJson<PendingOp>(Paths.PendingOp);

    public RecoveryResult? ReadResult() => ReadJson<RecoveryResult>(Paths.Result);

    /// <summary>Every baseline manifest in the images folder, newest first. A manifest that does not parse is skipped (status reports it as a problem).</summary>
    public IReadOnlyList<BaselineManifest> ListBaselines() =>
        _host.ListFiles(Paths.ImagesDirectory, "baseline-*.json")
            .Select(ReadJson<BaselineManifest>)
            .Where(m => m is not null && RecoveryPaths.IsValidId(m.Id))
            .Cast<BaselineManifest>()
            .OrderByDescending(m => m.CreatedAt)
            .ToArray();

    private async Task<string> BitLockerStateAsync(string volume, CancellationToken cancellationToken)
    {
        IReadOnlyDictionary<string, string>? map = await _systemInfo.GetBitLockerAsync([volume], cancellationToken).ConfigureAwait(false);
        return map is not null && map.TryGetValue(volume, out string? state) ? state : "unknown";
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // Preflight
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<RecoveryPreflight> PreflightAsync(CancellationToken cancellationToken)
    {
        RecoveryPaths paths = Paths;
        var checks = new List<RecoveryCheck>();
        SystemFacts facts = await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false);

        checks.Add(_platform.IsWindows ? RecoveryCheck.Pass("windows", "Windows") : RecoveryCheck.Fail("windows", "not Windows"));
        checks.Add(_systemInfo.IsProcessElevated() ? RecoveryCheck.Pass("elevated", "elevated or SYSTEM") : RecoveryCheck.Fail("elevated", "run elevated: BCD, manage-bde and the recovery folder need it"));
        checks.Add(facts.Firmware switch
        {
            FirmwareType.Uefi => RecoveryCheck.Pass("uefi", "UEFI firmware"),
            FirmwareType.Bios => RecoveryCheck.Fail("uefi", "legacy BIOS: the recovery boot entry loads winload.efi (UEFI only in this release)"),
            _ => RecoveryCheck.Unknown("uefi", "firmware type could not be read"),
        });
        checks.Add(facts.SecureBoot switch
        {
            true => RecoveryCheck.Pass("secure_boot", "Secure Boot is on: the WinPE boots with the system's Microsoft-signed boot manager (to be verified in the lab, E6)"),
            false => RecoveryCheck.Warn("secure_boot", "Secure Boot is off (the recovery works, but boot components are not validated)"),
            _ => RecoveryCheck.Unknown("secure_boot", "Secure Boot state could not be read"),
        });

        VolumeFacts volume = _systemInfo.GetVolumeFacts(paths.HostVolume);
        long? freeMb = volume.FreeBytes is { } free ? free / (1024 * 1024) : null;
        checks.Add(!volume.Exists ? RecoveryCheck.Fail("host_volume", $"{paths.HostVolume} does not exist")
            : !string.Equals(volume.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase) ? RecoveryCheck.Fail("host_volume", $"{paths.HostVolume} is {volume.FileSystem ?? "unknown"}, NTFS is required")
            : volume.IsFixed == false ? RecoveryCheck.Fail("host_volume", $"{paths.HostVolume} is not a fixed disk")
            : RecoveryCheck.Pass("host_volume", $"{paths.HostVolume} NTFS" + (freeMb is { } f ? $", {f} MB free" : string.Empty)));

        checks.Add(freeMb is null ? RecoveryCheck.Unknown("build_space", "free space unknown")
            : freeMb < _options.BuildFreeMb ? RecoveryCheck.Fail("build_space", $"{freeMb} MB free, {_options.BuildFreeMb} MB needed for the WinPE build (provisional figure)")
            : RecoveryCheck.Pass("build_space", $"{freeMb} MB free"));
        if (volume.SizeBytes is { } size && volume.FreeBytes is { } freeBytes)
        {
            long usedMb = (size - freeBytes) / (1024 * 1024);
            checks.Add(freeMb < _options.CaptureReserveMb ? RecoveryCheck.Fail("capture_space", $"{freeMb} MB free, less than the {_options.CaptureReserveMb} MB reserve")
                : freeMb < usedMb + _options.CaptureReserveMb ? RecoveryCheck.Warn("capture_space", $"{freeMb} MB free is less than the used space ({usedMb} MB) plus the reserve: the capture may not fit (WIM compression is to be measured)")
                : RecoveryCheck.Pass("capture_space", $"{freeMb} MB free, {usedMb} MB used"));
        }
        else
        {
            checks.Add(RecoveryCheck.Unknown("capture_space", "volume size unknown"));
        }

        string? adk = _builder.LocateAdk();
        IReadOnlyList<string> missing = adk is null ? [] : _builder.MissingParts(adk);
        checks.Add(adk is null ? RecoveryCheck.Fail("adk", "the Windows ADK and its WinPE add-on are not installed (DMS never ships them: install both from Microsoft)")
            : missing.Count > 0 ? RecoveryCheck.Fail("adk", "the ADK is installed but these parts are missing: " + string.Join(", ", missing))
            : RecoveryCheck.Pass("adk", adk));

        RecoveryPins pins = ReadPins();

        // WinPE image
        WinPeManifest? winPe = ReadWinPeManifest();
        bool wimThere = _host.FileExists(paths.WinPeWim) && _host.FileExists(paths.BootSdi);
        bool? winPeHashOk = null;
        if (!wimThere || winPe is null)
        {
            checks.Add(RecoveryCheck.Fail("winpe_present", wimThere ? "winpe-manifest.json is missing or unreadable" : $"{paths.WinPeWim} / boot.sdi not found: run  dmsfreeze recovery build-winpe"));
            checks.Add(RecoveryCheck.Unknown("winpe_hash", "no WinPE to verify"));
        }
        else
        {
            checks.Add(RecoveryCheck.Pass("winpe_present", paths.WinPeWim));
            (string expected, string? conflict) = Expected(pins.WinPeSha256, winPe.Sha256);
            if (conflict is not null)
            {
                checks.Add(RecoveryCheck.Fail("winpe_hash", "WinPE: " + conflict));
                winPeHashOk = false;
            }
            else
            {
                (RecoveryCheck check, bool? ok) = await VerifyHashAsync("winpe_hash", paths.WinPeWim, expected, cancellationToken).ConfigureAwait(false);
                checks.Add(check);
                winPeHashOk = ok;
            }
        }

        // Baselines
        IReadOnlyList<BaselineManifest> baselines = ListBaselines();
        BaselineManifest? newest = baselines.FirstOrDefault(b => _host.FileExists(paths.ImagePath(b.Id)));
        bool? baselineHashOk = null;
        if (newest is null)
        {
            checks.Add(RecoveryCheck.Fail("baseline_present", $"no baseline image in {paths.ImagesDirectory}: run  dmsfreeze recovery capture <id>"));
            checks.Add(RecoveryCheck.Unknown("baseline_hash", "no baseline to verify"));
        }
        else
        {
            checks.Add(RecoveryCheck.Pass("baseline_present", $"{baselines.Count} baseline(s), newest '{newest.Id}'"));
            (string expected, string? conflict) = Expected(pins.Images.GetValueOrDefault(newest.Id), newest.Sha256);
            if (conflict is not null)
            {
                checks.Add(RecoveryCheck.Fail("baseline_hash", $"baseline '{newest.Id}': " + conflict));
                baselineHashOk = false;
            }
            else
            {
                (RecoveryCheck check, bool? ok) = await VerifyHashAsync("baseline_hash", paths.ImagePath(newest.Id), expected, cancellationToken).ConfigureAwait(false);
                checks.Add(check);
                baselineHashOk = ok;
            }
        }

        string bitLocker = await BitLockerStateAsync(paths.HostVolume, cancellationToken).ConfigureAwait(false);
        checks.Add(bitLocker switch
        {
            "off" => RecoveryCheck.Pass("bitlocker", "BitLocker is off on the host volume"),
            "on" => RecoveryCheck.Warn("bitlocker", "BitLocker is on: a re-image suspends the protectors for one reboot and needs the recovery key escrowed (design section 8)"),
            _ => RecoveryCheck.Warn("bitlocker", "BitLocker state could not be read"),
        });

        bool Ok(params string[] ids) => checks.Where(c => ids.Contains(c.Id)).All(c => !c.Blocking);
        bool unreadable = checks.Any(c => c.Id is "uefi" && c.Status == "unknown");
        return new RecoveryPreflight
        {
            Checks = checks,
            CanBuildWinPe = Ok("windows", "elevated", "adk", "build_space"),
            CanCapture = Ok("windows", "elevated", "host_volume", "capture_space"),
            CanReimage = Ok("windows", "elevated", "uefi", "host_volume", "winpe_present", "winpe_hash", "baseline_present", "baseline_hash") && !unreadable,
            WinPePresent = wimThere && winPe is not null,
            WinPeHashOk = winPeHashOk,
            BaselinePresent = newest is not null,
            BaselineHashOk = baselineHashOk,
            BitLocker = bitLocker,
            HostFreeMb = freeMb,
            AdkRoot = adk,
            DefaultBaselineId = newest?.Id,
        };
    }

    private async Task<(RecoveryCheck Check, bool? Ok)> VerifyHashAsync(string id, string path, string expected, CancellationToken cancellationToken)
    {
        if (!_options.VerifyHashes)
        {
            return (RecoveryCheck.Warn(id, "hash verification is switched off"), null);
        }

        if (string.IsNullOrEmpty(expected))
        {
            return (RecoveryCheck.Fail(id, "the manifest records no SHA-256"), false);
        }

        (string? actual, string? error) = await _host.Sha256Async(path, cancellationToken).ConfigureAwait(false);
        if (actual is null)
        {
            return (RecoveryCheck.Fail(id, "cannot read the file to hash it: " + error), false);
        }

        return string.Equals(actual, expected, StringComparison.OrdinalIgnoreCase)
            ? (RecoveryCheck.Pass(id, "SHA-256 matches the manifest"), true)
            : (RecoveryCheck.Fail(id, $"SHA-256 differs from the manifest (file {actual[..Math.Min(12, actual.Length)]}..., manifest {expected[..Math.Min(12, expected.Length)]}...): the file was changed after it was recorded"), false);
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // build-winpe
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<RecoveryOperationResult> BuildWinPeAsync(bool dryRun, string? requestedBy, string? adkRootOverride, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPreflight pre = await PreflightAsync(cancellationToken).ConfigureAwait(false);
            string? adk = _builder.LocateAdk(adkRootOverride);
            if (adk is null)
            {
                return Refuse(ErrorCodes.ProviderUnavailable, "adk_not_installed", "The Windows ADK and the WinPE add-on are not installed. Install both from Microsoft; DMS does not ship or download them.");
            }

            IReadOnlyList<string> missing = _builder.MissingParts(adk);
            if (missing.Count > 0)
            {
                return Refuse(ErrorCodes.ProviderUnavailable, "adk_incomplete", "The ADK is missing: " + string.Join(", ", missing));
            }

            if (pre.Checks.Where(c => c.Id is "windows" or "elevated" or "build_space").FirstOrDefault(c => c.Blocking) is { } blocked)
            {
                return Refuse(ErrorCodes.StateConflict, blocked.Id, blocked.Detail);
            }

            string runner = _options.RunnerScriptPath ?? Path.Combine(AppContext.BaseDirectory, "recovery", "winpe", "dms-recovery-runner.ps1");
            if (!_host.FileExists(runner))
            {
                return Refuse(ErrorCodes.InvalidRequest, "runner_script_missing", $"The WinPE runner script was not found: {runner}");
            }

            string work = _options.BuildWorkDirectory ?? Path.Combine(_platform.ProgramDataDirectory, "DMS", "Freeze", "recovery-build");
            WinPeBuildPlan plan = _builder.Plan(adk, work, runner, Paths);
            if (dryRun)
            {
                return new RecoveryOperationResult { Ok = true, DryRun = true, Steps = plan.Steps.Select(s => new RecoveryStep(s.Name, "planned", s.Detail)).ToArray() };
            }

            return await _builder.RunAsync(plan, Paths, runner, requestedBy, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // capture
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<RecoveryOperationResult> CaptureAsync(CaptureRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            string volume = RecoveryPaths.NormalizeVolume(request.Volume ?? paths.HostVolume);
            if (!RecoveryPaths.IsValidId(request.BaselineId))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_baseline_id", "A baseline id is 1-40 letters, digits, '-' or '_'.");
            }

            if (_host.FileExists(paths.ImagePath(request.BaselineId)) || _host.FileExists(paths.ImageManifestPath(request.BaselineId)))
            {
                return Refuse(ErrorCodes.StateConflict, "baseline_exists", $"A baseline '{request.BaselineId}' already exists; baselines are never overwritten.");
            }

            RecoveryPreflight pre = await PreflightAsync(cancellationToken).ConfigureAwait(false);
            if (pre.Checks.Where(c => c.Id is "windows" or "elevated" or "host_volume" or "capture_space").FirstOrDefault(c => c.Blocking) is { } blocked)
            {
                return Refuse(ErrorCodes.StateConflict, blocked.Id, blocked.Detail);
            }

            if (ReadPending() is not null)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A recovery operation is pending; cancel or finish it first.");
            }

            string wim = paths.ImagePath(request.BaselineId);
            string link = paths.Root + @"\snapshot-" + request.BaselineId;
            var plan = new List<RecoveryStep>
            {
                new("vss_snapshot", "planned", $"crash-consistent snapshot of {volume}, exposed at {link}"),
                new("dism_capture", "planned", $"DISM /Capture-Image to {wim} (excludes \\DMSNative, \\DMSRecovery, page and hibernation files)"),
                new("hash", "planned", "SHA-256 of the image"),
                new("manifest", "planned", $"write {paths.ImageManifestPath(request.BaselineId)}"),
                new("cleanup", "planned", "remove the snapshot and the link"),
            };
            if (request.DryRun)
            {
                return new RecoveryOperationResult { Ok = true, DryRun = true, Steps = plan };
            }

            if (_shadow is null || _imaging is null)
            {
                return Refuse(ErrorCodes.ProviderUnavailable, "imaging_unavailable", "No VSS/DISM services are wired on this host.");
            }

            var done = new List<RecoveryStep>();
            if (_host.CreateDirectory(paths.ImagesDirectory) is { } dirError)
            {
                return Failed(ErrorCodes.InstallFailed, "images_folder", dirError, done);
            }

            (ShadowCopy? copy, string? shadowError) = await _shadow.CreateAsync(volume, link, cancellationToken).ConfigureAwait(false);
            if (copy is null)
            {
                return Failed(ErrorCodes.InstallFailed, "vss_snapshot", shadowError ?? "snapshot failed", done);
            }

            done.Add(new RecoveryStep("vss_snapshot", "ok", copy.CapturePath));
            try
            {
                string? captureError = await _imaging.CaptureAsync(copy.CapturePath, wim, request.BaselineId, _ => { }, cancellationToken).ConfigureAwait(false);
                if (captureError is not null)
                {
                    _host.DeleteFile(wim);
                    return Failed(ErrorCodes.InstallFailed, "dism_capture", captureError, done);
                }

                done.Add(new RecoveryStep("dism_capture", "ok", wim));
            }
            finally
            {
                string? cleanup = await _shadow.DeleteAsync(copy.Id, link, CancellationToken.None).ConfigureAwait(false);
                done.Add(new RecoveryStep("cleanup", cleanup is null ? "ok" : "failed", cleanup ?? "snapshot removed"));
            }

            (string? sha, string? hashError) = await _host.Sha256Async(wim, cancellationToken).ConfigureAwait(false);
            if (sha is null)
            {
                return Failed(ErrorCodes.VerificationFailed, "hash", hashError ?? "cannot hash the image", done);
            }

            done.Add(new RecoveryStep("hash", "ok", sha));
            var manifest = new BaselineManifest
            {
                Id = request.BaselineId,
                Kind = "wim",
                File = Path.GetFileName(wim),
                Sha256 = sha,
                SizeBytes = _host.FileLength(wim) ?? 0,
                ImageIndex = 1,
                ImageName = request.BaselineId,
                CreatedAt = _clock.UtcNow,
                SourceVolume = volume,
                OsBuild = (await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false)).Build,
                CapturedBy = request.RequestedBy,
                EngineVersion = _engineVersion,
            };
            if (_host.WriteText(paths.ImageManifestPath(request.BaselineId), JsonSerializer.Serialize(manifest, Indented)) is { } writeError)
            {
                return Failed(ErrorCodes.InstallFailed, "manifest", writeError, done);
            }

            done.Add(new RecoveryStep("manifest", "ok", paths.ImageManifestPath(request.BaselineId)));
            return new RecoveryOperationResult { Ok = true, Steps = done, Details = new Dictionary<string, object?> { ["baseline_id"] = request.BaselineId, ["sha256"] = sha } };
        }
        finally
        {
            _gate.Release();
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // reimage / boot once / cancel
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<RecoveryOperationResult> ReimageAsync(ReimageRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            string volume = RecoveryPaths.NormalizeVolume(request.Volume ?? paths.HostVolume);
            if (!string.Equals(volume, paths.HostVolume, StringComparison.OrdinalIgnoreCase))
            {
                return Refuse(ErrorCodes.InvalidRequest, "volume_not_supported", $"Only the host volume {paths.HostVolume} can be re-imaged in this release (the image lives on it).");
            }

            if (request.BitLockerUnlock is not ("suspend" or "recovery_key"))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_bitlocker_unlock", "bitlocker_unlock is 'suspend' or 'recovery_key'.");
            }

            if (!TryKeepPaths(request.KeepPaths, out List<string> keep, out string? keepError))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_keep_path", keepError!);
            }

            RecoveryPreflight pre = await PreflightAsync(cancellationToken).ConfigureAwait(false);
            if (!pre.CanReimage)
            {
                IReadOnlyList<RecoveryCheck> relevant = pre.Checks.Where(c => ReimageChecks.Contains(c.Id)).ToArray();
                RecoveryCheck blocked = relevant.FirstOrDefault(c => c.Blocking) ?? relevant.First(c => c.Status == "unknown");
                return Refuse(ErrorCodes.StateConflict, blocked.Id, blocked.Detail, relevant);
            }

            string baselineId = request.BaselineId ?? pre.DefaultBaselineId!;
            if (!RecoveryPaths.IsValidId(baselineId))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_baseline_id", "A baseline id is 1-40 letters, digits, '-' or '_'.");
            }

            BaselineManifest? baseline = ListBaselines().FirstOrDefault(b => string.Equals(b.Id, baselineId, StringComparison.Ordinal));
            if (baseline is null || !_host.FileExists(paths.ImagePath(baselineId)))
            {
                return Refuse(ErrorCodes.InvalidRequest, "baseline_not_available", $"Baseline '{baselineId}' is not on this PC.");
            }

            if (baseline.Kind != "wim")
            {
                return Refuse(ErrorCodes.InvalidRequest, "image_kind_not_supported", $"Image kind '{baseline.Kind}' is not implemented (only wim).");
            }

            (string baselineSha, string? pinConflict) = Expected(ReadPins().Images.GetValueOrDefault(baselineId), baseline.Sha256);
            if (pinConflict is not null)
            {
                return Refuse(ErrorCodes.VerificationFailed, "baseline_hash", $"baseline '{baselineId}': " + pinConflict);
            }

            if (baselineId != pre.DefaultBaselineId)
            {
                // the preflight verified the newest baseline; a named older one is verified here
                (RecoveryCheck check, bool? ok) = await VerifyHashAsync("baseline_hash", paths.ImagePath(baselineId), baselineSha, cancellationToken).ConfigureAwait(false);
                if (ok != true && _options.VerifyHashes)
                {
                    return Refuse(ErrorCodes.VerificationFailed, check.Id, check.Detail);
                }
            }

            // A generalized (golden) image comes back as a fresh Windows: it needs the personalization that gives the PC its name,
            // domain membership and agent back. A specialized capture of this PC is restored as it is and takes none.
            if (baseline.Generalized && request.Personalize is null)
            {
                return Refuse(ErrorCodes.InvalidRequest, "personalize_required", $"Baseline '{baselineId}' is a generalized image: the request must carry the personalization (answer file and first-boot bootstrap).");
            }

            if (!baseline.Generalized && request.Personalize is not null)
            {
                return Refuse(ErrorCodes.InvalidRequest, "personalize_not_allowed", $"Baseline '{baselineId}' is a copy of this PC, not a generalized image: it is restored as it is.");
            }

            if (request.Personalize is { } personalize)
            {
                if (!_host.FileExists(personalize.UnattendPath))
                {
                    return Refuse(ErrorCodes.InvalidRequest, "unattend_missing", "The answer file for the personalization was not found: " + personalize.UnattendPath);
                }

                if (!_host.FileExists(Path.Combine(personalize.BootstrapDirectory, "imaging-bootstrap.ps1")))
                {
                    return Refuse(ErrorCodes.InvalidRequest, "bootstrap_missing", "The first-boot bootstrap (imaging-bootstrap.ps1) was not found in " + personalize.BootstrapDirectory);
                }
            }

            string bitLocker = pre.BitLocker;
            if (request.RequireBitLockerOff && bitLocker != "off")
            {
                return Refuse(ErrorCodes.StateConflict, "bitlocker_on",
                    bitLocker == "on" ? "BitLocker is on: decrypt the drive first (the recovery boot would ask for the recovery key)." : "The BitLocker state could not be read; it must be off for this request.");
            }
            if (bitLocker != "off" && request.BitLockerUnlock == "suspend" && !request.KeyEscrowConfirmed)
            {
                return Refuse(ErrorCodes.StateConflict, "key_escrow_not_confirmed",
                    "BitLocker is on or unknown and the recovery key escrow is not confirmed. If the machine asks for the key after the re-image, it cannot be recovered without it.");
            }

            if (ReadPending() is not null)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A recovery operation is already pending; cancel it first (recovery cancel).");
            }

            bool suspend = bitLocker != "off" && request.BitLockerUnlock == "suspend";
            var plan = new List<RecoveryStep>
            {
                new("verify_hashes", "planned", "WinPE boot.wim and the baseline image match their manifests"),
                new("boot_entry", "planned", "create or repair the hidden WinPE ramdisk entry"),
                request.Personalize is null ? new RecoveryStep("stage_personalize", "skipped", "a copy of this PC is restored as it is")
                    : new RecoveryStep("stage_personalize", "planned", $"copy the answer file, first-boot bootstrap{(request.Personalize.DriversDirectory is null ? string.Empty : ", drivers")} to {paths.StageDirectory}"),
                new("pending_op", "planned", $"write {paths.PendingOp} (reimage {baselineId} onto {volume}, keep: {string.Join(", ", keep)})"),
                suspend ? new RecoveryStep("bitlocker_suspend", "planned", $"manage-bde -protectors -disable {volume} -RebootCount 1") : new RecoveryStep("bitlocker_suspend", "skipped", bitLocker == "off" ? "BitLocker is off" : "the runner will ask for the recovery key"),
                new("arm_boot_sequence", "planned", "one-time bootsequence to the WinPE entry (the default entry and the menu are not changed)"),
            };
            if (request.DryRun)
            {
                return new RecoveryOperationResult { Ok = true, DryRun = true, Steps = plan, RestartRequired = true };
            }

            PendingPersonalize? staged = null;
            if (request.Personalize is { } p)
            {
                (staged, string? stageError) = StagePersonalize(p);
                if (staged is null)
                {
                    return Refuse(ErrorCodes.InstallFailed, "stage_personalize", stageError!);
                }
            }

            RecoveryOperationResult armed = await ArmAsync(
                new PendingOp
                {
                    Op = "reimage",
                    RequestedAt = _clock.UtcNow,
                    RequestedBy = request.RequestedBy,
                    Nonce = NewNonce(),
                    Volume = volume,
                    BaselineId = baselineId,
                    BaselineFile = Path.GetFileName(paths.ImagePath(baselineId)),
                    BaselineSha256 = baselineSha,
                    ImageIndex = baseline.ImageIndex,
                    WinPeSha256 = ReadWinPeManifest()?.Sha256,
                    Mode = "purge_in_place",
                    KeepPaths = keep,
                    BitLocker = new PendingBitLocker { State = bitLocker, Unlock = request.BitLockerUnlock, Suspended = suspend },
                    Personalize = staged,
                },
                suspend, cancellationToken).ConfigureAwait(false);
            if (!armed.Ok && staged is not null)
            {
                // The stage holds the offline domain join data (a machine secret): nothing of it stays behind a failed request.
                _host.DeleteDirectory(paths.StageDirectory);
            }

            return armed;
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>One-time boot into the WinPE shell for emergency recovery (no image is applied; the runner shows the tools menu).</summary>
    public async Task<RecoveryOperationResult> BootOnceAsync(RecoveryBootOnceRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            RecoveryPreflight pre = await PreflightAsync(cancellationToken).ConfigureAwait(false);
            RecoveryCheck? blocked = pre.Checks.FirstOrDefault(c => c.Blocking && c.Id is "windows" or "elevated" or "uefi" or "host_volume" or "winpe_present" or "winpe_hash");
            if (blocked is not null)
            {
                return Refuse(ErrorCodes.StateConflict, blocked.Id, blocked.Detail, pre.Checks.Where(c => c.Id is "windows" or "elevated" or "uefi" or "host_volume" or "winpe_present" or "winpe_hash").ToArray());
            }

            if (ReadPending() is not null)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A recovery operation is already pending; cancel it first (recovery cancel).");
            }

            if (request.DryRun)
            {
                return new RecoveryOperationResult
                {
                    Ok = true,
                    DryRun = true,
                    RestartRequired = true,
                    Steps =
                    [
                        new("verify_hashes", "planned", "WinPE boot.wim matches its manifest"),
                        new("boot_entry", "planned", "create or repair the hidden WinPE ramdisk entry"),
                        new("pending_op", "planned", $"write {paths.PendingOp} (boot_once)"),
                        new("arm_boot_sequence", "planned", "one-time bootsequence to the WinPE entry"),
                    ],
                };
            }

            return await ArmAsync(
                new PendingOp
                {
                    Op = "boot_once",
                    RequestedAt = _clock.UtcNow,
                    RequestedBy = request.RequestedBy,
                    Nonce = NewNonce(),
                    Volume = paths.HostVolume,
                    WinPeSha256 = ReadWinPeManifest()?.Sha256,
                    KeepPaths = [RecoveryPaths.RootName],
                    BitLocker = new PendingBitLocker { State = pre.BitLocker, Unlock = "recovery_key", Suspended = false },
                },
                suspendBitLocker: false, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    private async Task<RecoveryOperationResult> ArmAsync(PendingOp op, bool suspendBitLocker, CancellationToken cancellationToken)
    {
        RecoveryPaths paths = Paths;
        var done = new List<RecoveryStep> { new("verify_hashes", "ok", "checked by the preflight") };

        BootStoreSnapshot snapshot;
        try
        {
            snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (BootStoreException ex)
        {
            return Failed(ErrorCodes.VerificationFailed, "boot_entry", "the boot configuration cannot be read: " + ex.Message, done);
        }

        string? existing = snapshot.OsLoaders.FirstOrDefault(e => e.Description == RecoveryPaths.EntryDescription)?.Id;
        var spec = new RecoveryEntrySpec(RecoveryPaths.EntryDescription, paths.HostVolume, RecoveryPaths.BcdPath(@"winpe\boot.wim"), RecoveryPaths.BcdPath(@"winpe\boot.sdi"));
        (string? entryId, string? entryError) = await _entryWriter.EnsureEntryAsync(spec, existing, cancellationToken).ConfigureAwait(false);
        if (entryId is null)
        {
            return Failed(ErrorCodes.VerificationFailed, "boot_entry", entryError ?? "the recovery boot entry could not be created", done);
        }

        done.Add(new RecoveryStep("boot_entry", "ok", entryId));

        // The runner the WinPE loader executes ships with this engine; the copy built into WinPE is only the fallback.
        (string? runnerSha, string? runnerError) = await StageRunnerAsync(cancellationToken).ConfigureAwait(false);
        if (runnerSha is null)
        {
            if (op.Personalize is not null)
            {
                return Failed(ErrorCodes.InstallFailed, "stage_runner", (runnerError ?? "the runner could not be staged") + " (a golden image deployment needs the current runner)", done);
            }

            done.Add(new RecoveryStep("stage_runner", "skipped", (runnerError ?? "no runner next to the engine") + "; the WinPE's own runner is used"));
        }
        else
        {
            done.Add(new RecoveryStep("stage_runner", "ok", "SHA-256 " + runnerSha));
        }

        op = op with { EntryId = entryId, RunnerSha256 = runnerSha, HostVolumeSerial = await VolumeSerialAsync(paths.HostVolume, cancellationToken).ConfigureAwait(false) };

        _host.DeleteFile(paths.Result);
        if (_host.WriteText(paths.PendingOp, JsonSerializer.Serialize(op, Indented)) is { } writeError)
        {
            return Failed(ErrorCodes.InstallFailed, "pending_op", writeError, done);
        }

        done.Add(new RecoveryStep("pending_op", "ok", paths.PendingOp));

        if (suspendBitLocker)
        {
            if (await _bitLocker.SuspendForOneRebootAsync(op.Volume, cancellationToken).ConfigureAwait(false) is { } suspendError)
            {
                _host.DeleteFile(paths.PendingOp);
                return Failed(ErrorCodes.VerificationFailed, "bitlocker_suspend", suspendError, done);
            }

            done.Add(new RecoveryStep("bitlocker_suspend", "ok", "protectors suspended for one reboot"));
        }
        else
        {
            done.Add(new RecoveryStep("bitlocker_suspend", "skipped", "not needed or attended"));
        }

        if (await _bcd.SetBootSequenceAsync([entryId], cancellationToken).ConfigureAwait(false) is { } sequenceError)
        {
            // undo: nothing may stay half armed
            _host.DeleteFile(paths.PendingOp);
            if (suspendBitLocker)
            {
                await _bitLocker.ResumeAsync(op.Volume, CancellationToken.None).ConfigureAwait(false);
            }

            return Failed(ErrorCodes.VerificationFailed, "arm_boot_sequence", sequenceError, done);
        }

        done.Add(new RecoveryStep("arm_boot_sequence", "ok", "the next restart boots the WinPE once"));
        return new RecoveryOperationResult
        {
            Ok = true,
            RestartRequired = true,
            Steps = done,
            Details = new Dictionary<string, object?> { ["entry_id"] = entryId, ["nonce"] = op.Nonce, ["op"] = op.Op, ["baseline_id"] = op.BaselineId },
        };
    }

    /// <summary>
    /// Arms an offline capture of the host volume (golden image of a sysprep-generalized reference PC): the WinPE runner captures the volume
    /// to <c>images\capture-&lt;id&gt;.wim</c>, records its hash, then writes the reference PC's own answer file and bootstrap (the
    /// personalization) so it comes back named, joined and enrolled. Called after sysprep, by the standalone console in <c>\DMSRecovery\tools</c>.
    /// </summary>
    public async Task<RecoveryOperationResult> ArmCaptureAsync(string captureId, string? captureName, PersonalizeRequest? personalize, string? requestedBy, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            if (!RecoveryPaths.IsValidId(captureId))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_capture_id", "A capture id is 1-40 letters, digits, '-' or '_'.");
            }

            if (_host.FileExists(paths.ImagesDirectory + @"\capture-" + captureId + ".wim"))
            {
                return Refuse(ErrorCodes.StateConflict, "capture_exists", $"A capture named {captureId} already exists.");
            }

            RecoveryPreflight pre = await PreflightAsync(cancellationToken).ConfigureAwait(false);
            RecoveryCheck? blocked = pre.Checks.FirstOrDefault(c => c.Blocking && c.Id is "windows" or "elevated" or "uefi" or "host_volume" or "winpe_present" or "winpe_hash" or "capture_space");
            if (blocked is not null)
            {
                return Refuse(ErrorCodes.StateConflict, blocked.Id, blocked.Detail);
            }

            if (pre.BitLocker == "on")
            {
                return Refuse(ErrorCodes.StateConflict, "bitlocker_on", "BitLocker is on: decrypt the drive before capturing it.");
            }

            if (ReadPending() is not null)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A recovery operation is already pending; cancel it first (recovery cancel).");
            }

            PendingPersonalize? staged = null;
            if (personalize is not null)
            {
                (staged, string? stageError) = StagePersonalize(personalize with { DriversDirectory = null, Bcdboot = false });
                if (staged is null)
                {
                    return Refuse(ErrorCodes.InstallFailed, "stage_personalize", stageError!);
                }
            }

            RecoveryOperationResult armed = await ArmAsync(
                new PendingOp
                {
                    Op = "capture",
                    RequestedAt = _clock.UtcNow,
                    RequestedBy = requestedBy,
                    Nonce = NewNonce(),
                    Volume = paths.HostVolume,
                    WinPeSha256 = ReadWinPeManifest()?.Sha256,
                    KeepPaths = [RecoveryPaths.RootName],
                    BitLocker = new PendingBitLocker { State = pre.BitLocker, Unlock = "recovery_key", Suspended = false },
                    Personalize = staged,
                    CaptureId = captureId,
                    CaptureName = string.IsNullOrWhiteSpace(captureName) ? null : captureName.Trim()[..Math.Min(120, captureName.Trim().Length)],
                },
                suspendBitLocker: false, cancellationToken).ConfigureAwait(false);
            if (!armed.Ok && staged is not null)
            {
                _host.DeleteDirectory(paths.StageDirectory);
            }

            return armed;
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>Undo an armed request: clear the one-time boot (only when it names the recovery entry), delete the pending file, resume BitLocker if this request suspended it.</summary>
    public async Task<RecoveryOperationResult> CancelAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            PendingOp? pending = ReadPending();
            var done = new List<RecoveryStep>();
            try
            {
                BootStoreSnapshot snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
                string? entryId = pending?.EntryId ?? snapshot.OsLoaders.FirstOrDefault(e => e.Description == RecoveryPaths.EntryDescription)?.Id;
                if (entryId is not null && snapshot.Manager.BootSequence.Any(id => BcdIds.Equal(id, entryId)))
                {
                    string? error = await _bcd.ClearBootSequenceAsync(cancellationToken).ConfigureAwait(false);
                    done.Add(new RecoveryStep("clear_boot_sequence", error is null ? "ok" : "failed", error ?? "the one-time boot is cleared"));
                    if (error is not null)
                    {
                        return new RecoveryOperationResult { Ok = false, ErrorCode = ErrorCodes.VerificationFailed, Error = error, Steps = done };
                    }
                }
            }
            catch (BootStoreException ex)
            {
                done.Add(new RecoveryStep("clear_boot_sequence", "failed", ex.Message));
                return new RecoveryOperationResult { Ok = false, ErrorCode = ErrorCodes.VerificationFailed, Error = ex.Message, Steps = done };
            }

            if (pending is { BitLocker.Suspended: true })
            {
                string? resume = await _bitLocker.ResumeAsync(pending.Volume, cancellationToken).ConfigureAwait(false);
                done.Add(new RecoveryStep("bitlocker_resume", resume is null ? "ok" : "failed", resume ?? "protection resumed"));
            }

            if (pending is not null)
            {
                string? delete = _host.DeleteFile(paths.PendingOp);
                done.Add(new RecoveryStep("pending_op", delete is null ? "ok" : "failed", delete ?? "removed"));
            }

            if (pending?.Personalize is not null || _host.DirectoryExists(paths.StageDirectory))
            {
                string? stage = _host.DeleteDirectory(paths.StageDirectory);
                done.Add(new RecoveryStep("stage", stage is null ? "ok" : "failed", stage ?? "personalization removed"));
            }

            return new RecoveryOperationResult { Ok = done.All(s => s.Status != "failed"), Steps = done };
        }
        finally
        {
            _gate.Release();
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // status
    // ------------------------------------------------------------------------------------------------------------------------

    // ------------------------------------------------------------------------------------------------------------------------
    // import from the DMS server (golden images)
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>Most imported images kept on the PC (the newest; older imported ones are deleted to free space). Captures are never pruned.</summary>
    public const int KeepImportedImages = 1;

    /// <summary>
    /// Moves an image the agent downloaded into <c>\DMSRecovery\images</c> as baseline <see cref="ImportImageRequest.Id"/>, verifies it
    /// against the hash of the signed request, writes its manifest and pins the hash. Importing the same id with the same hash again is a
    /// no-op; a different hash under an existing id is refused.
    /// </summary>
    public async Task<RecoveryOperationResult> ImportImageAsync(ImportImageRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            string sha = request.Sha256.Trim().ToLowerInvariant();
            if (!RecoveryPaths.IsValidId(request.Id))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_baseline_id", "A baseline id is 1-40 letters, digits, '-' or '_'.");
            }

            if (!IsSha256(sha) || request.ImageIndex < 1)
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_request", "A 64-character SHA-256 and an image index of 1 or more are required.");
            }

            BaselineManifest? existing = ListBaselines().FirstOrDefault(b => b.Id == request.Id);
            if (existing is not null && _host.FileExists(paths.ImagePath(request.Id)))
            {
                if (!string.Equals(existing.Sha256, sha, StringComparison.OrdinalIgnoreCase))
                {
                    return Refuse(ErrorCodes.StateConflict, "baseline_exists", $"Baseline '{request.Id}' already exists with another hash.");
                }

                PinImage(request.Id, sha);
                _host.DeleteFile(request.SourcePath);
                return new RecoveryOperationResult { Ok = true, Steps = [new("import", "ok", "already imported")] };
            }

            if (ReadPending() is { Op: "reimage" } pending && pending.BaselineId == request.Id)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A re-image with this baseline is armed; cancel it first.");
            }

            if (!_host.FileExists(request.SourcePath))
            {
                return Refuse(ErrorCodes.InvalidRequest, "source_missing", "The downloaded image was not found: " + request.SourcePath);
            }

            var done = new List<RecoveryStep>();
            string target = paths.ImagePath(request.Id);
            _host.CreateDirectory(paths.ImagesDirectory);
            _host.DeleteFile(target);
            if (_host.MoveFile(request.SourcePath, target) is { } moveError)
            {
                return Failed(ErrorCodes.InstallFailed, "move_image", moveError, done);
            }

            done.Add(new RecoveryStep("move_image", "ok", target));
            (string? actual, string? hashError) = await _host.Sha256Async(target, cancellationToken).ConfigureAwait(false);
            if (actual is null || !string.Equals(actual, sha, StringComparison.OrdinalIgnoreCase))
            {
                _host.DeleteFile(target);
                return Failed(ErrorCodes.VerificationFailed, "verify_image", hashError ?? $"the image hashes to {actual}, the request says {sha}: it was deleted", done);
            }

            done.Add(new RecoveryStep("verify_image", "ok", "SHA-256 " + sha));
            var manifest = new BaselineManifest
            {
                Id = request.Id,
                Kind = "wim",
                File = Path.GetFileName(target),
                Sha256 = sha,
                SizeBytes = _host.FileLength(target) ?? 0,
                ImageIndex = request.ImageIndex,
                ImageName = request.ImageName,
                CreatedAt = _clock.UtcNow,
                SourceVolume = null,
                OsBuild = request.OsBuild,
                CapturedBy = request.RequestedBy,
                EngineVersion = _engineVersion,
                Generalized = request.Generalized,
                Origin = "import",
            };
            if (_host.WriteText(paths.ImageManifestPath(request.Id), JsonSerializer.Serialize(manifest, Indented)) is { } manifestError)
            {
                _host.DeleteFile(target);
                return Failed(ErrorCodes.InstallFailed, "manifest", manifestError, done);
            }

            if (PinImage(request.Id, sha) is { } pinError)
            {
                return Failed(ErrorCodes.InstallFailed, "pin", pinError, done);
            }

            done.Add(new RecoveryStep("manifest", "ok", "written and pinned"));
            foreach (BaselineManifest old in ListBaselines().Where(b => b.Origin == "import" && b.Id != request.Id).Skip(KeepImportedImages - 1))
            {
                if (ReadPending()?.BaselineId == old.Id)
                {
                    continue;
                }

                _host.DeleteFile(paths.ImagePath(old.Id));
                _host.DeleteFile(paths.ImageManifestPath(old.Id));
                done.Add(new RecoveryStep("prune", "ok", $"older imported image '{old.Id}' deleted"));
            }

            PinImage(request.Id, sha); // also drops the pins of the images just deleted

            return new RecoveryOperationResult { Ok = true, Steps = done, Details = new Dictionary<string, object?> { ["baseline_id"] = request.Id, ["sha256"] = sha } };
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>Moves a WinPE (boot.wim + boot.sdi) the agent downloaded into <c>\DMSRecovery\winpe</c>, verifies both against the signed hashes and pins them.</summary>
    public async Task<RecoveryOperationResult> ImportWinPeAsync(ImportWinPeRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            RecoveryPaths paths = Paths;
            string wimSha = request.WimSha256.Trim().ToLowerInvariant();
            string sdiSha = request.SdiSha256.Trim().ToLowerInvariant();
            if (!IsSha256(wimSha) || !IsSha256(sdiSha))
            {
                return Refuse(ErrorCodes.InvalidRequest, "invalid_request", "64-character SHA-256 values are required for boot.wim and boot.sdi.");
            }

            WinPeManifest? current = ReadWinPeManifest();
            if (current is not null && string.Equals(current.Sha256, wimSha, StringComparison.OrdinalIgnoreCase) && _host.FileExists(paths.WinPeWim) && _host.FileExists(paths.BootSdi))
            {
                WritePins(ReadPins() with { WinPeSha256 = wimSha, SdiSha256 = sdiSha });
                _host.DeleteFile(request.WimPath);
                _host.DeleteFile(request.SdiPath);
                return new RecoveryOperationResult { Ok = true, Steps = [new("import", "ok", "this WinPE is already in place")] };
            }

            if (ReadPending() is not null)
            {
                return Refuse(ErrorCodes.StateConflict, "operation_pending", "A recovery boot is armed: the WinPE cannot be replaced until it ran or was cancelled.");
            }

            foreach ((string path, string sha, string what) in new[] { (request.WimPath, wimSha, "boot.wim"), (request.SdiPath, sdiSha, "boot.sdi") })
            {
                (string? actual, string? error) = await _host.Sha256Async(path, cancellationToken).ConfigureAwait(false);
                if (actual is null || !string.Equals(actual, sha, StringComparison.OrdinalIgnoreCase))
                {
                    return Refuse(ErrorCodes.VerificationFailed, "verify_winpe", error ?? $"{what} hashes to {actual}, the request says {sha}");
                }
            }

            var done = new List<RecoveryStep>();
            _host.CreateDirectory(paths.WinPeDirectory);
            _host.DeleteFile(paths.WinPeWim);
            _host.DeleteFile(paths.BootSdi);
            if ((_host.MoveFile(request.WimPath, paths.WinPeWim) ?? _host.MoveFile(request.SdiPath, paths.BootSdi)) is { } moveError)
            {
                return Failed(ErrorCodes.InstallFailed, "move_winpe", moveError, done);
            }

            var manifest = new WinPeManifest
            {
                File = "boot.wim",
                Sha256 = wimSha,
                SizeBytes = _host.FileLength(paths.WinPeWim) ?? 0,
                BuiltAt = _clock.UtcNow,
                Architecture = request.Architecture,
                BuiltBy = request.RequestedBy ?? "dms-server",
            };
            if ((_host.WriteText(paths.WinPeManifest, JsonSerializer.Serialize(manifest, Indented)) ?? WritePins(ReadPins() with { WinPeSha256 = wimSha, SdiSha256 = sdiSha })) is { } writeError)
            {
                return Failed(ErrorCodes.InstallFailed, "manifest", writeError, done);
            }

            done.Add(new RecoveryStep("import_winpe", "ok", $"boot.wim {wimSha}, boot.sdi {sdiSha}"));
            return new RecoveryOperationResult { Ok = true, Steps = done };
        }
        finally
        {
            _gate.Release();
        }
    }

    private string? PinImage(string id, string sha)
    {
        RecoveryPins pins = ReadPins();
        var images = new Dictionary<string, string>(pins.Images, StringComparer.Ordinal) { [id] = sha };
        foreach (string gone in images.Keys.Where(k => k != id && !_host.FileExists(Paths.ImagePath(k))).ToArray())
        {
            images.Remove(gone);
        }

        return WritePins(pins with { Images = images });
    }

    private static bool IsSha256(string value) => value.Length == 64 && value.All(Uri.IsHexDigit);

    /// <summary>Copies this engine's runner to <c>\DMSRecovery\runner</c> and returns its hash (the WinPE loader checks it before running it).</summary>
    private async Task<(string? Sha256, string? Error)> StageRunnerAsync(CancellationToken cancellationToken)
    {
        RecoveryPaths paths = Paths;
        string source = _options.RunnerScriptPath ?? Path.Combine(AppContext.BaseDirectory, "recovery", "winpe", "dms-recovery-runner.ps1");
        if (!_host.FileExists(source))
        {
            return (null, "the runner script was not found next to the engine (" + source + ")");
        }

        if (_host.CopyFile(source, paths.RunnerScript) is { } copyError)
        {
            return (null, copyError);
        }

        return await _host.Sha256Async(paths.RunnerScript, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>Rebuilds <c>\DMSRecovery\stage</c> from the files the agent prepared and returns what the runner must do with them.</summary>
    private (PendingPersonalize? Staged, string? Error) StagePersonalize(PersonalizeRequest request)
    {
        RecoveryPaths paths = Paths;
        if (_host.DeleteDirectory(paths.StageDirectory) is { } cleanError)
        {
            return (null, cleanError);
        }

        _host.CreateDirectory(paths.StageDirectory);
        string? error = _host.CopyFile(request.UnattendPath, Path.Combine(paths.StageDirectory, "unattend.xml"))
            ?? _host.CopyDirectory(request.BootstrapDirectory, Path.Combine(paths.StageDirectory, "bootstrap"));
        if (error is null && request.DriversDirectory is not null)
        {
            error = _host.CopyDirectory(request.DriversDirectory, Path.Combine(paths.StageDirectory, "drivers"));
        }

        if (error is not null)
        {
            _host.DeleteDirectory(paths.StageDirectory);
            return (null, error);
        }

        var marker = request.Marker
            .Where(kv => kv.Key.Length is > 0 and <= 40 && kv.Key.All(c => char.IsAsciiLetterOrDigit(c) || c == '_'))
            .Take(20)
            .ToDictionary(kv => kv.Key, kv => kv.Value.Length > 200 ? kv.Value[..200] : kv.Value, StringComparer.Ordinal);

        return (new PendingPersonalize
        {
            Unattend = @"stage\unattend.xml",
            Bootstrap = @"stage\bootstrap",
            Drivers = request.DriversDirectory is null ? null : @"stage\drivers",
            Bcdboot = request.Bcdboot,
            BootEx = request.BootEx,
            Marker = marker,
        }, null);
    }

    public async Task<RecoveryStatus> StatusAsync(CancellationToken cancellationToken)
    {
        RecoveryPaths paths = Paths;
        var problems = new List<string>();
        string? entryId = null;
        bool armed = false;
        try
        {
            BootStoreSnapshot snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
            entryId = snapshot.OsLoaders.FirstOrDefault(e => e.Description == RecoveryPaths.EntryDescription)?.Id;
            armed = entryId is not null && snapshot.Manager.BootSequence.Any(id => BcdIds.Equal(id, entryId));
        }
        catch (BootStoreException ex)
        {
            problems.Add("boot configuration unreadable: " + ex.Message);
        }

        PendingOp? pending = ReadPending();
        RecoveryResult? result = ReadResult();
        if (_host.FileExists(paths.PendingOp) && pending is null)
        {
            problems.Add("pending-op.json exists but cannot be read");
        }

        if (pending is not null && !armed && result is null)
        {
            problems.Add("a request is pending but the one-time boot is not armed (it was consumed or cleared): cancel and request again");
        }

        if (result is { Ok: false })
        {
            problems.Add("the last recovery operation failed: " + result.Message);
        }

        return new RecoveryStatus
        {
            HostVolume = paths.HostVolume,
            WinPePresent = _host.FileExists(paths.WinPeWim),
            WinPe = ReadWinPeManifest(),
            Baselines = ListBaselines(),
            Pending = pending,
            LastResult = result,
            EntryId = entryId,
            BootSequenceArmed = armed,
            BitLocker = await BitLockerStateAsync(paths.HostVolume, cancellationToken).ConfigureAwait(false),
            Problems = problems,
        };
    }

    /// <summary>Marks the runner's result as reported (so the engine reports it once) and removes the finished request. Returns the result that was not reported before, or <c>null</c>.</summary>
    public RecoveryResult? ConsumeResult()
    {
        RecoveryResult? result = ReadResult();
        if (result is null || result.ReportedAt is not null)
        {
            return null;
        }

        RecoveryPaths paths = Paths;
        _host.WriteText(paths.Result, JsonSerializer.Serialize(result with { ReportedAt = _clock.UtcNow }, Indented));
        if (ReadPending() is { } pending && pending.Nonce == result.Nonce)
        {
            _host.DeleteFile(paths.PendingOp);
        }

        return result;
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------------------------------------------------------------

    private static readonly HashSet<string> ReimageChecks = ["windows", "elevated", "uefi", "host_volume", "winpe_present", "winpe_hash", "baseline_present", "baseline_hash"];

    private static string NewNonce() => Convert.ToHexString(RandomNumberGenerator.GetBytes(16)).ToLowerInvariant();

    /// <summary>Keep paths are single top level folder names; the recovery folder is always kept. Nothing with separators, drive letters or '..'.</summary>
    private static bool TryKeepPaths(IReadOnlyList<string> requested, out List<string> keep, out string? error)
    {
        keep = [RecoveryPaths.RootName];
        error = null;
        foreach (string raw in requested)
        {
            string name = raw.Trim().Trim('\\');
            if (name.Length == 0 || name is "." or ".." || name.IndexOfAny(['\\', '/', ':', '*', '?', '"', '<', '>', '|']) >= 0)
            {
                error = $"'{raw}' is not a top level folder name.";
                return false;
            }

            if (!keep.Contains(name, StringComparer.OrdinalIgnoreCase))
            {
                keep.Add(name);
            }
        }

        return true;
    }

    private static RecoveryOperationResult Refuse(string code, string reason, string message, IReadOnlyList<RecoveryCheck>? checks = null) => new()
    {
        Ok = false,
        ErrorCode = code,
        Error = message,
        Details = new Dictionary<string, object?>
        {
            ["reason"] = reason,
            ["failed_checks"] = checks?.Where(c => c.Blocking).Select(c => c.Id).ToArray(),
        },
    };

    private static RecoveryOperationResult Failed(string code, string step, string error, List<RecoveryStep> done)
    {
        done.Add(new RecoveryStep(step, "failed", error));
        return new RecoveryOperationResult { Ok = false, ErrorCode = code, Error = $"{step}: {error}", Steps = done, Details = new Dictionary<string, object?> { ["reason"] = step } };
    }
}
