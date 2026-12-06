using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Security;

/// <summary>The service's long-lived P-256 key pair (one private key, used for ECDSA request signatures and ECDH secret unsealing).</summary>
public sealed class ServiceKey : IDisposable
{
    private readonly byte[] _pkcs8;
    private ECDsa? _ecdsa;
    private ECDiffieHellman? _ecdh;

    internal ServiceKey(byte[] pkcs8)
    {
        _pkcs8 = pkcs8;
        using var probe = ECDsa.Create();
        probe.ImportPkcs8PrivateKey(pkcs8, out _);
        PublicSpki = probe.ExportSubjectPublicKeyInfo();
        KeyId = SealedSecrets.KeyId(PublicSpki);
    }

    public byte[] PublicSpki { get; }

    /// <summary>Lower-case hex SHA-256 of <see cref="PublicSpki"/>.</summary>
    public string KeyId { get; }

    public static ServiceKey Generate()
    {
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        return new ServiceKey(key.ExportPkcs8PrivateKey());
    }

    /// <summary>Wraps an existing PKCS#8 key (tests and tooling).</summary>
    public static ServiceKey FromPkcs8(byte[] pkcs8) => new((byte[])pkcs8.Clone());

    internal byte[] Pkcs8 => _pkcs8;

    /// <summary>ECDSA P-256 / SHA-256 signature in DER form (what the backend verifies).</summary>
    public byte[] Sign(byte[] data)
    {
        if (_ecdsa is null)
        {
            var k = ECDsa.Create();
            k.ImportPkcs8PrivateKey(_pkcs8, out _);
            _ecdsa = k;
        }

        return _ecdsa.SignData(data, HashAlgorithmName.SHA256, DSASignatureFormat.Rfc3279DerSequence);
    }

    public ECDiffieHellman Ecdh
    {
        get
        {
            _ecdh ??= ImportEcdh();
            return _ecdh;
        }
    }

    private ECDiffieHellman ImportEcdh()
    {
        var k = ECDiffieHellman.Create();
        k.ImportPkcs8PrivateKey(_pkcs8, out _);
        return k;
    }

    public void Dispose()
    {
        _ecdsa?.Dispose();
        _ecdh?.Dispose();
        CryptographicOperations.ZeroMemory(_pkcs8);
    }
}

/// <summary>Encrypts the key file at rest. Windows: DPAPI machine scope. Elsewhere: none (the file is mode 0600, directory 0700).</summary>
public interface IKeyProtector
{
    byte Id { get; }
    byte[] Protect(byte[] data);
    byte[] Unprotect(byte[] data);
}

public sealed class NoKeyProtector : IKeyProtector
{
    public byte Id => 0;
    public byte[] Protect(byte[] data) => data;
    public byte[] Unprotect(byte[] data) => data;
}

/// <summary>DPAPI with the local-machine scope (CryptProtectData, CRYPTPROTECT_LOCAL_MACHINE): only code on this computer can decrypt, whichever account runs it. Combined with the file ACL (SYSTEM and the service account only).</summary>
public sealed class WindowsDpapiKeyProtector : IKeyProtector
{
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("DMS.AuthService.SealedDelivery.v1");
    private const uint UiForbidden = 0x1;
    private const uint LocalMachine = 0x4;

    public byte Id => 1;

    public byte[] Protect(byte[] data) => Transform(data, protect: true);

    public byte[] Unprotect(byte[] data) => Transform(data, protect: false);

    private static byte[] Transform(byte[] data, bool protect)
    {
        var input = Blob.From(data);
        var entropy = Blob.From(Entropy);
        var output = new Blob();
        try
        {
            bool ok = protect
                ? CryptProtectData(ref input, null, ref entropy, IntPtr.Zero, IntPtr.Zero, UiForbidden | LocalMachine, out output)
                : CryptUnprotectData(ref input, null, ref entropy, IntPtr.Zero, IntPtr.Zero, UiForbidden, out output);
            if (!ok)
            {
                throw new CryptographicException("The key file could not be " + (protect ? "protected" : "unprotected") + " with DPAPI.");
            }

            byte[] result = new byte[output.Length];
            Marshal.Copy(output.Data, result, 0, result.Length);
            return result;
        }
        finally
        {
            input.Free();
            entropy.Free();
            if (output.Data != IntPtr.Zero)
            {
                Marshal.Copy(new byte[output.Length], 0, output.Data, output.Length);
                LocalFree(output.Data);
            }
        }
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct Blob
    {
        public int Length;
        public IntPtr Data;

        public static Blob From(byte[] bytes)
        {
            var p = Marshal.AllocHGlobal(Math.Max(1, bytes.Length));
            Marshal.Copy(bytes, 0, p, bytes.Length);
            return new Blob { Length = bytes.Length, Data = p };
        }

        public void Free() => Marshal.FreeHGlobal(Data);
    }

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool CryptProtectData(ref Blob dataIn, string? description, ref Blob entropy, IntPtr reserved, IntPtr prompt, uint flags, out Blob dataOut);

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool CryptUnprotectData(ref Blob dataIn, string? description, ref Blob entropy, IntPtr reserved, IntPtr prompt, uint flags, out Blob dataOut);

    [DllImport("kernel32.dll")]
    private static extern IntPtr LocalFree(IntPtr handle);
}

/// <summary>What the service remembers about its key: the key itself, the backend's service id (pinned for AAD), whether the backend has the key, and a key waiting to be registered during a rotation.</summary>
internal sealed class ServiceKeyState
{
    [JsonPropertyName("pkcs8")] public string Pkcs8 { get; set; } = "";
    [JsonPropertyName("service_id")] public string? ServiceId { get; set; }
    [JsonPropertyName("registered")] public bool Registered { get; set; }
    [JsonPropertyName("pending_pkcs8")] public string? PendingPkcs8 { get; set; }
}

public interface IServiceKeyStore
{
    ServiceKey Current { get; }

