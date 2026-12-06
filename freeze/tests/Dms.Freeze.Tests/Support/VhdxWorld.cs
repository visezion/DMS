using Dms.Freeze.Core.Providers.Vhdx;

namespace Dms.Freeze.Tests.Support;

/// <summary>Raised by the world at a chosen operation: the machine lost power BEFORE that operation took effect.</summary>
public sealed class PowerLossException : Exception
{
    public PowerLossException(int op)
        : base($"power loss before operation {op}")
    {
    }
}

/// <summary>Windows could not boot (the default entry names a missing file, or a disk whose parent is missing or was modified).</summary>
public sealed class UnbootableException : Exception
{
    public UnbootableException(string message)
        : base(message)
    {
    }
}

/// <summary>
/// An in-memory host volume with VHDX semantics, the host side of the vhdx provider: the files of <c>\DMSNative</c>, the disk the machine is
/// running from, differencing links (a child names its parent and the parent's identifier at creation), content marks (what a session "wrote"),
/// and the rules that matter: the running disk and its ancestors cannot be deleted or moved, a child cannot be created of a disk that is open
/// read-write (the running one), a disk whose parent changed after the child was created does not boot. Every mutating operation (a file, a disk
/// or a BCD write) counts as one step, and <see cref="CrashAt"/> raises <see cref="PowerLossException"/> before the chosen step.
/// </summary>
public sealed class VhdxWorld : IVhdxHost, IDifferencingDiskService
{
    private sealed class Disk
    {
        public Guid Id { get; set; } = Guid.NewGuid();

        public string? Parent { get; init; }

        public Guid? ParentId { get; init; }

        public HashSet<string> Marks { get; } = new(StringComparer.Ordinal);

        public long Length { get; set; } = 4096;

        public DateTimeOffset Stamp { get; set; } = new(2026, 11, 30, 9, 0, 0, TimeSpan.Zero);
    }

    private readonly Dictionary<string, Disk> _disks = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, byte[]> _plain = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, long> _reserved = new(StringComparer.OrdinalIgnoreCase);
    private int _ops;

    public VhdxWorld()
    {
        Bcd = new FakeBootConfigurationStore();
        CrashingBcd = new CrashingStore(this, Bcd);
    }

    public string HostRoot { get; set; } = @"V:\";

    public string HostLetter { get; set; } = "E:";

    /// <summary>Full path of the disk Windows runs from; <c>null</c> = a physical install.</summary>
    public string? Running { get; set; }

    public FakeBootConfigurationStore Bcd { get; }

    /// <summary>The BCD as the provider sees it: every write is a counted step.</summary>
    public IBootConfigurationStore CrashingBcd { get; }

    public int? CrashAt { get; set; }

    public int Ops => _ops;

    /// <summary>Times something tried to delete, move or create over the running disk or its chain (must stay 0 for a correct provider).</summary>
    public int RunningTouches { get; private set; }

    /// <summary>Attempts to move or rename a disk that has a parent or a child (must stay 0: such a disk would not boot).</summary>
    public int ChainMoves { get; private set; }

    /// <summary>Differencing disks created so far.</summary>
    public int Creates { get; private set; }

    public bool BootFactsUnreadable { get; set; }

    public bool TearNextWrite { get; set; }

    public string P(string relative) => Path.Combine(HostRoot, "DMSNative", relative);

    public string Version(int n) => Path.Combine(HostRoot, "DMSNative", "base", VhdxPaths.VersionFileName(n));

    private void Tick()
    {
        _ops++;
        if (CrashAt == _ops)
        {
            CrashAt = null;
            throw new PowerLossException(_ops);
        }
    }

    internal void CountedStep() => Tick();

    // ---------------- disks ----------------

    public void AddBaseDisk(string path, params string[] marks)
    {
        var disk = new Disk();
        foreach (string mark in marks)
        {
            disk.Marks.Add(mark);
        }

        _disks[path] = disk;
    }

    public IEnumerable<string> DiskPaths => _disks.Keys.ToList();

    public bool Exists(string path) => _disks.ContainsKey(path) || _plain.ContainsKey(path);

    public string? ParentOf(string path) => _disks.TryGetValue(path, out Disk? d) ? d.Parent : null;

    /// <summary>The marks visible from a disk: its own and those of every ancestor.</summary>
    public HashSet<string> Visible(string path)
    {
        var marks = new HashSet<string>(StringComparer.Ordinal);
        string? current = path;
        while (current is not null && _disks.TryGetValue(current, out Disk? disk))
        {
            marks.UnionWith(disk.Marks);
            current = disk.Parent;
        }

        return marks;
    }

