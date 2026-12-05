using System.Security.Cryptography;
using System.Text;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>Audit finding T3: the device private key and the other secrets at rest. Everything runs over fakes in temporary folders.</summary>
public sealed class SecretAtRestTests : IDisposable
{
    private readonly TempFolder _folder = new();
    private readonly FakeProtector _protector = new();

    private DeviceKeyStore NewStore(Action<string>? harden = null) => new(
        new SecretFileStore(_protector, harden),
        _folder.Combine("Security", "device-request-signing.sk.dpapi"),
        _folder.Combine("device-request-signing.sk.b64"));

    [Fact]
    public void ANewKey_IsStoredProtected_NeverAsPlainText_AndIsStable()
    {
        byte[] key = NewStore().GetOrCreate();

        byte[] onDisk = File.ReadAllBytes(_folder.Combine("Security", "device-request-signing.sk.dpapi"));
        Assert.True(SecretFileStore.IsProtectedBlob(onDisk));
        Assert.Equal(-1, onDisk.AsSpan().IndexOf(key)); // the raw key bytes are not in the file
        Assert.DoesNotContain(Convert.ToBase64String(key), Encoding.UTF8.GetString(onDisk), StringComparison.Ordinal);
        Assert.False(File.Exists(_folder.Combine("device-request-signing.sk.b64")));

        DeviceKeyStore second = NewStore(); // a new process
        Assert.Equal(key, second.GetOrCreate());
        Assert.Equal("existing", second.LastAction);
    }

    [Fact]
    public void ALegacyPlainTextKey_IsMigratedTransparently_WithTheSameIdentity_AndTheOldFileIsRemoved()
    {
        byte[] legacyKey = RandomNumberGenerator.GetBytes(32);
        File.WriteAllText(_folder.Combine("device-request-signing.sk.b64"), Convert.ToBase64String(legacyKey));
        DeviceKeyStore store = NewStore();

        byte[] returned = store.GetOrCreate();

        Assert.Equal(legacyKey, returned); // the enrolled device keeps its identity
        Assert.Equal("migrated_legacy", store.LastAction);
        Assert.False(File.Exists(_folder.Combine("device-request-signing.sk.b64")));
        Assert.True(SecretFileStore.IsProtectedBlob(File.ReadAllBytes(_folder.Combine("Security", "device-request-signing.sk.dpapi"))));
        Assert.Equal(legacyKey, NewStore().GetOrCreate());
    }

    [Fact]
    public void ADamagedProtectedKey_IsNeverReplacedBySilentlyInventingANewIdentity()
    {
        NewStore().GetOrCreate();
        string path = _folder.Combine("Security", "device-request-signing.sk.dpapi");
        byte[] blob = File.ReadAllBytes(path);
        File.WriteAllBytes(path, [.. SecretFileStore.Magic, .. Encoding.ASCII.GetBytes("garbage-from-another-machine")]);

        Assert.Throws<CryptographicException>(() => NewStore().GetOrCreate());
        Assert.NotEqual(blob, File.ReadAllBytes(path)); // untouched by the failed read
    }

    [Fact]
    public void TheSecretFolder_IsRestrictedBeforeTheFirstSecretIsWritten()
    {
        var hardened = new List<string>();
        string securityFolder = _folder.Combine("Security");
        DeviceKeyStore store = NewStore(path =>
        {
            Assert.False(File.Exists(Path.Combine(path, "device-request-signing.sk.dpapi")), "the folder must be restricted before the secret exists");
            hardened.Add(path);
        });

        store.GetOrCreate();

        Assert.Equal([securityFolder], hardened);
    }

    [Fact]
    public void AFolderThatCannotBeRestricted_DoesNotLoseTheSecret()
    {
        DeviceKeyStore store = NewStore(_ => throw new UnauthorizedAccessException());

        byte[] key = store.GetOrCreate();

        Assert.Equal(32, key.Length);
        Assert.True(File.Exists(_folder.Combine("Security", "device-request-signing.sk.dpapi")));
    }

    [Fact]
    public void ShredFile_RemovesTheFile()
    {
        string path = _folder.Combine("token.txt");
        File.WriteAllText(path, "secret-token");

        SecretFileStore.ShredFile(path);

        Assert.False(File.Exists(path));
    }

