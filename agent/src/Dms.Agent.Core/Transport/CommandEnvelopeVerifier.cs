using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using System.Text.Encodings.Web;
using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Agent.Core.Transport;

public sealed class CommandEnvelopeVerifier(ReplayProtector replayProtector)
{
    private readonly Dictionary<string, byte[]> _publicKeys = new(StringComparer.Ordinal);
    // DMS_SIGNATURE_BYPASS was removed (audit T4): no environment variable, in any build, switches the signature check off.
    private const bool SignatureBypassEnabled = false;
    private static readonly int CommandExpiryGraceSeconds = ReadIntEnvironment("DMS_COMMAND_EXPIRY_GRACE_SECONDS", 900, 0, 86400);
    private static readonly int CommandIssuedAtFutureSkewSeconds = ReadIntEnvironment("DMS_COMMAND_ISSUED_AT_FUTURE_SKEW_SECONDS", 300, 0, 3600);

    /// <summary>The lab-only opt-out from payload-hash enforcement (logged at every start and reported in every check-in).</summary>
    public const string UnhashedPayloadOptOutVariable = "DMS_ALLOW_UNHASHED_PAYLOADS";

    /// <summary>
    /// Payload-hash enforcement is the default. The only way to switch it off is the explicit lab opt-out
    /// <c>DMS_ALLOW_UNHASHED_PAYLOADS=true</c> (read on every call, never cached). The old opt-in <c>DMS_ENFORCE_PAYLOAD_HASH</c> is still
    /// understood: when it is <c>true</c> it wins over the opt-out, so it can only tighten the check.
    /// </summary>
    public static bool PayloadHashEnforced =>
        !ReadFlag(Environment.GetEnvironmentVariable(UnhashedPayloadOptOutVariable))
        || ReadFlag(Environment.GetEnvironmentVariable("DMS_ENFORCE_PAYLOAD_HASH"));

    public void UpdateKeys(IEnumerable<KeysetKeyDto> keys)
    {
        _publicKeys.Clear();

        foreach (var key in keys)
        {
            if (!string.Equals(key.Alg, "Ed25519", StringComparison.Ordinal) || string.IsNullOrWhiteSpace(key.Kid))
            {
                continue;
            }

            try
            {
                _publicKeys[key.Kid] = Convert.FromBase64String(key.PublicKeyBase64);
            }
            catch
            {
                // Ignore malformed keys and continue.
            }
        }
    }

    /// <param name="command">The command as the server delivered it.</param>
    /// <param name="verificationNowUtc">The time the expiry window is checked against (tests; default: now).</param>
    /// <param name="expectedDeviceId">
    /// The id of this device. The envelope carries the device it was signed for; a command signed for another device is refused with
    /// <see cref="ErrorCodes.WrongDevice"/> (a captured command cannot be replayed against a different computer). <c>null</c> skips the check.
    /// </param>
    public void Verify(SignedCommandDto command, DateTimeOffset? verificationNowUtc = null, string? expectedDeviceId = null)
    {
        if (!string.Equals(command.Envelope.Schema, "dms.command.v1", StringComparison.Ordinal))
        {
            throw new InvalidOperationException(ErrorCodes.Schema);
        }

        DateTimeOffset now = verificationNowUtc?.ToUniversalTime() ?? DateTimeOffset.UtcNow;
        if (command.Envelope.IssuedAt > now.AddSeconds(CommandIssuedAtFutureSkewSeconds))
        {
            throw new InvalidOperationException(ErrorCodes.Expired);
        }

        if (command.Envelope.ExpiresAt < now.AddSeconds(-CommandExpiryGraceSeconds))
        {
            throw new InvalidOperationException(ErrorCodes.Expired);
        }

        string payloadJson = JsonSerializer.Serialize(command.Envelope.Payload);
        var payloadHashCandidates = BuildPayloadHashCandidates(command.Envelope.Payload, payloadJson);
        if (!payloadHashCandidates.Contains(command.Envelope.PayloadSha256, StringComparer.OrdinalIgnoreCase) && PayloadHashEnforced)
        {
            throw new InvalidOperationException(ErrorCodes.PayloadHash);
        }

        VerifySignatureCore(command);
        AssertAddressedToDevice(command.Envelope, expectedDeviceId);
        replayProtector.AssertNotReplay(command.Envelope.CommandId, command.Envelope.Nonce, command.Envelope.Sequence);
    }

