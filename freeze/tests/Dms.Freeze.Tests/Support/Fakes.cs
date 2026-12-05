using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Tests.Support;

/// <summary>A temp directory that removes itself. Used as the engine data root and as the exclusion "real" area.</summary>
public sealed class TempDirectory : IDisposable
{
    public TempDirectory()
    {
        // Resolve to a long path so no segment looks like an 8.3 name.
        string root = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "dmsfz-" + Guid.NewGuid().ToString("N")[..12]);
        Directory.CreateDirectory(root);
        Path = LongPath(root);
    }

    public string Path { get; }

    public string Combine(params string[] parts) => System.IO.Path.Combine(new[] { Path }.Concat(parts).ToArray());

    public void Dispose()
    {
        try
        {
            Directory.Delete(Path, recursive: true);
        }
        catch (IOException)
        {
        }
        catch (UnauthorizedAccessException)
        {
        }
    }

    private static string LongPath(string path)
    {
        var builder = new StringBuilder(1024);
        uint length = GetLongPathName(path, builder, (uint)builder.Capacity);
        return length > 0 && length < builder.Capacity ? builder.ToString() : path;
    }

    [System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true)]
    private static extern uint GetLongPathName(string lpszShortPath, StringBuilder lpszLongPath, uint cchBuffer);
}

public sealed class FakeClock : IClock
{
    public FakeClock(DateTimeOffset? start = null) => UtcNow = start ?? new DateTimeOffset(2026, 11, 27, 10, 0, 0, TimeSpan.Zero);

    public DateTimeOffset UtcNow { get; set; }

    public void Advance(TimeSpan by) => UtcNow += by;
}

/// <summary>A scripted process runner: first matching rule wins; every request is recorded.</summary>
public sealed class FakeProcessRunner : IProcessRunner
{
    private readonly List<(Func<ProcessRequest, bool> Match, Func<ProcessRequest, ProcessResult> Respond)> _rules = new();

    public List<ProcessRequest> Requests { get; } = new();

    public ProcessResult Default { get; set; } = new(-1, string.Empty, string.Empty, StartError: "no scripted rule matches");

    public void When(Func<ProcessRequest, bool> match, ProcessResult result) => _rules.Add((match, _ => result));

    public void When(Func<ProcessRequest, bool> match, Func<ProcessRequest, ProcessResult> respond) => _rules.Add((match, respond));

    public Task<ProcessResult> RunAsync(ProcessRequest request, CancellationToken cancellationToken)
    {
        Requests.Add(request);
        foreach ((Func<ProcessRequest, bool> match, Func<ProcessRequest, ProcessResult> respond) in _rules)
        {
            if (match(request))
            {
                return Task.FromResult(respond(request));
            }
        }

        return Task.FromResult(Default);
    }

    public static bool IsPowerShell(ProcessRequest r) => r.FileName.EndsWith("powershell.exe", StringComparison.OrdinalIgnoreCase);

    /// <summary>The decoded <c>DMSFREEZE_INPUT</c> JSON a PowerShell request carried, or null.</summary>
    public static JsonElement? InputOf(ProcessRequest r)
    {
        if (r.Environment is null || !r.Environment.TryGetValue("DMSFREEZE_INPUT", out string? b64))
        {
            return null;
        }

        using JsonDocument doc = JsonDocument.Parse(Convert.FromBase64String(b64));
        return doc.RootElement.Clone();
    }

    /// <summary>The script text of a PowerShell request (decoded from -EncodedCommand).</summary>
    public static string ScriptOf(ProcessRequest r)
    {
        int i = r.Arguments.ToList().IndexOf("-EncodedCommand");
        return i < 0 ? string.Empty : Encoding.Unicode.GetString(Convert.FromBase64String(r.Arguments[i + 1]));
    }

    /// <summary>Wraps a JSON document the way the real PowerShell wrapper prints it.</summary>
    public static ProcessResult PowerShellOutput(string json) =>
        new(0, "noise before\r\nDMSFREEZE_JSON:" + Convert.ToBase64String(Encoding.UTF8.GetBytes(json)) + "\r\n", string.Empty);

    public static ProcessResult PowerShellOutput(object value) => PowerShellOutput(FreezeJson.Serialize(value));

    public static ProcessResult PowerShellFatal(string type, string message) =>
        PowerShellOutput("{\"__fatal\":{\"type\":\"" + type + "\",\"message\":\"" + message.Replace("\"", "'") + "\",\"native\":\"\"}}");
}

