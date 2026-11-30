using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// A scripted driver control client. Nothing here touches the real driver. <see cref="Reboot"/> rebuilds what a running driver would
/// report from the fake registry's <c>Parameters\Volumes</c> values and the fake devices' <c>UpperFilters</c> (the same inputs the real
/// driver reads when a volume starts).
/// </summary>
public sealed class FakeNativeDriverClient : INativeDriverClient
{
    public NativeControlDevice Device { get; set; } = NativeControlDevice.Absent;

    public NativeServiceState Service { get; set; } = NativeServiceState.Stopped;

    public NativeDriverStatus Status { get; set; } = StatusOf(2, 2, 0);

    public List<NativeVolumeStatus> Volumes { get; set; } = new();

    public string? Error { get; set; } = "scripted failure";

    public bool VolumesFail { get; set; }

    public int StatusCalls { get; private set; }

    /// <summary>Every SET_NEXT_STATE the engine sent.</summary>
    public List<NativeNextState> NextStateCalls { get; } = new();

    /// <summary>When set, SET_NEXT_STATE fails with this text.</summary>
    public string? SetNextStateError { get; set; }

    /// <summary>The driver of this fake speaks protocol 3 after <see cref="Reboot"/> (layouts, control blocks); false is a protocol 2 driver.</summary>
    public bool Protocol3 { get; set; }

    /// <summary>The version string a protocol 3 driver reports after <see cref="Reboot"/>.</summary>
    public string DriverVersion { get; set; } = "0.3.0-phase6";

    /// <summary>Capability mask a protocol 3 driver reports after <see cref="Reboot"/>: RAM, disk, system volume, pass-through ranges, control block, overlay encryption.</summary>
    public uint DriverCapabilities { get; set; } = 0x7E;

    private FakeRegistry? _registry;
    private FakeVolumeDeviceAccess? _devices;
    private FakePersistentAreaFiles? _files;

    /// <summary>Gives the fake the world the real driver reads: the registry, the devices and the control files (for protocol 3).</summary>
    public FakeNativeDriverClient InWorld(FakeRegistry registry, FakeVolumeDeviceAccess devices, FakePersistentAreaFiles files)
    {
        _registry = registry;
        _devices = devices;
        _files = files;
        return this;
    }

    private string? LetterOf(string instanceId) =>
        _devices?.Letters.FirstOrDefault(kv => string.Equals(kv.Value, instanceId, StringComparison.OrdinalIgnoreCase)).Key;