    [Fact]
    public void Dpapi_RoundTrips_AndTheBlobIsNotTheClearText()
    {
        // Real DPAPI (machine scope): pure in-memory cryptography, nothing on this computer is changed.
        var dpapi = new DpapiMachineProtector();
        byte[] secret = RandomNumberGenerator.GetBytes(32);

        byte[] blob = dpapi.Protect(secret);

        Assert.NotEqual(secret, blob);
        Assert.Equal(-1, blob.AsSpan().IndexOf(secret));
        Assert.Equal(secret, dpapi.Unprotect(blob));
        Assert.ThrowsAny<CryptographicException>(() => dpapi.Unprotect(RandomNumberGenerator.GetBytes(40)));
    }

    public void Dispose() => _folder.Dispose();
}

/// <summary>Audit finding T1: the command-signing keyset is only accepted when the pinned offline root signed it.</summary>
public sealed class KeysetTrustTests : IDisposable
{
    private static readonly DateTimeOffset T0 = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);
    private readonly TempFolder _folder = new();
    private readonly List<(string Kind, string Detail)> _events = [];
    private DateTimeOffset _now = T0;
    private readonly RootKey _root = new("root-1");

    private TrustStore Store() => new(_folder.Combine("Security"), null);

    private KeysetTrustValidator Validator(TrustBundle? provisioned, bool enrolledBefore = false, int graceDays = 30) => new(
        Store(),
        provisioned,
        new KeysetTrustOptions { WasEnrolledBefore = enrolledBefore, LegacyGraceDays = graceDays },
        () => _now,
        (kind, detail) => _events.Add((kind, detail)));

    [Fact]
    public void AKeysetSignedByThePinnedRoot_IsAccepted_AndPersisted()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());

        KeysetDecision decision = validator.Validate(_root.Keyset([RootKey.CommandKey("k1")], T0));

        Assert.True(decision.Accepted);
        Assert.Equal("pinned", decision.Status);
        Assert.Equal(["k1"], decision.Keys.Select(k => k.Kid));
        Assert.Equal(_root.PublicKeyBase64, Store().Load()!.RootKeys.Single().PublicKeyBase64); // pinned in the protected folder
        Assert.Contains(_events, e => e.Kind == "trust_root_pinned");
    }

    [Fact]
    public void AnUnsignedKeyset_IsRefused_AndTheLastGoodKeysStayInForce()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());
        validator.Validate(_root.Keyset([RootKey.CommandKey("good")], T0));

        KeysetDecision decision = validator.Validate(_root.Keyset([RootKey.CommandKey("attacker")], T0.AddMinutes(1), sign: false));

        Assert.False(decision.Accepted);
        Assert.Equal("rejected", decision.Status);
        Assert.Equal(["good"], decision.Keys.Select(k => k.Kid)); // a refused keyset never replaces what is trusted
        Assert.Contains(_events, e => e.Kind == "keyset_refused" && e.Detail.Contains("keyset_unsigned"));
    }

    [Fact]
    public void AKeysetSignedByAnotherKey_OrWithATamperedKeyList_IsRefused()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());
        var attackerRoot = new RootKey("root-1"); // same kid, different key
        Assert.False(validator.Validate(attackerRoot.Keyset([RootKey.CommandKey("evil")], T0)).Accepted);

        KeysetResponseDto genuine = _root.Keyset([RootKey.CommandKey("k1")], T0);
        var tampered = new KeysetResponseDto
        {
            GeneratedAt = genuine.GeneratedAt,
            Keys = [.. genuine.Keys, RootKey.CommandKey("injected")], // a key added after signing
            RootSignature = genuine.RootSignature,
        };
        Assert.False(validator.Validate(tampered).Accepted);
        Assert.True(validator.Validate(genuine).Accepted);
    }

    [Fact]
    public void ARevokedOrRetiredKey_IsNotUsable()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());

        KeysetDecision decision = validator.Validate(_root.Keyset(
            [RootKey.CommandKey("a"), RootKey.CommandKey("b", "revoked"), RootKey.CommandKey("c", "retired")], T0));

        Assert.Equal(["a"], decision.Keys.Select(k => k.Kid));
    }

    [Fact]
    public void AnOlderKeyset_IsRefusedAsARollback_AnEqualOrNewerOneIsNot()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());
        Assert.True(validator.Validate(_root.Keyset([RootKey.CommandKey("k")], T0.AddHours(1))).Accepted);

        KeysetDecision replay = validator.Validate(_root.Keyset([RootKey.CommandKey("old")], T0));

        Assert.False(replay.Accepted);
        Assert.Contains("keyset_rollback", replay.Detail);
        Assert.True(validator.Validate(_root.Keyset([RootKey.CommandKey("k")], T0.AddHours(1).AddSeconds(30))).Accepted); // clock tolerance
        Assert.True(validator.Validate(_root.Keyset([RootKey.CommandKey("k")], T0.AddHours(2))).Accepted);
    }

    [Fact]
    public void ARootRotation_IsAcceptedOnlyWhenSignedByTheCurrentRoot()
    {
        KeysetTrustValidator validator = Validator(_root.Bundle());
        validator.Validate(_root.Keyset([RootKey.CommandKey("k1")], T0));
        var next = new RootKey("root-2");

        // Forged: signed by a key nobody pinned.
        var forger = new RootKey("root-1");
        KeysetDecision forged = validator.Validate(next.Keyset([RootKey.CommandKey("k2")], T0.AddMinutes(1), rotation: forger.RotateTo(next, T0)));
        Assert.False(forged.Accepted);
        Assert.Equal(_root.PublicKeyBase64, validator.Bundle.RootKeys.Single().PublicKeyBase64);

        // Genuine: the old root vouches for the new one, and the new root signs the keyset.
        KeysetDecision rotated = validator.Validate(next.Keyset([RootKey.CommandKey("k2")], T0.AddMinutes(2), rotation: _root.RotateTo(next, T0)));
        Assert.True(rotated.Accepted);
        Assert.True(rotated.RootRotated);
        Assert.Equal("root-2", validator.Bundle.RootKeys.Single().Kid);
        Assert.Equal("rotation", validator.Bundle.PinSource);

        // The old root is no longer trusted.
        Assert.False(validator.Validate(_root.Keyset([RootKey.CommandKey("k3")], T0.AddMinutes(3))).Accepted);
    }

    [Fact]
    public void ThePinnedRoot_SurvivesARestart_AndAChangedProvisioningDoesNotReplaceIt()
    {
        Validator(_root.Bundle()).Validate(_root.Keyset([RootKey.CommandKey("k1")], T0));
        var other = new RootKey("other");

        KeysetTrustValidator restarted = Validator(other.Bundle("env"));

        Assert.Equal(_root.PublicKeyBase64, restarted.Bundle.RootKeys.Single().PublicKeyBase64);
        Assert.Contains(_events, e => e.Kind == "trust_provisioned_root_ignored");
        Assert.Equal(["k1"], restarted.LastGoodKeys.Select(k => k.Kid)); // the last good keyset is re-validated and reused offline
    }

    [Fact]
    public void ATamperedKeysetCache_IsIgnoredAfterARestart()
    {
        Validator(_root.Bundle()).Validate(_root.Keyset([RootKey.CommandKey("k1")], T0));
        string cache = _folder.Combine("Security", "keyset-last-good.json");
        File.WriteAllText(cache, File.ReadAllText(cache).Replace("\"k1\"", "\"planted\""));

        KeysetTrustValidator restarted = Validator(null);

        Assert.Empty(restarted.LastGoodKeys);
    }

    [Fact]
    public void WithoutAPinnedRoot_AFreshInstall_RefusesEveryKeyset()
    {
        KeysetTrustValidator validator = Validator(null, enrolledBefore: false);

        KeysetDecision decision = validator.Validate(_root.Keyset([RootKey.CommandKey("k1")], T0, offerRoot: true));

        Assert.False(decision.Accepted);
        Assert.Equal("not_provisioned", decision.Status);
        Assert.Empty(decision.Keys);
    }

    [Fact]
    public void MigrationWindow_AnAlreadyEnrolledAgent_KeepsWorkingWithAnUnsignedKeyset_UntilTheWindowEnds()
    {
        KeysetTrustValidator validator = Validator(null, enrolledBefore: true, graceDays: 30);

        KeysetDecision during = validator.Validate(new KeysetResponseDto { GeneratedAt = T0, Keys = [RootKey.CommandKey("legacy")] });
        Assert.True(during.Accepted);
        Assert.Equal("legacy_unsigned", during.Status);
        Assert.Contains(_events, e => e.Kind == "keyset_legacy_unsigned");

        _now = T0.AddDays(31);
        KeysetDecision after = Validator(null, enrolledBefore: true, graceDays: 30).Validate(
            new KeysetResponseDto { GeneratedAt = _now, Keys = [RootKey.CommandKey("legacy")] });
        Assert.False(after.Accepted);
        Assert.Equal("not_provisioned", after.Status);
    }

    [Fact]
    public void MigrationWindow_TheRootTheServerOffers_IsPinnedOnce_OnlyWhenTheKeysetIsSignedByIt_AndThenTheAgentIsStrict()
    {
        KeysetTrustValidator validator = Validator(null, enrolledBefore: true);

        // An offered root without a matching signature is not pinned.
        var impostor = new RootKey("root-1");
        KeysetResponseDto lying = new()
        {
            GeneratedAt = T0,
            Keys = [RootKey.CommandKey("k1")],
            RootPublicKey = new RootPublicKeyDto { Kid = "root-1", PublicKeyBase64 = _root.PublicKeyBase64 },
            RootSignature = new SignatureDto { Kid = "root-1", Alg = "Ed25519", Sig = impostor.Sign("whatever") },
        };
        Assert.Equal("legacy_unsigned", validator.Validate(lying).Status);
        Assert.False(validator.Bundle.HasRoot);

        KeysetDecision pinned = validator.Validate(_root.Keyset([RootKey.CommandKey("k1")], T0.AddMinutes(1), offerRoot: true));
        Assert.Equal("pinned_tofu", pinned.Status);
        Assert.Equal("tofu_migration", validator.Bundle.PinSource);

        // From now on an unsigned keyset is refused, whatever the window says.
        KeysetDecision strict = validator.Validate(new KeysetResponseDto { GeneratedAt = T0.AddMinutes(2), Keys = [RootKey.CommandKey("evil")] });
        Assert.False(strict.Accepted);
        Assert.Equal(["k1"], strict.Keys.Select(k => k.Kid));
    }

    [Fact]
    public void ProvisionedTrust_IsReadFromTheInstallerBundle_TheEnvironment_AndAppSettings()
    {
        string program = _folder.Combine("Program");
        string data = _folder.Combine("Data");
        Directory.CreateDirectory(program);
        Directory.CreateDirectory(data);

        Assert.Null(TrustStore.ReadProvisioned(program, data, _ => null, null));

        TrustBundle? fromEnv = TrustStore.ReadProvisioned(program, data, name => name switch
        {
            "DMS_TRUST_ROOT_PUBLIC_KEY" => _root.PublicKeyBase64,
            "DMS_TRUST_ROOT_KID" => "env-root",
            _ => null,
        }, null);
        Assert.Equal("env", fromEnv!.PinSource);
        Assert.Equal("env-root", fromEnv.RootKeys.Single().Kid);

        using var settings = System.Text.Json.JsonDocument.Parse($$$"""{"Dms":{"TrustRootPublicKey":"{{{_root.PublicKeyBase64}}}","TrustRootKid":"app-root"}}""");
        Assert.Equal("appsettings", TrustStore.ReadProvisioned(program, data, _ => null, settings.RootElement.Clone())!.PinSource);

        File.WriteAllText(Path.Combine(data, "trust-bundle.json"), System.Text.Json.JsonSerializer.Serialize(_root.Bundle()));
        Assert.Equal("file", TrustStore.ReadProvisioned(program, data, _ => null, null)!.PinSource);

        File.WriteAllText(Path.Combine(program, "trust-bundle.json"), System.Text.Json.JsonSerializer.Serialize(_root.Bundle()));
        Assert.Equal("installer", TrustStore.ReadProvisioned(program, data, _ => null, null)!.PinSource);
    }

    public void Dispose() => _folder.Dispose();
}
