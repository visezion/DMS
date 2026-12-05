using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>The collaborators of protocol 3 (the persistent area, virtual disks, the state migration). Real in production, fakes in tests.</summary>
public sealed class NativePersistenceServices
{
    public NativePersistenceServices(IPersistentAreaFiles files, IVirtualDiskService disks, IStateDirectoryOps directories, string engineRoot)
    {
        Files = files;
        Disks = disks;
        Directories = directories;
        EngineRoot = engineRoot;
    }

    public IPersistentAreaFiles Files { get; }

    public IVirtualDiskService Disks { get; }

    public IStateDirectoryOps Directories { get; }

    /// <summary>The engine's data root, whose four directories move into the state space.</summary>
    public string EngineRoot { get; }

    /// <summary>How long the state space gets to appear after it was attached (tests shorten it).</summary>
    public TimeSpan? MountWait { get; init; }

    public TimeSpan? MountPoll { get; init; }
}

/// <summary>The protocol and capability mask of the driver, and where the engine learned them.</summary>
public sealed record DriverCaps(uint Protocol, uint Mask, string Source)
{
    public bool Has(uint capability) => Protocol >= NativeDriverProtocol.ProtocolVersion && (Mask & capability) == capability;
}

/// <summary>
/// The native (kernel driver) provider: <c>DmsFreezeFlt.sys</c>, a volume filter that redirects writes of a protected volume into a
/// RAM overlay that is discarded when the volume stops (freeze/driver, protocol 2) and, with protocol 3 (PHASE6_DESIGN.md), the system volume, a
/// disk overlay and persistent spaces for volumes that carry a layout.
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
public sealed partial class NativeProtectionProvider : IProtectionProvider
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

    /// <summary>The overlay type the engine configured (<c>ram</c> or <c>disk</c>), a REG_SZ in <see cref="EngineSettingsKey"/>.</summary>
    public const string OverlayTypeValue = "EngineOverlayType";

    /// <summary>The last protocol and capability mask read from the control device (or from the bundled package at install): the control device does not exist before a volume is filtered.</summary>
    public const string DriverProtocolValue = "DriverProtocol";

    public const string DriverCapabilitiesValue = "DriverCapabilities";

    /// <summary>Volumes whose layout was removed and whose control and overlay files wait for the next start (REG_MULTI_SZ of drive letters).</summary>
    public const string PendingFileRemovalValue = "PendingFileRemoval";

    /// <summary>Largest and smallest disk overlay (MiB).</summary>
    public const int MaxDiskOverlayMb = 1_048_576;

    public const int MinDiskOverlayMb = 256;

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
    private readonly NativePersistenceServices? _persistence;
    private readonly PersistentAreaProvisioner? _provisioner;
    private readonly SystemVolumePreparer? _preparer;
    private readonly StateSpaceManager? _stateSpace;
    private readonly Dictionary<string, LayoutVerification> _verifications = new(StringComparer.OrdinalIgnoreCase);
    private StateSpaceInfo? _stateSpaceInfo;
    private DriverCaps? _caps;
    private (SystemVolumeReadiness Value, long At)? _readinessCache;

    public NativeProtectionProvider(
        IRegistryAccess registry,
        IPlatform platform,
        INativeDriverClient? client = null,
        IVolumeDeviceAccess? devices = null,
        IProcessRunner? runner = null,
        IFileSystem? fileSystem = null,
        string? driverPackageDirectory = null,
        NativePersistenceServices? persistence = null)
    {
        _registry = registry;
        _platform = platform;
        _client = client ?? new UnavailableNativeDriverClient();
        _devices = devices ?? new UnavailableVolumeDeviceAccess();
        _runner = runner;
        _fileSystem = fileSystem;
        _driverPackageDirectory = driverPackageDirectory;
        _persistence = persistence;
        if (persistence is not null)
        {
            _provisioner = new PersistentAreaProvisioner(persistence.Files, persistence.Disks, registry);
            _stateSpace = new StateSpaceManager(
                registry, persistence.Disks, persistence.Files, persistence.Directories, platform, persistence.EngineRoot, persistence.MountWait, persistence.MountPoll);
            if (runner is not null)
            {
                _preparer = new SystemVolumePreparer(registry, runner, platform, persistence.Files);
            }
        }
    }

    /// <summary>The production provider: real control device client and Device Manager access.</summary>
    /// <param name="driverPackageDirectory">The engine's <c>driver</c> directory; <c>null</c> derives it from the engine service's image path.</param>
    /// <param name="security">The ACL helper for the persistent area; the read-only probe passes <c>null</c> (it never creates anything).</param>
    /// <param name="engineRoot">The engine's data root (state, events, logs, secrets); <c>null</c> is <c>&lt;ProgramData&gt;\DMS\Freeze</c>.</param>
    public static NativeProtectionProvider CreateDefault(
        IRegistryAccess registry, IPlatform platform, IProcessRunner runner, IFileSystem fileSystem, string? driverPackageDirectory = null,
        IFileSecurity? security = null, string? engineRoot = null) =>
        new(registry, platform, new WindowsNativeDriverClient(), new WindowsVolumeDeviceAccess(), runner, fileSystem, driverPackageDirectory,
            new NativePersistenceServices(
                new WindowsPersistentAreaFiles(security ?? new NullFileSecurity()),
                new WindowsVirtualDiskService(runner, platform),
                new WindowsStateDirectoryOps(runner, platform),
                engineRoot ?? Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze")));

    /// <summary>The state space (attached by the service before the engine opens its state).</summary>
    public StateSpaceManager? StateSpace => _stateSpace;

    /// <summary>The service calls this with the outcome of <see cref="StateSpaceManager.BootstrapAsync"/> so the provider can report it.</summary>
    public void SetStateSpaceInfo(StateSpaceInfo info) => _stateSpaceInfo = info;

    public string Id => ProviderId;

    public bool SupportsExclusions => false;

    public bool SupportsPersistentSpaces => _provisioner is not null;

    /// <summary>The engine's data on the system volume is kept durable by the state space when the driver can protect that volume.</summary>
    public bool CanPersistEngineData(string path) =>
        _provisioner is not null && path.Length >= 2 && string.Equals(path[..2], _platform.SystemDrive, StringComparison.OrdinalIgnoreCase)
        && CachedCaps() is { } caps && caps.Has(NativeDriverProtocol.CapSystemVolume | NativeDriverProtocol.CapsForLayout);

    /// <summary>
    /// A legacy (RAM) volume reads its overlay size when it starts, so the size can change while frozen. A volume with a layout keeps its overlay
    /// in a file and its layout in the registry of a volume that may itself be frozen: that can only change while thawed.
    /// </summary>
    public bool OverlayChangeNeedsFilterOff => _registry.GetValueNames(PersistentAreaProvisioner.LayoutKey).Count > 0;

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
            ["boot_start"] = ReadBootStart(),
            ["overlay_types"] = new[] { "ram" },
            ["state_space"] = StateSpaceDetails(),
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
                RememberCapabilities(status);
                if (!ProtocolAccepted(status))
                {
                    details["expected_protocol_version"] = (int)NativeDriverProtocol.ProtocolVersion;
                    details["error"] = $"the loaded driver speaks protocol {status.ProtocolVersion}"
                        + (status.HasRamOverlay ? string.Empty : " without the RAM overlay capability")
                        + $"; this engine needs protocol {NativeDriverProtocol.MinProtocolVersion} to {NativeDriverProtocol.ProtocolVersion} with a RAM overlay";
                    return new ProviderCapability(ProviderId, false, ProviderReason.DriverVersionMismatch, details);
                }

                await AddProtocol3DetailsAsync(details, cancellationToken).ConfigureAwait(false);
                return Available(details);

            case NativeControlDevice.Absent:
                // The control device exists only while at least one volume is filtered: with the service key present this is the normal
                // state before the first protected volume starts. The provider can configure the next session.
                details["service_state"] = ServiceStateName(_client.QueryServiceState());
                details["note"] = "the control device does not exist: no volume is filtered in this session";
                if (CachedCaps() is { } cached)
                {
                    details["capabilities"] = CapabilityNames(cached.Mask);
                    details["capabilities_source"] = cached.Source;
                    details["protocol_version"] = (int)cached.Protocol;
                }

                await AddProtocol3DetailsAsync(details, cancellationToken).ConfigureAwait(false);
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

    private static readonly (uint Flag, string Name)[] CapabilityTable =
    [
        (NativeDriverProtocol.CapPassThroughOnly, "pass_through_only"),
        (NativeDriverProtocol.CapRamOverlay, "ram_overlay"),
        (NativeDriverProtocol.CapDiskOverlay, "disk_overlay"),
        (NativeDriverProtocol.CapSystemVolume, "system_volume"),
        (NativeDriverProtocol.CapPassThroughRanges, "pass_through_ranges"),
        (NativeDriverProtocol.CapControlBlock, "control_block"),
        (NativeDriverProtocol.CapOverlayEncryption, "overlay_encryption"),
    ];

    private static string[] CapabilityNames(uint capabilities) =>
        CapabilityTable.Where(c => (capabilities & c.Flag) != 0).Select(c => c.Name).ToArray();

    /// <summary>The capability mask of a list of names (<c>driver.json</c> of the release); unknown names are ignored.</summary>
    public static uint CapabilityMask(IEnumerable<string> names)
    {
        uint mask = 0;
        foreach (string name in names)
        {
            foreach ((uint flag, string known) in CapabilityTable)
            {
                if (string.Equals(known, name, StringComparison.OrdinalIgnoreCase))
                {
                    mask |= flag;
                }
            }
        }

        return mask;
    }

    /// <summary>A driver of protocol 2 or 3 that can protect with a RAM overlay.</summary>
    private static bool ProtocolAccepted(NativeDriverStatus status) =>
        status.ProtocolVersion is >= NativeDriverProtocol.MinProtocolVersion and <= NativeDriverProtocol.ProtocolVersion && status.HasRamOverlay;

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

        // The driver just installed is the bundled one: its capabilities are known before its control device exists.
        RecordBundledCapabilities(directory);

        return ProviderOpResult.Ok(steps);
    }

    private static string Tail(string text)
    {
        string flat = string.Join(' ', text.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries));
        return flat.Length <= 400 ? flat : flat[^400..];
    }
}