    private static void AssertAddressedToDevice(CommandEnvelopeDto envelope, string? expectedDeviceId)
    {
        if (!string.IsNullOrWhiteSpace(expectedDeviceId) && !DeviceIdsMatch(envelope.DeviceId, expectedDeviceId))
        {
            throw new InvalidOperationException(ErrorCodes.WrongDevice);
        }
    }

    /// <summary>Device ids are GUIDs; they match when they are the same GUID, whatever the casing or braces. Anything else must match exactly (ignoring case).</summary>
    internal static bool DeviceIdsMatch(string? left, string? right) =>
        Guid.TryParse(left, out Guid leftId) && Guid.TryParse(right, out Guid rightId)
            ? leftId == rightId
            : string.Equals(left?.Trim(), right?.Trim(), StringComparison.OrdinalIgnoreCase);

    /// <summary>How a boolean switch is read: only the word <c>true</c>, in any case, switches it on (so <c>1</c>, <c>yes</c> or an empty value do not).</summary>
    internal static bool ReadFlag(string? value) => string.Equals(value, "true", StringComparison.OrdinalIgnoreCase);

    /// <summary>Always <c>false</c>: the signature bypass switch no longer exists (kept so that callers and tests that inject their own value compile).</summary>
    public static bool SignatureBypassActive => SignatureBypassEnabled;

    /// <summary>
    /// Verifies the schema and the Ed25519 signature only: no expiry window and no replay bookkeeping. Used to verify a command again
    /// that was persisted (a maintenance run continuing after a restart) before anything in it is executed. 
    /// </summary>
    public void VerifySignatureOnly(SignedCommandDto command)
    {
        if (!string.Equals(command.Envelope.Schema, "dms.command.v1", StringComparison.Ordinal))
        {
            throw new InvalidOperationException(ErrorCodes.Schema);
        }

        VerifySignatureCore(command);
    }

    /// <summary>
    /// Re-verifies a signed command that was persisted to disk (restore manifests, remediation rules) before anything in it is executed.
    /// Unlike <see cref="Verify"/> it never honours the unhashed-payload opt-out, does not touch the replay protector (the same bytes are
    /// legitimately read on every boot) and replaces the short delivery TTL with a stored-content max age counted from issued_at.
    /// </summary>
    public void VerifyStored(SignedCommandDto command, string? expectedDeviceId, TimeSpan maxAge, DateTimeOffset? nowUtc = null)
    {
        if (!string.Equals(command.Envelope.Schema, "dms.command.v1", StringComparison.Ordinal))
        {
            throw new InvalidOperationException(ErrorCodes.Schema);
        }

        // Fail closed: a device that does not know its own id cannot show that stored content is meant for it.
        if (string.IsNullOrWhiteSpace(expectedDeviceId) || !DeviceIdsMatch(command.Envelope.DeviceId, expectedDeviceId))
        {
            throw new InvalidOperationException(ErrorCodes.WrongDevice);
        }

        DateTimeOffset now = nowUtc?.ToUniversalTime() ?? DateTimeOffset.UtcNow;
        if (command.Envelope.IssuedAt > now.AddSeconds(CommandIssuedAtFutureSkewSeconds) || command.Envelope.IssuedAt.Add(maxAge) < now)
        {
            throw new InvalidOperationException(ErrorCodes.Expired);
        }

        string payloadJson = JsonSerializer.Serialize(command.Envelope.Payload);
        if (!BuildPayloadHashCandidates(command.Envelope.Payload, payloadJson).Contains(command.Envelope.PayloadSha256, StringComparer.OrdinalIgnoreCase))
        {
            throw new InvalidOperationException(ErrorCodes.PayloadHash);
        }

        VerifySignatureCore(command);
    }

