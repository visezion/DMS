using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Recovery;

/// <summary>The few file operations the recovery provider needs. Real: System.IO. Tests: an in-memory fake.</summary>
public interface IRecoveryHost
{
    bool FileExists(string path);

    bool DirectoryExists(string path);

    string? CreateDirectory(string path);

    string? ReadText(string path);

    /// <summary>Writes the text next to the target and replaces it (never a half written file). Returns an error text, or <c>null</c>.</summary>
    string? WriteText(string path, string text);

    string? DeleteFile(string path);

    string? CopyFile(string source, string target);

    /// <summary>Moves a file (instant on the same volume; copy and delete across volumes). Fails when the target exists.</summary>
    string? MoveFile(string source, string target);

    /// <summary>Copies a folder tree into <paramref name="target"/> (created; existing files are replaced). Reparse points are not followed.</summary>
    string? CopyDirectory(string source, string target);

    /// <summary>Deletes a folder tree (nothing when it does not exist). Reparse points are removed as links, never followed.</summary>
    string? DeleteDirectory(string path);

    long? FileLength(string path);

    /// <summary>Lower case hex SHA-256 of the file, or <c>null</c> + error.</summary>
    Task<(string? Sha256, string? Error)> Sha256Async(string path, CancellationToken cancellationToken);

    IReadOnlyList<string> ListFiles(string directory, string pattern);
}

/// <summary>Real file operations.</summary>
public sealed class WindowsRecoveryHost : IRecoveryHost
{
    public bool FileExists(string path) => File.Exists(path);

    public bool DirectoryExists(string path) => Directory.Exists(path);

