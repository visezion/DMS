using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService.Grace;

/// <summary>
/// Remembers which users DMS verified successfully on THIS device and when, for the <c>offline_grace</c> sign-in policy.
/// It answers one question only: "was this user verified here within the last N hours?". It never holds a password or a password hash.
/// </summary>
public interface IOfflineGraceStore
{
    /// <summary>Records a successful verification now. Never throws: a store problem must not turn a good sign-in into an error.</summary>
    void RecordSuccess(string username);

    /// <summary>True when <paramref name="username"/> was recorded no longer than <paramref name="window"/> ago (and not in the future).</summary>
    bool WasVerifiedWithin(string username, TimeSpan window);
}

/// <summary>Used when no store is configured (tests, tools): nobody is ever inside the grace period.</summary>
public sealed class NullGraceStore : IOfflineGraceStore
{
    public void RecordSuccess(string username)
    {
    }

    public bool WasVerifiedWithin(string username, TimeSpan window) => false;
}

/// <summary>Protects the grace data at rest. Production uses DPAPI; the seam exists so the store can be tested on its own.</summary>
public interface IGraceProtector
{
    byte[] Protect(byte[] clear);

    /// <summary>Returns <c>null</c> when the blob cannot be decrypted (other account, damaged file): the store then starts empty, which fails closed.</summary>
    byte[]? Unprotect(byte[] blob);
}

/// <summary>
/// Windows DPAPI in the scope of the account the logon service runs as (LocalSystem), with a fixed entropy string. Called through P/Invoke so the
/// service needs no extra package.
/// </summary>
public sealed class DpapiGraceProtector : IGraceProtector
{
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("DMS.Logon.OfflineGrace.v1");
    private const int UiForbidden = 0x1;

    public byte[] Protect(byte[] clear) => Transform(clear, protect: true) ?? throw new CryptographicException("DPAPI could not protect the offline grace data.");

    public byte[]? Unprotect(byte[] blob) => Transform(blob, protect: false);

    [StructLayout(LayoutKind.Sequential)]
    private struct DataBlob
    {
        public int Size;
        public IntPtr Data;
    }

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool CryptProtectData(ref DataBlob input, string? description, ref DataBlob entropy, IntPtr reserved, IntPtr prompt, int flags, out DataBlob output);

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool CryptUnprotectData(ref DataBlob input, IntPtr description, ref DataBlob entropy, IntPtr reserved, IntPtr prompt, int flags, out DataBlob output);

    [DllImport("kernel32.dll")]
    private static extern IntPtr LocalFree(IntPtr handle);

    private static byte[]? Transform(byte[] data, bool protect)
    {
        IntPtr input = Marshal.AllocHGlobal(Math.Max(1, data.Length));
        IntPtr entropy = Marshal.AllocHGlobal(Entropy.Length);
        try
        {
            Marshal.Copy(data, 0, input, data.Length);
            Marshal.Copy(Entropy, 0, entropy, Entropy.Length);
            var inBlob = new DataBlob { Size = data.Length, Data = input };
            var entropyBlob = new DataBlob { Size = Entropy.Length, Data = entropy };
            bool ok = protect
                ? CryptProtectData(ref inBlob, "DMS offline grace", ref entropyBlob, IntPtr.Zero, IntPtr.Zero, UiForbidden, out DataBlob outBlob)
                : CryptUnprotectData(ref inBlob, IntPtr.Zero, ref entropyBlob, IntPtr.Zero, IntPtr.Zero, UiForbidden, out outBlob);
            if (!ok)
            {
                return null;
            }

            try
            {
                byte[] result = new byte[outBlob.Size];
                Marshal.Copy(outBlob.Data, result, 0, outBlob.Size);
                return result;
            }
            finally
            {
                LocalFree(outBlob.Data);
            }
        }
        finally
        {
            Marshal.FreeHGlobal(input);
            Marshal.FreeHGlobal(entropy);
        }
    }
}

/// <summary>
/// File-backed grace store. Content: a random per-device key (32 bytes) and a list of <c>HMAC-SHA256(key, normalised user name)</c> with the time of the
/// last successful verification. No password and no password hash is ever stored; without the device key the user names cannot be recovered or
/// even tested. The whole document is DPAPI-protected and the file is readable by SYSTEM only. Size is bounded (<see cref="MaxEntries"/> users,
/// entries older than <see cref="MaxRetention"/> are dropped; the oldest go first when full).
/// </summary>
public sealed class FileOfflineGraceStore : IOfflineGraceStore
{
    public const int MaxEntries = 256;
    public const long MaxFileBytes = 128 * 1024;
    public static readonly TimeSpan MaxRetention = TimeSpan.FromHours(720);
    private static readonly TimeSpan FutureSkew = TimeSpan.FromMinutes(5);

    private readonly string _path;
    private readonly IGraceProtector _protector;
    private readonly ILogger? _logger;
    private readonly TimeProvider _time;
    private readonly bool _restrictToSystem;
    private readonly object _gate = new();
    private byte[]? _key;
    private Dictionary<string, long> _entries = [];
    private bool _loaded;

