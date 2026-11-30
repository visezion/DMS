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

    /// <summary>The machine restarted: the driver loads and attaches to every volume whose UpperFilters list it, protecting those with a value.</summary>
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

            int? mb = registry.GetValue(NativeProtectionProvider.VolumesKey, id) is int value ? value : null;
            Volumes.Add(mb is > 0
                ? Volume(id, NativeVolumeState.Protected, (ulong)mb.Value)
                : Volume(id, NativeVolumeState.PassThrough));
        }

        Device = Volumes.Count > 0 ? NativeControlDevice.Open : NativeControlDevice.Absent;
        Service = Volumes.Count > 0 ? NativeServiceState.Running : NativeServiceState.Stopped;
        Status = StatusOf(2, 2, (uint)Volumes.Count);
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
