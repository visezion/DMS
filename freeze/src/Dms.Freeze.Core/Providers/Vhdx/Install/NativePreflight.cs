using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>
/// <c>dmsfreeze vhdx preflight</c>: read only. Decides whether this PC can be converted (or given a baseline from an image) and estimates the space and the
/// time. Each check is <c>pass</c>, <c>warn</c> or <c>fail</c> with a plain reason; a single <c>fail</c> blocks. Never changes anything: BitLocker in particular
/// is only reported (the operator must turn it off explicitly; DMS never does it silently).
/// </summary>
public sealed class NativePreflight
{
    /// <summary>Compressed WIM size as a fraction of the used space (a conservative guess for a typical Windows install).</summary>
    public const double WimRatio = 0.7;

    /// <summary>The factor of the space rule: used space x 1.7 (the VHDX of about the used size plus the temporary WIM).</summary>
    public const double SpaceFactor = 1.7;

    private static readonly string[] SupportedEditions =
    [
        "Professional", "ProfessionalWorkstation", "ProfessionalEducation", "Education", "Enterprise", "EnterpriseS", "IoTEnterprise", "IoTEnterpriseS", "ServerStandard", "ServerDatacenter",
    ];

    private readonly ISystemInfo _systemInfo;
    private readonly IPlatform _platform;
    private readonly IInstallHost _host;
    private readonly IVhdxHost _vhdxHost;
    private readonly VhdxOptions _options;

    public NativePreflight(ISystemInfo systemInfo, IPlatform platform, IInstallHost host, IVhdxHost vhdxHost, VhdxOptions options)
    {
        _systemInfo = systemInfo;
        _platform = platform;
        _host = host;
        _vhdxHost = vhdxHost;
        _options = options;
    }

    public static string? NormalizeLetter(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string text = value.Trim().TrimEnd('\\');
        if (text.Length == 1 && char.IsLetter(text[0]))
        {
            text += ":";
        }

        return text.Length == 2 && char.IsLetter(text[0]) && text[1] == ':' ? text.ToUpperInvariant() : null;
    }

    /// <summary>Convert duration per GB of used space. Calibrated on a measured run (TESTPC, 2026-12: about 50 GB used took about 90 minutes: snapshot 20, capture 34, apply 33, the rest about 3).</summary>
    public const double MinutesPerGb = 1.6;

    /// <summary>The fixed part of a convert (snapshot, VHDX creation, boot entries, verification), in minutes.</summary>
    public const int MinutesFixed = 10;

    /// <summary>The image path's duration. UNMEASURED: nobody has timed an image install on hardware yet; keep it until someone does.</summary>
    public const int ImageMinutes = 15;

    /// <summary>The space an image-path baseline needs for a dynamic disk: the applied Windows (about 15 GB) plus room to grow.</summary>
    public const long ImageDynamicNeedMb = 25 * 1024;

    /// <summary>The space estimate for a conversion of a system volume with <paramref name="usedMb"/> in use (or, when <paramref name="imageDiskMb"/> is given, for the image path).</summary>
    public InstallEstimate Estimate(long usedMb, long? volumeSizeMb, long pageFileMb, bool fixedVhdx, long? imageDiskMb = null)
    {
        bool image = imageDiskMb is not null;
        long wimMb = image ? 0 : (long)Math.Ceiling(usedMb * WimRatio);
        long vhdxMb = VirtualSizeMb(usedMb, volumeSizeMb, fixedVhdx, imageDiskMb);
        long need;
        if (image)
        {
            need = fixedVhdx ? vhdxMb : ImageDynamicNeedMb;
        }
        else
        {
            long dynamicNeed = (long)Math.Ceiling(usedMb * SpaceFactor);
            need = fixedVhdx ? Math.Max(dynamicNeed, wimMb + vhdxMb) : dynamicNeed;
        }

        return new InstallEstimate
        {
            UsedMb = usedMb,
            TempMb = wimMb,
            VhdxMb = vhdxMb,
            Fixed = fixedVhdx,
            RequiredFreeMb = need + _options.CriticalFreeMb + pageFileMb,
            Minutes = image ? ImageMinutes : Math.Max(MinutesFixed, (int)Math.Ceiling(usedMb / 1024.0 * MinutesPerGb) + MinutesFixed),
        };
    }

