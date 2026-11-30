using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>
/// The native (kernel driver) provider: <c>DmsFreezeFlt.sys</c>, a volume filter that redirects writes of a protected volume into a
/// RAM overlay that is discarded when the volume stops (freeze/driver, protocol 2).
/// <para>
/// <b>Configuration is registry only.</b> The driver reads <c>HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Volumes</c> when a
/// volume starts: one REG_DWORD per protected volume, value name = the volume's device instance id, data = overlay MiB. So everything
/// this provider configures is a NEXT session change; the current session is only ever read (control device, two read only IOCTLs).
/// </para>
/// <para>
/// <b>Phase 5 limits (DRIVER_DESIGN.md section 14a):</b> RAM overlay only; one overlay budget shared by all protected volumes (split evenly);
/// the system/boot volume and any volume with a paging or crash dump file are refused; no file or registry exclusions, commit or servicing
/// mode (a block level overlay cannot offer them); no Safe Mode registration, so Safe Mode is unprotected.
/// </para>
/// <para>
/// <b>Tri-state:</b> a volume is reported protected only when the driver says so (current) or when its configuration value exists AND the
/// filter is in that device's <c>UpperFilters</c> (next). Anything that cannot be confirmed is <c>null</c>.
/// </para>
/// </summary>
public sealed class NativeProtectionProvider : IProtectionProvider
{
    public const string ProviderId = "native";

    /// <summary>Service key the driver registers.</summary>
    public const string DriverServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt";

    /// <summary>The filter's name in a device's <c>UpperFilters</c> (the service name).</summary>
    public const string FilterName = "DmsFreezeFlt";

    public const string ParametersKey = DriverServiceKey + @"\Parameters";

    /// <summary>One REG_DWORD per protected volume; name = device instance id, data = overlay MiB. Read by the driver.</summary>
    public const string VolumesKey = ParametersKey + @"\Volumes";

    /// <summary>
    /// Where the ENGINE keeps its own provider settings (budget, thresholds). Never under the driver's service key: writing there creates the
    /// key of a service that does not exist, which once looked like "driver installed" (0.2.0 bug). The old location is read as a fallback only.
    /// </summary>
    public const string EngineSettingsKey = @"HKLM\SOFTWARE\DMS\Freeze\NativeProvider";

    // Names of the engine's settings values (in EngineSettingsKey; the old 0.2.0 location was the driver's Parameters key).
    public const string BudgetValue = "EngineOverlayBudgetMb";
    public const string WarningValue = "EngineWarningThresholdMb";
    public const string CriticalValue = "EngineCriticalThresholdMb";

    /// <summary>The driver clamps each volume's overlay to this range (DmsFreezeFlt.h).</summary>
    public const int MinVolumeOverlayMb = 16;

    public const int MaxVolumeOverlayMb = 16384;

    /// <summary>Total overlay budget when none was configured.</summary>
    public const int DefaultBudgetMb = 1024;

    public const string DriverInfName = "DmsFreezeFlt.inf";
    public const string DriverSysName = "DmsFreezeFlt.sys";

    private const string EngineServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreeze";
    private const string MemoryManagementKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management";
    private const string CrashControlKey = @"HKLM\SYSTEM\CurrentControlSet\Control\CrashControl";
    private const string ControlKey = @"HKLM\SYSTEM\CurrentControlSet\Control";
    private const long Mib = 1024L * 1024L;

    private readonly IRegistryAccess _registry;
    private readonly IPlatform _platform;
    private readonly INativeDriverClient _client;
    private readonly IVolumeDeviceAccess _devices;
    private readonly IProcessRunner? _runner;
    private readonly IFileSystem? _fileSystem;
    private readonly string? _driverPackageDirectory;

    public NativeProtectionProvider(
        IRegistryAccess registry,
        IPlatform platform,
        INativeDriverClient? client = null,
        IVolumeDeviceAccess? devices = null,
        IProcessRunner? runner = null,
        IFileSystem? fileSystem = null,
        string? driverPackageDirectory = null)
    {
        _registry = registry;
        _platform = platform;
        _client = client ?? new UnavailableNativeDriverClient();
        _devices = devices ?? new UnavailableVolumeDeviceAccess();
        _runner = runner;
        _fileSystem = fileSystem;
        _driverPackageDirectory = driverPackageDirectory;
    }

    /// <summary>The production provider: real control device client and Device Manager access.</summary>
    /// <param name="driverPackageDirectory">The engine's <c>driver</c> directory; <c>null</c> derives it from the engine service's image path.</param>
    public static NativeProtectionProvider CreateDefault(
        IRegistryAccess registry, IPlatform platform, IProcessRunner runner, IFileSystem fileSystem, string? driverPackageDirectory = null) =>
        new(registry, platform, new WindowsNativeDriverClient(), new WindowsVolumeDeviceAccess(), runner, fileSystem, driverPackageDirectory);

    public string Id => ProviderId;

    public bool SupportsExclusions => false;

    public bool OverlayChangeNeedsFilterOff => false;

    // ------------------------------------------------------------------------------------------------------------
    // Detection
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        string? packageDirectory = ResolvePackageDirectory();
        bool bundled = PackageBundled(packageDirectory);
        var details = new Dictionary<string, object?>
        {
            ["implemented"] = true,
            ["driver_service_key"] = DriverServiceKey,
            ["driver_service_present"] = false,
            ["driver_package_bundled"] = bundled,
            ["driver_version"] = null,
            ["protocol_version"] = null,
            ["capabilities"] = Array.Empty<string>(),
            ["attached_volumes"] = null,
            ["attach_failures"] = null,
            ["control_device"] = "absent",
            ["test_signing"] = ReadTestSigning(),
            ["system_volume_supported"] = false,
            ["overlay_types"] = new[] { "ram" },
        };

        if (!_platform.IsWindows)
        {
            return new ProviderCapability(ProviderId, false, ProviderReason.NotWindows, details);
        }

