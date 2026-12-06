using System.Security.Cryptography;
using System.Text;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Org.BouncyCastle.Crypto.Generators;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;
using Org.BouncyCastle.Security;

namespace Dms.Agent.Tests.Hardening;

/// <summary>An offline root key (or any Ed25519 key) with the signing helpers the server side would have.</summary>
internal sealed class RootKey
{
    private readonly Ed25519PrivateKeyParameters _private;

    public RootKey(string kid = "root-1")
    {
        Kid = kid;
        var generator = new Ed25519KeyPairGenerator();
        generator.Init(new Ed25519KeyGenerationParameters(new SecureRandom()));
        var pair = generator.GenerateKeyPair();
        _private = (Ed25519PrivateKeyParameters)pair.Private;
        PublicKey = ((Ed25519PublicKeyParameters)pair.Public).GetEncoded();
    }

    public string Kid { get; }

    public byte[] PublicKey { get; }

    public string PublicKeyBase64 => Convert.ToBase64String(PublicKey);

    public string Sign(string text) => Sign(Encoding.UTF8.GetBytes(text));

    public string Sign(byte[] message)
    {
        var signer = new Ed25519Signer();
        signer.Init(true, _private);
        signer.BlockUpdate(message, 0, message.Length);
        return Convert.ToBase64String(signer.GenerateSignature());
    }

    public TrustBundle Bundle(string source = "installer") => new()
    {
        PinSource = source,
        RootKeys = [new TrustRootKey { Kid = Kid, PublicKeyBase64 = PublicKeyBase64 }],
    };

    /// <summary>A keyset as the server serves it, signed by this root (unless <paramref name="sign"/> is false).</summary>
    public KeysetResponseDto Keyset(
        IEnumerable<KeysetKeyDto> keys,
        DateTimeOffset generatedAt,
        bool sign = true,
        bool offerRoot = false,
        RootRotationDto? rotation = null)
    {
        List<KeysetKeyDto> list = [.. keys];
        var unsigned = new KeysetResponseDto { Schema = "dms.keyset.v1", GeneratedAt = generatedAt, Keys = list };
        return new KeysetResponseDto
        {
            Schema = "dms.keyset.v1",
            GeneratedAt = generatedAt,
            Keys = list,
            RootSignature = sign ? new SignatureDto { Kid = Kid, Alg = "Ed25519", Sig = Sign(KeysetTrustValidator.KeysetSigningText(unsigned)) } : null,
            RootPublicKey = offerRoot ? new RootPublicKeyDto { Kid = Kid, PublicKeyBase64 = PublicKeyBase64 } : null,
            RootRotation = rotation,
        };
    }

    /// <summary>A rotation to <paramref name="next"/>, signed by this (the current) root.</summary>
    public RootRotationDto RotateTo(RootKey next, DateTimeOffset effectiveFrom)
    {
        var unsigned = new RootRotationDto { NewKid = next.Kid, NewPublicKeyBase64 = next.PublicKeyBase64, EffectiveFrom = effectiveFrom };
        return new RootRotationDto
        {
            NewKid = next.Kid,
            NewPublicKeyBase64 = next.PublicKeyBase64,
            EffectiveFrom = effectiveFrom,
            Signature = new SignatureDto { Kid = Kid, Alg = "Ed25519", Sig = Sign(KeysetTrustValidator.RotationSigningText(unsigned)) },
        };
    }

    public static KeysetKeyDto CommandKey(string kid, string status = "active") => new()
    {
        Kid = kid,
        Alg = "Ed25519",
        Status = status,
        PublicKeyBase64 = new RootKey(kid).PublicKeyBase64,
    };
}

/// <summary>A reversible stand-in for DPAPI: nothing leaves the process, and a blob that was not made by it fails like a foreign DPAPI blob.</summary>
internal sealed class FakeProtector : ISecretProtector
{
    private static readonly byte[] Tag = Encoding.ASCII.GetBytes("FAKE");

    public int ProtectCalls { get; private set; }

    public byte[] Protect(byte[] plain)
    {
        ProtectCalls++;
        return [.. Tag, .. plain.Select(b => (byte)(b ^ 0x5A))];
    }

    public byte[] Unprotect(byte[] protectedData)
    {
        if (protectedData.Length < Tag.Length || !protectedData.AsSpan(0, Tag.Length).SequenceEqual(Tag))
        {
            throw new CryptographicException("not a blob of this machine");
        }

        return protectedData[Tag.Length..].Select(b => (byte)(b ^ 0x5A)).ToArray();
    }
}

/// <summary>Clears the process-level variables that steer the agent configuration (the owner's machine may have them set) and restores them afterwards.</summary>
internal sealed class EnvScope : IDisposable
{
    private static readonly string[] Names =
    [
        "DMS_API_BASE_URL", "DMS_ENROLLMENT_TOKEN", "DMS_DEVICE_ID", "DMS_ALLOW_INSECURE_HTTP", "DMS_TRUST_ROOT_PUBLIC_KEY", "DMS_TRUST_ROOT_KID",
        "DMS_PINNED_CA_FILE", "DMS_LEGACY_KEYSET_GRACE_DAYS", "DMS_CHECKIN_INTERVAL_SECONDS", "DMS_SERVICE_NAME", "DMS_RUN_COMMAND_ENABLED",
        "DMS_RUN_COMMAND_ENFORCE_ALLOWLIST", "DMS_RUN_COMMAND_APPROVAL_REQUIRED", "DMS_API_FALLBACK_URLS",
    ];

    private readonly Dictionary<string, string?> _old = [];

    public EnvScope()
    {
        foreach (string name in Names)
        {
            _old[name] = Environment.GetEnvironmentVariable(name);
            Environment.SetEnvironmentVariable(name, null);
        }
    }

    public void Dispose()
    {
        foreach ((string name, string? value) in _old)
        {
            Environment.SetEnvironmentVariable(name, value);
        }
    }
}

internal sealed class TempFolder : IDisposable
{
    public TempFolder()
    {
        Path = System.IO.Path.Combine(System.IO.Path.GetTempPath(), "dms-hardening-tests", Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(Path);
    }

    public string Path { get; }

    public string Combine(params string[] parts) => System.IO.Path.Combine([Path, .. parts]);

    public void Dispose()
    {
        try
        {
            Directory.Delete(Path, recursive: true);
        }
        catch
        {
            // Best effort.
        }
    }
}