    /// <summary>
    /// The virtual size of the new disk. Image path: the size asked for. Convert: a fixed disk is the used space plus 25 % and 10 GB (never more than the source
    /// volume); a dynamic disk can grow to the source volume's size. Never below 20 GB.
    /// </summary>
    public static long VirtualSizeMb(long usedMb, long? volumeSizeMb, bool fixedVhdx, long? imageDiskMb = null)
    {
        if (imageDiskMb is { } requested)
        {
            return requested;
        }

        long grown = (long)Math.Ceiling(usedMb * 1.25) + 10 * 1024;
        long size = fixedVhdx ? (volumeSizeMb is { } cap ? Math.Min(grown, cap) : grown) : volumeSizeMb ?? grown;
        return Math.Max(size, 20 * 1024);
    }

    public async Task<PreflightReport> RunAsync(InstallRequest request, CancellationToken cancellationToken)
    {
        var report = new PreflightReport();
        List<InstallCheck> checks = report.Checks;
        bool imagePath = request.Mode == InstallState.ModeImage;

        string system = NormalizeLetter(_platform.SystemDrive) ?? "C:";
        string? hostLetter = NormalizeLetter(request.HostVolume) ?? system;
        report.HostVolume = hostLetter;
        var paths = new VhdxPaths(hostLetter + @"\");

        checks.Add(_systemInfo.IsProcessElevated()
            ? InstallCheck.Pass("elevated", "running elevated (" + _systemInfo.CurrentIdentityName() + ")")
            : InstallCheck.Fail("elevated", "this needs an elevated process (an administrator prompt, or SYSTEM)"));

        SystemFacts facts = await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false);
        checks.Add(EditionCheck(facts));
        checks.Add(facts.Firmware switch
        {
            FirmwareType.Uefi => InstallCheck.Pass("firmware", "UEFI"),
            FirmwareType.Bios => InstallCheck.Warn("firmware", "legacy BIOS boot: native VHDX boot works, but only UEFI was verified in the lab"),
            _ => InstallCheck.Warn("firmware", "the firmware type could not be read"),
        });
        checks.Add(facts.SecureBoot switch
        {
            true => InstallCheck.Pass("secure_boot", "Secure Boot is on (VHDX boot works with it; nothing is turned off)"),
            false => InstallCheck.Pass("secure_boot", "Secure Boot is off (supported; turning it on later is recommended)"),
            _ => InstallCheck.Warn("secure_boot", "the Secure Boot state could not be read"),
        });

        // Read-only facts the abstractions do not carry.
        InstallFacts extra = await _host.ReadFactsAsync(system, cancellationToken).ConfigureAwait(false);
        checks.Add(extra.TpmPresent switch
        {
            true => InstallCheck.Pass("tpm", "a TPM is present"),
            false => InstallCheck.Warn("tpm", "no TPM found: nothing here needs it, Windows 11 and BitLocker do"),
            _ => InstallCheck.Warn("tpm", "the TPM state could not be read"),
        });

        // BitLocker: system volume and host volume. Never turned off silently.
        string[] volumes = new[] { system, hostLetter }.Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
        IReadOnlyDictionary<string, string>? bitlocker = await _systemInfo.GetBitLockerAsync(volumes, cancellationToken).ConfigureAwait(false);
        checks.Add(BitLockerCheck(bitlocker, volumes));

        // Host volume.
        VolumeFacts hostFacts = _systemInfo.GetVolumeFacts(hostLetter);
        VolumeFacts systemFacts = _systemInfo.GetVolumeFacts(system);
        bool hostOk = hostFacts.Exists && string.Equals(hostFacts.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase) && hostFacts.IsFixed != false;
        checks.Add(hostOk
            ? InstallCheck.Pass("host_volume", $"{hostLetter} is a fixed NTFS volume")
            : InstallCheck.Fail("host_volume", $"{hostLetter} must be a fixed NTFS volume ({(hostFacts.Exists ? hostFacts.FileSystem ?? "unreadable" : "not found")})"));

        // Dynamic disk: the system volume of a convert (the image path never reads it).
        if (!imagePath)
        {
            checks.Add(extra.DynamicDisk switch
            {
                true => InstallCheck.Fail("dynamic_disk", "the system volume is on a dynamic disk: VHDX boot from it is not supported (convert it to a basic disk first)"),
                false => InstallCheck.Pass("dynamic_disk", "the system volume is on a basic disk"),
                _ => InstallCheck.Warn("dynamic_disk", "could not tell whether the system volume is on a dynamic disk"),
            });
        }

        // Space.
        long rawUsedMb = systemFacts.SizeBytes is { } size && systemFacts.FreeBytes is { } free ? Math.Max(0, (size - free) / (1024 * 1024)) : 0;

        // pagefile.sys, hiberfil.sys and swapfile.sys count as used space but the capture excludes them (DismImagingService.ExclusionList), so they are not
        // in the baseline. The page file is added again below as its own term (it is recreated outside the VHDX), so it must not be counted twice.
        long excludedMb = Math.Min(rawUsedMb, Math.Max(0, extra.SystemFilesMb ?? 0));
        long usedMb = rawUsedMb - excludedMb;
        long? sizeMb = systemFacts.SizeBytes is { } total ? total / (1024 * 1024) : null;
        long? imageMb = imagePath ? (request.SizeGb ?? 64) * 1024 : null;
        InstallEstimate estimate = Estimate(imagePath ? 0 : usedMb, sizeMb, extra.PageFileMb ?? 0, request.Fixed, imageMb);

        long freeMb = (hostFacts.FreeBytes ?? 0) / (1024 * 1024);
        estimate.FreeMb = freeMb;
        report.Estimate = estimate;
        if (!hostOk)
        {
            checks.Add(InstallCheck.Warn("free_space", "not checked: the host volume is not usable"));
        }
        else if (!imagePath && systemFacts.SizeBytes is null)
        {
            checks.Add(InstallCheck.Fail("free_space", "the used space of the system volume could not be read"));
        }
        else if (freeMb < estimate.RequiredFreeMb)
        {
            checks.Add(InstallCheck.Fail("free_space",
                $"{hostLetter} has {freeMb / 1024.0:F1} GB free; {estimate.RequiredFreeMb / 1024.0:F1} GB are needed ({(imagePath ? "the disk" : (excludedMb > 0 ? $"used {rawUsedMb / 1024.0:F1} GB - {excludedMb / 1024.0:F1} GB page, hibernation and swap files (not captured) = {usedMb / 1024.0:F1} GB x {SpaceFactor}" : $"used {usedMb / 1024.0:F1} GB x {SpaceFactor}"))} + {_options.CriticalFreeMb / 1024.0:F0} GB critical host-space reserve + {(extra.PageFileMb ?? 0) / 1024.0:F1} GB page file)"));
        }
        else
        {
            long afterMb = freeMb - (request.Fixed ? estimate.VhdxMb : imagePath ? ImageDynamicNeedMb : usedMb);
            checks.Add(afterMb < _options.WarningFreeMb
                ? InstallCheck.Warn("free_space", $"{freeMb / 1024.0:F1} GB free is enough, but about {Math.Max(0, afterMb) / 1024.0:F1} GB will be left afterwards, below the {_options.WarningFreeMb / 1024.0:F0} GB warning level of the host volume")
                : InstallCheck.Pass("free_space", $"{freeMb / 1024.0:F1} GB free, {estimate.RequiredFreeMb / 1024.0:F1} GB needed"));
        }

        // State: an existing layout, an interrupted install, a VHDX boot.
        VhdxBootFacts boot = await _vhdxHost.ReadBootFactsAsync(cancellationToken).ConfigureAwait(false);
        checks.Add(boot.Readable && VhdxPaths.Classify(boot.RunningDiskLocation) != VhdxSlot.Other
            ? InstallCheck.Fail("booted_from_vhd", "Windows runs from a VHDX now: convert from the original physical Windows (the service OS), not from a protected session")
            : InstallCheck.Pass("booted_from_vhd", boot.Readable ? "Windows runs from a physical disk" : "the boot location could not be read; assumed physical"));

        InstallState? state = new InstallStateStore(_vhdxHost, paths).Load().State;
        bool layout = _vhdxHost.FileExists(Path.Combine(paths.Root, "provision.json")) || _vhdxHost.FileExists(Path.Combine(paths.BaseDirectory, VhdxPaths.VersionFileName(1)));
        if (state is { Phase: InstallPhases.Done })
        {
            report.AlreadyInstalled = true;
            checks.Add(InstallCheck.Fail("existing_layout", "DMS Native Protection is already installed on this PC (uninstall it first)"));
        }
        else if (state is not null)
        {
            report.ResumablePhase = state.Phase;
            checks.Add(InstallCheck.Warn("existing_layout", $"an earlier {state.Mode} installation was interrupted in phase '{state.Phase}': run it again to continue, or 'convert --abort' to remove its temporary files"));
        }
        else if (_vhdxHost.FileExists(Path.Combine(paths.Root, "provision.json")))
        {
            report.AlreadyInstalled = true;
            checks.Add(InstallCheck.Fail("existing_layout", $"{paths.Root} already holds a DMS layout (undo it with 'dmsfreeze vhdx provision --undo --host-volume {hostLetter}' first)"));
        }
        else if (layout)
        {
            // Only baseline files are left: an uninstall keeps them on purpose, and convert would collide with them.
            checks.Add(InstallCheck.Fail("existing_layout", $"{paths.Root} still holds the baseline files of an uninstalled layout; delete that folder (rmdir /s /q {paths.Root}) to install again"));
        }
        else
        {
            checks.Add(InstallCheck.Pass("existing_layout", "no DMS layout on this PC"));
        }

        checks.Add(extra.PendingReboot switch
        {
            true => InstallCheck.Fail("pending_reboot", "a restart is pending (updates or file operations): restart Windows first, so the copy is taken from a settled system"),
            false => InstallCheck.Pass("pending_reboot", "no restart pending"),
            _ => InstallCheck.Warn("pending_reboot", "could not tell whether a restart is pending"),
        });

        checks.Add(extra.DiskHealth switch
        {
            null => InstallCheck.Warn("disk_health", "the disk health could not be read"),
            var health when string.Equals(health, "Healthy", StringComparison.OrdinalIgnoreCase) => InstallCheck.Pass("disk_health", "the physical disk reports Healthy"),
            var health when string.Equals(health, "Warning", StringComparison.OrdinalIgnoreCase) => InstallCheck.Warn("disk_health", "the physical disk reports Warning: back it up before anything else"),
            var health => InstallCheck.Fail("disk_health", $"the physical disk reports {health}: do not convert a failing disk"),
        });

        checks.Add(facts.DomainJoined == true
            ? InstallCheck.Warn("domain_join", "the PC is domain joined: DMS handles the machine account password. The protected baseline gets Netlogon DisablePasswordChange = 1 (undone by an uninstall only if DMS set it), so a restore to the baseline cannot leave a stale password (see DEPLOYMENT_AND_MIGRATION.md)")
            : InstallCheck.Pass("domain_join", facts.DomainJoined == false ? "not domain joined" : "the domain membership could not be read"));

        checks.Add(facts.FastStartupEnabled == true || facts.HibernationEnabled == true
            ? InstallCheck.Pass("fast_startup", "Fast Startup / hibernation is on; it is turned off in the baseline (the physical Windows keeps its setting)")
            : InstallCheck.Pass("fast_startup", "Fast Startup and hibernation are off"));

        report.CanConvert = checks.All(c => c.Status != "fail");
        return report;
    }