    public FileOfflineGraceStore(string path, IGraceProtector protector, ILogger? logger = null, TimeProvider? time = null, bool restrictToSystem = true)
    {
        _path = path;
        _protector = protector;
        _logger = logger;
        _time = time ?? TimeProvider.System;
        _restrictToSystem = restrictToSystem;
    }

    public static string DefaultPath => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Identity", "grace.dat");

    /// <summary>Lower-case, trimmed. Deliberately no domain or realm stripping: the user must type the same name that was verified.</summary>
    public static string Normalise(string username) => username.Trim().ToLowerInvariant();

    public void RecordSuccess(string username)
    {
        try
        {
            lock (_gate)
            {
                EnsureLoaded();
                long now = _time.GetUtcNow().ToUnixTimeSeconds();
                _entries[Hash(username)] = now;
                Prune(now);
                Save();
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or CryptographicException or JsonException)
        {
            _logger?.LogWarning("offline grace record could not be saved ({Error})", ex.GetType().Name);
        }
    }

    public bool WasVerifiedWithin(string username, TimeSpan window)
    {
        try
        {
            lock (_gate)
            {
                EnsureLoaded();
                if (!_entries.TryGetValue(Hash(username), out long at))
                {
                    return false;
                }

                DateTimeOffset when = DateTimeOffset.FromUnixTimeSeconds(at);
                DateTimeOffset now = _time.GetUtcNow();
                return when <= now + FutureSkew && now - when <= window && window <= MaxRetention;
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or CryptographicException or JsonException)
        {
            _logger?.LogWarning("offline grace record could not be read ({Error})", ex.GetType().Name);
            return false; // fail closed
        }
    }

    private string Hash(string username)
    {
        using var hmac = new HMACSHA256(_key!);
        return Convert.ToBase64String(hmac.ComputeHash(Encoding.UTF8.GetBytes(Normalise(username))));
    }

    private void EnsureLoaded()
    {
        if (_loaded)
        {
            return;
        }

        _loaded = true;
        try
        {
            var info = new FileInfo(_path);
            if (info.Exists && info.Length <= MaxFileBytes)
            {
                byte[]? clear = _protector.Unprotect(File.ReadAllBytes(_path));
                if (clear is not null && TryParse(clear))
                {
                    return;
                }
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or JsonException or FormatException)
        {
            // an unreadable store is an empty store: nobody is in grace until they sign in online again
        }

        _key = RandomNumberGenerator.GetBytes(32);
        _entries = [];
    }

    private bool TryParse(byte[] clear)
    {
        try
        {
            using JsonDocument doc = JsonDocument.Parse(clear);
            byte[] key = Convert.FromBase64String(doc.RootElement.GetProperty("key").GetString() ?? "");
            if (key.Length != 32)
            {
                return false;
            }

            var entries = new Dictionary<string, long>();
            foreach (JsonElement item in doc.RootElement.GetProperty("users").EnumerateArray())
            {
                if (entries.Count >= MaxEntries)
                {
                    break;
                }

                entries[item.GetProperty("h").GetString() ?? ""] = item.GetProperty("t").GetInt64();
            }

            _key = key;
            _entries = entries;
            return true;
        }
        finally
        {
            CryptographicOperations.ZeroMemory(clear);
        }
    }

    private void Prune(long nowUnix)
    {
        long oldest = nowUnix - (long)MaxRetention.TotalSeconds;
        foreach (string stale in _entries.Where(e => e.Value < oldest).Select(e => e.Key).ToList())
        {
            _entries.Remove(stale);
        }

        while (_entries.Count > MaxEntries)
        {
            _entries.Remove(_entries.MinBy(e => e.Value).Key);
        }
    }

    private void Save()
    {
        string json = JsonSerializer.Serialize(new
        {
            v = 1,
            key = Convert.ToBase64String(_key!),
            users = _entries.Select(e => new { h = e.Key, t = e.Value }),
        });
        byte[] clear = Encoding.UTF8.GetBytes(json);
        byte[] blob;
        try
        {
            blob = _protector.Protect(clear);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(clear);
        }

        string? dir = Path.GetDirectoryName(_path);
        if (!string.IsNullOrEmpty(dir))
        {
            Directory.CreateDirectory(dir);
        }

        string temp = _path + ".tmp";
        if (_restrictToSystem)
        {
            new FileInfo(temp).Delete();
            using var stream = new FileInfo(temp).Create(FileMode.CreateNew, FileSystemRights.Write | FileSystemRights.ReadPermissions | FileSystemRights.ChangePermissions,
                FileShare.None, 4096, FileOptions.None, BuildSystemOnlySecurity());
            stream.Write(blob);
        }
        else
        {
            File.WriteAllBytes(temp, blob);
        }

        File.Move(temp, _path, overwrite: true);
    }

    /// <summary>Owner SYSTEM, one rule (SYSTEM full control), inheritance cut: no user and no Administrators group can read the file without taking ownership.</summary>
    public static FileSecurity BuildSystemOnlySecurity()
    {
        var security = new FileSecurity();
        var system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        security.SetOwner(system);
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        security.AddAccessRule(new FileSystemAccessRule(system, FileSystemRights.FullControl, AccessControlType.Allow));
        return security;
    }
}
