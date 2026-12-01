using Dms.Freeze.Core.Providers.Vhdx;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// An in-memory <see cref="IBootConfigurationStore"/> with the same contract as the real one (every mutation is visible in the next read; an
/// unknown entry is an error text) and failure injection: <see cref="FailNext"/> makes the next mutating call return an error, and
/// <see cref="IgnoreWrites"/> makes mutations report success without changing anything (so a caller's own readback is what catches it).
/// </summary>
public sealed class FakeBootConfigurationStore : IBootConfigurationStore
{
    private readonly List<(string Id, string Description, string? Device, string? OsDevice)> _loaders = new();
    private readonly Dictionary<string, string> _paths = new(StringComparer.OrdinalIgnoreCase);

    public string? DefaultId { get; set; }

    public string? CurrentId { get; set; }

    public List<string> BootSequence { get; } = new();

    public List<string> DisplayOrder { get; } = new();

    public List<string> Calls { get; } = new();

    public string? FailNext { get; set; }

    /// <summary>Every write that left the default outside a non-empty display order (the boot manager then boots the first entry of the order, not the default).</summary>
    public List<string> Violations { get; } = new();

    private void CheckInvariant(string after)
    {
        if (DisplayOrder.Count > 0 && DefaultId is not null && !DisplayOrder.Any(i => BcdIds.Equal(i, DefaultId)))
        {
            Violations.Add($"after '{after}': default {DefaultId} is not in displayorder [{string.Join(' ', DisplayOrder)}]");
        }
    }

    public bool IgnoreWrites { get; set; }

    public bool ReadFails { get; set; }

    public int Timeout { get; set; } = 30;

    /// <summary>Adds an OS loader (a physical one when <paramref name="device"/> is a partition value, a VHD when it is <c>vhd=[X:]\...</c>).</summary>
    public string AddLoader(string description, string device = "partition=C:", string? id = null, string path = @"\Windows\system32\winload.efi")
    {
        id ??= "{" + Guid.NewGuid().ToString() + "}";
        _loaders.Add((id, description, device, device));
        _paths[id] = path;
        DisplayOrder.Add(id);
        DefaultId ??= id;
        CurrentId ??= id;
        return id;
    }

    public Task<BootStoreSnapshot> ReadAsync(CancellationToken cancellationToken)
    {
        if (ReadFails)
        {
            throw new BootStoreException("the fake store is unreadable");
        }

        var entries = new List<BootEntry>
        {
            new(BcdIds.BootManager, BootEntryKind.BootManager, "Windows Boot Manager", null, null, null, new Dictionary<string, IReadOnlyList<string>>()),
        };
        foreach ((string id, string description, string? device, string? osDevice) in _loaders)
        {
            entries.Add(new BootEntry(id, BootEntryKind.OsLoader, description, device, osDevice, _paths.TryGetValue(id, out string? loaderPath) ? loaderPath : @"\Windows\system32\winload.efi",
                new Dictionary<string, IReadOnlyList<string>>()));
        }

        return Task.FromResult(new BootStoreSnapshot(entries, new BootManagerState(DefaultId, DisplayOrder.ToArray(), BootSequence.ToArray(), Timeout), CurrentId));
    }

    private string? Gate(string call, string? id = null)
    {
        Calls.Add(call);
        if (FailNext is { } error)
        {
            FailNext = null;
            return error;
        }

        if (id is not null && _loaders.All(l => !BcdIds.Equal(l.Id, id)))
        {
            return $"the entry {id} does not exist";
        }

        return null;
    }

    public Task<BootCopyResult> CopyEntryAsync(string sourceId, string description, CancellationToken cancellationToken)
    {
        if (Gate($"copy {sourceId}", sourceId) is { } error)
        {
            return Task.FromResult(new BootCopyResult(null, error));
        }

        var source = _loaders.First(l => BcdIds.Equal(l.Id, sourceId));
        string id = "{" + Guid.NewGuid() + "}";
        if (!IgnoreWrites)
        {
            _loaders.Add((id, description, source.Device, source.OsDevice));
            DisplayOrder.Add(id);
        }

        return Task.FromResult(new BootCopyResult(id, null));
    }

