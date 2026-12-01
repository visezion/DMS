using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Gateway;

/// <summary>
/// The relay's own Ed25519 identity. It signs only transport attestations (heartbeats and the relayed-request attestation of delayed device
/// requests). It never signs commands and never signs for a device: the server's command key and the devices' request keys are not here.
/// </summary>
public sealed class RelayIdentity
{
    private readonly byte[] _privateKey;

    public RelayIdentity(string keyPath, string? relayId)
    {
        RelayId = string.IsNullOrWhiteSpace(relayId) ? Environment.MachineName.ToLowerInvariant() : relayId.Trim();
        if (File.Exists(keyPath))
        {
            _privateKey = Convert.FromBase64String(File.ReadAllText(keyPath).Trim());
        }
        else
        {
            _privateKey = RandomNumberGenerator.GetBytes(32);
            Directory.CreateDirectory(Path.GetDirectoryName(Path.GetFullPath(keyPath))!);
            File.WriteAllText(keyPath, Convert.ToBase64String(_privateKey));
            if (!OperatingSystem.IsWindows())
            {
                File.SetUnixFileMode(keyPath, UnixFileMode.UserRead | UnixFileMode.UserWrite);
            }
        }

        PublicKeyBase64 = Convert.ToBase64String(new Ed25519PrivateKeyParameters(_privateKey, 0).GeneratePublicKey().GetEncoded());
    }

    public string RelayId { get; }

    public string PublicKeyBase64 { get; }

    public string Sign(string text)
    {
        var signer = new Ed25519Signer();
        signer.Init(true, new Ed25519PrivateKeyParameters(_privateKey, 0));
        byte[] message = Encoding.UTF8.GetBytes(text);
        signer.BlockUpdate(message, 0, message.Length);
        return Convert.ToBase64String(signer.GenerateSignature());
    }

    public static bool Verify(string publicKeyBase64, string text, string signatureBase64)
    {
        try
        {
            var verifier = new Ed25519Signer();
            verifier.Init(false, new Ed25519PublicKeyParameters(Convert.FromBase64String(publicKeyBase64), 0));
            byte[] message = Encoding.UTF8.GetBytes(text);
            verifier.BlockUpdate(message, 0, message.Length);
            return verifier.VerifySignature(Convert.FromBase64String(signatureBase64));
        }
        catch (Exception ex) when (ex is FormatException or ArgumentException)
        {
            return false;
        }
    }

    /// <summary>Text signed for a delayed device request: it binds the relay, the device, the nonce, the time the relay received the request, the body hash and the device's own signature.</summary>
    public static string AttestationText(string relayId, string deviceId, string nonce, long receivedAtUnix, string bodySha256, string deviceSignature)
        => $"dms.relayed.v1\n{relayId}\n{deviceId}\n{nonce}\n{receivedAtUnix}\n{bodySha256}\n{deviceSignature}";

    /// <summary>Text signed for a relay API request (heartbeat): same layout as the device request signature, with the relay id in the device place.</summary>
    public static string RequestText(string method, string pathAndQuery, string timestamp, string nonce, string relayId, string bodySha256)
        => string.Join("\n", method.ToUpperInvariant(), pathAndQuery, timestamp, nonce, relayId, bodySha256);

    public Dictionary<string, string> AttestationHeaders(string deviceId, string nonce, long receivedAtUnix, byte[] body, string deviceSignature)
    {
        string bodySha = Convert.ToHexString(SHA256.HashData(body)).ToLowerInvariant();
        return new Dictionary<string, string>
        {
            ["X-DMS-Relayed"] = "1",
            ["X-DMS-Relay-Id"] = RelayId,
            ["X-DMS-Relay-Received-At"] = receivedAtUnix.ToString(),
            ["X-DMS-Relay-Signature"] = Sign(AttestationText(RelayId, deviceId, nonce, receivedAtUnix, bodySha, deviceSignature)),
        };
    }
}

/// <summary>Enrols the relay with the server (once) and sends heartbeats. Both are relay-signed; neither carries device data.</summary>
public sealed class RelayRegistrar(GatewayOptions options, RelayIdentity identity, UpstreamClient upstream, RelayStore store, ILogger<RelayRegistrar> logger)
{
    private const string EnrolledKey = "relay.enrolled";

    public bool Enrolled => store.GetValue(EnrolledKey) is { Length: > 0 };

    public async Task<bool> EnrolIfNeededAsync(CancellationToken ct)
    {
        if (Enrolled)
        {
            return true;
        }

        if (string.IsNullOrWhiteSpace(options.Identity.EnrolmentToken))
        {
            return false;
        }

        byte[] body = JsonSerializer.SerializeToUtf8Bytes(new
        {
            relay_id = identity.RelayId,
            public_key_base64 = identity.PublicKeyBase64,
            enrolment_token = options.Identity.EnrolmentToken,
            version = typeof(RelayRegistrar).Assembly.GetName().Version?.ToString(),
        });
        try
        {
            using HttpResponseMessage response = await upstream.SendAsync("POST", options.Identity.EnrolPath,
                [new("Content-Type", ["application/json"])], body, ct);
            if (response.IsSuccessStatusCode)
            {
                store.SetValue(EnrolledKey, "1"u8.ToArray());
                logger.LogInformation("Relay {RelayId} enrolled with the server.", identity.RelayId);
                return true;
            }

            logger.LogWarning("Relay enrolment refused: HTTP {Status}.", (int)response.StatusCode);
        }
        catch (UpstreamUnavailableException ex)
        {
            logger.LogWarning("Relay enrolment postponed (server unreachable): {Message}", ex.Message);
        }

        return false;
    }

    public async Task<bool> HeartbeatAsync(object status, CancellationToken ct)
    {
        byte[] body = JsonSerializer.SerializeToUtf8Bytes(status);
        string timestamp = DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString();
        string nonce = Convert.ToBase64String(RandomNumberGenerator.GetBytes(16));
        string bodySha = Convert.ToHexString(SHA256.HashData(body)).ToLowerInvariant();
        string signature = identity.Sign(RelayIdentity.RequestText("POST", options.Identity.HeartbeatPath, timestamp, nonce, identity.RelayId, bodySha));
        try
        {
            using HttpResponseMessage response = await upstream.SendAsync("POST", options.Identity.HeartbeatPath,
                [new("Content-Type", ["application/json"])], body, ct,
                [new("X-DMS-Relay-Id", identity.RelayId), new("X-DMS-Relay-Timestamp", timestamp), new("X-DMS-Relay-Nonce", nonce), new("X-DMS-Relay-Signature", signature)]);
            return response.IsSuccessStatusCode;
        }
        catch (UpstreamUnavailableException)
        {
            return false;
        }
    }
}
