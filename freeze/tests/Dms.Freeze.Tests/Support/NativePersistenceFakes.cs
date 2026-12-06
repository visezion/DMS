using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// An in-memory persistent area: files with sizes, extents laid out on a fake volume, cluster protection handles, small reads and writes.
/// Nothing touches a disk. <see cref="Move"/> relocates a file's extents the way a defragmenter would.
/// </summary>
public sealed class FakePersistentAreaFiles : IPersistentAreaFiles
{
    public sealed class FakeFile
    {
        public long Length { get; set; }

        public byte[]? Data { get; set; }

        public bool Sparse { get; set; }

        public bool Compressed { get; set; }

        public FillMethod Fill { get; set; }

        public List<FileExtent> Extents { get; } = new();
    }

    private readonly Dictionary<string, FakeFile> _files = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, ulong> _cursor = new(StringComparer.OrdinalIgnoreCase);
    private readonly HashSet<string> _protected = new(StringComparer.OrdinalIgnoreCase);

    public Dictionary<string, VolumeGeometry> Geometries { get; } = new(StringComparer.OrdinalIgnoreCase)
    {
        ["C:"] = new("C:", 4096, 512, 100UL << 30, 50UL << 30, "NTFS"),
        ["D:"] = new("D:", 4096, 512, 200UL << 30, 150UL << 30, "NTFS"),
        ["E:"] = new("E:", 4096, 512, 50UL << 30, 40UL << 30, "NTFS"),
    };

    public List<string> Directories { get; } = new();

    public List<string> Calls { get; } = new();