    public Task<NativeDriverReply<NativeVolumeStatus>> SetNextStateAsync(NativeNextState request, CancellationToken cancellationToken)
    {
        NextStateCalls.Add(request);
        if (Device != NativeControlDevice.Open)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(Device, Error ?? "failed"));
        }

        if (SetNextStateError is not null)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, SetNextStateError));
        }

        int index = Volumes.FindIndex(v => string.Equals(v.InstanceId, request.InstanceId, StringComparison.OrdinalIgnoreCase));
        if (index < 0)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, "STATUS_NOT_FOUND"));
        }

        if (!Volumes[index].HasControlBlock)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, "STATUS_INVALID_DEVICE_STATE"));
        }

        // The driver commits the control block: the inactive slot, sequence + 1, generation as it is.
        if (_files is not null && LetterOf(request.InstanceId) is { } letter)
        {
            string path = PersistentAreaPaths.Control(letter);
            byte[] region = _files.ReadAt(path, 0, ControlBlock.RegionSize);
            var current = ControlBlock.Read(region);
            (int offset, byte[] slot) = ControlBlock.NextCommit(region, new ControlState(request.Mode, request.ThawRestarts, current?.State.Generation ?? 0, request.Flags));
            _files.WriteAt(path, offset, slot);
        }

        NativeVolumeStatus updated = Volumes[index] with { NextMode = request.Mode, ThawRestartsRemaining = request.ThawRestarts };
        Volumes[index] = updated;
        return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Ok(updated));
    }

    public static NativeDriverStatus StatusOf(uint protocol, uint capabilities, uint attached, uint failures = 0, string version = "0.2.0-phase5") =>
        new(NativeDriverProtocol.DriverStatusSize, protocol, capabilities, attached, failures, 0, 0, 0, version);

    public static NativeVolumeStatus Volume(
        string instanceId, NativeVolumeState state, ulong maxMb = 0, ulong usedMb = 0, NativeOverlayLevel level = NativeOverlayLevel.Normal, int lastError = 0) =>
        new(instanceId, (uint)state, (uint)level, lastError, 512, 100UL << 30, maxMb << 20, usedMb << 20, 10, 1, 20);

    public Task<NativeDriverReply<NativeDriverStatus>> GetStatusAsync(CancellationToken cancellationToken)
    {
        StatusCalls++;
        return Task.FromResult(Device == NativeControlDevice.Open
            ? NativeDriverReply<NativeDriverStatus>.Ok(Status)
            : NativeDriverReply<NativeDriverStatus>.Failed(Device, Error ?? "failed"));
    }

    public Task<NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>> GetVolumesAsync(CancellationToken cancellationToken) =>
        Task.FromResult(Device == NativeControlDevice.Open && !VolumesFail
            ? NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Ok(Volumes)
            : NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Failed(
                Device == NativeControlDevice.Open ? NativeControlDevice.Error : Device, Error ?? "failed"));

    public NativeServiceState QueryServiceState() => Service;

    /// <summary>What the SCM reports for the service type (1 = kernel driver) and its binary path.</summary>
    public uint ServiceType { get; set; } = 1;

    public string? ImagePath { get; set; } = @"\SystemRoot\System32\drivers\DmsFreezeFlt.sys";

    public NativeServiceInfo QueryServiceInfo() =>
        new(Service, Service == NativeServiceState.NotInstalled ? null : ServiceType, Service == NativeServiceState.NotInstalled ? null : ImagePath);

    /// <summary>
    /// The machine restarted: the driver loads and attaches to every volume whose UpperFilters list it. A volume with a valid layout (protocol 3) is
    /// run from its control block: the driver reads it, decides the session, commits the boot transition (N - 1 for thawed restarts, generation + 1)
    /// and reports the next mode; any other volume with a value is protected with a RAM overlay.
    /// </summary>
    public void Reboot(FakeRegistry registry, FakeVolumeDeviceAccess devices)
    {
        Volumes = new List<NativeVolumeStatus>();
        foreach ((string letter, string id) in devices.Letters)
        {
            IReadOnlyList<string>? filters = devices.GetUpperFilters(id);
            if (filters is null || !filters.Contains(NativeProtectionProvider.FilterName, StringComparer.OrdinalIgnoreCase))
            {
                continue;
            }

            if (Protocol3 && _files is not null
                && registry.GetValue(NativeProtectionProvider.ParametersKey + @"\Layout", id) is byte[] blob
                && NativeLayout.TryParse(blob, out NativeLayout? layout, out _))
            {
                Volumes.Add(BootLayoutVolume(letter, id, layout!));
                continue;
            }

            int? mb = registry.GetValue(NativeProtectionProvider.VolumesKey, id) is int value ? value : null;
            NativeVolumeStatus legacy = mb is > 0
                ? Volume(id, NativeVolumeState.Protected, (ulong)mb.Value)
                : Volume(id, NativeVolumeState.PassThrough);
            Volumes.Add(Protocol3 ? legacy with { Protocol3 = true, OverlayType = mb is > 0 ? 1u : 0u, ControlStatus = 3 } : legacy);
        }

        Device = Volumes.Count > 0 ? NativeControlDevice.Open : NativeControlDevice.Absent;
        Service = Volumes.Count > 0 ? NativeServiceState.Running : NativeServiceState.Stopped;
        Status = Protocol3 ? StatusOf(3, DriverCapabilities, (uint)Volumes.Count, version: DriverVersion) : StatusOf(2, 2, (uint)Volumes.Count);
    }

    private NativeVolumeStatus BootLayoutVolume(string letter, string id, NativeLayout layout)
    {
        string path = PersistentAreaPaths.Control(letter);
        byte[] region = _files!.ReadAt(path, 0, ControlBlock.RegionSize);
        var read = ControlBlock.Read(region);
        ControlState state = read?.State ?? ControlState.FailSafe;

        // dmsfz_ctl_boot_transition
        (uint session, ControlState next) = state.Mode switch
        {
            ControlState.ModeThawed => (2u, state),
            ControlState.ModeThawedRestarts when state.ThawRestartsRemaining >= 1 =>
                state.ThawRestartsRemaining - 1 == 0
                    ? (3u, new ControlState(ControlState.ModeFrozen, 0, state.Generation, state.Flags))
                    : (3u, state with { ThawRestartsRemaining = state.ThawRestartsRemaining - 1 }),
            _ => (1u, state),
        };
        next = next with { Generation = state.Generation + 1 };
        (int offset, byte[] slot) = ControlBlock.NextCommit(region, next);
        _files.WriteAt(path, offset, slot);

        bool frozen = session == 1;
        uint flags = NativeDriverProtocol.VolFlagLayoutPresent
            | (layout.IsSystemVolume ? NativeDriverProtocol.VolFlagSystemVolume | NativeDriverProtocol.VolFlagBootVolume : 0)
            | (layout.IsDiskOverlay ? NativeDriverProtocol.VolFlagOverlayEncrypted : 0)
            | (read is null ? NativeDriverProtocol.VolFlagControlFailSafe : 0);
        NativeVolumeStatus volume = frozen
            ? Volume(id, NativeVolumeState.Protected, layout.OverlayMb)
            : Volume(id, NativeVolumeState.PassThrough);
        return volume with
        {
            Protocol3 = true,
            OverlayType = layout.OverlayType,
            Flags = flags,
            SessionMode = session,
            NextMode = next.Mode,
            ThawRestartsRemaining = next.ThawRestartsRemaining,
            ControlStatus = read is null ? 1u : 0u,
            Generation = next.Generation,
            PassThroughBytes = layout.PassThroughBytes,
        };
    }
}

