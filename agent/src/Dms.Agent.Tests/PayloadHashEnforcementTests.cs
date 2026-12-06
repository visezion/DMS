using System;
using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests;

[Collection("EnvironmentSerial")]
public class PayloadHashEnforcementTests : IDisposable
{
    private readonly string? _oldOptOut = Environment.GetEnvironmentVariable("DMS_ALLOW_UNHASHED_PAYLOADS");
    private readonly string? _oldLegacy = Environment.GetEnvironmentVariable("DMS_ENFORCE_PAYLOAD_HASH");
    private readonly SignedFixtures _fixtures = new();

    public PayloadHashEnforcementTests()
    {
        Environment.SetEnvironmentVariable("DMS_ALLOW_UNHASHED_PAYLOADS", null);
        Environment.SetEnvironmentVariable("DMS_ENFORCE_PAYLOAD_HASH", null);
    }

    public void Dispose()
    {
        Environment.SetEnvironmentVariable("DMS_ALLOW_UNHASHED_PAYLOADS", _oldOptOut);
        Environment.SetEnvironmentVariable("DMS_ENFORCE_PAYLOAD_HASH", _oldLegacy);
    }

    private SignedCommandDto WithPayloadHash(SignedCommandDto source, string hash)
    {
        return new SignedCommandDto
        {
            Envelope = new CommandEnvelopeDto
            {
                Schema = source.Envelope.Schema,
                CommandId = source.Envelope.CommandId,
                DeviceId = source.Envelope.DeviceId,
                Sequence = source.Envelope.Sequence,
                Nonce = source.Envelope.Nonce,
                IssuedAt = source.Envelope.IssuedAt,
                ExpiresAt = source.Envelope.ExpiresAt,
                Type = source.Envelope.Type,
                Payload = source.Envelope.Payload,
                PayloadSha256 = hash,
            },
            Signature = source.Signature,
        };
    }

    [Fact]
    public void EnforcementIsOnByDefault()
    {
        Assert.True(CommandEnvelopeVerifier.PayloadHashEnforced);
    }

    [Fact]
    public void WrongPayloadHashIsRejectedByDefault()
    {
        var verifier = _fixtures.NewVerifier();
        var bad = WithPayloadHash(_fixtures.Sign("run_script", "{\"a\":1}"), new string('0', 64));

        var ex = Assert.Throws<InvalidOperationException>(() => verifier.Verify(bad));
        Assert.Equal(ErrorCodes.PayloadHash, ex.Message);
    }

    [Fact]
    public void MissingPayloadHashIsRejectedByDefault()
    {
        var verifier = _fixtures.NewVerifier();
        var bad = WithPayloadHash(_fixtures.Sign("run_script", "{\"a\":1}"), string.Empty);

        var ex = Assert.Throws<InvalidOperationException>(() => verifier.Verify(bad));
        Assert.Equal(ErrorCodes.PayloadHash, ex.Message);
    }

    [Fact]
    public void ValidHashAndSignaturePass()
    {
        var verifier = _fixtures.NewVerifier();
        verifier.Verify(_fixtures.Sign("run_script", "{\"a\":1}"));
    }

    [Fact]
    public void LabOptOutSkipsOnlyTheHashCheck()
    {
        Environment.SetEnvironmentVariable("DMS_ALLOW_UNHASHED_PAYLOADS", "true");
        Assert.False(CommandEnvelopeVerifier.PayloadHashEnforced);

        var verifier = _fixtures.NewVerifier();
        // Hash is ignored, the signature (which covers the hash field) still fails.
        var bad = WithPayloadHash(_fixtures.Sign("run_script", "{\"a\":1}"), new string('0', 64));
        var ex = Assert.Throws<InvalidOperationException>(() => verifier.Verify(bad));
        Assert.Equal(ErrorCodes.SigInvalid, ex.Message);
    }

    [Fact]
    public void LegacyEnforceSwitchCannotWeakenTheDefault()
    {
        Environment.SetEnvironmentVariable("DMS_ENFORCE_PAYLOAD_HASH", "false");
        Assert.True(CommandEnvelopeVerifier.PayloadHashEnforced);
    }

    [Fact]
    public void BackendCanonicalHashWithUnicodePunctuationAndEmptyArraysIsAccepted()
    {
        // Hash produced by the backend's payloadHashForAgent() (PHP) for exactly this payload.
        const string payloadJson = """{"zeta":"Merhaba D\u00fcnya \u015f\u011f & a+b <x> 'q' c:/tmp/x","args":[],"alpha":{"k":[1,2.5,true,null],"e":{}},"cmd":"say \"hi\""}""";
        const string phpHash = "a1b27fe744399436f1a0eaa2e276f0e9b4f8e0b13087e5695b0a3c3f369ce424";

        var command = _fixtures.Sign("run_script", payloadJson);
        var withPhpHash = WithPayloadHash(command, phpHash);

        // Hash check passes (signature then fails because the fixture signed its own hash), proving the candidate matches PHP.
        var verifier = _fixtures.NewVerifier();
        var ex = Assert.Throws<InvalidOperationException>(() => verifier.Verify(withPhpHash));
        Assert.Equal(ErrorCodes.SigInvalid, ex.Message);
    }
}
