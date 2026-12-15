using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Power;

/// <summary>A network card as Windows lists it (the fields the wired-card filter and the wake settings need).</summary>
public sealed record NicAdapter(
    string Name,
    string Description,
    string Mac,
    string InterfaceGuid,
    string PnpDeviceId,
    bool LinkUp,
    int InterfaceType,
    int NdisPhysicalMedium,
    bool HardwareInterface,
    bool Virtual);

/// <summary>An advanced-property keyword of a card: whether the driver has it at all, and the stored value (null = not stored, the driver default applies).</summary>
public sealed record KeywordState(bool Present, string? Value);

/// <summary>
/// The Windows interfaces behind a network card's Power Management tab. The real implementation (<see cref="WindowsNicPowerApi"/>) reads and
/// writes WMI and the registry; tests use a fake. Nothing here ever disables or restarts an adapter.
/// </summary>
public interface INicPowerApi
{
    IReadOnlyList<NicAdapter> GetAdapters();

    /// <summary><c>MSPower_DeviceWakeEnable.Enable</c>; null when the card has no such instance.</summary>
    bool? GetWakeEnable(NicAdapter nic);

    void SetWakeEnable(NicAdapter nic, bool enable);

    /// <summary><c>MSNdis_DeviceWakeOnMagicPacketOnly.EnableWakeOnMagicPacketOnly</c>; null when the card has no such instance.</summary>
    bool? GetMagicOnly(NicAdapter nic);

    void SetMagicOnly(NicAdapter nic, bool enable);

    KeywordState GetKeyword(NicAdapter nic, string keyword);

    void SetKeyword(NicAdapter nic, string keyword, string value);

    /// <summary>Removes a stored keyword value (undo of a value that did not exist before).</summary>
    void ClearKeyword(NicAdapter nic, string keyword);
}

/// <summary>HKLM DWORD values (Fast Startup and its Group Policy). Paths start with <c>HKLM\</c>.</summary>
public interface IPowerRegistry
{
    int? GetDword(string keyPath, string name);

    void SetDword(string keyPath, string name, int value);
}

public sealed class WmiUnavailableException(string message, Exception? inner = null) : Exception(message, inner);

/// <summary>Read and call WMI (the vendor BIOS interfaces and the computer's manufacturer). Missing namespace or class: <see cref="WmiUnavailableException"/>.</summary>
public interface IWmi
{
    IReadOnlyList<IReadOnlyDictionary<string, object?>> Query(string wmiNamespace, string wql);

    /// <summary>Calls <paramref name="method"/> on the first instance of <paramref name="className"/>; returns the output parameters (including <c>ReturnValue</c>).</summary>
    IReadOnlyDictionary<string, object?> Invoke(string wmiNamespace, string className, string method, IReadOnlyDictionary<string, object?> arguments);
}

/// <summary>
/// A BIOS administrator password held only as long as it is needed. Dispose clears the buffer. It has no <c>ToString</c> and is never logged.
/// </summary>
public sealed class BiosPassword : IDisposable
{
    private readonly byte[] _utf8;

    public BiosPassword(byte[] utf8) => _utf8 = utf8;

    public byte[] Utf8Bytes => _utf8;

    /// <summary>The text, for the vendor calls that take a string. The string itself cannot be cleared; keep it local.</summary>
    public string AsString() => Encoding.UTF8.GetString(_utf8);

    public void Dispose() => CryptographicOperations.ZeroMemory(_utf8);

    public override string ToString() => "(BIOS password)";
}

/// <summary>
/// "dms-bios-v1": the server seals the BIOS administrator password to THIS computer's key, exactly like "dms-backup-v1" (ECDH P-256, HKDF-SHA256,
/// AES-256-GCM, wire "v1.kid.b64url(ephemeral SPKI).b64url(nonce).b64url(ciphertext).b64url(tag)") but with the info string
/// <c>dms-bios-v1|kid|device id (lower case)|bios</c>. The plaintext is the password as UTF-8 (a JSON object with a string "password" is accepted too).
/// </summary>
public static class BiosSealedPassword
{
    public const string Scheme = "dms-bios-v1";

    public static string Info(string keyId, string deviceId) => $"{Scheme}|{keyId}|{deviceId.ToLowerInvariant()}|bios";

    /// <summary>Throws <see cref="CryptographicException"/> (or <see cref="FormatException"/>) when the blob was made for another key or device or was changed.</summary>
    public static BiosPassword Open(string sealedValue, ECDiffieHellman devicePrivate, string deviceId)
    {
        string[] p = sealedValue.Split('.');
        if (p.Length != 6 || p[0] != "v1")
        {
            throw new CryptographicException("Unrecognised sealed value.");
        }

        using ECDiffieHellman ephemeralPublic = ECDiffieHellman.Create();
        ephemeralPublic.ImportSubjectPublicKeyInfo(FromB64u(p[2]), out _);
        byte[] z = devicePrivate.DeriveRawSecretAgreement(ephemeralPublic.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(p[1], deviceId));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        CryptographicOperations.ZeroMemory(z);
        try
        {
            byte[] cipher = FromB64u(p[4]);
            byte[] plain = new byte[cipher.Length];
            using var aes = new AesGcm(key, 16);
            aes.Decrypt(FromB64u(p[3]), cipher, FromB64u(p[5]), plain, info);

            return new BiosPassword(Unwrap(plain));
        }
        finally
        {
            CryptographicOperations.ZeroMemory(key);
        }
    }