    private void VerifySignatureCore(SignedCommandDto command)
    {
        if (!string.Equals(command.Signature.Alg, "Ed25519", StringComparison.Ordinal))
        {
            throw new InvalidOperationException(ErrorCodes.SigUnknownKid);
        }

        if (!_publicKeys.TryGetValue(command.Signature.Kid, out byte[]? publicKey))
        {
            throw new InvalidOperationException(ErrorCodes.SigUnknownKid);
        }

        if (string.IsNullOrWhiteSpace(command.Signature.Sig))
        {
            throw new InvalidOperationException(ErrorCodes.SigInvalid);
        }

        byte[] signature;
        try
        {
            signature = Convert.FromBase64String(command.Signature.Sig);
        }
        catch
        {
            throw new InvalidOperationException(ErrorCodes.SigInvalid);
        }

        if (!VerifyAnyCompatibleSignature(command, publicKey, signature) && !VerifyAgainstAllKnownKeys(command, signature))
        {
            throw new InvalidOperationException(ErrorCodes.SigInvalid);
        }
    }

    /// <summary>The canonical text that is signed for an envelope (the first compatible form). Used by tests to sign envelopes.</summary>
    internal static string CanonicalEnvelopeForSigning(CommandEnvelopeDto envelope) => BuildCanonicalCandidates(envelope).First();

