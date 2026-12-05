using System.Net.Http.Json;
using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>
/// Cross-language contract (finding E-lab-2). <c>backend/tests/Fixtures/keyset_contract.json</c> is produced by PHP
/// (<c>KeysetContractFixtureTest</c>) with fixed root keys; the real <see cref="KeysetTrustValidator"/> must accept it exactly as the
/// real agent would receive it from <c>GET device/keyset</c>. Before the fix the agent signed text used <c>+00:00</c> instead of <c>Z</c>
/// and no real server signature ever verified, while all the in-C# tests (signing and verifying with the same function) stayed green.
/// </summary>
public sealed class KeysetContractFixtureTests : IDisposable
{
    private static readonly DateTimeOffset Now = new(2026, 12, 1, 16, 0, 0, TimeSpan.Zero);

    private readonly TempFolder _folder = new();
    private readonly List<(string Kind, string Detail)> _events = [];
    private DateTimeOffset _now = Now;

    public void Dispose() => _folder.Dispose();

    private static JsonElement Fixture()
    {
        for (DirectoryInfo? dir = new(AppContext.BaseDirectory); dir is not null; dir = dir.Parent)
        {
            string candidate = Path.Combine(dir.FullName, "backend", "tests", "Fixtures", "keyset_contract.json");
            if (File.Exists(candidate))
            {
                using JsonDocument doc = JsonDocument.Parse(File.ReadAllText(candidate));
                return doc.RootElement.Clone();
            }
        }

        throw new FileNotFoundException("backend/tests/Fixtures/keyset_contract.json not found above " + AppContext.BaseDirectory);
    }

    /// <summary>Deserialised the way ApiClient does (ReadFromJsonAsync, web defaults).</summary>
    private static KeysetResponseDto Parse(JsonElement element) =>
        JsonSerializer.Deserialize<KeysetResponseDto>(element.GetRawText(), new JsonSerializerOptions(JsonSerializerDefaults.Web))!;

    private KeysetTrustValidator Validator(TrustBundle? provisioned = null, bool enrolledBefore = true) => new(
        new TrustStore(_folder.Combine("Security"), null),
        provisioned,
        new KeysetTrustOptions { WasEnrolledBefore = enrolledBefore, LegacyGraceDays = 30 },
        () => _now,
        (kind, detail) => _events.Add((kind, detail)));

    private static TrustBundle Bundle(JsonElement root) => new()
    {
        PinSource = "installer",
        RootKeys = [new TrustRootKey { Kid = root.GetProperty("kid").GetString()!, PublicKeyBase64 = root.GetProperty("public_key_base64").GetString()! }],
    };

    [Fact]
    public void TheAgentBuildsExactlyTheSignedTextThatPhpSigned()
    {
        JsonElement f = Fixture();
        Assert.Equal(f.GetProperty("offer_signing_text").GetString(), KeysetTrustValidator.KeysetSigningText(Parse(f.GetProperty("offer_keyset"))));
        Assert.Equal(f.GetProperty("rotated_signing_text").GetString(), KeysetTrustValidator.KeysetSigningText(Parse(f.GetProperty("rotated_keyset"))));

        RootRotationDto rotation = Parse(f.GetProperty("rotated_keyset")).RootRotation!;
        Assert.Equal(f.GetProperty("rotation_signing_text").GetString(), KeysetTrustValidator.RotationSigningText(rotation));
    }

    [Fact]
    public void AKeysetSignedByPhp_VerifiesAgainstAPinnedRoot()
    {
        JsonElement f = Fixture();
        KeysetTrustValidator validator = Validator(Bundle(f.GetProperty("old_root")));

        KeysetDecision decision = validator.Validate(Parse(f.GetProperty("offer_keyset")));

        Assert.True(decision.Accepted, decision.Detail);
        Assert.Equal("pinned", decision.Status);
        Assert.Equal(2, decision.Keys.Count);
    }