    public string? CreateDirectory(string path)
    {
        try
        {
            Directory.CreateDirectory(path);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? ReadText(string path)
    {
        try
        {
            return File.Exists(path) ? File.ReadAllText(path, Encoding.UTF8) : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public string? WriteText(string path, string text)
    {
        try
        {
            string? dir = Path.GetDirectoryName(path);
            if (!string.IsNullOrEmpty(dir))
            {
                Directory.CreateDirectory(dir);
            }

            string temp = path + ".tmp";
            File.WriteAllText(temp, text, new UTF8Encoding(false));
            File.Move(temp, path, overwrite: true);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? DeleteFile(string path)
    {
        try
        {
            File.Delete(path);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? CopyFile(string source, string target)
    {
        try
        {
            string? dir = Path.GetDirectoryName(target);
            if (!string.IsNullOrEmpty(dir))
            {
                Directory.CreateDirectory(dir);
            }

            File.Copy(source, target, overwrite: true);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? MoveFile(string source, string target)
    {
        try
        {
            string? dir = Path.GetDirectoryName(target);
            if (!string.IsNullOrEmpty(dir))
            {
                Directory.CreateDirectory(dir);
            }

            File.Move(source, target, overwrite: false);
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? CopyDirectory(string source, string target)
    {
        try
        {
            var root = new DirectoryInfo(source);
            if (!root.Exists)
            {
                return "folder not found: " + source;
            }

            Directory.CreateDirectory(target);
            foreach (FileSystemInfo item in root.EnumerateFileSystemInfos())
            {
                if (item.Attributes.HasFlag(FileAttributes.ReparsePoint))
                {
                    continue;
                }

                string to = Path.Combine(target, item.Name);
                if (item is DirectoryInfo)
                {
                    if (CopyDirectory(item.FullName, to) is { } error)
                    {
                        return error;
                    }
                }
                else
                {
                    File.Copy(item.FullName, to, overwrite: true);
                }
            }

            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public string? DeleteDirectory(string path)
    {
        try
        {
            var root = new DirectoryInfo(path);
            if (!root.Exists)
            {
                return null;
            }

            foreach (FileSystemInfo item in root.EnumerateFileSystemInfos())
            {
                if (item is DirectoryInfo dir && !item.Attributes.HasFlag(FileAttributes.ReparsePoint))
                {
                    if (DeleteDirectory(dir.FullName) is { } error)
                    {
                        return error;
                    }
                }
                else
                {
                    item.Attributes = FileAttributes.Normal;
                    item.Delete(); // a link is removed as a link
                }
            }

            root.Delete();
            return null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ex.Message;
        }
    }

    public long? FileLength(string path)
    {
        try
        {
            return File.Exists(path) ? new FileInfo(path).Length : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public async Task<(string? Sha256, string? Error)> Sha256Async(string path, CancellationToken cancellationToken)
    {
        try
        {
            await using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read, 1 << 20, useAsync: true);
            byte[] hash = await SHA256.HashDataAsync(stream, cancellationToken).ConfigureAwait(false);
            return (Convert.ToHexString(hash).ToLowerInvariant(), null);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return (null, ex.Message);
        }
    }

    public IReadOnlyList<string> ListFiles(string directory, string pattern)
    {
        try
        {
            return Directory.Exists(directory) ? Directory.GetFiles(directory, pattern) : Array.Empty<string>();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return Array.Empty<string>();
        }
    }
}

/// <summary>BitLocker protector control for the one-reboot suspension. Real: <c>manage-bde</c>. Tests: a recording fake.</summary>
public interface IBitLockerController
{
    /// <summary><c>manage-bde -protectors -disable &lt;volume&gt; -RebootCount 1</c>. Returns an error text, or <c>null</c>.</summary>
    Task<string?> SuspendForOneRebootAsync(string volume, CancellationToken cancellationToken);

    /// <summary><c>manage-bde -protectors -enable &lt;volume&gt;</c>. Succeeds when protection is already on. Returns an error text, or <c>null</c>.</summary>
    Task<string?> ResumeAsync(string volume, CancellationToken cancellationToken);
}

public sealed class ManageBdeController : IBitLockerController
{
    private static readonly TimeSpan Timeout = TimeSpan.FromSeconds(60);

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public ManageBdeController(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    private string Exe => Path.Combine(_platform.SystemDirectory, "manage-bde.exe");

    public Task<string?> SuspendForOneRebootAsync(string volume, CancellationToken cancellationToken) =>
        RunAsync(["-protectors", "-disable", volume, "-RebootCount", "1"], "manage-bde -protectors -disable", cancellationToken);

    public Task<string?> ResumeAsync(string volume, CancellationToken cancellationToken) =>
        RunAsync(["-protectors", "-enable", volume], "manage-bde -protectors -enable", cancellationToken);

    private async Task<string?> RunAsync(string[] args, string what, CancellationToken cancellationToken)
    {
        ProcessResult result = await _runner.RunAsync(new ProcessRequest(Exe, args, Timeout), cancellationToken).ConfigureAwait(false);
        if (result.Succeeded)
        {
            return null;
        }

        return result.StartError is not null ? $"{what}: {result.StartError}" : result.TimedOut ? $"{what} timed out" : $"{what} exited with {result.ExitCode}: {Trim(result.StandardOutput + result.StandardError)}";
    }

    private static string Trim(string text) => text.Length <= 300 ? text.Trim() : text[..300].Trim();
}

/// <summary>What the one-time WinPE boot entry must look like.</summary>
public sealed record RecoveryEntrySpec(string Description, string Volume, string WimBcdPath, string SdiBcdPath);

/// <summary>
/// Creates (or repairs) the BCD ramdisk entry for the WinPE (<c>{ramdiskoptions}</c> + an OS loader with <c>device ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{ramdiskoptions}</c>, <c>winpe yes</c>)
/// and keeps it out of the boot menu. Reading, the one-shot <c>bootsequence</c> and deleting go through the existing <see cref="Vhdx.IBootConfigurationStore"/>. Real: bcdedit. Tests: a fake over the fake store.
/// </summary>
public interface IRecoveryBootEntryWriter
{
    /// <summary>Returns the entry identifier, or an error text. Idempotent: an existing entry of the same description is reused and re-checked.</summary>
    Task<(string? Id, string? Error)> EnsureEntryAsync(RecoveryEntrySpec spec, string? existingId, CancellationToken cancellationToken);
}

/// <summary>bcdedit implementation. UNVERIFIED on a real machine (lab experiment E6); element names follow Microsoft's WinPE ramdisk examples.</summary>
public sealed partial class BcdEditRecoveryEntryWriter : IRecoveryBootEntryWriter
{
    private const string RamdiskOptions = "{ramdiskoptions}";
    private static readonly TimeSpan Timeout = TimeSpan.FromSeconds(30);

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public BcdEditRecoveryEntryWriter(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    private string Exe => Path.Combine(_platform.SystemDirectory, "bcdedit.exe");

    [GeneratedRegex(@"\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}")]
    private static partial Regex GuidPattern();

    private Task<ProcessResult> Run(params string[] args) => _runner.RunAsync(new ProcessRequest(Exe, args, Timeout), CancellationToken.None);

    public async Task<(string? Id, string? Error)> EnsureEntryAsync(RecoveryEntrySpec spec, string? existingId, CancellationToken cancellationToken)
    {
        string partition = "partition=" + spec.Volume;
        string device = $"ramdisk=[{spec.Volume}]{spec.WimBcdPath},{RamdiskOptions}";

        // {ramdiskoptions} may already exist (WinRE/other tools use it): creating it again fails, which is fine; the elements are set below either way.
        await Run("/create", RamdiskOptions, "/d", "DMS Recovery ramdisk options").ConfigureAwait(false);
        foreach ((string name, string value) in new[] { ("ramdisksdidevice", partition), ("ramdisksdipath", spec.SdiBcdPath) })
        {
            ProcessResult set = await Run("/set", RamdiskOptions, name, value).ConfigureAwait(false);
            if (!set.Succeeded)
            {
                return (null, $"bcdedit /set {RamdiskOptions} {name}: {Describe(set)}");
            }
        }

        string? id = existingId;
        if (id is null)
        {
            ProcessResult create = await Run("/create", "/d", spec.Description, "/application", "osloader").ConfigureAwait(false);
            Match match = GuidPattern().Match(create.StandardOutput);
            if (!create.Succeeded || !match.Success)
            {
                return (null, $"bcdedit /create (osloader): {Describe(create)}");
            }

            id = match.Value;
        }

        foreach ((string name, string value) in new[]
                 {
                     ("device", device), ("osdevice", device), ("path", @"\windows\system32\winload.efi"), ("systemroot", @"\windows"),
                     ("winpe", "yes"), ("detecthal", "yes"),
                 })
        {
            ProcessResult set = await Run("/set", id, name, value).ConfigureAwait(false);
            if (!set.Succeeded)
            {
                return (null, $"bcdedit /set {id} {name}: {Describe(set)}");
            }
        }

        // The entry must not appear in the boot menu: it is only ever started through a one-time bootsequence.
        await Run("/displayorder", id, "/remove").ConfigureAwait(false);

        ProcessResult verify = await Run("/enum", id, "/v").ConfigureAwait(false);
        if (!verify.Succeeded || verify.StandardOutput.IndexOf(spec.WimBcdPath, StringComparison.OrdinalIgnoreCase) < 0)
        {
            return (null, "the recovery boot entry does not read back with the expected ramdisk device");
        }

        return (id, null);
    }

    private static string Describe(ProcessResult r) =>
        r.StartError ?? (r.TimedOut ? "timed out" : $"exit {r.ExitCode}: {(r.StandardOutput + r.StandardError).Trim()}");
}