    /// <summary>What the running session writes (visible in this disk, gone with it when it is a discarded child).</summary>
    public void Write(string mark)
    {
        Disk disk = _disks[Running!];
        disk.Marks.Add(mark);
        disk.Id = Guid.NewGuid();
        disk.Length += 1024;
        disk.Stamp = disk.Stamp.AddMinutes(1);
    }

    /// <summary>The disk is modified while no session runs from it (attached read-write offline): its identifier and timestamp change.</summary>
    public void ModifyOffline(string path)
    {
        Disk disk = _disks[path];
        disk.Id = Guid.NewGuid();
        disk.Stamp = disk.Stamp.AddMinutes(5);
    }

    public void TouchOffline(string path, long newLength)
    {
        Disk disk = _disks[path];
        disk.Length = newLength;
        disk.Stamp = disk.Stamp.AddHours(1);
    }

    private bool InUse(string path)
    {
        string? current = Running;
        while (current is not null)
        {
            if (string.Equals(current, path, StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }

            current = _disks.TryGetValue(current, out Disk? d) ? d.Parent : null;
        }

        return false;
    }

    /// <summary>Boots the default entry: validates the chain like the boot loader and makes it the running disk.</summary>
    public void Boot()
    {
        string? id = Bcd.BootSequence.FirstOrDefault() ?? Bcd.DefaultId;
        // The boot manager with timeout 0: a default that is not in the display order is NOT booted, the first entry of the order is (the lab's boot loop).
        if (Bcd.BootSequence.Count == 0 && Bcd.DisplayOrder.Count > 0 && !Bcd.DisplayOrder.Any(i => BcdIds.Equal(i, id)))
        {
            id = Bcd.DisplayOrder[0];
        }

        BootEntry entry = Bcd.ReadAsync(CancellationToken.None).GetAwaiter().GetResult().Find(id!)
            ?? throw new UnbootableException("the default entry does not exist");
        VhdReference? vhd = entry.OsDeviceVhd;
        if (vhd is null)
        {
            Running = null; // a physical entry
            Bcd.CurrentId = id;
            Bcd.BootSequence.Clear();
            return;
        }

        string path = Path.Combine(HostRoot, vhd.Path.TrimStart('\\'));
        string? current = path;
        while (current is not null)
        {
            if (!_disks.TryGetValue(current, out Disk? disk))
            {
                throw new UnbootableException($"{current} does not exist");
            }

            if (disk.Parent is not null)
            {
                if (!_disks.TryGetValue(disk.Parent, out Disk? parent))
                {
                    throw new UnbootableException($"the parent {disk.Parent} of {current} does not exist");
                }

                if (parent.Id != disk.ParentId)
                {
                    throw new UnbootableException($"the parent {disk.Parent} of {current} was modified after the child was created");
                }
            }

            current = disk.Parent;
        }

        Running = path;
        Bcd.CurrentId = id;
        Bcd.BootSequence.Clear();
    }

    // ---------------- IDifferencingDiskService ----------------

    public string? CreateDifferencing(string childPath, string parentPath)
    {
        Tick();
        if (InUse(childPath))
        {
            RunningTouches++;
        }

        if (_disks.ContainsKey(childPath))
        {
            return $"{childPath} already exists";
        }

        if (!_disks.TryGetValue(parentPath, out Disk? parent))
        {
            return $"the parent disk {parentPath} does not exist";
        }

        if (string.Equals(parentPath, Running, StringComparison.OrdinalIgnoreCase))
        {
            return "the process cannot access the file because it is being used by another process (parent open read-write)";
        }

        Creates++;
        _disks[childPath] = new Disk { Parent = parentPath, ParentId = parent.Id };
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
            : new VirtualDiskParentInfo(true, _disks.ContainsKey(disk.Parent), [disk.Parent], disk.ParentId, 1, Array.Empty<string>());
    }

    public VirtualDiskIdentifiers GetIdentifiers(string path) =>
        _disks.TryGetValue(path, out Disk? disk)
            ? new VirtualDiskIdentifiers(disk.Id, disk.Parent is null ? VirtualDiskSubtype.Dynamic : VirtualDiskSubtype.Differencing, Array.Empty<string>())
            : VirtualDiskIdentifiers.Unknown($"{path} does not exist");

    // ---------------- IVhdxHost ----------------

    public Task<VhdxBootFacts> ReadBootFactsAsync(CancellationToken cancellationToken)
    {
        if (BootFactsUnreadable)
        {
            return Task.FromResult(new VhdxBootFacts(false, null, null, null, "scripted failure"));
        }

        string? location = Running is null ? "PCIROOT(0)#PCI(1700)#ATA(C00T00L00)" : @"\Device\HarddiskVolume5\" + Path.GetRelativePath(HostRoot, Running);
        return Task.FromResult(new VhdxBootFacts(true, location, HostRoot, HostLetter));
    }

    public bool FileExists(string path) => Exists(path);

    public string? CreateReserve(string path, long sizeBytes)
    {
        _plain[path] = [0];
        _reserved[path] = sizeBytes;
        return null;
    }

    public VhdxFileFact? GetFileFact(string path) =>
        _reserved.TryGetValue(path, out long reservedSize) ? new VhdxFileFact(reservedSize, DateTimeOffset.UnixEpoch) : _disks.TryGetValue(path, out Disk? d) ? new VhdxFileFact(d.Length, d.Stamp) : _plain.TryGetValue(path, out byte[]? bytes) ? new VhdxFileFact(bytes.Length, d?.Stamp ?? DateTimeOffset.UnixEpoch) : null;

    public void EnsureDirectory(string path)
    {
    }

    public string? DeleteFile(string path)
    {
        Tick();
        if (InUse(path))
        {
            RunningTouches++;
            return "the file is in use";
        }

        _disks.Remove(path);
        _plain.Remove(path);
        _reserved.Remove(path);
        return null;
    }

    public string? MoveFile(string from, string to)
    {
        Tick();
        if (InUse(from))
        {
            RunningTouches++;
            return "the file is in use";
        }

        // A VHDX that is part of a chain (it has a parent or a child) is never moved or renamed: its parent locator is relative, so the moved disk would not boot.
        if (_disks.TryGetValue(from, out Disk? chained) && (chained.Parent is not null || _disks.Values.Any(d => string.Equals(d.Parent, from, StringComparison.OrdinalIgnoreCase))))
        {
            ChainMoves++;
            return "refusing to move a VHDX that is part of a differencing chain (its relative parent locator would be wrong)";
        }

        if (_disks.ContainsKey(to) || !_disks.TryGetValue(from, out Disk? disk))
        {
            return "the destination exists or the source does not";
        }

        _disks.Remove(from);
        _disks[to] = disk;
        // a child that names the moved disk as its parent is re-pointed by path only when it was created later (not modelled: the provider never has one)
        return null;
    }

    public byte[]? ReadAllBytes(string path) => _plain.TryGetValue(path, out byte[]? bytes) ? bytes : null;

    public string? WriteAllBytes(string path, byte[] data)
    {
        Tick();
        if (TearNextWrite)
        {
            TearNextWrite = false;
            _plain[path] = data[..(data.Length / 2)];
            throw new PowerLossException(_ops);
        }

        _plain[path] = data;
        return null;
    }

    private sealed class CrashingStore : IBootConfigurationStore
    {
        private readonly VhdxWorld _world;
        private readonly FakeBootConfigurationStore _inner;

        public CrashingStore(VhdxWorld world, FakeBootConfigurationStore inner)
        {
            _world = world;
            _inner = inner;
        }

        public Task<BootStoreSnapshot> ReadAsync(CancellationToken cancellationToken) => _inner.ReadAsync(cancellationToken);

        public Task<BootCopyResult> CopyEntryAsync(string sourceId, string description, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.CopyEntryAsync(sourceId, description, cancellationToken);
        }

        public Task<string?> DeleteEntryAsync(string id, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.DeleteEntryAsync(id, cancellationToken);
        }

        public Task<string?> SetVhdDeviceAsync(string id, VhdReference vhd, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetVhdDeviceAsync(id, vhd, cancellationToken);
        }

        public Task<string?> SetDescriptionAsync(string id, string description, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetDescriptionAsync(id, description, cancellationToken);
        }

        public Task<string?> SetDefaultAsync(string id, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetDefaultAsync(id, cancellationToken);
        }

        public Task<string?> SetBootSequenceAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetBootSequenceAsync(ids, cancellationToken);
        }

        public Task<string?> SetDisplayOrderAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetDisplayOrderAsync(ids, cancellationToken);
        }

        public Task<string?> SetTimeoutAsync(int seconds, CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.SetTimeoutAsync(seconds, cancellationToken);
        }

        public Task<string?> ClearBootSequenceAsync(CancellationToken cancellationToken)
        {
            _world.Tick();
            return _inner.ClearBootSequenceAsync(cancellationToken);
        }
    }
}
