using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Protocol;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Agent.Core.Security;

/// <summary>One offline root public key (Ed25519) that the agent pins.</summary>
public sealed class TrustRootKey
{
    [JsonPropertyName("kid")]
    public string Kid { get; set; } = string.Empty;

    [JsonPropertyName("public_key_base64")]
    public string PublicKeyBase64 { get; set; } = string.Empty;
}

/// <summary>What the agent trusts, persisted in the SYSTEM-only <c>Security</c> folder.</summary>
public sealed class TrustBundle
{
    public const string SchemaName = "dms.trust.v1";

    [JsonPropertyName("schema")]
    public string Schema { get; set; } = SchemaName;

    /// <summary>The pinned offline root keys. More than one is allowed (a primary and an offline backup root).</summary>
    [JsonPropertyName("root_keys")]
    public List<TrustRootKey> RootKeys { get; set; } = [];

    /// <summary>The internal CA certificate(s) (PEM) the server certificate must chain to. Empty: the operating system trust store is used.</summary>
    [JsonPropertyName("ca_certificates_pem")]
    public List<string> CaCertificatesPem { get; set; } = [];

    /// <summary><c>installer</c>, <c>file</c>, <c>env</c>, <c>appsettings</c>, <c>tofu_migration</c> or <c>rotation</c>.</summary>
    [JsonPropertyName("pin_source")]
    public string PinSource { get; set; } = string.Empty;

    [JsonPropertyName("pinned_at")]
    public DateTimeOffset? PinnedAt { get; set; }

    /// <summary>When this agent first ran with trust pinning while it had no root yet and was already enrolled (the migration window starts here).</summary>
    [JsonPropertyName("legacy_started_at")]
    public DateTimeOffset? LegacyStartedAt { get; set; }

    /// <summary>Anti-rollback: keysets older than this (minus a small tolerance) are refused.</summary>
    [JsonPropertyName("last_keyset_generated_at")]
    public DateTimeOffset? LastKeysetGeneratedAt { get; set; }

    [JsonIgnore]
    public bool HasRoot => RootKeys.Count > 0;
}

/// <summary>Persistence of the <see cref="TrustBundle"/> and of the last accepted keyset.</summary>
public sealed class TrustStore
{
    internal static readonly JsonSerializerOptions Json = new() { WriteIndented = true };

    private readonly string _bundlePath;
    private readonly string _keysetCachePath;
    private readonly Action<string>? _hardenDirectory;

    public TrustStore(string securityDirectory, Action<string>? hardenDirectory)
    {
        SecurityDirectory = securityDirectory;
        _bundlePath = Path.Combine(securityDirectory, "trust-store.json");
        _keysetCachePath = Path.Combine(securityDirectory, "keyset-last-good.json");
        _hardenDirectory = hardenDirectory;
    }

    public string SecurityDirectory { get; }

    public string BundlePath => _bundlePath;

