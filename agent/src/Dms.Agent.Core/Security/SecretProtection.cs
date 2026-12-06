using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Security;

/// <summary>Encrypts a secret for storage at rest. Production: DPAPI machine scope. Tests: a fake (nothing touches the real system).</summary>
public interface ISecretProtector
{
    byte[] Protect(byte[] plain);

    /// <exception cref="CryptographicException">The blob was not produced by this protector on this machine, or it is damaged.</exception>
    byte[] Unprotect(byte[] protectedData);
}

/// <summary>
/// DPAPI with <c>CRYPTPROTECT_LOCAL_MACHINE</c>: the blob is bound to this computer (copying the file elsewhere, or reading a backup or the
/// disk offline, yields nothing). Machine scope is required because the service runs as LocalSystem and must still open it after a profile change.
/// It is NOT a barrier against other code running on this same computer: that is the job of the SYSTEM-only ACL on the folder.
/// </summary>
public sealed class DpapiMachineProtector : ISecretProtector
{
    private const uint CryptProtectUiForbidden = 0x1;
    private const uint CryptProtectLocalMachine = 0x4;
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("DMS.Agent.SecretStore.v1");

    public byte[] Protect(byte[] plain) => Transform(plain, protect: true);

    public byte[] Unprotect(byte[] protectedData) => Transform(protectedData, protect: false);

    private static byte[] Transform(byte[] input, bool protect)
    {
        if (!OperatingSystem.IsWindows())
        {
            throw new PlatformNotSupportedException("DPAPI is only available on Windows.");
        }

        var inBlob = new DataBlob();
        var entropyBlob = new DataBlob();
        var outBlob = new DataBlob();
        IntPtr inPtr = Marshal.AllocHGlobal(input.Length);
        IntPtr entropyPtr = Marshal.AllocHGlobal(Entropy.Length);
        try
        {
            Marshal.Copy(input, 0, inPtr, input.Length);
            Marshal.Copy(Entropy, 0, entropyPtr, Entropy.Length);
            inBlob.cbData = input.Length;
            inBlob.pbData = inPtr;
            entropyBlob.cbData = Entropy.Length;
            entropyBlob.pbData = entropyPtr;

            bool ok = protect
                ? CryptProtectData(ref inBlob, "DMS Agent secret", ref entropyBlob, IntPtr.Zero, IntPtr.Zero, CryptProtectUiForbidden | CryptProtectLocalMachine, ref outBlob)
                : CryptUnprotectData(ref inBlob, IntPtr.Zero, ref entropyBlob, IntPtr.Zero, IntPtr.Zero, CryptProtectUiForbidden, ref outBlob);
            if (!ok)
            {
                throw new CryptographicException(new Win32Exception(Marshal.GetLastWin32Error()).Message);
            }

            byte[] result = new byte[outBlob.cbData];
            Marshal.Copy(outBlob.pbData, result, 0, outBlob.cbData);
            return result;
        }
        finally
        {
            if (outBlob.pbData != IntPtr.Zero)
            {
                // Wipe the clear text that DPAPI allocated before giving the memory back.
                if (!protect && outBlob.cbData > 0)
                {
                    Marshal.Copy(new byte[outBlob.cbData], 0, outBlob.pbData, outBlob.cbData);
                }

                LocalFree(outBlob.pbData);
            }

            Marshal.FreeHGlobal(inPtr);
            Marshal.FreeHGlobal(entropyPtr);
        }
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct DataBlob
    {
        public int cbData;
        public IntPtr pbData;
    }

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CryptProtectData(ref DataBlob dataIn, string description, ref DataBlob entropy, IntPtr reserved, IntPtr prompt, uint flags, ref DataBlob dataOut);

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CryptUnprotectData(ref DataBlob dataIn, IntPtr description, ref DataBlob entropy, IntPtr reserved, IntPtr prompt, uint flags, ref DataBlob dataOut);

    [DllImport("kernel32.dll")]
    private static extern IntPtr LocalFree(IntPtr handle);
}

/// <summary>
/// Files that hold secrets: written protected (magic header + protector output) into a folder that is restricted to SYSTEM and Administrators
/// before the first secret is written. Reading transparently accepts the legacy plain-text layout so that existing installations migrate
/// on first use.
/// </summary>
public sealed class SecretFileStore
{
    internal static readonly byte[] Magic = Encoding.ASCII.GetBytes("DMSSEC1\n");

    private readonly ISecretProtector _protector;
    private readonly Action<string>? _hardenDirectory;

    /// <param name="protector">DPAPI in production.</param>
    /// <param name="hardenDirectory">Restricts a folder to SYSTEM+Administrators (production). <c>null</c> in tests: no ACL is changed.</param>
    public SecretFileStore(ISecretProtector protector, Action<string>? hardenDirectory)
    {
        _protector = protector;
        _hardenDirectory = hardenDirectory;
    }