public sealed class FakeRegistry : IRegistryAccess
{
    private readonly Dictionary<string, Dictionary<string, object>> _keys = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Writes { get; } = new();

    public FakeRegistry Set(string keyPath, string name, object value)
    {
        if (!_keys.TryGetValue(keyPath, out Dictionary<string, object>? values))
        {
            values = new Dictionary<string, object>(StringComparer.OrdinalIgnoreCase);
            _keys[keyPath] = values;
        }

        values[name] = value;
        return this;
    }

    public FakeRegistry AddKey(string keyPath)
    {
        if (!_keys.ContainsKey(keyPath))
        {
            _keys[keyPath] = new Dictionary<string, object>(StringComparer.OrdinalIgnoreCase);
        }

        return this;
    }

    public bool KeyExists(string keyPath) => _keys.ContainsKey(keyPath);

    public object? GetValue(string keyPath, string valueName) =>
        _keys.TryGetValue(keyPath, out Dictionary<string, object>? v) && v.TryGetValue(valueName, out object? value) ? value : null;

    public IReadOnlyList<string> GetSubKeyNames(string keyPath)
    {
        string prefix = keyPath.TrimEnd('\\') + "\\";
        return _keys.Keys
            .Where(k => k.StartsWith(prefix, StringComparison.OrdinalIgnoreCase))
            .Select(k => k[prefix.Length..].Split('\\')[0])
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToList();
    }

    public IReadOnlyList<string> GetValueNames(string keyPath) =>
        _keys.TryGetValue(keyPath, out Dictionary<string, object>? v) ? v.Keys.ToList() : new List<string>();

    public void SetValue(string keyPath, string valueName, object value, RegistryValueType type)
    {
        Writes.Add($"{keyPath}!{valueName}={value}");
        Set(keyPath, valueName, value);
    }

    public bool DeleteValue(string keyPath, string valueName)
    {
        Writes.Add($"{keyPath}!{valueName} deleted");
        return _keys.TryGetValue(keyPath, out Dictionary<string, object>? v) && v.Remove(valueName);
    }

    public static FakeRegistry ForEdition(string editionId)
    {
        var registry = new FakeRegistry();
        registry.Set(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion", "EditionID", editionId);
        return registry;
    }
}

public sealed class FakeFileSystem : IFileSystem
{
    private readonly HashSet<string> _directories = new(StringComparer.OrdinalIgnoreCase);
    private readonly HashSet<string> _files = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Short path prefix (<c>C:\PROGRA~1</c>) to the long path it stands for.</summary>
    public Dictionary<string, string> ShortNames { get; } = new(StringComparer.OrdinalIgnoreCase);

    public HashSet<string> ReparsePoints { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<string> CreatedDirectories { get; } = new();

    /// <summary>Paths below this root are answered by the real file system.</summary>
    public string? RealRoot { get; set; }

    public FakeFileSystem WithDirectory(string path)
    {
        _directories.Add(path.TrimEnd('\\'));
        return this;
    }

    public FakeFileSystem WithFile(string path)
    {
        _files.Add(path);
        return this;
    }

    private bool IsReal(string path) => RealRoot is not null && path.StartsWith(RealRoot, StringComparison.OrdinalIgnoreCase);

    public bool FileExists(string path) => _files.Contains(path) || (IsReal(path) && File.Exists(path));

    public bool DirectoryExists(string path) => _directories.Contains(path.TrimEnd('\\')) || (IsReal(path) && Directory.Exists(path));

    public void CreateDirectory(string path)
    {
        if (IsReal(path))
        {
            Directory.CreateDirectory(path);
        }

        _directories.Add(path.TrimEnd('\\'));
        CreatedDirectories.Add(path);
    }

    public string? ResolveLongPath(string path)
    {
        if (DirectoryExists(path) || FileExists(path))
        {
            return path;
        }

        foreach ((string shortPath, string longPath) in ShortNames.OrderByDescending(p => p.Key.Length))
        {
            if (path.StartsWith(shortPath, StringComparison.OrdinalIgnoreCase))
            {
                return longPath + path[shortPath.Length..];
            }
        }

        return IsReal(path) ? path : null;
    }

    public bool HasReparsePoint(string path) =>
        ReparsePoints.Any(r => path.StartsWith(r, StringComparison.OrdinalIgnoreCase));
}

public sealed class FakePlatform : IPlatform
{
    public bool IsWindows { get; set; } = true;

    public string WindowsDirectory { get; set; } = @"C:\Windows";

    public string SystemDirectory { get; set; } = @"C:\Windows\System32";

    public string SystemDrive { get; set; } = "C:";