    /// <summary>True once the backend accepted <see cref="Current"/>.</summary>
    bool Registered { get; }

    /// <summary>The backend's id of this service, pinned from the registration answer (it is part of every sealed field's AAD). <c>null</c> until registered.</summary>
    string? ServiceId { get; }

    /// <summary>A freshly generated key that has been saved but not yet accepted by the backend (key rotation in progress), or <c>null</c>.</summary>
    ServiceKey? Pending { get; }

    void MarkRegistered(string serviceId);

    /// <summary>Creates and saves a pending key (or returns the one already pending).</summary>
    ServiceKey BeginRotation();

    /// <summary>The backend accepted the pending key: it becomes current.</summary>
    void CommitRotation(string serviceId);

    void DiscardPending();
}

/// <summary>
/// Persists the key pair. Created on first start; never leaves the machine. Windows: file encrypted with DPAPI (machine scope) and
/// an ACL that grants only SYSTEM and the account the service runs as, with inheritance removed, applied when the file is created.
/// Linux and others: directory 0700 and file 0600, set at creation. Writes are atomic (temp file in the same directory, then rename).
/// </summary>
public sealed class ServiceKeyStore : IServiceKeyStore, IDisposable
{
    private static readonly byte[] Magic = "DMSKEY1"u8.ToArray();
    private static readonly JsonSerializerOptions Json = new() { DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull };

    private readonly string _path;
    private readonly IKeyProtector _protector;
    private readonly ILogger? _log;
    private readonly object _gate = new();
    private ServiceKeyState _state;
    private ServiceKey _current;
    private ServiceKey? _pending;

    public ServiceKeyStore(string path, ILogger? log = null, IKeyProtector? protector = null)
    {
        _path = path;
        _log = log;
        _protector = protector ?? (OperatingSystem.IsWindows() ? new WindowsDpapiKeyProtector() : new NoKeyProtector());
        EnsureDirectory(Path.GetDirectoryName(Path.GetFullPath(path))!);
        if (File.Exists(path))
        {
            _state = Read();
            _current = new ServiceKey(Convert.FromBase64String(_state.Pkcs8));
            _pending = _state.PendingPkcs8 is null ? null : new ServiceKey(Convert.FromBase64String(_state.PendingPkcs8));
            FixUnixModeIfNeeded();
        }
        else
        {
            _current = ServiceKey.Generate();
            _state = new ServiceKeyState { Pkcs8 = Convert.ToBase64String(_current.Pkcs8) };
            Write();
            _log?.LogInformation("Generated the service key pair (key id {KeyId}).", _current.KeyId);
        }
    }

    /// <summary>Default location: <c>%ProgramData%\DMS\AuthService\service-key.dat</c> on Windows, <c>/var/lib/dms-auth-service/service-key.dat</c> elsewhere.</summary>
    public static string DefaultPath() => OperatingSystem.IsWindows()
        ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "AuthService", "service-key.dat")
        : "/var/lib/dms-auth-service/service-key.dat";

    public ServiceKey Current { get { lock (_gate) { return _current; } } }
    public bool Registered { get { lock (_gate) { return _state.Registered; } } }
    public string? ServiceId { get { lock (_gate) { return _state.ServiceId; } } }
    public ServiceKey? Pending { get { lock (_gate) { return _pending; } } }

    public void MarkRegistered(string serviceId)
    {
        lock (_gate)
        {
            _state.Registered = true;
            _state.ServiceId = serviceId;
            Write();
        }
    }