    public static bool IsProtectedBlob(byte[] content) =>
        content.Length > Magic.Length && content.AsSpan(0, Magic.Length).SequenceEqual(Magic);

    /// <summary>The clear text, or <c>null</c> when the file does not exist. A legacy plain-text file is returned as it is (see <see cref="IsProtectedFile"/>).</summary>
    public byte[]? Read(string path)
    {
        if (!File.Exists(path))
        {
            return null;
        }

        byte[] content = File.ReadAllBytes(path);
        return IsProtectedBlob(content) ? _protector.Unprotect(content[Magic.Length..]) : content;
    }

    public bool IsProtectedFile(string path) => File.Exists(path) && IsProtectedBlob(File.ReadAllBytes(path));

    public void Write(string path, byte[] plain)
    {
        string? directory = Path.GetDirectoryName(path);
        if (!string.IsNullOrEmpty(directory))
        {
            Directory.CreateDirectory(directory);
            TryHarden(directory);
        }

        byte[] blob = [.. Magic, .. _protector.Protect(plain)];
        string temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            File.WriteAllBytes(temp, blob);
            File.Move(temp, path, true);
        }
        finally
        {
            if (File.Exists(temp))
            {
                File.Delete(temp);
            }
        }
    }

    /// <summary>Overwrites a file with zeros before deleting it (best effort: not a guarantee on SSDs or journaling volumes).</summary>
    public static void ShredFile(string path)
    {
        try
        {
            if (!File.Exists(path))
            {
                return;
            }

            long length = new FileInfo(path).Length;
            using (var stream = new FileStream(path, FileMode.Open, FileAccess.Write, FileShare.None))
            {
                stream.Write(new byte[Math.Max(0, (int)Math.Min(length, 1_048_576))]);
                stream.Flush(true);
            }
        }
        catch
        {
            // Deleting is what matters.
        }

        try
        {
            File.Delete(path);
        }
        catch
        {
            // Reported by the caller through the file still existing.
        }
    }

    private void TryHarden(string directory)
    {
        try
        {
            _hardenDirectory?.Invoke(directory);
        }
        catch
        {
            // A folder that cannot be restricted (not elevated) is reported by the self-diagnostics; the secret is still DPAPI-protected.
        }
    }
}

/// <summary>
/// The device's Ed25519 request-signing private key at rest. Only the storage of the 32 key bytes lives here; how requests are signed
/// stays in <c>ApiClient</c>. A legacy plain-text key (<c>device-request-signing.sk.b64</c>) is migrated transparently on first use: the same
/// key keeps its identity, so enrolled devices keep working.
/// </summary>
public sealed class DeviceKeyStore
{
    private readonly SecretFileStore _store;
    private readonly string _protectedPath;
    private readonly string _legacyPath;

    public DeviceKeyStore(SecretFileStore store, string protectedPath, string legacyPlainPath)
    {
        _store = store;
        _protectedPath = protectedPath;
        _legacyPath = legacyPlainPath;
    }

    /// <summary>What the last <see cref="GetOrCreate"/> did: <c>existing</c>, <c>migrated_legacy</c> or <c>created</c>.</summary>
    public string LastAction { get; private set; } = "none";

    /// <summary>True when the legacy plain-text file could not be removed after the migration (reported by the diagnostics).</summary>
    public bool LegacyFileStillPresent => File.Exists(_legacyPath);

    private byte[]? _cached;

    public byte[] GetOrCreate() => _cached is { } cached ? [.. cached] : (_cached = Load()) is { } loaded ? [.. loaded] : throw new InvalidOperationException();

    private byte[] Load()
    {
        if (File.Exists(_protectedPath))
        {
            byte[]? stored = _store.Read(_protectedPath);
            if (stored is { Length: 32 })
            {
                LastAction = "existing";
                RemoveLegacyIfPresent();
                return stored;
            }

            // Damaged or from another machine: never silently invent a new identity.
            throw new CryptographicException("The protected device key could not be read; re-enrol the device.");
        }

        byte[]? legacy = ReadLegacy();
        if (legacy is not null)
        {
            _store.Write(_protectedPath, legacy);
            RemoveLegacyIfPresent();
            LastAction = "migrated_legacy";
            return legacy;
        }

        byte[] created = RandomNumberGenerator.GetBytes(32);
        _store.Write(_protectedPath, created);
        LastAction = "created";
        return created;
    }

    private byte[]? ReadLegacy()
    {
        if (!File.Exists(_legacyPath))
        {
            return null;
        }

        try
        {
            byte[] decoded = Convert.FromBase64String(File.ReadAllText(_legacyPath).Trim());
            return decoded.Length == 32 ? decoded : null;
        }
        catch (FormatException)
        {
            return null;
        }
    }

    private void RemoveLegacyIfPresent()
    {
        if (File.Exists(_legacyPath))
        {
            SecretFileStore.ShredFile(_legacyPath);
        }
    }
}