    public string ProgramDataDirectory { get; set; } = @"C:\ProgramData";

    public Dictionary<string, string> Variables { get; } = new(StringComparer.OrdinalIgnoreCase)
    {
        ["SystemRoot"] = @"C:\Windows",
        ["WinDir"] = @"C:\Windows",
        ["SystemDrive"] = "C:",
        ["ProgramData"] = @"C:\ProgramData",
        ["ProgramFiles"] = @"C:\Program Files",
    };

    public string? GetKnownVariable(string name) => Variables.TryGetValue(name, out string? value) ? value : null;
}

public sealed class FakeSystemInfo : ISystemInfo
{
    private readonly FakeClock _clock;

    public FakeSystemInfo(FakeClock clock)
    {
        _clock = clock;
        BootTime = clock.UtcNow - TimeSpan.FromMinutes(5);
    }

    public SystemFacts Facts { get; set; } = new()
    {
        OsCaption = "Microsoft Windows 10 Enterprise",
        EditionId = "Enterprise",
        Build = "19045",
        Architecture = "x64",
        Firmware = FirmwareType.Uefi,
        SecureBoot = true,
        FastStartupEnabled = false,
        HibernationEnabled = false,
        DomainJoined = false,
    };

    public Dictionary<string, string>? BitLocker { get; set; } = new() { ["C:"] = "off" };

    public Dictionary<string, VolumeFacts> Volumes { get; } = new(StringComparer.OrdinalIgnoreCase)
    {
        ["C:"] = new("C:", true, "NTFS", 255_000_000_000, 90_000_000_000, true),
    };

    public DateTimeOffset BootTime { get; set; }

    public bool Elevated { get; set; } = true;

    public string Identity { get; set; } = "NT AUTHORITY\\SYSTEM";

    public Task<SystemFacts> GetFactsAsync(CancellationToken cancellationToken) => Task.FromResult(Facts);

    public Task<IReadOnlyDictionary<string, string>?> GetBitLockerAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken) =>
        Task.FromResult<IReadOnlyDictionary<string, string>?>(BitLocker);

    public VolumeFacts GetVolumeFacts(string volume) =>
        Volumes.TryGetValue(volume, out VolumeFacts? facts) ? facts : new VolumeFacts(volume, false, null, null, null, null);

    public BootInfo GetBootInfo() => new(BootTime, _clock.UtcNow - BootTime);

    public bool IsProcessElevated() => Elevated;

    public string CurrentIdentityName() => Identity;

    /// <summary>Simulates a fresh boot: the boot time becomes "just now".</summary>
    public void NewBoot() => BootTime = _clock.UtcNow - TimeSpan.FromSeconds(20);
}

/// <summary>Reversible fake protector (the real one is DPAPI). Fails on data it did not protect.</summary>
public sealed class FakeSecretProtector : ISecretProtector
{
    private static readonly byte[] Magic = Encoding.ASCII.GetBytes("FAKEDPAPI");

    public byte[] Protect(byte[] plaintext) => Magic.Concat(plaintext.Select(b => (byte)(b ^ 0x5A))).ToArray();

    public byte[] Unprotect(byte[] protectedData)
    {
        if (protectedData.Length < Magic.Length || !protectedData.AsSpan(0, Magic.Length).SequenceEqual(Magic))
        {
            throw new CryptographicException("not protected by the fake protector");
        }

        return protectedData.Skip(Magic.Length).Select(b => (byte)(b ^ 0x5A)).ToArray();
    }
}

public sealed class FakeRestartExecutor : IRestartExecutor
{
    public List<(int Delay, string Message)> Scheduled { get; } = new();

    public int CancelCalls { get; private set; }

    public RestartExecution Result { get; set; } = new(true, false, null);

    public bool CancelResult { get; set; } = true;

    public Task<RestartExecution> ScheduleAsync(int delaySeconds, string message, CancellationToken cancellationToken)
    {
        Scheduled.Add((delaySeconds, message));
        return Task.FromResult(Result);
    }

    public Task<bool> CancelAsync(CancellationToken cancellationToken)
    {
        CancelCalls++;
        return Task.FromResult(CancelResult);
    }
}

public sealed class FakeSessionEnumerator : ISessionEnumerator
{
    public List<UserSession> Sessions { get; } = new();

    public IReadOnlyList<UserSession> GetSessions() => Sessions;

    public FakeSessionEnumerator SignIn(string user, int id = 1)
    {
        Sessions.Add(new UserSession(id, user, "PC", SessionConnectState.Active, true));
        return this;
    }
}
