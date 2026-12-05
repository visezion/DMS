using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// The real <see cref="IVhdxHost"/>: the boot disk and the host volume come from one read-only PowerShell query (Storage module: the boot disk's
/// <c>Location</c>, the volume that holds <c>\DMSNative</c> addressed by its volume GUID path), files go through System.IO with write-through.
/// Never run by unit tests; verified on the lab VM. The answer is cached for ten minutes (the running disk cannot change within a session).
/// </summary>
public sealed class WindowsVhdxHost : IVhdxHost
{
    private static readonly TimeSpan CacheFor = TimeSpan.FromMinutes(10);

    private const string Script = """
        $boot = @(Get-Disk | Where-Object { $_.IsBoot }) | Select-Object -First 1
        $location = $null
        if ($null -ne $boot) { $location = [string]$boot.Location }
        $root = $null
        $letter = $null
        foreach ($v in @(Get-Volume | Where-Object { $_.FileSystemType -eq 'NTFS' -and $_.Path })) {
          if (Test-Path -LiteralPath ($v.Path + 'DMSNative')) {
            $root = [string]$v.Path
            if ($v.DriveLetter) { $letter = ([string]$v.DriveLetter) + ':' }
            break
          }
        }
        [ordered]@{ ok = $true; location = $location; root = $root; letter = $letter }
        """;

    private readonly PowerShellRunner _powerShell;
    private readonly IClock _clock;
    private VhdxBootFacts? _cached;
    private DateTimeOffset _cachedAt;

    public WindowsVhdxHost(IProcessRunner runner, IPlatform platform, IClock? clock = null)
    {
        _powerShell = new PowerShellRunner(runner, platform);
        _clock = clock ?? SystemClock.Instance;
    }

    public async Task<VhdxBootFacts> ReadBootFactsAsync(CancellationToken cancellationToken)
    {
        if (_cached is { Readable: true } && _clock.UtcNow - _cachedAt < CacheFor)
        {
            return _cached;
        }

        PowerShellResult result = await _powerShell.RunAsync(Script, null, TimeSpan.FromSeconds(60), cancellationToken).ConfigureAwait(false);
        if (!result.Ok)
        {
            return new VhdxBootFacts(false, null, null, null, result.Describe());
        }

        System.Text.Json.JsonElement json = result.Json!.Value;
        string? Text(string name) => json.TryGetProperty(name, out var p) && p.ValueKind == System.Text.Json.JsonValueKind.String ? p.GetString() : null;
        var facts = new VhdxBootFacts(true, Text("location"), Text("root"), Text("letter"));
        _cached = facts;
        _cachedAt = _clock.UtcNow;
        return facts;
    }

    public bool FileExists(string path) => File.Exists(path);

    public VhdxFileFact? GetFileFact(string path)
    {
        var info = new FileInfo(path);
        return info.Exists ? new VhdxFileFact(info.Length, new DateTimeOffset(info.LastWriteTimeUtc, TimeSpan.Zero)) : null;
    }

    public void EnsureDirectory(string path) => Directory.CreateDirectory(path);

    public string? DeleteFile(string path)
    {
        try
        {
            File.Delete(path);
            return File.Exists(path) ? $"{path} still exists after it was deleted" : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? CreateReserve(string path, long sizeBytes)
    {
        try
        {
            string? directory = Path.GetDirectoryName(path);
            if (directory is not null)
            {
                Directory.CreateDirectory(directory);
            }

            // SetLength extends the allocation (the clusters are taken; reading returns zeros): no SetFileValidData, so no privilege and no write of the whole file.
            using var stream = new FileStream(path, FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough);
            stream.SetLength(sizeBytes);
            stream.Flush(flushToDisk: true);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            try
            {
                File.Delete(path);
            }
            catch (Exception cleanup) when (cleanup is IOException or UnauthorizedAccessException)
            {
                // best effort: a half-made reserve is deleted
            }

            return ex.Message;
        }
    }

    public string? MoveFile(string from, string to)
    {
        try
        {
            File.Move(from, to, overwrite: false);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public byte[]? ReadAllBytes(string path)
    {
        try
        {
            return File.Exists(path) ? File.ReadAllBytes(path) : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public string? WriteAllBytes(string path, byte[] data)
    {
        try
        {
            string? directory = Path.GetDirectoryName(path);
            if (directory is not null)
            {
                Directory.CreateDirectory(directory);
            }

            using var stream = new FileStream(path, FileMode.Create, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough);
            stream.Write(data, 0, data.Length);
            stream.Flush(flushToDisk: true);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }
}
