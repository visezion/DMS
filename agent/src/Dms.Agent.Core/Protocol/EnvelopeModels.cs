using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Protocol;

public sealed class SignatureDto
{
    [JsonPropertyName("kid")]
    public string Kid { get; init; } = string.Empty;

    [JsonPropertyName("alg")]
    public string Alg { get; init; } = string.Empty;

    [JsonPropertyName("sig")]
    public string? Sig { get; init; }
}

public sealed class CommandEnvelopeDto
{
    [JsonPropertyName("schema")]
    public string Schema { get; init; } = string.Empty;

    [JsonPropertyName("command_id")]
    public string CommandId { get; init; } = string.Empty;

    [JsonPropertyName("device_id")]
    public string DeviceId { get; init; } = string.Empty;

    [JsonPropertyName("sequence")]
    public long Sequence { get; init; }

    [JsonPropertyName("nonce")]
    public string Nonce { get; init; } = string.Empty;

    [JsonPropertyName("issued_at")]
    public DateTimeOffset IssuedAt { get; init; }

    [JsonPropertyName("expires_at")]
    public DateTimeOffset ExpiresAt { get; init; }

    [JsonPropertyName("type")]
    public string Type { get; init; } = string.Empty;

    [JsonPropertyName("payload")]
    public Dictionary<string, object?> Payload { get; init; } = [];

    [JsonPropertyName("payload_sha256")]
    public string PayloadSha256 { get; init; } = string.Empty;
}

public sealed class SignedCommandDto
{
    [JsonPropertyName("envelope")]
    public CommandEnvelopeDto Envelope { get; init; } = new();

    [JsonPropertyName("signature")]
    public SignatureDto Signature { get; init; } = new();
}

public sealed class CheckinResponseDto
{
    [JsonPropertyName("server_time")]
    public DateTimeOffset ServerTime { get; init; }

    [JsonPropertyName("commands")]
    public List<SignedCommandDto> Commands { get; init; } = [];

    [JsonPropertyName("bootstrap")]
    public BootstrapDto? Bootstrap { get; init; }

    /// <summary>Acknowledgement of the protection report of the check-in (contract 2.1); absent for older servers.</summary>
    [JsonPropertyName("protection_ack")]
    public Dms.Agent.Core.Protection.ProtectionAckDto? ProtectionAck { get; init; }
}

public sealed class KeysetResponseDto
{
    [JsonPropertyName("schema")]
    public string Schema { get; init; } = string.Empty;

    [JsonPropertyName("generated_at")]
    public DateTimeOffset GeneratedAt { get; init; }

    [JsonPropertyName("keys")]
    public List<KeysetKeyDto> Keys { get; init; } = [];

    /// <summary>Ed25519 signature of the keyset by an offline root key (see <c>KeysetTrustValidator.KeysetSigningText</c>). Absent on older servers.</summary>
    [JsonPropertyName("root_signature")]
    public SignatureDto? RootSignature { get; init; }

    /// <summary>The root key itself, offered for the one-time migration pin of agents that were enrolled before trust pinning. Never trusted without a pin or the migration window.</summary>
    [JsonPropertyName("root_public_key")]
    public RootPublicKeyDto? RootPublicKey { get; init; }

    /// <summary>A rotation to a new root, signed by the currently pinned root.</summary>
    [JsonPropertyName("root_rotation")]
    public RootRotationDto? RootRotation { get; init; }
}

public sealed class RootPublicKeyDto
{
    [JsonPropertyName("kid")]
    public string Kid { get; init; } = string.Empty;

    [JsonPropertyName("public_key_base64")]
    public string PublicKeyBase64 { get; init; } = string.Empty;
}

public sealed class RootRotationDto
{
    [JsonPropertyName("new_kid")]
    public string NewKid { get; init; } = string.Empty;

    [JsonPropertyName("new_public_key_base64")]
    public string NewPublicKeyBase64 { get; init; } = string.Empty;

    [JsonPropertyName("effective_from")]
    public DateTimeOffset EffectiveFrom { get; init; }

    [JsonPropertyName("signature")]
    public SignatureDto? Signature { get; init; }
}

public sealed class EnrollmentResponseDto
{
    [JsonPropertyName("device_id")]
    public string DeviceId { get; init; } = string.Empty;

    [JsonPropertyName("bootstrap")]
    public BootstrapDto? Bootstrap { get; init; }
}

public sealed class BootstrapDto
{
    [JsonPropertyName("checkin_interval_seconds")]
    public int? CheckinIntervalSeconds { get; init; }

    [JsonPropertyName("nonce_window_seconds")]
    public int? NonceWindowSeconds { get; init; }

    [JsonPropertyName("behavior_ingest_token")]
    public string? BehaviorIngestToken { get; init; }

    /// <summary>The server's <c>agent_transport.mtls</c> (<c>off</c>, <c>optional</c>, <c>required</c>). Missing means off.</summary>
    [JsonPropertyName("mtls")]
    public string? Mtls { get; init; }

    /// <summary>The server supports partial inventories (<c>inventory_mode</c> delta). Without it the agent keeps sending the full inventory on every check-in.</summary>
    [JsonPropertyName("inventory_delta_supported")]
    public bool? InventoryDeltaSupported { get; init; }

    /// <summary>How often a full inventory is sent in delta mode (minutes, clamped 15..1440).</summary>
    [JsonPropertyName("inventory_full_interval_minutes")]
    public int? InventoryFullIntervalMinutes { get; init; }

    /// <summary>How often the inventory is collected and compared in delta mode (seconds, clamped 60..3600).</summary>
    [JsonPropertyName("inventory_collect_interval_seconds")]
    public int? InventoryCollectIntervalSeconds { get; init; }

    /// <summary>The server asks for a full inventory at the next check-in.</summary>
    [JsonPropertyName("inventory_full_requested")]
    public bool? InventoryFullRequested { get; init; }
}

public sealed class KeysetKeyDto
{
    [JsonPropertyName("kid")]
    public string Kid { get; init; } = string.Empty;

    [JsonPropertyName("alg")]
    public string Alg { get; init; } = string.Empty;

    [JsonPropertyName("status")]
    public string Status { get; init; } = string.Empty;

    [JsonPropertyName("public_key_base64")]
    public string PublicKeyBase64 { get; init; } = string.Empty;
}

public static class ErrorCodes
{
    public const string SigInvalid = "E_SIG_INVALID";
    public const string SigUnknownKid = "E_SIG_UNKNOWN_KID";
    public const string Expired = "E_EXPIRED";
    public const string Replay = "E_REPLAY";

    /// <summary>The (validly signed) envelope is addressed to another device: a replayed or misrouted command.</summary>
    public const string WrongDevice = "E_WRONG_DEVICE";
    public const string Schema = "E_SCHEMA";
    public const string PayloadHash = "E_PAYLOAD_HASH";
    public const string Unsupported = "E_UNSUPPORTED";
    public const string ExecFailed = "E_EXEC_FAILED";
    public const string Transient = "E_TRANSIENT";

    /// <summary>The handler did not finish within the time limit of its job type and was abandoned.</summary>
    /// <summary>A command that was accepted earlier has no result and is delivered again: it is not re-run (at-most-once).</summary>
    public const string Interrupted = "E_INTERRUPTED";

    public const string JobTimeout = "E_JOB_TIMEOUT";

    /// <summary>Persisted privileged content (restore manifest, remediation rules) is not a server-signed container: it is never executed.</summary>
    public const string Unsigned = "E_UNSIGNED";
}