    private static byte[] Unwrap(byte[] plain)
    {
        if (plain.Length > 0 && plain[0] == (byte)'{')
        {
            try
            {
                using var doc = System.Text.Json.JsonDocument.Parse(plain);
                if (doc.RootElement.ValueKind == System.Text.Json.JsonValueKind.Object
                    && doc.RootElement.TryGetProperty("password", out System.Text.Json.JsonElement pw)
                    && pw.ValueKind == System.Text.Json.JsonValueKind.String)
                {
                    byte[] unwrapped = Encoding.UTF8.GetBytes(pw.GetString()!);
                    CryptographicOperations.ZeroMemory(plain);
                    return unwrapped;
                }
            }
            catch (System.Text.Json.JsonException)
            {
                // not JSON: the password itself starts with '{'
            }
        }

        return plain;
    }

    /// <summary>What the server does; used by tests to prove the round trip without the PHP code.</summary>
    public static string Seal(string plaintext, byte[] devicePublicSpki, string keyId, string deviceId)
    {
        using ECDiffieHellman device = ECDiffieHellman.Create();
        device.ImportSubjectPublicKeyInfo(devicePublicSpki, out _);
        using ECDiffieHellman ephemeral = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        byte[] z = ephemeral.DeriveRawSecretAgreement(device.PublicKey);
        byte[] info = Encoding.UTF8.GetBytes(Info(keyId, deviceId));
        byte[] key = HKDF.DeriveKey(HashAlgorithmName.SHA256, z, 32, salt: [], info: info);
        byte[] nonce = RandomNumberGenerator.GetBytes(12);
        byte[] plain = Encoding.UTF8.GetBytes(plaintext);
        byte[] cipher = new byte[plain.Length];
        byte[] tag = new byte[16];
        using (var aes = new AesGcm(key, 16))
        {
            aes.Encrypt(nonce, plain, cipher, tag, info);
        }

        return string.Join('.', "v1", keyId, B64u(ephemeral.ExportSubjectPublicKeyInfo()), B64u(nonce), B64u(cipher), B64u(tag));
    }

    private static string B64u(byte[] data) => Convert.ToBase64String(data).TrimEnd('=').Replace('+', '-').Replace('/', '_');

    private static byte[] FromB64u(string s)
    {
        string t = s.Replace('-', '+').Replace('_', '/');
        return Convert.FromBase64String(t.PadRight(t.Length + (4 - t.Length % 4) % 4, '='));
    }
}

/// <summary>Which network cards are wired, physical Ethernet (not Wi-Fi, Bluetooth, virtual, VPN or tunnel adapters).</summary>
public static class NicFilter
{
    private static readonly string[] ExcludedWords =
    [
        "wi-fi", "wifi", "wireless", "wlan", "802.11", "bluetooth", "virtual", "hyper-v", "vethernet", "vmware", "virtualbox", "vbox",
        "tap-", "tap adapter", "vpn", "wireguard", "tailscale", "zerotier", "openvpn", "npcap", "loopback", "miniport", "tunnel", "teredo",
        "isatap", "wan ", "ras ", "pseudo", "teamviewer", "docker", "wsl", "host-only", "nordlynx",
    ];

    public static bool IsWiredPhysical(NicAdapter nic)
    {
        if (nic.InterfaceType != 6 || nic.Virtual || !nic.HardwareInterface)
        {
            return false; // 6 = Ethernet; Wi-Fi is 71
        }

        if (nic.NdisPhysicalMedium is not (0 or 14))
        {
            return false; // 14 = 802.3 (wired Ethernet); 9 = native 802.11
        }

        bool bus = nic.PnpDeviceId.StartsWith("PCI\\", StringComparison.OrdinalIgnoreCase) || nic.PnpDeviceId.StartsWith("USB\\", StringComparison.OrdinalIgnoreCase);
        if (!bus)
        {
            return false;
        }

        string text = (nic.Name + " | " + nic.Description).ToLowerInvariant();
        return !ExcludedWords.Any(text.Contains);
    }

    public static string NormalizeMac(string? mac) =>
        new string((mac ?? string.Empty).Where(Uri.IsHexDigit).ToArray()).ToUpperInvariant();

    public static string FormatMac(string? mac)
    {
        string hex = NormalizeMac(mac);
        return hex.Length == 12 ? string.Join('-', Enumerable.Range(0, 6).Select(i => hex.Substring(i * 2, 2))) : (mac ?? string.Empty);
    }
}