    public Dictionary<string, object?> BuildSignatureDiagnostics(SignedCommandDto command)
    {
        var envelope = command.Envelope;
        var canonicalCandidates = BuildCanonicalCandidates(envelope).ToList();

        var canonicalSha256 = canonicalCandidates
            .Select(c => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(c))).ToLowerInvariant())
            .Distinct(StringComparer.Ordinal)
            .ToArray();

        var digestSha256 = canonicalCandidates
            .Select(c => SHA256.HashData(Encoding.UTF8.GetBytes(c)))
            .Select(d => Convert.ToHexString(SHA256.HashData(d)).ToLowerInvariant())
            .Distinct(StringComparer.Ordinal)
            .ToArray();

        return new Dictionary<string, object?>
        {
            ["signature_bypass_enabled"] = SignatureBypassEnabled,
            ["kid"] = command.Signature.Kid,
            ["alg"] = command.Signature.Alg,
            ["known_kid"] = _publicKeys.ContainsKey(command.Signature.Kid),
            ["issued_at_utc_o"] = envelope.IssuedAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
            ["issued_at_original_o"] = envelope.IssuedAt.ToString("O", CultureInfo.InvariantCulture),
            ["expires_at_utc_o"] = envelope.ExpiresAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
            ["expires_at_original_o"] = envelope.ExpiresAt.ToString("O", CultureInfo.InvariantCulture),
            ["now_utc_o"] = DateTimeOffset.UtcNow.ToString("O", CultureInfo.InvariantCulture),
            ["expiry_grace_seconds"] = CommandExpiryGraceSeconds,
            ["issued_at_future_skew_seconds"] = CommandIssuedAtFutureSkewSeconds,
            ["payload_sha256_from_envelope"] = envelope.PayloadSha256,
            ["candidate_canonical_sha256"] = canonicalSha256,
            ["candidate_digest_sha256"] = digestSha256,
        };
    }

    public Dictionary<string, object?> BuildPayloadHashDiagnostics(SignedCommandDto command)
    {
        string defaultJson = JsonSerializer.Serialize(command.Envelope.Payload);
        var candidates = BuildPayloadHashCandidates(command.Envelope.Payload, defaultJson)
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .OrderBy(x => x, StringComparer.Ordinal)
            .ToArray();

        return new Dictionary<string, object?>
        {
            ["payload_sha256_from_envelope"] = command.Envelope.PayloadSha256,
            ["candidate_payload_sha256"] = candidates,
            ["payload_default_json"] = defaultJson,
        };
    }

    private static string CanonicalJson(object? value)
    {
        if (value is null)
        {
            return "null";
        }

        if (value is JsonElement element)
        {
            return CanonicalJsonFromElement(element);
        }

        if (value is string s)
        {
            return JsonSerializer.Serialize(s);
        }

        if (value is bool b)
        {
            return b ? "true" : "false";
        }

        if (value is byte or sbyte or short or ushort or int or uint or long or ulong or float or double or decimal)
        {
            return JsonSerializer.Serialize(value);
        }

        if (value is IDictionary<string, object?> dict)
        {
            return CanonicalObject(dict);
        }

        if (value is System.Collections.IDictionary legacyDict)
        {
            var converted = new Dictionary<string, object?>();
            foreach (System.Collections.DictionaryEntry entry in legacyDict)
            {
                converted[Convert.ToString(entry.Key, CultureInfo.InvariantCulture) ?? string.Empty] = entry.Value;
            }
            return CanonicalObject(converted);
        }

        if (value is System.Collections.IEnumerable enumerable and not string)
        {
            var items = new List<string>();
            foreach (var item in enumerable)
            {
                items.Add(CanonicalJson(item));
            }
            return "[" + string.Join(',', items) + "]";
        }

        return CanonicalJson(JsonSerializer.Deserialize<JsonElement>(JsonSerializer.Serialize(value)));
    }

    private static string CanonicalJsonFromElement(JsonElement element)
    {
        return element.ValueKind switch
        {
            JsonValueKind.Object => CanonicalObject(element.EnumerateObject().ToDictionary(p => p.Name, p => (object?)p.Value)),
            JsonValueKind.Array => "[" + string.Join(',', element.EnumerateArray().Select(CanonicalJsonFromElement)) + "]",
            JsonValueKind.String => JsonSerializer.Serialize(element.GetString()),
            JsonValueKind.Number => element.GetRawText(),
            JsonValueKind.True => "true",
            JsonValueKind.False => "false",
            _ => "null",
        };
    }

    private static string CanonicalObject(IDictionary<string, object?> dict)
    {
        var keys = dict.Keys.OrderBy(k => k, StringComparer.Ordinal).ToList();
        var parts = keys.Select(k => JsonSerializer.Serialize(k) + ":" + CanonicalJson(dict[k]));
        return "{" + string.Join(',', parts) + "}";
    }

    private static bool VerifyAnyCompatibleSignature(SignedCommandDto command, byte[] publicKey, byte[] signature)
    {
        var canonicalCandidates = BuildCanonicalCandidates(command.Envelope)
            .Distinct(StringComparer.Ordinal)
            .ToList();

        var wireCandidates = BuildWireEnvelopeCandidates(command.Envelope)
            .Distinct(StringComparer.Ordinal)
            .ToList();

        var candidates = BuildPhpEnvelopeCandidates(command.Envelope)
            .Concat(canonicalCandidates
                .Concat(wireCandidates)
                .SelectMany(BuildServerEscapeVariants))
            .Distinct(StringComparer.Ordinal)
            .SelectMany(canonical => new[]
            {
                // Current mode: sign SHA-256(canonical envelope)
                SHA256.HashData(Encoding.UTF8.GetBytes(canonical)),
                // Legacy compatibility mode: sign canonical bytes directly
                Encoding.UTF8.GetBytes(canonical),
            })
            .ToList();

        foreach (var message in candidates)
        {
            var verifier = new Ed25519Signer();
            verifier.Init(false, new Ed25519PublicKeyParameters(publicKey, 0));
            verifier.BlockUpdate(message, 0, message.Length);
            if (verifier.VerifySignature(signature))
            {
                return true;
            }
        }

        return false;
    }

    private bool VerifyAgainstAllKnownKeys(SignedCommandDto command, byte[] signature)
    {
        foreach (byte[] key in _publicKeys.Values)
        {
            if (VerifyAnyCompatibleSignature(command, key, signature))
            {
                return true;
            }
        }

        return false;
    }

    private static IEnumerable<string> BuildCanonicalCandidates(CommandEnvelopeDto envelope)
    {
        var issuedVariants = new[]
        {
            envelope.IssuedAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
            envelope.IssuedAt.ToString("O", CultureInfo.InvariantCulture),
        }.Distinct(StringComparer.Ordinal);

        var expiresVariants = new[]
        {
            envelope.ExpiresAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
            envelope.ExpiresAt.ToString("O", CultureInfo.InvariantCulture),
        }.Distinct(StringComparer.Ordinal);

        foreach (var issued in issuedVariants)
        {
            foreach (var expires in expiresVariants)
            {
                yield return CanonicalJson(new Dictionary<string, object?>
                {
                    ["schema"] = envelope.Schema,
                    ["command_id"] = envelope.CommandId,
                    ["device_id"] = envelope.DeviceId,
                    ["sequence"] = envelope.Sequence,
                    ["nonce"] = envelope.Nonce,
                    ["issued_at"] = issued,
                    ["expires_at"] = expires,
                    ["type"] = envelope.Type,
                    ["payload"] = envelope.Payload,
                    ["payload_sha256"] = envelope.PayloadSha256,
                });
            }
        }
    }

    /// <summary>
    /// The envelope exactly as the server's PHP encodes it (E-lab-4): canonical (sorted keys) and wire (delivery order) forms, each with
    /// non-ASCII escaped (PHP default) and raw (JSON_UNESCAPED_UNICODE, the wire form from server E-lab-4 on).
    /// </summary>
    private static IEnumerable<string> BuildPhpEnvelopeCandidates(CommandEnvelopeDto envelope)
    {
        string[] issuedVariants = new[]
        {
            envelope.IssuedAt.ToString("O", CultureInfo.InvariantCulture),
            envelope.IssuedAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
        }.Distinct(StringComparer.Ordinal).ToArray();

        string[] expiresVariants = new[]
        {
            envelope.ExpiresAt.ToString("O", CultureInfo.InvariantCulture),
            envelope.ExpiresAt.ToUniversalTime().ToString("O", CultureInfo.InvariantCulture),
        }.Distinct(StringComparer.Ordinal).ToArray();

        foreach (string issued in issuedVariants)
        {
            foreach (string expires in expiresVariants)
            {
                // Same field order as DeviceCheckinController builds the envelope.
                var ordered = new Dictionary<string, object?>
                {
                    ["schema"] = envelope.Schema,
                    ["command_id"] = envelope.CommandId,
                    ["device_id"] = envelope.DeviceId,
                    ["sequence"] = envelope.Sequence,
                    ["nonce"] = envelope.Nonce,
                    ["issued_at"] = issued,
                    ["expires_at"] = expires,
                    ["type"] = envelope.Type,
                    ["payload"] = envelope.Payload,
                    ["payload_sha256"] = envelope.PayloadSha256,
                };
                JsonElement element = JsonSerializer.SerializeToElement(ordered);

                foreach (bool unescapedUnicode in new[] { true, false })
                {
                    yield return PhpJson.Encode(element, unescapedUnicode, sortKeys: false);
                    yield return PhpJson.Encode(element, unescapedUnicode, sortKeys: true);
                }
            }
        }
    }

    private static HashSet<string> BuildPayloadHashCandidates(Dictionary<string, object?> payload, string defaultJson)
    {
        var candidates = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            HashOf(defaultJson),
            // The server's canonical payload hash, byte-exact (E-lab-4).
            HashOf(PhpJson.Encode(payload, unescapedUnicode: false, sortKeys: true)),
            HashOf(PhpJson.Encode(payload, unescapedUnicode: true, sortKeys: true)),
            // The same with the server's empty-array quirk (an empty array hashes as "{}").
            HashOf(PhpJson.Encode(payload, unescapedUnicode: false, sortKeys: true, emptyArrayAsObject: true)),
            HashOf(PhpJson.Encode(payload, unescapedUnicode: true, sortKeys: true, emptyArrayAsObject: true)),
        };

        // Legacy server payload hashing may escape "/" as "\/".
        string slashEscaped = defaultJson.Replace("/", "\\/", StringComparison.Ordinal);
        candidates.Add(HashOf(slashEscaped));

        // Canonical payload form with ordinal key sort.
        string canonical = CanonicalJson(payload);
        candidates.Add(HashOf(canonical));
        candidates.Add(HashOf(canonical.Replace("/", "\\/", StringComparison.Ordinal)));

        // Relaxed encoder candidate to tolerate backend escaping differences.
        string relaxed = JsonSerializer.Serialize(payload, new JsonSerializerOptions
        {
            Encoder = JavaScriptEncoder.UnsafeRelaxedJsonEscaping,
        });
        candidates.Add(HashOf(relaxed));

        // Legacy bug compatibility: double-hash payload JSON.
        candidates.Add(HashOfHexDigest(defaultJson));
        candidates.Add(HashOfHexDigest(canonical));

        return candidates;
    }

    private static string HashOf(string text)
    {
        return Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(text))).ToLowerInvariant();
    }

    private static string HashOfHexDigest(string text)
    {
        byte[] digest = SHA256.HashData(Encoding.UTF8.GetBytes(text));
        string hex = Convert.ToHexString(digest).ToLowerInvariant();
        return HashOf(hex);
    }

    private static IEnumerable<string> BuildWireEnvelopeCandidates(CommandEnvelopeDto envelope)
    {
        var options = new JsonSerializerOptions
        {
            Encoder = JavaScriptEncoder.UnsafeRelaxedJsonEscaping,
        };

        var orderedObject = new Dictionary<string, object?>
        {
            ["schema"] = envelope.Schema,
            ["command_id"] = envelope.CommandId,
            ["device_id"] = envelope.DeviceId,
            ["sequence"] = envelope.Sequence,
            ["nonce"] = envelope.Nonce,
            ["issued_at"] = envelope.IssuedAt.ToString("O", CultureInfo.InvariantCulture),
            ["expires_at"] = envelope.ExpiresAt.ToString("O", CultureInfo.InvariantCulture),
            ["type"] = envelope.Type,
            ["payload"] = envelope.Payload,
            ["payload_sha256"] = envelope.PayloadSha256,
        };

        yield return JsonSerializer.Serialize(orderedObject);
        yield return JsonSerializer.Serialize(orderedObject, options);
        yield return JsonSerializer.Serialize(envelope);
        yield return JsonSerializer.Serialize(envelope, options);
    }

    private static IEnumerable<string> BuildServerEscapeVariants(string text)
    {
        yield return text;

        string escaped = text
            .Replace("+", "\\u002B", StringComparison.Ordinal)
            .Replace("<", "\\u003C", StringComparison.Ordinal)
            .Replace(">", "\\u003E", StringComparison.Ordinal)
            .Replace("&", "\\u0026", StringComparison.Ordinal)
            .Replace("'", "\\u0027", StringComparison.Ordinal);
        if (!string.Equals(escaped, text, StringComparison.Ordinal))
        {
            yield return escaped;
        }
    }

    private static int ReadIntEnvironment(string name, int fallback, int min, int max)
    {
        string? raw = Environment.GetEnvironmentVariable(name);
        if (!string.IsNullOrWhiteSpace(raw) && int.TryParse(raw, out int parsed))
        {
            return Math.Clamp(parsed, min, max);
        }

        return Math.Clamp(fallback, min, max);
    }
}