    /// <summary>How many pieces a file is allocated in (default 1).</summary>
    public Dictionary<string, int> Fragments { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Paths whose creation fails.</summary>
    public HashSet<string> FailCreate { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Paths that come out sparse (a file system that made the file sparse behind the engine's back).</summary>
    public HashSet<string> SparseOnCreate { get; } = new(StringComparer.OrdinalIgnoreCase);

    public bool ProtectFails { get; set; }

    /// <summary>Paths whose reads and writes throw.</summary>
    public HashSet<string> Unreadable { get; } = new(StringComparer.OrdinalIgnoreCase);

    public int ProtectedCount => _protected.Count;

    public bool IsProtected(string path) => _protected.Contains(path);

    public FakeFile? File(string path) => _files.TryGetValue(path, out FakeFile? file) ? file : null;

    public IReadOnlyCollection<string> Paths => _files.Keys.ToList();

    /// <summary>Puts a file in place (a persistent area that already exists).</summary>
    public FakeFile Add(string path, long length, bool sparse = false)
    {
        string volume = path[..2].ToUpperInvariant();
        var file = new FakeFile { Length = length, Sparse = sparse, Data = length <= 8 * 1024 * 1024 ? new byte[length] : null };
        Allocate(volume, path, file);
        _files[path] = file;
        return file;
    }

    private void Allocate(string volume, string path, FakeFile file)
    {
        VolumeGeometry geometry = Geometries.TryGetValue(volume, out VolumeGeometry? known) ? known : new VolumeGeometry(volume, 4096, 512, 1UL << 40, 1UL << 39, "NTFS");
        ulong cluster = geometry.ClusterBytes;
        ulong total = (ulong)((file.Length + (long)cluster - 1) / (long)cluster) * cluster;
        int pieces = Math.Max(1, Fragments.TryGetValue(path, out int n) ? n : 1);
        ulong each = Math.Max(cluster, total / (ulong)pieces / cluster * cluster);
        file.Extents.Clear();
        ulong cursor = _cursor.TryGetValue(volume, out ulong c) ? c : 1UL << 20;
        ulong left = total;
        for (int i = 0; i < pieces && left > 0; i++)
        {
            ulong length = i == pieces - 1 ? left : Math.Min(each, left);
            file.Extents.Add(new FileExtent(cursor, length));
            cursor += length + cluster * 3; // a gap, so pieces are never adjacent
            left -= length;
        }

        _cursor[volume] = cursor;
    }

    /// <summary>A defragmenter moved the file: its extents are somewhere else now.</summary>
    public void Move(string path)
    {
        FakeFile file = _files[path];
        string volume = path[..2].ToUpperInvariant();
        _cursor[volume] = (_cursor.TryGetValue(volume, out ulong c) ? c : 1UL << 20) + (64UL << 20);
        Allocate(volume, path, file);
    }

    public IReadOnlyList<string> ListFixedVolumes() => Geometries.Keys.OrderBy(k => k, StringComparer.Ordinal).ToList();

    public VolumeGeometry? GetGeometry(string volume) => Geometries.TryGetValue(volume.TrimEnd('\\'), out VolumeGeometry? g) ? g : null;

    public void EnsureHiddenDirectory(string path)
    {
        Calls.Add("dir " + path);
        Directories.Add(path);
    }

    public bool FileExists(string path) => _files.ContainsKey(path);

    public AreaFileState? Inspect(string path) =>
        _files.TryGetValue(path, out FakeFile? f) ? new AreaFileState(f.Length, true, true, f.Sparse, f.Compressed, false) : null;

    public FillMethod CreateFixedFile(string path, long length, FillMethod preferred)
    {
        Calls.Add($"create {path} {length} {preferred}");
        if (FailCreate.Contains(path))
        {
            throw new IOException("scripted create failure for " + path);
        }

        if (_files.ContainsKey(path))
        {
            throw new IOException(path + " already exists");
        }

        Add(path, length);
        _files[path].Fill = preferred;
        _files[path].Sparse = SparseOnCreate.Contains(path);
        return preferred;
    }

    /// <summary>A virtual disk file as VirtDisk would make it: a little larger than its virtual size.</summary>
    public FakeFile AddVirtualDisk(string path, long virtualBytes) => Add(path, virtualBytes + 4 * 1024 * 1024);

    public IReadOnlyList<FileExtent> GetExtents(string path)
    {
        if (!_files.TryGetValue(path, out FakeFile? f))
        {
            throw new IOException(path + " does not exist");
        }

        if (f.Sparse)
        {
            throw new IOException(path + " is sparse");
        }

        return f.Extents.ToList();
    }

    public IDisposable ProtectClusters(string path)
    {
        Calls.Add("protect " + path);
        if (ProtectFails)
        {
            throw new IOException("scripted protect failure");
        }

        if (!_files.ContainsKey(path))
        {
            throw new IOException(path + " does not exist");
        }

        _protected.Add(path);
        return new Handle(() => _protected.Remove(path));
    }

    private sealed class Handle : IDisposable
    {
        private readonly Action _onDispose;

        public Handle(Action onDispose) => _onDispose = onDispose;

        public void Dispose() => _onDispose();
    }

    public byte[] ReadAt(string path, long offset, int count)
    {
        if (Unreadable.Contains(path))
        {
            throw new IOException("scripted read failure");
        }

        FakeFile file = _files.TryGetValue(path, out FakeFile? f) ? f : throw new FileNotFoundException(path);
        var result = new byte[count];
        if (file.Data is not null)
        {
            Array.Copy(file.Data, offset, result, 0, Math.Min(count, file.Data.Length - offset));
        }

        return result;
    }

    public void WriteAt(string path, long offset, byte[] data)
    {
        Calls.Add($"write {path} @{offset} {data.Length}");
        if (Unreadable.Contains(path))
        {
            throw new IOException("scripted write failure");
        }

        FakeFile file = _files.TryGetValue(path, out FakeFile? f) ? f : throw new FileNotFoundException(path);
        if (file.Data is null || offset + data.Length > file.Data.Length)
        {
            return;
        }

        Array.Copy(data, 0, file.Data, offset, data.Length);
    }

    public byte[]? ReadAll(string path) => _files.TryGetValue(path, out FakeFile? f) ? f.Data?.ToArray() : null;

    public void WriteAll(string path, byte[] data)
    {
        Calls.Add($"writeall {path} {data.Length}");
        if (!_files.TryGetValue(path, out FakeFile? file))
        {
            file = Add(path, Math.Max(1, data.Length));
        }

        file.Length = data.Length;
        file.Data = data.ToArray();
    }

    public void Delete(string path)
    {
        Calls.Add("delete " + path);
        _files.Remove(path);
        _protected.Remove(path);
    }

    public IReadOnlyList<string> ListFiles(string directory, string pattern) =>
        _files.Keys.Where(k => k.StartsWith(directory.TrimEnd('\\') + "\\", StringComparison.OrdinalIgnoreCase)).Select(k => Path.GetFileName(k)).ToList();
}

/// <summary>Fixed VHDX files in memory: created, attached (permanently), formatted, mounted. No VirtDisk or PowerShell call is made.</summary>
public sealed class FakeVirtualDiskService : IVirtualDiskService
{
    private readonly FakePersistentAreaFiles _files;

    public FakeVirtualDiskService(FakePersistentAreaFiles files) => _files = files;

    public HashSet<string> Attached { get; } = new(StringComparer.OrdinalIgnoreCase);

    public HashSet<string> Formatted { get; } = new(StringComparer.OrdinalIgnoreCase);

    public Dictionary<string, MountSpec> Mounts { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Calls { get; } = new();

    public string? CreateError { get; set; }

    public string? AttachError { get; set; }

    public string? FormatError { get; set; }

    public string? MountError { get; set; }

    public string? CreateFixed(string path, long sizeBytes)
    {
        Calls.Add($"create {path} {sizeBytes}");
        if (CreateError is not null)
        {
            return CreateError;
        }

        _files.AddVirtualDisk(path, sizeBytes);
        return null;
    }

    public VirtualDiskStatus Attach(string path)
    {
        Calls.Add("attach " + path);
        if (AttachError is not null || !_files.FileExists(path))
        {
            return new VirtualDiskStatus(VirtualDiskAttachState.NotAttached, AttachError ?? "no such file");
        }

        Attached.Add(path);
        return new VirtualDiskStatus(VirtualDiskAttachState.Attached, @"\\.\PhysicalDrive7");
    }

    public VirtualDiskStatus Query(string path) =>
        new(Attached.Contains(path) ? VirtualDiskAttachState.Attached : VirtualDiskAttachState.NotAttached);

    public Task<string?> FormatNewAsync(string path, string label, CancellationToken cancellationToken)
    {
        Calls.Add("format " + path + " " + label);
        if (FormatError is not null)
        {
            return Task.FromResult<string?>(FormatError);
        }

        Formatted.Add(path);
        return Task.FromResult<string?>(null);
    }

    public Task<string?> MountAsync(string path, MountSpec mount, CancellationToken cancellationToken)
    {
        Calls.Add($"mount {path} {mount.DriveLetter}|{mount.FolderPath}");
        if (MountError is not null)
        {
            return Task.FromResult<string?>(MountError);
        }

        Mounts[path] = mount;
        OnMounted?.Invoke(path, mount);
        return Task.FromResult<string?>(null);
    }

    /// <summary>Lets a test make the mounted volume's content appear (the marker file of the state space).</summary>
    public Action<string, MountSpec>? OnMounted { get; set; }

    public string? Detach(string path)
    {
        Calls.Add("detach " + path);
        Attached.Remove(path);
        Mounts.Remove(path);
        return null;
    }
}

/// <summary>Directories with files and junctions in memory (the state migration). No file system call is made.</summary>
public sealed class FakeStateDirectoryOps : IStateDirectoryOps
{
    private readonly Dictionary<string, Dictionary<string, (byte[] Data, DateTime Time)>> _dirs = new(StringComparer.OrdinalIgnoreCase);
    private readonly Dictionary<string, string> _junctions = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Calls { get; } = new();

    public string? JunctionError { get; set; }

    /// <summary>Directories that cannot be renamed (a file inside is open).</summary>
    public HashSet<string> Busy { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>When set, the junction is created but points here (a wrong target).</summary>
    public string? JunctionPointsTo { get; set; }

    private static string Key(string path) => path.TrimEnd('\\');

    public FakeStateDirectoryOps WithDirectory(string path, params (string Name, string Content)[] files)
    {
        var dir = new Dictionary<string, (byte[] Data, DateTime Time)>(StringComparer.OrdinalIgnoreCase);
        foreach ((string name, string content) in files)
        {
            dir[name] = (System.Text.Encoding.UTF8.GetBytes(content), new DateTime(2026, 11, 30, 10, 0, 0, DateTimeKind.Utc));
        }

        _dirs[Key(path)] = dir;
        return this;
    }

    private Dictionary<string, (byte[] Data, DateTime Time)>? Resolve(string path)
    {
        string key = Key(path);
        if (_junctions.TryGetValue(key, out string? target))
        {
            key = Key(target);
        }

        return _dirs.TryGetValue(key, out var dir) ? dir : null;
    }

    public IReadOnlyList<string> FilesOf(string path) => Resolve(path)?.Keys.ToList() ?? new List<string>();

    public string? ContentOf(string path, string name) =>
        Resolve(path) is { } dir && dir.TryGetValue(name, out var file) ? System.Text.Encoding.UTF8.GetString(file.Data) : null;

    public bool DirectoryExists(string path) => _junctions.ContainsKey(Key(path)) || _dirs.ContainsKey(Key(path));

    public void CreateDirectory(string path)
    {
        Calls.Add("mkdir " + path);
        if (!DirectoryExists(path))
        {
            _dirs[Key(path)] = new Dictionary<string, (byte[] Data, DateTime Time)>(StringComparer.OrdinalIgnoreCase);
        }
    }

    public bool IsJunction(string path, out string? target)
    {
        bool is_ = _junctions.TryGetValue(Key(path), out target);
        return is_;
    }

    public void SyncTree(string source, string destination)
    {
        Calls.Add($"sync {source} -> {destination}");
        Dictionary<string, (byte[] Data, DateTime Time)> from = Resolve(source) ?? new();
        if (!_dirs.TryGetValue(Key(destination), out var to))
        {
            to = new Dictionary<string, (byte[] Data, DateTime Time)>(StringComparer.OrdinalIgnoreCase);
            _dirs[Key(destination)] = to;
        }

        foreach (var (name, file) in from)
        {
            if (!to.TryGetValue(name, out var existing) || file.Time > existing.Time || file.Data.Length != existing.Data.Length)
            {
                to[name] = file;
            }
        }
    }

    public void Rename(string fromPath, string toPath)
    {
        Calls.Add($"rename {fromPath} -> {toPath}");
        if (Busy.Contains(Key(fromPath)))
        {
            throw new IOException("the directory is in use");
        }

        _dirs[Key(toPath)] = _dirs[Key(fromPath)];
        _dirs.Remove(Key(fromPath));
    }

    public void DeleteTree(string path)
    {
        Calls.Add("delete " + path);
        _dirs.Remove(Key(path));
    }

    public Task<string?> CreateJunctionAsync(string link, string target, CancellationToken cancellationToken)
    {
        Calls.Add($"junction {link} -> {target}");
        if (JunctionError is not null)
        {
            return Task.FromResult<string?>(JunctionError);
        }

        if (_dirs.ContainsKey(Key(link)))
        {
            return Task.FromResult<string?>("Cannot create a file when that file already exists.");
        }

        _junctions[Key(link)] = JunctionPointsTo ?? target;
        return Task.FromResult<string?>(null);
    }

    public void RemoveJunction(string link)
    {
        Calls.Add("rmjunction " + link);
        _junctions.Remove(Key(link));
    }
}