        (bool installed, string installReason, NativeServiceInfo serviceInfo) = CheckInstalled();
        details["driver_service_present"] = serviceInfo.State is not (NativeServiceState.NotInstalled or NativeServiceState.Unknown);
        details["driver_installed"] = installed;
        // A filter entry is dangling only while the driver is definitely not installed (the same rule RepairAsync uses); with the driver
        // installed the volumes that list it are simply attached.
        IReadOnlyList<string>? dangling = installed ? Array.Empty<string>()
            : serviceInfo.State == NativeServiceState.Unknown ? null
            : FindDanglingFilterDevices();
        details["dangling_filter_volumes"] = dangling?.ToArray();
        if (!installed)
        {
            details["note"] = (bundled
                ? "the driver package is bundled with the engine but not installed; applying a native configuration installs it"
                : "the DMS Freeze kernel driver is not installed and no driver package is bundled with this engine")
                + " (" + installReason + ")";
            return new ProviderCapability(ProviderId, false, ProviderReason.DriverNotInstalled, details);
        }

        NativeDriverReply<NativeDriverStatus> reply = await _client.GetStatusAsync(cancellationToken).ConfigureAwait(false);
        details["control_device"] = ControlDeviceName(reply.Device);

        switch (reply.Device)
        {
            case NativeControlDevice.Open when reply.Value is { } status:
                details["driver_version"] = status.DriverVersion;
                details["protocol_version"] = (int)status.ProtocolVersion;
                details["capabilities"] = CapabilityNames(status.Capabilities);
                details["attached_volumes"] = (int)status.AttachedVolumes;
                details["attach_failures"] = (int)status.AttachFailures;
                if (status.ProtocolVersion != NativeDriverProtocol.ProtocolVersion || !status.HasRamOverlay)
                {
                    details["expected_protocol_version"] = (int)NativeDriverProtocol.ProtocolVersion;
                    details["error"] = $"the loaded driver speaks protocol {status.ProtocolVersion}"
                        + (status.HasRamOverlay ? string.Empty : " without the RAM overlay capability")
                        + $"; this engine needs protocol {NativeDriverProtocol.ProtocolVersion} with a RAM overlay";
                    return new ProviderCapability(ProviderId, false, ProviderReason.DriverVersionMismatch, details);
                }

                return Available(details);

            case NativeControlDevice.Absent:
                // The control device exists only while at least one volume is filtered: with the service key present this is the normal
                // state before the first protected volume starts. The provider can configure the next session.
                details["service_state"] = ServiceStateName(_client.QueryServiceState());
                details["note"] = "the control device does not exist: no volume is filtered in this session";
                return Available(details);

            case NativeControlDevice.AccessDenied:
                details["error"] = reply.Error;
                return new ProviderCapability(ProviderId, false, ProviderReason.NotElevated, details);

            default:
                details["error"] = reply.Error;
                return new ProviderCapability(ProviderId, false, ProviderReason.ProbeFailed, details);
        }
    }

    /// <summary>
    /// "The driver is installed" is a fact about the service control manager and the disk, never about a registry key (the engine's own
    /// settings once created that key without a service). True only when the SCM knows the service, it is a kernel driver (type 1) and its
    /// binary exists. Anything that cannot be confirmed is "not installed", so nothing is ever attached to a volume on a guess.
    /// </summary>
    private (bool Installed, string Reason, NativeServiceInfo Info) CheckInstalled()
    {
        NativeServiceInfo info = _client.QueryServiceInfo();
        if (info.State == NativeServiceState.NotInstalled)
        {
            return (false, "the DmsFreezeFlt service is not known to the service control manager", info);
        }

        if (info.State == NativeServiceState.Unknown)
        {
            return (false, "the service control manager could not be queried", info);
        }

        if (info.ServiceType != 1)
        {
            return (false, "the DmsFreezeFlt service is not a kernel driver", info);
        }

        string? binary = ResolveImagePath(info.ImagePath);
        if (binary is null)
        {
            return (false, "the service has no usable binary path", info);
        }

        if (_fileSystem is null || !_fileSystem.FileExists(binary))
        {
            return (false, $"the driver binary '{binary}' does not exist (or cannot be checked)", info);
        }

        return (true, "ok", info);
    }

    /// <summary>Resolves a service image path: <c>\SystemRoot\...</c>, <c>System32\drivers\...</c>, <c>\??\C:\...</c>, <c>%SystemRoot%\...</c>, or a drive path.</summary>
    private string? ResolveImagePath(string? imagePath)
    {
        if (string.IsNullOrWhiteSpace(imagePath))
        {
            return null;
        }

        string path = imagePath.Trim().Trim('"');
        if (path.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            path = path[4..];
        }

        if (path.StartsWith(@"\SystemRoot\", StringComparison.OrdinalIgnoreCase))
        {
            return Path.Combine(_platform.WindowsDirectory, path[@"\SystemRoot\".Length..]);
        }

        if (path.StartsWith("%SystemRoot%", StringComparison.OrdinalIgnoreCase) || path.StartsWith("%windir%", StringComparison.OrdinalIgnoreCase))
        {
            return ExpandSystemRoot(path);
        }

        if (path.Length >= 3 && char.IsAsciiLetter(path[0]) && path[1] == ':' && path[2] == '\\')
        {
            return path;
        }

        if (path.StartsWith("System32\\", StringComparison.OrdinalIgnoreCase))
        {
            return Path.Combine(_platform.WindowsDirectory, path);
        }

        return null;
    }

    /// <summary>
    /// Volume devices whose <c>UpperFilters</c> name the filter. When the driver is not installed such an entry keeps the volume from starting
    /// (problem code 32) at the next boot. <c>null</c> when the devices cannot be listed.
    /// </summary>
    private IReadOnlyList<string>? FindDanglingFilterDevices()
    {
        IReadOnlyList<string>? ids = _devices.ListVolumeInstanceIds();
        if (ids is null)
        {
            return null;
        }

        return ids.Where(id => _devices.GetUpperFilters(id)?.Contains(FilterName, StringComparer.OrdinalIgnoreCase) == true).ToList();
    }

    /// <summary>
    /// Removes ONLY this driver's entry from the <c>UpperFilters</c> of volume devices while the driver is definitely not installed (the SCM answered
    /// and said so, or the binary is gone). Every other filter on the device is preserved. Does nothing when the answer is unknown.
    /// </summary>
    public async Task<ProviderRepairResult> RepairAsync(CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        if (!_platform.IsWindows)
        {
            return ProviderRepairResult.None;
        }

        (bool installed, _, NativeServiceInfo info) = CheckInstalled();
        if (installed || info.State == NativeServiceState.Unknown)
        {
            return ProviderRepairResult.None;
        }

        IReadOnlyList<string>? dangling = FindDanglingFilterDevices();
        if (dangling is null || dangling.Count == 0)
        {
            return ProviderRepairResult.None;
        }

        var removed = new List<string>();
        var failed = new List<string>();
        foreach (string id in dangling)
        {
            IReadOnlyList<string> filters = _devices.GetUpperFilters(id) ?? Array.Empty<string>();
            string? error = _devices.SetUpperFilters(id, filters.Where(f => !string.Equals(f, FilterName, StringComparison.OrdinalIgnoreCase)).ToList());
            IReadOnlyList<string>? after = error is null ? _devices.GetUpperFilters(id) : null;
            if (error is null && after is not null && !after.Contains(FilterName, StringComparer.OrdinalIgnoreCase))
            {
                removed.Add(id);
            }
            else
            {
                failed.Add(id);
            }
        }

        return new ProviderRepairResult(removed, failed);
    }

    private static ProviderCapability Available(IReadOnlyDictionary<string, object?> details) =>
        new(ProviderId, true, ProviderReason.Ok, details, ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay);

    private static string ControlDeviceName(NativeControlDevice device) => device switch
    {
        NativeControlDevice.Open => "open",
        NativeControlDevice.Absent => "absent",
        NativeControlDevice.AccessDenied => "access_denied",
        _ => "error",
    };

    private static string ServiceStateName(NativeServiceState state) => state switch
    {
        NativeServiceState.NotInstalled => "not_installed",
        NativeServiceState.Stopped => "stopped",
        NativeServiceState.Running => "running",
        NativeServiceState.Other => "transitioning",
        _ => "unknown",
    };

    private static string[] CapabilityNames(uint capabilities)
    {
        var names = new List<string>();
        if ((capabilities & NativeDriverProtocol.CapPassThroughOnly) != 0)
        {
            names.Add("pass_through_only");
        }

        if ((capabilities & NativeDriverProtocol.CapRamOverlay) != 0)
        {
            names.Add("ram_overlay");
        }

        return names.ToArray();
    }

    /// <summary>
    /// Whether the machine boots with test signing (read only: <c>SystemStartOptions</c> lists the options of THIS boot, for example
    /// <c>... TESTSIGNING</c>). <c>null</c> when it cannot be read. The Phase 5 driver is test-signed and loads only when this is true.
    /// </summary>
    private bool? ReadTestSigning()
    {
        string? options = _registry.GetString(ControlKey, "SystemStartOptions");
        return options is null ? null : options.Contains("TESTSIGNING", StringComparison.OrdinalIgnoreCase);
    }

    private string? ResolvePackageDirectory()
    {
        if (_driverPackageDirectory is not null)
        {
            return _driverPackageDirectory;
        }

        // The engine service's image path ("C:\Program Files\DMS\Freeze\Dms.Freeze.Service.exe" --service): the package sits in driver\ next to it.
        string? imagePath = _registry.GetString(EngineServiceKey, "ImagePath");
        if (string.IsNullOrWhiteSpace(imagePath))
        {
            return null;
        }

        string trimmed = imagePath.Trim();
        string exe = trimmed.StartsWith('"') ? trimmed[1..].Split('"')[0] : trimmed.Split(' ')[0];
        string? directory = Path.GetDirectoryName(exe);
        return string.IsNullOrEmpty(directory) ? null : Path.Combine(directory, "driver");
    }

    private bool PackageBundled(string? directory) =>
        directory is not null && _fileSystem is not null
        && _fileSystem.FileExists(Path.Combine(directory, DriverInfName))
        && _fileSystem.FileExists(Path.Combine(directory, DriverSysName));

    // ------------------------------------------------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------------------------------------------------

    private enum SessionKnowledge
    {
        /// <summary>The driver listed its volumes.</summary>
        Listed,

        /// <summary>The driver cannot be protecting anything (service stopped or not installed, no control device).</summary>
        NoneInForce,

        Unknown,
    }

    public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        if (!_platform.IsWindows)
        {
            return ProviderState.Failure(ProviderId, "not a Windows host", "driver");
        }

        var issues = new List<string>();

        // ---- Current session: the control device ----
        SessionKnowledge session = SessionKnowledge.Unknown;
        IReadOnlyList<NativeVolumeStatus> driverVolumes = Array.Empty<NativeVolumeStatus>();
        bool listComplete = false;
        NativeDriverReply<NativeDriverStatus> status = await _client.GetStatusAsync(cancellationToken).ConfigureAwait(false);
        switch (status.Device)
        {
            case NativeControlDevice.Open when status.Value is { } driver:
                if (driver.ProtocolVersion != NativeDriverProtocol.ProtocolVersion || !driver.HasRamOverlay)
                {
                    issues.Add($"the loaded driver speaks protocol {driver.ProtocolVersion}; the current session cannot be read");
                    break;
                }

                NativeDriverReply<IReadOnlyList<NativeVolumeStatus>> list = await _client.GetVolumesAsync(cancellationToken).ConfigureAwait(false);
                if (list.Device == NativeControlDevice.Open && list.Value is { } entries)
                {
                    session = SessionKnowledge.Listed;
                    driverVolumes = entries;
                    listComplete = entries.Count < NativeDriverProtocol.MaxVolumes;
                }
                else
                {
                    issues.Add("the driver's volume list could not be read: " + (list.Error ?? ControlDeviceName(list.Device)));
                }

                break;

            case NativeControlDevice.Absent:
                NativeServiceState service = _client.QueryServiceState();
                if (service is NativeServiceState.Stopped or NativeServiceState.NotInstalled)
                {
                    session = SessionKnowledge.NoneInForce;
                }
                else
                {
                    issues.Add($"the control device does not exist but the driver service is {ServiceStateName(service)}: the current session cannot be confirmed");
                }

                break;

            default:
                issues.Add("the driver's control device could not be read: " + (status.Error ?? ControlDeviceName(status.Device)));
                break;
        }

        // ---- Next session: the configuration the driver reads when a volume starts ----
        var configured = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        foreach (string name in _registry.GetValueNames(VolumesKey))
        {
            if (_registry.GetDword(VolumesKey, name) is { } mb)
            {
                configured[name] = mb;
            }
        }

        bool? nextAnyActive = false;
        var activeNext = new List<string>();
        foreach (string id in configured.Where(c => c.Value > 0).Select(c => c.Key))
        {
            bool? attached = FilterAttached(id);
            if (attached == true)
            {
                activeNext.Add(id);
            }
            else if (attached is null)
            {
                nextAnyActive = null;
            }
        }

        bool? filterNext = activeNext.Count > 0 ? true : nextAnyActive;

        bool? filterCurrent = session switch
        {
            SessionKnowledge.Listed => driverVolumes.Any(v => v.State == (uint)NativeVolumeState.Protected),
            SessionKnowledge.NoneInForce => false,
            _ => null,
        };

        // ---- Volumes ----
        var states = new List<VolumeProviderState>();
        foreach (string volume in volumes.Select(v => v.ToUpperInvariant()).Distinct())
        {
            states.Add(BuildVolumeState(volume, session, driverVolumes, listComplete, filterCurrent, filterNext, activeNext, configured, issues));
        }

        // ---- Overlay ----
        OverlayProviderState overlay = BuildOverlay(session, driverVolumes, filterCurrent, configured, activeNext);

        bool partial = session == SessionKnowledge.Unknown || filterNext is null || states.Any(s => s.ProtectedCurrent is null || s.ProtectedNext is null);
        return new ProviderState
        {
            ProviderId = ProviderId,
            Outcome = partial ? ProbeOutcome.Partial : ProbeOutcome.Ok,
            Source = "driver",
            FilterCurrent = filterCurrent,
            FilterNext = filterNext,
            Volumes = states,
            Overlay = overlay,
            // No file or registry exclusions exist for this provider: the confirmed answer is "none", never "unknown".
            Exclusions = new ExclusionProviderState
            {
                FilesCurrent = Array.Empty<string>(),
                FilesNext = Array.Empty<string>(),
                RegistryCurrent = Array.Empty<string>(),
                RegistryNext = Array.Empty<string>(),
                PersistDomainSecretCurrent = false,
                PersistDomainSecretNext = false,
            },
            Servicing = null,
            RestartRequired = null,
            Issues = issues,
        };
    }

    private VolumeProviderState BuildVolumeState(
        string volume,
        SessionKnowledge session,
        IReadOnlyList<NativeVolumeStatus> driverVolumes,
        bool listComplete,
        bool? filterCurrent,
        bool? filterNext,
        IReadOnlyList<string> activeNext,
        IReadOnlyDictionary<string, int> configured,
        List<string> issues)
    {
        // When nothing is protected in a session, no volume is, and the volume's device id is not needed to say so. The id is resolved
        // lazily; a failure only matters (is reported as an issue) when a verdict depends on it.
        string? instanceId = null;
        bool resolved = false;

        string? Resolve(bool needed)
        {
            if (!resolved)
            {
                resolved = true;
                VolumeDeviceResolution resolution = _devices.ResolveInstanceId(volume);
                instanceId = resolution.InstanceId;
                if (instanceId is null && needed)
                {
                    issues.Add($"{volume}: the volume device could not be resolved ({resolution.Error})");
                }
            }

            return instanceId;
        }

        NativeVolumeStatus? driverEntry = null;
        bool? protectedCurrent;
        if (session == SessionKnowledge.Listed)
        {
            string? id = Resolve(needed: filterCurrent != false);
            driverEntry = id is null ? null : driverVolumes.FirstOrDefault(v => string.Equals(v.InstanceId, id, StringComparison.OrdinalIgnoreCase));
            protectedCurrent = filterCurrent == false ? false
                : id is null ? null
                : driverEntry is not null ? driverEntry.State == (uint)NativeVolumeState.Protected
                : listComplete ? false : null;
        }
        else
        {
            protectedCurrent = filterCurrent == false ? false : null;
        }

        bool? protectedNext;
        if (filterNext == false)
        {
            protectedNext = false;
        }
        else
        {
            string? id = Resolve(needed: true);
            if (id is null)
            {
                protectedNext = null;
            }
            else if (activeNext.Contains(id, StringComparer.OrdinalIgnoreCase))
            {
                protectedNext = true;
            }
            else if (configured.FirstOrDefault(c => string.Equals(c.Key, id, StringComparison.OrdinalIgnoreCase)) is { Key: not null, Value: > 0 })
            {
                // A value exists but the filter is not (or cannot be confirmed to be) in this device's UpperFilters.
                protectedNext = FilterAttached(id) == false ? false : null;
            }
            else
            {
                protectedNext = false; // no value for this volume
            }
        }

        DriverVolumeDetail? detail = null;
        if (driverEntry is not null)
        {
            detail = new DriverVolumeDetail
            {
                InstanceId = driverEntry.InstanceId,
                DriverState = driverEntry.State switch
                {
                    (uint)NativeVolumeState.Protected => "protected",
                    (uint)NativeVolumeState.ProtectionFailed => "protection_failed",
                    _ => "pass_through",
                },
                OverlayMaxMb = ToMb(driverEntry.OverlayMaxBytes),
                OverlayUsedMb = ToMb(driverEntry.OverlayUsedBytes),
                OverlayStatus = driverEntry.State == (uint)NativeVolumeState.Protected ? OverlayStatusName(LevelToStatus(driverEntry.Level)) : "unknown",
                WritesRedirected = ClampToLong(driverEntry.WritesRedirected),
                WritesFailed = ClampToLong(driverEntry.WritesFailed),
                ReadsServed = ClampToLong(driverEntry.ReadsServed),
                LastError = driverEntry.LastError != 0 ? $"0x{unchecked((uint)driverEntry.LastError):X8}" : null,
            };
        }
        else if (instanceId is not null)
        {
            detail = new DriverVolumeDetail
            {
                InstanceId = instanceId,
                DriverState = session == SessionKnowledge.Listed && listComplete ? "not_attached" : null,
            };
        }

        return new VolumeProviderState(volume, protectedCurrent, protectedNext) { Driver = detail };
    }

    /// <summary>Whether the filter is in the device's <c>UpperFilters</c>: <c>null</c> when that cannot be read.</summary>
    private bool? FilterAttached(string instanceId)
    {
        IReadOnlyList<string>? filters = _devices.GetUpperFilters(instanceId);
        return filters?.Contains(FilterName, StringComparer.OrdinalIgnoreCase);
    }

    private OverlayProviderState BuildOverlay(
        SessionKnowledge session,
        IReadOnlyList<NativeVolumeStatus> driverVolumes,
        bool? filterCurrent,
        IReadOnlyDictionary<string, int> configured,
        IReadOnlyList<string> activeNext)
    {
        int? budget = ReadSetting(BudgetValue);
        int? warning = ReadSetting(WarningValue);
        int? critical = ReadSetting(CriticalValue);

        int? currentMax = null;
        double? used = null;
        double? available = null;
        OverlayStatus? reported = null;
        OverlayType? currentType = null;
        int currentProtected = 0;

        if (session == SessionKnowledge.Listed)
        {
            var protectedVolumes = driverVolumes.Where(v => v.State == (uint)NativeVolumeState.Protected).ToList();
            currentProtected = protectedVolumes.Count;
            currentType = OverlayType.Ram;
            ulong max = 0;
            ulong usedBytes = 0;
            foreach (NativeVolumeStatus v in protectedVolumes)
            {
                max += v.OverlayMaxBytes;
                usedBytes += v.OverlayUsedBytes;
            }

            currentMax = (int)Math.Min(int.MaxValue, (long)Math.Round(max / (double)Mib));
            used = ToMb(usedBytes);
            available = Math.Max(0, ToMb(max) - ToMb(usedBytes));
            reported = protectedVolumes.Count == 0
                ? OverlayStatus.Unknown
                : protectedVolumes.Select(v => LevelToStatus(v.Level)).OrderBy(Severity).Last();
        }
        else if (session == SessionKnowledge.NoneInForce)
        {
            currentType = OverlayType.Ram;
            currentMax = 0;
            used = 0;
        }

        // Next session: the sum of the per volume values when volumes are configured, otherwise the configured shared budget.
        int nextVolumes = activeNext.Count;
        int? nextMax = nextVolumes > 0
            ? activeNext.Sum(id => configured.First(c => string.Equals(c.Key, id, StringComparison.OrdinalIgnoreCase)).Value)
            : budget;

        return new OverlayProviderState
        {
            CurrentType = currentType,
            NextType = OverlayType.Ram,
            CurrentMaxSizeMb = currentMax,
            NextMaxSizeMb = nextMax,
            ConsumptionMb = used,
            AvailableMb = available,
            WarningThresholdMb = warning,
            CriticalThresholdMb = critical,
            ReportedStatus = reported,
            IgnoreSizeInRestartCheck = filterCurrent == false && nextVolumes == 0,
        };
    }

    private static double ToMb(ulong bytes) => Math.Round(bytes / (double)Mib, 2);

    private static long ClampToLong(ulong value) => value > long.MaxValue ? long.MaxValue : (long)value;

    private static OverlayStatus LevelToStatus(uint level) => level switch
    {
        (uint)NativeOverlayLevel.Normal => OverlayStatus.Normal,
        (uint)NativeOverlayLevel.Warning => OverlayStatus.Warning,
        (uint)NativeOverlayLevel.Critical => OverlayStatus.Critical,
        (uint)NativeOverlayLevel.Exhausted => OverlayStatus.Exhausted,
        _ => OverlayStatus.Unknown,
    };

    private static int Severity(OverlayStatus status) => status switch
    {
        OverlayStatus.Normal => 0,
        OverlayStatus.Warning => 1,
        OverlayStatus.Critical => 2,
        OverlayStatus.Exhausted => 3,
        _ => -1,
    };

    private static string OverlayStatusName(OverlayStatus status) => status.ToString().ToLowerInvariant();

    // ------------------------------------------------------------------------------------------------------------
    // Configuration (next session only)
    // ------------------------------------------------------------------------------------------------------------

    /// <inheritdoc />
    public async Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        (ProviderOpResult? failure, _) = ValidateProtectTargets(protectVolumes);
        return failure ?? ProviderOpResult.Ok();
    }

    public async Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        var steps = new List<ProviderStep>();

        try
        {
            // Filter off: the thaw. Every configured volume is removed; the UpperFilters entries stay (pass-through when no value exists).
            if (request.FilterEnabled == false)
            {
                foreach (string name in _registry.GetValueNames(VolumesKey).ToList())
                {
                    _registry.DeleteValue(VolumesKey, name);
                }

                steps.Add(new ProviderStep("remove_all_volume_values", true));
                int left = _registry.GetValueNames(VolumesKey).Count;
                return left == 0
                    ? ProviderOpResult.Ok(steps)
                    : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"{left} volume configuration value(s) remain after removal.", steps);
            }

            var protect = request.VolumeProtection.Where(p => p.Value).Select(p => p.Key.ToUpperInvariant()).Distinct().ToList();
            var unprotect = request.VolumeProtection.Where(p => !p.Value).Select(p => p.Key.ToUpperInvariant()).Distinct().ToList();

            // Everything is validated before the first change.
            (ProviderOpResult? failure, Dictionary<string, string> ids) = ValidateProtectTargets(protect);
            if (failure is not null)
            {
                return failure;
            }

            var removeIds = new List<string>();
            foreach (string letter in unprotect)
            {
                if (string.Equals(letter, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase))
                {
                    continue; // never protected by this provider; there is nothing to remove, and no need to resolve it
                }

                VolumeDeviceResolution resolution = _devices.ResolveInstanceId(letter);
                if (resolution.InstanceId is null)
                {
                    return InvalidVolume(letter, "volume_not_found", $"The volume {letter} could not be resolved to a device, so its protection cannot be removed: {resolution.Error}.");
                }

                removeIds.Add(resolution.InstanceId);
            }

            // The driver must be verifiably installed BEFORE anything is attached or written: a filter entry that names a missing driver
            // keeps the volume from starting at the next boot. Install it (pnputil) if needed, re-verify, otherwise change nothing.
            bool installed = CheckInstalled().Installed;
            if (protect.Count > 0 && !installed)
            {
                ProviderOpResult install = await EnsureFeatureInstalledAsync(cancellationToken).ConfigureAwait(false);
                (installed, string stillMissing, _) = CheckInstalled();
                if (!install.Success || !installed)
                {
                    return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable,
                        "The DMS Freeze kernel driver is not installed and could not be installed, so nothing was changed: "
                        + (install.Success ? stillMissing : install.Message),
                        install.Steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "driver_not_installed" });
                }
            }

            // 1. Filter attachment: append DmsFreezeFlt to that one device's UpperFilters (never class wide, never overwriting).
            foreach ((string letter, string id) in ids)
            {
                ProviderOpResult? attach = EnsureFilterAttached(letter, id, steps);
                if (attach is not null)
                {
                    return attach;
                }
            }

            // 2. Values. Existing values of volumes this request does not mention stay; the shared budget is split over all protected volumes.
            foreach (string id in removeIds)
            {
                bool removed = _registry.DeleteValue(VolumesKey, id);
                steps.Add(new ProviderStep("remove_volume_value", true, removed ? id : id + " (was not configured)"));
            }

            var finalIds = _registry.GetValueNames(VolumesKey)
                .Where(n => _registry.GetDword(VolumesKey, n) is > 0)
                .Concat(ids.Values)
                .Distinct(StringComparer.OrdinalIgnoreCase)
                .ToList();

            // Values are written (and so the driver's Parameters key touched) only with a verified driver. Without one, only removals happen.
            IReadOnlyDictionary<string, int> split = installed ? SplitBudget(ReadBudget(), finalIds) : new Dictionary<string, int>();
            ProviderOpResult? written = WriteSplit(split, steps);
            if (written is not null)
            {
                return written;
            }

            // 3. Read back.
            foreach (string id in removeIds)
            {
                if (_registry.GetDword(VolumesKey, id) is not null)
                {
                    return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The configuration value of {id} is still present after removal.", steps);
                }
            }

            foreach ((string id, int mb) in split)
            {
                if (_registry.GetDword(VolumesKey, id) != mb)
                {
                    return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The configuration value of {id} did not read back as {mb} MiB.", steps);
                }
            }

            steps.Add(new ProviderStep("read_back", true));
            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            return ProviderOpResult.Fail(ErrorCodes.NotElevated, "The driver configuration could not be written (administrator rights are needed): " + ex.Message, steps);
        }
        catch (IOException ex)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The driver configuration could not be written: " + ex.Message, steps);
        }
    }

    public async Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);

        if (request.Type == OverlayType.Disk)
        {
            return Refuse("overlay_type_not_supported", "The native provider supports only a RAM overlay (a disk overlay is not part of Phase 5).", null);
        }

        var steps = new List<ProviderStep>();
        try
        {
            var activeIds = _registry.GetValueNames(VolumesKey).Where(n => _registry.GetDword(VolumesKey, n) is > 0).ToList();

            if (request.MaxSizeMb is { } budget)
            {
                int volumes = Math.Max(1, activeIds.Count);
                if (budget > (long)MaxVolumeOverlayMb * volumes)
                {
                    return Refuse("overlay_size_out_of_range",
                        $"The shared overlay budget of {budget} MB exceeds {MaxVolumeOverlayMb} MB per protected volume ({volumes} volume(s)).",
                        new Dictionary<string, object?> { ["max_size_mb"] = budget, ["per_volume_limit_mb"] = MaxVolumeOverlayMb, ["volumes"] = volumes });
                }

                if (activeIds.Count > 0 && budget < (long)MinVolumeOverlayMb * activeIds.Count)
                {
                    return Refuse("overlay_size_out_of_range",
                        $"The shared overlay budget of {budget} MB is below {MinVolumeOverlayMb} MB per protected volume ({activeIds.Count} volume(s)).",
                        new Dictionary<string, object?> { ["max_size_mb"] = budget, ["per_volume_minimum_mb"] = MinVolumeOverlayMb, ["volumes"] = activeIds.Count });
                }

                _registry.SetValue(EngineSettingsKey, BudgetValue, budget, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_budget", true, $"{budget} MB"));

                // Volumes that are already configured get the new split (the driver reads it when each volume starts).
                if (activeIds.Count > 0 && CheckInstalled().Installed)
                {
                    ProviderOpResult? written = WriteSplit(SplitBudget(budget, activeIds), steps);
                    if (written is not null)
                    {
                        return written;
                    }
                }
            }

            if (request.WarningThresholdMb is { } warning)
            {
                _registry.SetValue(EngineSettingsKey, WarningValue, warning, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_warning_threshold", true, $"{warning} MB"));
            }

            if (request.CriticalThresholdMb is { } critical)
            {
                _registry.SetValue(EngineSettingsKey, CriticalValue, critical, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_critical_threshold", true, $"{critical} MB"));
            }

            if (request.MaxSizeMb is { } expected && _registry.GetDword(EngineSettingsKey, BudgetValue) != expected)
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "The overlay budget did not read back.", steps);
            }

            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            return ProviderOpResult.Fail(ErrorCodes.NotElevated, "The overlay settings could not be written (administrator rights are needed): " + ex.Message, steps);
        }
        catch (IOException ex)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The overlay settings could not be written: " + ex.Message, steps);
        }
    }

    /// <summary>An engine setting: the engine's own key first, the 0.2.0 location (the driver's Parameters key) as a read-only fallback.</summary>
    private int? ReadSetting(string name) => _registry.GetDword(EngineSettingsKey, name) ?? _registry.GetDword(ParametersKey, name);

    private int ReadBudget() => ReadSetting(BudgetValue) is { } stored and > 0 ? stored : DefaultBudgetMb;

    /// <summary>
    /// Splits the shared budget evenly over the volumes (the first <c>budget % n</c> volumes in id order get one MiB more, so the sum is the budget),
    /// each clamped to the driver's 16..16384 MiB range.
    /// </summary>
    public static IReadOnlyDictionary<string, int> SplitBudget(int budgetMb, IReadOnlyCollection<string> instanceIds)
    {
        var result = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        if (instanceIds.Count == 0)
        {
            return result;
        }

        int n = instanceIds.Count;
        int baseMb = budgetMb / n;
        int remainder = budgetMb % n;
        int index = 0;
        foreach (string id in instanceIds.OrderBy(i => i, StringComparer.OrdinalIgnoreCase))
        {
            int mb = baseMb + (index < remainder ? 1 : 0);
            result[id] = Math.Clamp(mb, MinVolumeOverlayMb, MaxVolumeOverlayMb);
            index++;
        }

        return result;
    }

    private ProviderOpResult? WriteSplit(IReadOnlyDictionary<string, int> split, List<ProviderStep> steps)
    {
        foreach ((string id, int mb) in split)
        {
            _registry.SetValue(VolumesKey, id, mb, RegistryValueType.DWord);
            steps.Add(new ProviderStep("write_volume_value", true, $"{id} = {mb} MiB"));
        }

        foreach ((string id, int mb) in split)
        {
            if (_registry.GetDword(VolumesKey, id) != mb)
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The configuration value of {id} did not read back as {mb} MiB.", steps);
            }
        }

        return null;
    }

    private ProviderOpResult? EnsureFilterAttached(string letter, string instanceId, List<ProviderStep> steps)
    {
        IReadOnlyList<string>? filters = _devices.GetUpperFilters(instanceId);
        if (filters is null)
        {
            return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, $"The UpperFilters of {letter} ({instanceId}) could not be read, so the filter was not attached.", steps);
        }

        if (filters.Contains(FilterName, StringComparer.OrdinalIgnoreCase))
        {
            steps.Add(new ProviderStep("filter_attached", true, $"{letter}: already in UpperFilters"));
            return null;
        }

        // Append only: the other filters of this device are preserved, in order.
        string? error = _devices.SetUpperFilters(instanceId, filters.Append(FilterName).ToList());
        if (error is not null)
        {
            return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, $"The filter could not be attached to {letter}: {error}", steps);
        }

        IReadOnlyList<string>? after = _devices.GetUpperFilters(instanceId);
        bool good = after is not null
            && after.Contains(FilterName, StringComparer.OrdinalIgnoreCase)
            && filters.All(f => after.Contains(f, StringComparer.OrdinalIgnoreCase));
        steps.Add(new ProviderStep("filter_attached", good, $"{letter}: UpperFilters = {(after is null ? "unreadable" : string.Join(", ", after))}"));
        return good
            ? null
            : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"UpperFilters of {letter} did not read back with {FilterName} appended.", steps);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Validation of the volumes to protect
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Refuses the system volume and any volume with a paging file or crash dump target, and resolves the rest to device instance ids.
    /// Returns the first failure, or the letter to instance id map.
    /// </summary>
    private (ProviderOpResult? Failure, Dictionary<string, string> Ids) ValidateProtectTargets(IEnumerable<string> letters)
    {
        var ids = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (string letter in letters.Select(l => l.ToUpperInvariant()).Distinct())
        {
            if (string.Equals(letter, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase))
            {
                return (InvalidVolume(letter, "system_volume_not_supported",
                    $"The native provider cannot protect the system volume {letter} (Phase 5 protects secondary volumes only: the filter would have to load at boot and the system volume holds the paging file and the crash dump target)."), ids);
            }

            string? paging = FindPagingOrDumpEvidence(letter);
            if (paging is not null)
            {
                return (InvalidVolume(letter, "paging_or_dump_on_volume",
                    $"The volume {letter} holds a paging file, hibernation file or crash dump target ({paging}) and cannot be protected."), ids);
            }

            VolumeDeviceResolution resolution = _devices.ResolveInstanceId(letter);
            if (resolution.InstanceId is null)
            {
                return (InvalidVolume(letter, "volume_not_found", $"The volume {letter} could not be resolved to a volume device: {resolution.Error}."), ids);
            }

            ids[letter] = resolution.InstanceId;
        }

        return (null, ids);
    }

    private static ProviderOpResult InvalidVolume(string letter, string reason, string message) =>
        Refuse(reason, message, new Dictionary<string, object?> { ["volume"] = letter });

    private static ProviderOpResult Refuse(string reason, string message, IReadOnlyDictionary<string, object?>? extra)
    {
        var details = new Dictionary<string, object?> { ["reason"] = reason };
        if (extra is not null)
        {
            foreach (var pair in extra)
            {
                details[pair.Key] = pair.Value;
            }
        }

        return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, message).WithDetails(details);
    }

    /// <summary>
    /// Evidence that <paramref name="letter"/> holds a paging file or crash dump target, or <c>null</c>. Read only: the PagingFiles and
    /// CrashControl registry values, plus the existence of <c>pagefile.sys</c>, <c>swapfile.sys</c> and <c>hiberfil.sys</c> in the volume root.
    /// A system managed paging file (<c>?:</c>) is attributed to the system drive, which is never protected anyway.
    /// </summary>
    private string? FindPagingOrDumpEvidence(string letter)
    {
        if (_registry.GetValue(MemoryManagementKey, "PagingFiles") is string[] paging)
        {
            foreach (string entry in paging)
            {
                if (DriveOf(entry) is { } drive && string.Equals(drive, letter, StringComparison.OrdinalIgnoreCase))
                {
                    return "paging file configured: " + entry.Trim();
                }
            }
        }
        else if (_registry.GetValue(MemoryManagementKey, "PagingFiles") is string single && DriveOf(single) is { } one
            && string.Equals(one, letter, StringComparison.OrdinalIgnoreCase))
        {
            return "paging file configured: " + single.Trim();
        }

        int? dumpMode = _registry.GetDword(CrashControlKey, "CrashDumpEnabled");
        if (dumpMode != 0)
        {
            foreach (string name in new[] { "DedicatedDumpFile", "DumpFile" })
            {
                string? path = _registry.GetString(CrashControlKey, name);
                string? drive = path is null ? null : DriveOf(ExpandSystemRoot(path));
                if (drive is not null && string.Equals(drive, letter, StringComparison.OrdinalIgnoreCase))
                {
                    return $"crash dump target ({name}): {path}";
                }
            }
        }

        if (_fileSystem is not null)
        {
            foreach (string file in new[] { "pagefile.sys", "swapfile.sys", "hiberfil.sys" })
            {
                if (_fileSystem.FileExists(letter + "\\" + file))
                {
                    return $"{letter}\\{file} exists";
                }
            }
        }

        return null;
    }

    private string ExpandSystemRoot(string path) =>
        path.Replace("%SystemRoot%", _platform.WindowsDirectory, StringComparison.OrdinalIgnoreCase)
            .Replace("%windir%", _platform.WindowsDirectory, StringComparison.OrdinalIgnoreCase);

    /// <summary>The drive letter of a path such as <c>D:\pagefile.sys 1024 2048</c>, <c>\??\D:\x</c>; the system drive for <c>?:</c>; else <c>null</c>.</summary>
    private string? DriveOf(string entry)
    {
        string text = entry.Trim();
        if (text.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            text = text[4..];
        }

        if (text.Length >= 2 && text[1] == ':')
        {
            if (text[0] == '?')
            {
                return _platform.SystemDrive.ToUpperInvariant();
            }

            if (char.IsAsciiLetter(text[0]))
            {
                return char.ToUpperInvariant(text[0]) + ":";
            }
        }

        return null;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Unsupported operations
    // ------------------------------------------------------------------------------------------------------------

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        NotSupported("file and registry exclusions");

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) =>
        NotSupported("file and registry exclusions");

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken) => NotSupported("committing a file from the overlay");

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken) =>
        NotSupported("committing a registry key from the overlay");

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken) => NotSupported("a servicing mode");

    /// <summary>The overlay lives in RAM and is discarded by any restart, so the normal restart path is the safe one.</summary>
    public Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken) =>
        NotSupported("a provider restart (a RAM overlay is discarded by any restart; the normal restart path is used)");

    private static Task<ProviderOpResult> NotSupported(string what) =>
        Task.FromResult(ProviderOpResult.Unavailable(ProviderId,
            $"{what} is not supported by the native provider (a block level RAM overlay cannot offer it)"));

    // ------------------------------------------------------------------------------------------------------------
    // Driver installation
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Installs the driver package bundled with the engine (<c>pnputil /add-driver DmsFreezeFlt.inf /install</c>), which creates the
    /// <c>DmsFreezeFlt</c> service. Does nothing when the service already exists. It does NOT attach the filter to any volume.
    /// </summary>
    public async Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken)
    {
        if (CheckInstalled().Installed)
        {
            return ProviderOpResult.Ok(new[] { new ProviderStep("driver_service", true, "already installed (service known to the SCM, kernel driver, binary present)") });
        }

        string? directory = ResolvePackageDirectory();
        if (!PackageBundled(directory) || directory is null)
        {
            return ProviderOpResult.Unavailable(ProviderId, "the driver is not installed and no driver package is bundled with this engine installation");
        }

        if (_runner is null)
        {
            return ProviderOpResult.Unavailable(ProviderId, "the driver cannot be installed from this context (no process runner)");
        }

        if (ReadTestSigning() == false)
        {
            return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable,
                "The bundled driver is test-signed and this computer is not started with test signing, so Windows would refuse to load it. "
                + "The engine never changes boot settings; enable test signing (development machines only) and apply the configuration again.");
        }

        string inf = Path.Combine(directory, DriverInfName);
        string pnputil = Path.Combine(_platform.SystemDirectory, "pnputil.exe");
        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(pnputil, ["/add-driver", inf, "/install"], TimeSpan.FromMinutes(2)), cancellationToken).ConfigureAwait(false);

        // 3010 = ERROR_SUCCESS_REBOOT_REQUIRED: the package is installed.
        bool installed = result.Started && !result.TimedOut && result.ExitCode is 0 or 3010;
        var steps = new List<ProviderStep>
        {
            new("pnputil_add_driver", installed, installed ? null : Tail(result.StandardOutput + " " + result.StandardError + " " + result.StartError)),
        };
        if (!installed)
        {
            return ProviderOpResult.Fail(ErrorCodes.InstallFailed,
                $"pnputil could not install the driver package (exit code {result.ExitCode}{(result.TimedOut ? ", timed out" : string.Empty)}): "
                + Tail(result.StandardOutput + " " + result.StandardError + " " + result.StartError), steps);
        }

        (bool nowInstalled, string whyNot, _) = CheckInstalled();
        if (!nowInstalled)
        {
            return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "pnputil reported success but the driver is not installed: " + whyNot + ".", steps);
        }

        return ProviderOpResult.Ok(steps);
    }

    private static string Tail(string text)
    {
        string flat = string.Join(' ', text.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries));
        return flat.Length <= 400 ? flat : flat[^400..];
    }
}