    public TrustBundle? Load()
    {
        try
        {
            if (!File.Exists(_bundlePath))
            {
                return null;
            }

            return JsonSerializer.Deserialize<TrustBundle>(File.ReadAllText(_bundlePath));
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public void Save(TrustBundle bundle) => WriteAtomically(_bundlePath, JsonSerializer.Serialize(bundle, Json));

    public KeysetResponseDto? LoadKeysetCache()
    {
        try
        {
            return File.Exists(_keysetCachePath)
                ? JsonSerializer.Deserialize<KeysetResponseDto>(File.ReadAllText(_keysetCachePath))
                : null;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    public void SaveKeysetCache(KeysetResponseDto keyset) => WriteAtomically(_keysetCachePath, JsonSerializer.Serialize(keyset));

    private void WriteAtomically(string path, string contents)
    {
        Directory.CreateDirectory(SecurityDirectory);
        try
        {
            _hardenDirectory?.Invoke(SecurityDirectory);
        }
        catch
        {
            // Not elevated: reported by the diagnostics.
        }

        string temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            File.WriteAllText(temp, contents);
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

    /// <summary>
    /// The trust material that an installer or an administrator provisioned, in priority order: <c>trust-bundle.json</c> next to the program
    /// (written by the installer), <c>trust-bundle.json</c> in the data folder, the environment (<c>DMS_TRUST_ROOT_PUBLIC_KEY</c>,
    /// <c>DMS_TRUST_ROOT_KID</c>, <c>DMS_PINNED_CA_FILE</c>) and <c>appsettings.json</c> (<c>Dms:TrustRootPublicKey</c>, <c>Dms:TrustRootKid</c>).
    /// Returns <c>null</c> when nothing is provisioned.
    /// </summary>
    public static TrustBundle? ReadProvisioned(string programDirectory, string dataDirectory, Func<string, string?> environment, JsonElement? appSettings)
    {
        foreach ((string path, string source) in new[]
        {
            (Path.Combine(programDirectory, "trust-bundle.json"), "installer"),
            (Path.Combine(dataDirectory, "trust-bundle.json"), "file"),
        })
        {
            try
            {
                if (File.Exists(path) && JsonSerializer.Deserialize<TrustBundle>(File.ReadAllText(path)) is { HasRoot: true } fromFile)
                {
                    fromFile.PinSource = source;
                    return fromFile;
                }
            }
            catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
            {
                // An unreadable bundle provisions nothing.
            }
        }

        string? envKey = environment("DMS_TRUST_ROOT_PUBLIC_KEY");
        string? appKey = ReadAppSetting(appSettings, "TrustRootPublicKey");
        string? key = !string.IsNullOrWhiteSpace(envKey) ? envKey : appKey;
        if (string.IsNullOrWhiteSpace(key))
        {
            return null;
        }

        string kid = (!string.IsNullOrWhiteSpace(envKey) ? environment("DMS_TRUST_ROOT_KID") : ReadAppSetting(appSettings, "TrustRootKid")) ?? "root";
        var bundle = new TrustBundle
        {
            PinSource = !string.IsNullOrWhiteSpace(envKey) ? "env" : "appsettings",
            RootKeys = [new TrustRootKey { Kid = kid.Trim(), PublicKeyBase64 = key.Trim() }],
        };

        string? caFile = environment("DMS_PINNED_CA_FILE");
        if (!string.IsNullOrWhiteSpace(caFile) && File.Exists(caFile))
        {
            bundle.CaCertificatesPem.Add(File.ReadAllText(caFile));
        }

        return bundle;
    }

    private static string? ReadAppSetting(JsonElement? root, string name)
    {
        if (root is { ValueKind: JsonValueKind.Object } r
            && r.TryGetProperty("Dms", out JsonElement dms)
            && dms.ValueKind == JsonValueKind.Object
            && dms.TryGetProperty(name, out JsonElement value)
            && value.ValueKind == JsonValueKind.String)
        {
            return value.GetString();
        }

        return null;
    }

    /// <summary>Parses the PEM certificates of a bundle (invalid entries are skipped).</summary>
    public static List<X509Certificate2> ParseCertificates(IEnumerable<string> pems)
    {
        var certificates = new List<X509Certificate2>();
        foreach (string pem in pems)
        {
            try
            {
                certificates.Add(X509Certificate2.CreateFromPem(pem));
            }
            catch (Exception ex) when (ex is System.Security.Cryptography.CryptographicException or ArgumentException)
            {
                // Skipped; an empty set means "operating system trust".
            }
        }

        return certificates;
    }
}

/// <summary>The outcome of checking one keyset against the pinned root.</summary>
public sealed class KeysetDecision
{
    public required bool Accepted { get; init; }

    /// <summary>The keys that the command verifier may use now (the new ones when accepted, the last good ones otherwise).</summary>
    public required List<KeysetKeyDto> Keys { get; init; }

    /// <summary><c>pinned</c>, <c>pinned_tofu</c>, <c>legacy_unsigned</c>, <c>not_provisioned</c> or <c>rejected</c>.</summary>
    public required string Status { get; init; }

    public string? Detail { get; init; }

    public bool RootRotated { get; init; }
}

/// <summary>Knobs for <see cref="KeysetTrustValidator"/>.</summary>
public sealed class KeysetTrustOptions
{
    /// <summary>
    /// Days during which an agent that was already enrolled before trust pinning existed, and that has no provisioned root, keeps accepting
    /// unsigned keysets (and may pin the root that the server offers, once). 0 disables the migration window.
    /// </summary>
    public int LegacyGraceDays { get; init; } = 30;

    /// <summary>Whether this agent was enrolled before it ever ran with trust pinning (decides whether the migration window applies).</summary>
    public bool WasEnrolledBefore { get; init; }

    public TimeSpan RollbackTolerance { get; init; } = TimeSpan.FromMinutes(2);
}

/// <summary>
/// The trust root of server-to-device commands. The command-signing keyset that the server hands out is only accepted when it is signed by
/// a root key that was pinned out of band (installer, administrator) and never by the server channel alone:
/// <list type="bullet">
/// <item>Signed text: <c>dms.keyset.v1\n{generated_at UTC, 7 fractional digits, trailing Z}\n</c> then one line <c>kid|alg|status|public_key_base64\n</c> per key, sorted by kid (ordinal).
/// Signature: Ed25519 over the UTF-8 bytes (not a hash), carried as <c>root_signature {kid, alg, sig}</c>.</item>
/// <item>Rotation: <c>root_rotation {new_kid, new_public_key_base64, effective_from, signature}</c>, signed by a currently pinned root over
/// <c>dms.root-rotation.v1\n{new_kid}\n{new_public_key_base64}\n{effective_from UTC, same shape}\n</c>. The new root replaces the old ones.</item>
/// <item>Anti-rollback: a keyset whose <c>generated_at</c> is older than the last accepted one (beyond a small tolerance) is refused.</item>
/// </list>
/// A refused keyset never replaces the keys in use: the last good keyset stays active, so an attacker on the channel cannot change what is trusted.
/// </summary>
public sealed class KeysetTrustValidator
{
    private readonly TrustStore _store;
    private readonly KeysetTrustOptions _options;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Action<string, string>? _securityEvent;
    private TrustBundle _bundle;
    private List<KeysetKeyDto> _lastGood = [];

    public KeysetTrustValidator(
        TrustStore store,
        TrustBundle? provisioned,
        KeysetTrustOptions options,
        Func<DateTimeOffset> clock,
        Action<string, string>? securityEvent = null)
    {
        _store = store;
        _options = options;
        _clock = clock;
        _securityEvent = securityEvent;

        TrustBundle? persisted = store.Load();
        if (persisted is { HasRoot: true })
        {
            _bundle = persisted;
            if (provisioned is { HasRoot: true } && !SameRoots(provisioned, persisted))
            {
                _securityEvent?.Invoke("trust_provisioned_root_ignored", "A provisioned root differs from the pinned root; roots change only through a rotation signed by the pinned root.");
            }

            // A CA that was provisioned later (for example by an upgrade of the installer) may be added; roots are never replaced this way.
            if (provisioned is { CaCertificatesPem.Count: > 0 } && persisted.CaCertificatesPem.Count == 0)
            {
                persisted.CaCertificatesPem = provisioned.CaCertificatesPem;
                _store.Save(persisted);
            }
        }
        else if (provisioned is { HasRoot: true })
        {
            _bundle = provisioned;
            _bundle.PinnedAt = clock();
            if (persisted?.LegacyStartedAt is not null)
            {
                _bundle.LegacyStartedAt = persisted.LegacyStartedAt;
            }

            _store.Save(_bundle);
            _securityEvent?.Invoke("trust_root_pinned", $"Pinned {provisioned.RootKeys.Count} root key(s) from {provisioned.PinSource}.");
        }
        else
        {
            _bundle = persisted ?? new TrustBundle();
            if (_bundle.LegacyStartedAt is null && options.WasEnrolledBefore)
            {
                _bundle.LegacyStartedAt = clock();
                _store.Save(_bundle);
            }
        }

        // The cached keyset is re-validated every time it is loaded: a planted cache file proves nothing.
        if (_store.LoadKeysetCache() is { } cached && Evaluate(cached, persist: false, applyRotation: false) is { Accepted: true } good)
        {
            _lastGood = good.Keys;
        }
    }

    public TrustBundle Bundle => _bundle;

    public IReadOnlyList<KeysetKeyDto> LastGoodKeys => _lastGood;

    /// <summary>The root public keys as raw bytes (used to verify package signatures).</summary>
    public IReadOnlyList<byte[]> RootPublicKeys() => _bundle.RootKeys
        .Select(k => TryDecode(k.PublicKeyBase64))
        .Where(k => k is { Length: 32 })
        .Select(k => k!)
        .ToList();

    public KeysetDecision Validate(KeysetResponseDto keyset) => Evaluate(keyset, persist: true, applyRotation: true);

    private KeysetDecision Evaluate(KeysetResponseDto keyset, bool persist, bool applyRotation)
    {
        if (!_bundle.HasRoot)
        {
            return EvaluateWithoutRoot(keyset, persist);
        }

        bool rotated = false;
        // The server keeps publishing the rotation for months; an agent that already pinned the new root must not choke on it.
        if (keyset.RootRotation is { } rotation && applyRotation && !_bundle.RootKeys.Any(r => string.Equals(r.PublicKeyBase64, rotation.NewPublicKeyBase64, StringComparison.Ordinal)))
        {
            if (!TryApplyRotation(rotation))
            {
                return Reject("root_rotation_invalid", "The root rotation is not signed by a pinned root.");
            }

            rotated = true;
        }

        if (keyset.RootSignature is null || string.IsNullOrWhiteSpace(keyset.RootSignature.Sig))
        {
            return Reject("keyset_unsigned", "The keyset carries no root signature.");
        }

        if (!VerifyRootSignature(keyset))
        {
            return Reject("keyset_signature_invalid", "The keyset signature does not verify against a pinned root.");
        }

        if (IsRollback(keyset))
        {
            return Reject("keyset_rollback", "The keyset is older than the last accepted one.");
        }

        List<KeysetKeyDto> accepted = FilterKeys(keyset);
        if (persist)
        {
            _bundle.LastKeysetGeneratedAt = keyset.GeneratedAt;
            _store.Save(_bundle);
            _store.SaveKeysetCache(keyset);
            _lastGood = accepted;
        }

        return new KeysetDecision { Accepted = true, Keys = accepted, Status = "pinned", RootRotated = rotated };
    }

    private KeysetDecision EvaluateWithoutRoot(KeysetResponseDto keyset, bool persist)
    {
        bool inWindow = _options.LegacyGraceDays > 0
            && _bundle.LegacyStartedAt is { } started
            && _clock() < started.AddDays(_options.LegacyGraceDays);
        if (!inWindow)
        {
            return RejectNoRoot("not_provisioned", "No trust root is pinned and the migration window does not apply; provision a root with the installer.");
        }

        // One-time pin of the root the server offers, only if the keyset is signed by exactly that root (never an unsigned offer).
        if (keyset.RootPublicKey is { } offered && keyset.RootSignature is not null
            && TryDecode(offered.PublicKeyBase64) is { Length: 32 } offeredKey
            && VerifySignature(offeredKey, KeysetSigningText(keyset), keyset.RootSignature.Sig))
        {
            if (persist)
            {
                _bundle.RootKeys = [new TrustRootKey { Kid = offered.Kid, PublicKeyBase64 = offered.PublicKeyBase64 }];
                _bundle.PinSource = "tofu_migration";
                _bundle.PinnedAt = _clock();
                _bundle.LastKeysetGeneratedAt = keyset.GeneratedAt;
                _store.Save(_bundle);
                _store.SaveKeysetCache(keyset);
                _lastGood = FilterKeys(keyset);
                _securityEvent?.Invoke("trust_root_pinned_tofu", $"Pinned root {offered.Kid} offered by the server during the migration window.");
            }

            return new KeysetDecision { Accepted = true, Keys = FilterKeys(keyset), Status = "pinned_tofu" };
        }

        if (persist)
        {
            _securityEvent?.Invoke("keyset_legacy_unsigned", "Accepted an unsigned keyset during the migration window; provision a root before it ends.");
        }

        return new KeysetDecision
        {
            Accepted = true,
            Keys = FilterKeys(keyset),
            Status = "legacy_unsigned",
            Detail = "migration window: keyset not signed by a pinned root",
        };
    }

    private KeysetDecision RejectNoRoot(string status, string detail)
    {
        _securityEvent?.Invoke("keyset_refused", $"{status}: {detail}");
        return new KeysetDecision { Accepted = false, Keys = [], Status = status, Detail = detail };
    }

    private KeysetDecision Reject(string code, string detail)
    {
        _securityEvent?.Invoke("keyset_refused", $"{code}: {detail}");
        return new KeysetDecision { Accepted = false, Keys = [.. _lastGood], Status = "rejected", Detail = $"{code}: {detail}" };
    }

    private static List<KeysetKeyDto> FilterKeys(KeysetResponseDto keyset) => keyset.Keys
        .Where(k => string.Equals(k.Alg, "Ed25519", StringComparison.Ordinal) && !string.IsNullOrWhiteSpace(k.Kid))
        .Where(k => !string.Equals(k.Status, "revoked", StringComparison.OrdinalIgnoreCase)
            && !string.Equals(k.Status, "retired", StringComparison.OrdinalIgnoreCase))
        .ToList();

    private bool IsRollback(KeysetResponseDto keyset) =>
        _bundle.LastKeysetGeneratedAt is { } last && keyset.GeneratedAt < last - _options.RollbackTolerance;

    /// <summary>The exact text that the root signs for a keyset (documented in <c>AGENT_HARDENING.md</c>).</summary>
    public static string KeysetSigningText(KeysetResponseDto keyset)
    {
        var builder = new StringBuilder("dms.keyset.v1\n");
        builder.Append(ContractTime(keyset.GeneratedAt)).Append('\n');
        foreach (KeysetKeyDto key in keyset.Keys.OrderBy(k => k.Kid, StringComparer.Ordinal))
        {
            builder.Append(key.Kid).Append('|').Append(key.Alg).Append('|').Append(key.Status).Append('|').Append(key.PublicKeyBase64).Append('\n');
        }

        return builder.ToString();
    }

    /// <summary>
    /// UTC time in the contract shape <c>2026-12-01T15:13:49.0000000Z</c>. NOT <c>DateTimeOffset.ToString("O")</c>, which prints <c>+00:00</c>
    /// instead of <c>Z</c> and made every real keyset signature fail (finding E-lab-2).
    /// </summary>
    public static string ContractTime(DateTimeOffset value) =>
        value.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss.fffffff'Z'", System.Globalization.CultureInfo.InvariantCulture);

    public static string RotationSigningText(RootRotationDto rotation) =>
        $"dms.root-rotation.v1\n{rotation.NewKid}\n{rotation.NewPublicKeyBase64}\n{ContractTime(rotation.EffectiveFrom)}\n";

    private bool VerifyRootSignature(KeysetResponseDto keyset)
    {
        string text = KeysetSigningText(keyset);
        foreach (TrustRootKey root in _bundle.RootKeys)
        {
            if (keyset.RootSignature is { } sig
                && (string.IsNullOrEmpty(sig.Kid) || string.Equals(sig.Kid, root.Kid, StringComparison.Ordinal))
                && TryDecode(root.PublicKeyBase64) is { Length: 32 } key
                && VerifySignature(key, text, sig.Sig))
            {
                return true;
            }
        }

        return false;
    }

    private bool TryApplyRotation(RootRotationDto rotation)
    {
        if (string.IsNullOrWhiteSpace(rotation.NewKid) || TryDecode(rotation.NewPublicKeyBase64) is not { Length: 32 })
        {
            return false;
        }

        string text = RotationSigningText(rotation);
        bool signedByPinned = _bundle.RootKeys.Any(root =>
            TryDecode(root.PublicKeyBase64) is { Length: 32 } key && VerifySignature(key, text, rotation.Signature?.Sig));
        if (!signedByPinned || rotation.EffectiveFrom > _clock().AddMinutes(5))
        {
            return false;
        }

        _bundle.RootKeys = [new TrustRootKey { Kid = rotation.NewKid, PublicKeyBase64 = rotation.NewPublicKeyBase64 }];
        _bundle.PinSource = "rotation";
        _bundle.PinnedAt = _clock();
        _store.Save(_bundle);
        _securityEvent?.Invoke("trust_root_rotated", $"The pinned root was replaced by {rotation.NewKid} (signed by the previous root).");
        return true;
    }

    internal static bool VerifySignature(byte[] publicKey, string text, string? signatureBase64) =>
        VerifySignature(publicKey, Encoding.UTF8.GetBytes(text), signatureBase64);

    internal static bool VerifySignature(byte[] publicKey, byte[] message, string? signatureBase64)
    {
        byte[]? signature = TryDecode(signatureBase64);
        if (signature is not { Length: 64 } || publicKey.Length != 32)
        {
            return false;
        }

        var verifier = new Ed25519Signer();
        verifier.Init(false, new Ed25519PublicKeyParameters(publicKey, 0));
        verifier.BlockUpdate(message, 0, message.Length);
        return verifier.VerifySignature(signature);
    }

    private static byte[]? TryDecode(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        try
        {
            return Convert.FromBase64String(value.Trim());
        }
        catch (FormatException)
        {
            return null;
        }
    }

    private static bool SameRoots(TrustBundle a, TrustBundle b) =>
        a.RootKeys.Select(k => k.PublicKeyBase64).OrderBy(x => x, StringComparer.Ordinal)
            .SequenceEqual(b.RootKeys.Select(k => k.PublicKeyBase64).OrderBy(x => x, StringComparer.Ordinal), StringComparer.Ordinal);
}