    [Fact]
    public void TheOfferOfAnEnrolledAgent_IsPinnedOnce_AndTheNextCycleIsPinnedNotLegacy()
    {
        JsonElement f = Fixture();
        KeysetResponseDto offer = Parse(f.GetProperty("offer_keyset"));

        // The lab scenario: enrolled before pinning, nothing provisioned, offer open.
        var store = new TrustStore(_folder.Combine("Security"), null);
        KeysetTrustValidator validator = Validator();
        KeysetDecision first = validator.Validate(offer);

        Assert.True(first.Accepted);
        Assert.Equal("pinned_tofu", first.Status);
        Assert.DoesNotContain(_events, e => e.Kind == "keyset_legacy_unsigned");
        TrustBundle persisted = store.Load()!;
        Assert.Equal(f.GetProperty("old_root").GetProperty("public_key_base64").GetString(), persisted.RootKeys.Single().PublicKeyBase64);
        Assert.Equal("tofu_migration", persisted.PinSource);
        Assert.NotNull(persisted.LastKeysetGeneratedAt);

        // A new process, the offer closed (no root_public_key): verified against the pin.
        _now = _now.AddMinutes(10);
        KeysetResponseDto closed = Parse(f.GetProperty("offer_keyset"));
        var withoutOffer = new KeysetResponseDto { Schema = closed.Schema, GeneratedAt = closed.GeneratedAt, Keys = closed.Keys, RootSignature = closed.RootSignature };
        KeysetDecision next = Validator().Validate(withoutOffer);
        Assert.True(next.Accepted, next.Detail);
        Assert.Equal("pinned", next.Status);
    }

    [Fact]
    public void ATamperedPhpKeyset_IsRefused()
    {
        JsonElement f = Fixture();
        KeysetResponseDto offer = Parse(f.GetProperty("offer_keyset"));
        KeysetTrustValidator validator = Validator(Bundle(f.GetProperty("old_root")));

        var tampered = new KeysetResponseDto
        {
            Schema = offer.Schema,
            GeneratedAt = offer.GeneratedAt,
            Keys = [.. offer.Keys.Select(k => new KeysetKeyDto { Kid = k.Kid, Alg = k.Alg, Status = "active", PublicKeyBase64 = k.PublicKeyBase64 + "A" })],
            RootSignature = offer.RootSignature,
        };

        Assert.False(validator.Validate(tampered).Accepted);
    }

    [Fact]
    public void ARotationSignedByPhp_IsFollowedFromThePinnedOldRoot_ToTheNewRoot()
    {
        JsonElement f = Fixture();
        _now = new DateTimeOffset(2026, 12, 2, 10, 0, 0, TimeSpan.Zero);
        var store = new TrustStore(_folder.Combine("Security"), null);
        KeysetTrustValidator validator = Validator(Bundle(f.GetProperty("old_root")));

        KeysetDecision decision = validator.Validate(Parse(f.GetProperty("rotated_keyset")));

        Assert.True(decision.Accepted, decision.Detail);
        Assert.True(decision.RootRotated);
        Assert.Equal(f.GetProperty("new_root").GetProperty("public_key_base64").GetString(), store.Load()!.RootKeys.Single().PublicKeyBase64);
        Assert.Contains(_events, e => e.Kind == "trust_root_rotated");
    }

    [Fact]
    public void ARotatedKeyset_IsRefusedByAnAgentThatPinnedNothingRelated()
    {
        JsonElement f = Fixture();
        _now = new DateTimeOffset(2026, 12, 2, 10, 0, 0, TimeSpan.Zero);
        // Pinned to the NEW root already (no rotation needed) still verifies the keyset: signed by the new root.
        KeysetTrustValidator validator = Validator(Bundle(f.GetProperty("new_root")));
        Assert.True(validator.Validate(Parse(f.GetProperty("rotated_keyset"))).Accepted);

        // An agent pinned to an unrelated root must refuse both the rotation and the keyset.
        using var other = new TempFolder();
        var foreign = new RootKey("foreign");
        var v2 = new KeysetTrustValidator(new TrustStore(other.Combine("Security"), null), foreign.Bundle(), new KeysetTrustOptions(), () => _now);
        Assert.False(v2.Validate(Parse(f.GetProperty("rotated_keyset"))).Accepted);
    }

    [Fact]
    public void TheContractTime_IsZNotPlusZeroOffset()
    {
        var t = new DateTimeOffset(2026, 12, 1, 15, 13, 49, TimeSpan.Zero);
        Assert.Equal("2026-12-01T15:13:49.0000000Z", KeysetTrustValidator.ContractTime(t));
        Assert.Equal("2026-12-01T15:13:49.0000000Z", KeysetTrustValidator.ContractTime(t.ToOffset(TimeSpan.FromHours(2))));
    }
}