    public Task<string?> DeleteEntryAsync(string id, CancellationToken cancellationToken)
    {
        if (BcdIds.Equal(id, BcdIds.BootManager))
        {
            return Task.FromResult<string?>("the boot manager cannot be deleted");
        }

        string? error = FailNext is not null ? Gate($"delete {id}") : null;
        Calls.Add($"delete {id}");
        if (error is null && !IgnoreWrites)
        {
            _loaders.RemoveAll(l => BcdIds.Equal(l.Id, id));
            DisplayOrder.RemoveAll(i => BcdIds.Equal(i, id));
            CheckInvariant("delete " + id);
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetVhdDeviceAsync(string id, VhdReference vhd, CancellationToken cancellationToken)
    {
        string? error = Gate($"set-vhd {id} {vhd.ToBcdValue()}", id);
        if (error is null && !IgnoreWrites)
        {
            int i = _loaders.FindIndex(l => BcdIds.Equal(l.Id, id));
            _loaders[i] = (_loaders[i].Id, _loaders[i].Description, vhd.ToBcdValue(), vhd.ToBcdValue());
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetDescriptionAsync(string id, string description, CancellationToken cancellationToken)
    {
        string? error = Gate($"set-description {id}", id);
        if (error is null && !IgnoreWrites)
        {
            int i = _loaders.FindIndex(l => BcdIds.Equal(l.Id, id));
            _loaders[i] = (_loaders[i].Id, description, _loaders[i].Device, _loaders[i].OsDevice);
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetDefaultAsync(string id, CancellationToken cancellationToken)
    {
        string? error = Gate($"default {id}", id);
        if (error is null && !IgnoreWrites)
        {
            DefaultId = id;
            CheckInvariant("default " + id);
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetBootSequenceAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
    {
        string? error = Gate("bootsequence " + string.Join(' ', ids));
        if (error is null && !IgnoreWrites)
        {
            BootSequence.Clear();
            BootSequence.AddRange(ids);
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetDisplayOrderAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
    {
        string? error = Gate("displayorder " + string.Join(' ', ids));
        if (error is null && !IgnoreWrites)
        {
            DisplayOrder.Clear();
            DisplayOrder.AddRange(ids);
            CheckInvariant("displayorder " + string.Join(' ', ids));
        }

        return Task.FromResult(error);
    }

    public Task<string?> SetTimeoutAsync(int seconds, CancellationToken cancellationToken)
    {
        string? error = Gate("timeout " + seconds);
        if (error is null && !IgnoreWrites)
        {
            Timeout = seconds;
        }

        return Task.FromResult(error);
    }

    public Task<string?> ClearBootSequenceAsync(CancellationToken cancellationToken)
    {
        string? error = Gate("clear-bootsequence");
        if (error is null && !IgnoreWrites)
        {
            BootSequence.Clear();
        }

        return Task.FromResult(error);
    }
}

/// <summary>An in-memory <see cref="IDifferencingDiskService"/>: parents and children are plain entries with identifiers and a parent link.</summary>
public sealed class FakeDifferencingDiskService : IDifferencingDiskService
{
    private sealed record Disk(Guid Id, string? Parent, Guid? ParentId, uint Subtype, uint? ParentTimestamp);

    private readonly Dictionary<string, Disk> _disks = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Calls { get; } = new();

    public string? FailCreate { get; set; }

    public Guid AddParent(string path, uint subtype = VirtualDiskSubtype.Fixed)
    {
        var id = Guid.NewGuid();
        _disks[path] = new Disk(id, null, null, subtype, null);
        return id;
    }

    public bool Exists(string path) => _disks.ContainsKey(path);

    public string? CreateDifferencing(string childPath, string parentPath)
    {
        Calls.Add($"create {childPath} <- {parentPath}");
        if (FailCreate is not null)
        {
            return FailCreate;
        }

        if (_disks.ContainsKey(childPath))
        {
            return $"{childPath} already exists";
        }

        if (!_disks.TryGetValue(parentPath, out Disk? parent))
        {
            return $"the parent disk {parentPath} does not exist";
        }

        _disks[childPath] = new Disk(Guid.NewGuid(), parentPath, parent.Id, VirtualDiskSubtype.Differencing, 0x5EED);
        return null;
    }

    public VirtualDiskParentInfo GetParentInfo(string path)
    {
        if (!_disks.TryGetValue(path, out Disk? disk))
        {
            return VirtualDiskParentInfo.Unknown($"{path} does not exist");
        }

        return disk.Parent is null
            ? new VirtualDiskParentInfo(false, null, Array.Empty<string>(), null, null, Array.Empty<string>())
            : new VirtualDiskParentInfo(true, _disks.ContainsKey(disk.Parent), [disk.Parent], disk.ParentId, disk.ParentTimestamp, Array.Empty<string>());
    }

    public VirtualDiskIdentifiers GetIdentifiers(string path) =>
        _disks.TryGetValue(path, out Disk? disk)
            ? new VirtualDiskIdentifiers(disk.Id, disk.Subtype, Array.Empty<string>())
            : VirtualDiskIdentifiers.Unknown($"{path} does not exist");
}

/// <summary>An in-memory <see cref="IHostSecurity"/>: the folder is either locked or open to Users; locking can be made to fail.</summary>
public sealed class FakeHostSecurity : IHostSecurity
{
    public bool Locked { get; set; }

    public string? LockError { get; set; }

    public int Locks { get; private set; }

    public List<string> StoppedServices { get; } = new();

    public Task<string?> StopServicesAsync(IReadOnlyList<string> names, CancellationToken cancellationToken)
    {
        StoppedServices.AddRange(names);
        return Task.FromResult<string?>(null);
    }

    public int Reads { get; private set; }

    public List<string> Paths { get; } = new();

    public Task<DirectoryAclState> ReadAclAsync(string directory, CancellationToken cancellationToken)
    {
        Reads++;
        Paths.Add(directory);
        return Task.FromResult(Locked ? DmsNativeAcl.Evaluate(true, [new AclRule(DmsNativeAcl.System, "FullControl", true, false), new AclRule(DmsNativeAcl.Administrators, "FullControl", true, false)])
            : DmsNativeAcl.Evaluate(true, [new AclRule(DmsNativeAcl.System, "FullControl", true, false), new AclRule("S-1-5-32-545", "ReadAndExecute", true, false)]));
    }

    public Task<string?> LockDirectoryAsync(string directory, CancellationToken cancellationToken)
    {
        Locks++;
        Paths.Add(directory);
        if (LockError is not null)
        {
            return Task.FromResult<string?>(LockError);
        }

        Locked = true;
        return Task.FromResult<string?>(null);
    }
}
