using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Abstractions;

/// <summary>Wall clock. Replaced by a fake in tests.</summary>
public interface IClock
{
    DateTimeOffset UtcNow { get; }
}

/// <summary>The real clock.</summary>
public sealed class SystemClock : IClock
{
    public static readonly SystemClock Instance = new();

    public DateTimeOffset UtcNow => DateTimeOffset.UtcNow;
}

/// <summary>A process to run. Arguments are passed as a list (never as a shell string) so nothing is re-parsed.</summary>
public sealed record ProcessRequest(string FileName, IReadOnlyList<string> Arguments, TimeSpan Timeout)
{
    /// <summary>Extra environment variables (used to hand data to PowerShell scripts without command line quoting).</summary>
    public IReadOnlyDictionary<string, string>? Environment { get; init; }

    public string? StandardInput { get; init; }

    /// <summary>Called with every output line (standard output and error; a carriage return also ends a line, which is how DISM prints its percentages) while the process runs. Optional.</summary>
    public Action<string>? OnOutput { get; init; }

    /// <summary>Single line description for logs and test assertions. Environment values are never included.</summary>
    public string Describe() => Arguments.Count == 0 ? FileName : $"{FileName} {string.Join(' ', Arguments)}";
}

/// <summary>Result of a process run. A timeout or a failure to start is reported, never thrown.</summary>
public sealed record ProcessResult(int ExitCode, string StandardOutput, string StandardError, bool TimedOut = false, string? StartError = null)
{
    public bool Started => StartError is null;

    public bool Succeeded => Started && !TimedOut && ExitCode == 0;

    public static ProcessResult Ok(string stdout = "") => new(0, stdout, string.Empty);
}

/// <summary>Runs external programs. Replaced by a scripted fake in tests; the real one is <c>SystemProcessRunner</c>.</summary>
public interface IProcessRunner
{
    Task<ProcessResult> RunAsync(ProcessRequest request, CancellationToken cancellationToken);
}

/// <summary>
/// Read/write access to the local machine registry (HKLM only; 64-bit view). Keys are written as
/// <c>HKLM\SOFTWARE\...</c>. Replaced by an in-memory fake in tests.
/// </summary>
public interface IRegistryAccess
{
    bool KeyExists(string keyPath);

    /// <summary>Returns the raw value (int, long, string, string[], byte[]) or <c>null</c> when key or value is missing or unreadable.</summary>
    object? GetValue(string keyPath, string valueName);

    IReadOnlyList<string> GetSubKeyNames(string keyPath);

    IReadOnlyList<string> GetValueNames(string keyPath);

    void SetValue(string keyPath, string valueName, object value, RegistryValueType type);

    /// <summary>Deletes a value; returns false when it did not exist.</summary>
    bool DeleteValue(string keyPath, string valueName);
}

/// <summary>Registry value kinds the engine writes.</summary>
public enum RegistryValueType
{
    String,
    DWord,

    /// <summary>REG_BINARY (the value is a <c>byte[]</c>): the native driver's layout blob.</summary>
    Binary,

    /// <summary>REG_MULTI_SZ (the value is a <c>string[]</c>): paging files, service dependencies.</summary>
    MultiString,
}

/// <summary>Convenience readers over <see cref="IRegistryAccess"/>.</summary>
public static class RegistryAccessExtensions
{
    public static int? GetDword(this IRegistryAccess registry, string keyPath, string valueName) =>
        registry.GetValue(keyPath, valueName) switch
        {
            int i => i,
            uint u => unchecked((int)u),
            long l when l is >= int.MinValue and <= int.MaxValue => (int)l,
            _ => null,
        };

    public static string? GetString(this IRegistryAccess registry, string keyPath, string valueName) =>
        registry.GetValue(keyPath, valueName) as string;
}

/// <summary>File system facts the engine needs about SYSTEM paths. Persistence stores use System.IO on their own roots directly.</summary>
public interface IFileSystem
{
    bool FileExists(string path);

    bool DirectoryExists(string path);

    void CreateDirectory(string path);

    /// <summary>
    /// Expands 8.3 short names of the existing part of <paramref name="path"/> to long names.
    /// Returns <c>null</c> when nothing could be resolved.
    /// </summary>
    string? ResolveLongPath(string path);

    /// <summary>True when any existing component of the path is a reparse point (junction, symlink, mount point).</summary>
    bool HasReparsePoint(string path);
}

/// <summary>Static facts about the host and the environment variables exclusions may reference.</summary>
public interface IPlatform
{
    bool IsWindows { get; }

    /// <summary>For example <c>C:\Windows</c>.</summary>
    string WindowsDirectory { get; }

    /// <summary>For example <c>C:\Windows\System32</c>.</summary>
    string SystemDirectory { get; }

    /// <summary>The volume Windows is installed on, for example <c>C:</c>.</summary>
    string SystemDrive { get; }

    /// <summary>For example <c>C:\ProgramData</c>.</summary>
    string ProgramDataDirectory { get; }

    /// <summary>Resolves one of the allowed <c>%NAME%</c> variables, or <c>null</c> when unknown.</summary>
    string? GetKnownVariable(string name);
}

/// <summary>Facts about one volume. All members are <c>null</c>/false when the volume cannot be read.</summary>
public sealed record VolumeFacts(string Volume, bool Exists, string? FileSystem, long? SizeBytes, long? FreeBytes, bool? IsFixed);

/// <summary>Boot identity of the running OS session.</summary>
public sealed record BootInfo(DateTimeOffset BootTime, TimeSpan Uptime);

/// <summary>Best effort compatibility facts (<c>compatibility</c> in the report). <c>null</c> = unknown.</summary>
public sealed record SystemFacts
{
    public string? OsCaption { get; init; }
    public string? EditionId { get; init; }
    public string? Build { get; init; }
    public string? Architecture { get; init; }
    public FirmwareType? Firmware { get; init; }
    public bool? SecureBoot { get; init; }
    public bool? FastStartupEnabled { get; init; }
    public bool? HibernationEnabled { get; init; }
    public bool? DomainJoined { get; init; }
}

/// <summary>Reads host facts. Replaced by a fake in tests.</summary>
public interface ISystemInfo
{
    Task<SystemFacts> GetFactsAsync(CancellationToken cancellationToken);

    /// <summary>BitLocker protection per drive (<c>on</c>/<c>off</c>/<c>unknown</c>), or <c>null</c> when it cannot be read.</summary>
    Task<IReadOnlyDictionary<string, string>?> GetBitLockerAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken);

    VolumeFacts GetVolumeFacts(string volume);

    BootInfo GetBootInfo();

    /// <summary>True when this process runs as SYSTEM or as an elevated administrator.</summary>
    bool IsProcessElevated();

    /// <summary>User name of the process (for diagnostics).</summary>
    string CurrentIdentityName();
}

/// <summary>Protects small secrets at rest. Production uses DPAPI (LocalMachine); tests use a fake.</summary>
public interface ISecretProtector
{
    byte[] Protect(byte[] plaintext);

    /// <summary>Throws <see cref="System.Security.Cryptography.CryptographicException"/> when the data cannot be unprotected.</summary>
    byte[] Unprotect(byte[] protectedData);
}

/// <summary>Applies restrictive file permissions (SYSTEM + Administrators only). Replaced by a no-op fake in tests.</summary>
public interface IFileSecurity
{
    void RestrictToSystemAndAdministrators(string path, bool isDirectory);
}