    private static InstallCheck EditionCheck(SystemFacts facts)
    {
        if (facts.EditionId is not { Length: > 0 } edition)
        {
            return InstallCheck.Warn("edition", "the Windows edition could not be read");
        }

        if (edition.StartsWith("Core", StringComparison.OrdinalIgnoreCase))
        {
            // Microsoft's native-boot documents do not exclude any edition, and nothing was tested on Home yet: warn, do not block.
            return InstallCheck.Warn("edition", $"{edition} (Home): native VHDX boot is not verified on Home yet (Microsoft's documentation does not exclude it); Pro, Education or Enterprise are the tested editions");
        }

        return SupportedEditions.Contains(edition, StringComparer.OrdinalIgnoreCase)
            ? InstallCheck.Pass("edition", $"{edition} supports native VHDX boot")
            : InstallCheck.Warn("edition", $"{edition} is not one of the verified editions (Pro, Education, Enterprise)");
    }

    private static InstallCheck BitLockerCheck(IReadOnlyDictionary<string, string>? bitlocker, string[] volumes)
    {
        if (bitlocker is null)
        {
            return InstallCheck.Warn("bitlocker", "the BitLocker state could not be read; the provisioning checks it again and refuses when it is on");
        }

        List<string> on = new(), unknown = new();
        foreach (string volume in volumes)
        {
            string state = bitlocker.TryGetValue(volume, out string? value) ? value : "unknown";
            if (state == "off")
            {
                continue;
            }

            (state == "unknown" ? unknown : on).Add(volume);
        }

        if (on.Count > 0)
        {
            return InstallCheck.Fail("bitlocker", $"BitLocker is on for {string.Join(", ", on)}: a VHDX boot volume cannot be BitLocker protected. Turn it off and wait for the decryption to finish (manage-bde -off); DMS never does this for you");
        }

        return unknown.Count > 0
            ? InstallCheck.Warn("bitlocker", $"the BitLocker state of {string.Join(", ", unknown)} could not be read; the provisioning refuses when it is on")
            : InstallCheck.Pass("bitlocker", "BitLocker is off for " + string.Join(", ", volumes));
    }

    /// <summary>The report as the JSON of <c>vhdx preflight --json</c>.</summary>
    public static string ToJson(PreflightReport report) => JsonSerializer.Serialize(report, new JsonSerializerOptions { WriteIndented = true });
}