/// <summary>An in-memory Device Manager: drive letters, instance ids and UpperFilters. No CfgMgr call is made.</summary>
public sealed class FakeVolumeDeviceAccess : IVolumeDeviceAccess
{
    public const string SystemId = @"STORAGE\VOLUME\{00000000-0000-0000-0000-000000000001}#0000000000100000";
    public const string DataId = @"STORAGE\VOLUME\{00000000-0000-0000-0000-000000000002}#0000000004E00000";
    public const string SecondId = @"STORAGE\VOLUME\{00000000-0000-0000-0000-000000000003}#0000000009C00000";

    public Dictionary<string, string> Letters { get; } = new(StringComparer.OrdinalIgnoreCase)
    {
        ["C:"] = SystemId,
        ["D:"] = DataId,
        ["E:"] = SecondId,
    };

    public Dictionary<string, List<string>> UpperFilters { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Writes { get; } = new();

    public string? SetError { get; set; }

    public bool ReadFails { get; set; }

    public string? SetsButDoesNotStick { get; set; }

    public IReadOnlyList<string>? ListVolumeInstanceIds() =>
        ReadFails ? null : Letters.Values.Concat(UpperFilters.Keys).Distinct(StringComparer.OrdinalIgnoreCase).ToList();

    public VolumeDeviceResolution ResolveInstanceId(string driveLetter) =>
        Letters.TryGetValue(driveLetter.TrimEnd('\\'), out string? id)
            ? VolumeDeviceResolution.Found(id)
            : VolumeDeviceResolution.Failed($"no volume is mounted at {driveLetter}");

    public IReadOnlyList<string>? GetUpperFilters(string instanceId) =>
        ReadFails ? null : UpperFilters.TryGetValue(instanceId, out List<string>? list) ? list.ToList() : new List<string>();

    public string? SetUpperFilters(string instanceId, IReadOnlyList<string> filters)
    {
        if (SetError is not null)
        {
            return SetError;
        }

        Writes.Add($"{instanceId} <- {string.Join(",", filters)}");
        if (SetsButDoesNotStick != instanceId)
        {
            UpperFilters[instanceId] = filters.ToList();
        }

        return null;
    }
}