    public ServiceKey BeginRotation()
    {
        lock (_gate)
        {
            if (_pending is null)
            {
                _pending = ServiceKey.Generate();
                _state.PendingPkcs8 = Convert.ToBase64String(_pending.Pkcs8);
                Write();
            }

            return _pending;
        }
    }

    public void CommitRotation(string serviceId)
    {
        lock (_gate)
        {
            if (_pending is null)
            {
                return;
            }

            _current = _pending;
            _pending = null;
            _state.Pkcs8 = Convert.ToBase64String(_current.Pkcs8);
            _state.PendingPkcs8 = null;
            _state.Registered = true;
            _state.ServiceId = serviceId;
            Write();
        }
    }

    public void DiscardPending()
    {
        lock (_gate)
        {
            _pending?.Dispose();
            _pending = null;
            if (_state.PendingPkcs8 is not null)
            {
                _state.PendingPkcs8 = null;
                Write();
            }
        }
    }

    public void Dispose()
    {
        _current.Dispose();
        _pending?.Dispose();
    }

    // ---- persistence ----

    private ServiceKeyState Read()
    {
        byte[] file = File.ReadAllBytes(_path);
        if (file.Length < Magic.Length + 1 || !file.AsSpan(0, Magic.Length).SequenceEqual(Magic))
        {
            throw new CryptographicException("The service key file is not in the expected format.");
        }

        byte[] payload = file.AsSpan(Magic.Length + 1).ToArray();
        byte[] plain = _protector.Id == file[Magic.Length] ? _protector.Unprotect(payload) : throw new CryptographicException("The service key file was written on a different platform.");
        try
        {
            return JsonSerializer.Deserialize<ServiceKeyState>(plain, Json) ?? throw new CryptographicException("The service key file is empty.");
        }
        finally
        {
            CryptographicOperations.ZeroMemory(plain);
        }
    }

    private void Write()
    {
        byte[] plain = JsonSerializer.SerializeToUtf8Bytes(_state, Json);
        byte[] blob;
        try
        {
            blob = Magic.Concat(new[] { _protector.Id }).Concat(_protector.Protect(plain)).ToArray();
        }
        finally
        {
            CryptographicOperations.ZeroMemory(plain);
        }

        string temp = _path + ".tmp";
        using (var stream = CreateRestrictedFile(temp))
        {
            stream.Write(blob);
            stream.Flush(true);
        }

        File.Move(temp, _path, overwrite: true);
    }

    private static FileStream CreateRestrictedFile(string path)
    {
        if (OperatingSystem.IsWindows())
        {
            var security = new FileSecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            foreach (var sid in OwnerSids())
            {
                security.AddAccessRule(new FileSystemAccessRule(sid, FileSystemRights.FullControl, AccessControlType.Allow));
            }

            return FileSystemAclExtensions.Create(new FileInfo(path), FileMode.Create, FileSystemRights.Write | FileSystemRights.ReadData, FileShare.None, 4096, FileOptions.None, security);
        }

        return new FileStream(path, new FileStreamOptions { Mode = FileMode.Create, Access = FileAccess.Write, Share = FileShare.None, UnixCreateMode = UnixFileMode.UserRead | UnixFileMode.UserWrite });
    }

    private static void EnsureDirectory(string dir)
    {
        if (System.IO.Directory.Exists(dir))
        {
            return;
        }

        if (OperatingSystem.IsWindows())
        {
            var security = new DirectorySecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            foreach (var sid in OwnerSids())
            {
                security.AddAccessRule(new FileSystemAccessRule(sid, FileSystemRights.FullControl, InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
            }

            System.IO.Directory.CreateDirectory(dir);
            new DirectoryInfo(dir).SetAccessControl(security);
        }
        else
        {
            System.IO.Directory.CreateDirectory(dir, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute);
        }
    }

    [System.Runtime.Versioning.SupportedOSPlatform("windows")]
    private static IEnumerable<SecurityIdentifier> OwnerSids()
    {
        yield return new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        var self = WindowsIdentity.GetCurrent().User;
        if (self is not null && !self.IsWellKnown(WellKnownSidType.LocalSystemSid))
        {
            yield return self;
        }
    }

    private void FixUnixModeIfNeeded()
    {
        if (OperatingSystem.IsWindows())
        {
            return;
        }

        var mode = File.GetUnixFileMode(_path);
        if ((mode & ~(UnixFileMode.UserRead | UnixFileMode.UserWrite)) != 0)
        {
            File.SetUnixFileMode(_path, UnixFileMode.UserRead | UnixFileMode.UserWrite);
            _log?.LogWarning("The service key file had wider permissions than 0600; they were tightened.");
        }
    }
}
