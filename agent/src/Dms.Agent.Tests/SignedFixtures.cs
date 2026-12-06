using System;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Transport;
using Dms.Agent.Core.Security;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Agent.Tests;

/// <summary>Builds server-style signed command envelopes with a throwaway Ed25519 key.</summary>
internal sealed class SignedFixtures
{
    public const string Kid = "test-kid";
    public string DeviceId { get; } = Guid.NewGuid().ToString();
    private readonly Ed25519PrivateKeyParameters _privateKey = new(RandomNumberGenerator.GetBytes(32), 0);

    public CommandEnvelopeVerifier NewVerifier()
    {
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys(
        [
            new KeysetKeyDto
            {
                Kid = Kid,
                Alg = "Ed25519",
                Status = "active",
                PublicKeyBase64 = Convert.ToBase64String(_privateKey.GeneratePublicKey().GetEncoded()),
            },
        ]);
        return verifier;
    }

    public SignedCommandDto Sign(string type, string payloadJson, DateTimeOffset? issuedAt = null, string? deviceId = null, string? commandId = null)
    {
        DateTimeOffset issued = (issuedAt ?? DateTimeOffset.UtcNow).ToUniversalTime();
        DateTimeOffset expires = issued.AddMinutes(15);
        var payload = JsonSerializer.Deserialize<Dictionary<string, object?>>(payloadJson)!;
        string payloadHash = Hex(SHA256.HashData(Encoding.UTF8.GetBytes(Canon(JsonSerializer.SerializeToElement(payload)))));
        string commandIdValue = commandId ?? Guid.NewGuid().ToString();
        string canonical = "{"
            + $"\"command_id\":{JsonSerializer.Serialize(commandIdValue)},"
            + $"\"device_id\":{JsonSerializer.Serialize(deviceId ?? DeviceId)},"
            + $"\"expires_at\":{JsonSerializer.Serialize(expires.ToString("O", CultureInfo.InvariantCulture))},"
            + $"\"issued_at\":{JsonSerializer.Serialize(issued.ToString("O", CultureInfo.InvariantCulture))},"
            + "\"nonce\":\"bm9uY2U=\","
            + $"\"payload\":{Canon(JsonSerializer.SerializeToElement(payload))},"
            + $"\"payload_sha256\":\"{payloadHash}\","
            + "\"schema\":\"dms.command.v1\","
            + "\"sequence\":1,"
            + $"\"type\":{JsonSerializer.Serialize(type)}"
            + "}";
        byte[] message = SHA256.HashData(Encoding.UTF8.GetBytes(canonical));
        var signer = new Ed25519Signer();
        signer.Init(true, _privateKey);
        signer.BlockUpdate(message, 0, message.Length);

        return new SignedCommandDto
        {
            Envelope = new CommandEnvelopeDto
            {
                Schema = "dms.command.v1",
                CommandId = commandIdValue,
                DeviceId = deviceId ?? DeviceId,
                Sequence = 1,
                Nonce = "bm9uY2U=",
                IssuedAt = issued,
                ExpiresAt = expires,
                Type = type,
                Payload = payload,
                PayloadSha256 = payloadHash,
            },
            Signature = new SignatureDto { Kid = Kid, Alg = "Ed25519", Sig = Convert.ToBase64String(signer.GenerateSignature()) },
        };
    }

    public static string Canon(JsonElement element)
    {
        return element.ValueKind switch
        {
            JsonValueKind.Object => "{" + string.Join(',', element.EnumerateObject()
                .OrderBy(p => p.Name, StringComparer.Ordinal)
                .Select(p => JsonSerializer.Serialize(p.Name) + ":" + Canon(p.Value))) + "}",
            JsonValueKind.Array => "[" + string.Join(',', element.EnumerateArray().Select(Canon)) + "]",
            JsonValueKind.String => JsonSerializer.Serialize(element.GetString()),
            JsonValueKind.Number => element.GetRawText(),
            JsonValueKind.True => "true",
            JsonValueKind.False => "false",
            _ => "null",
        };
    }

    private static string Hex(byte[] bytes) => Convert.ToHexString(bytes).ToLowerInvariant();
}
