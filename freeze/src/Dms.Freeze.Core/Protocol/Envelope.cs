using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Protocol;

/// <summary>Limits of the local API (contract section 5).</summary>
public static class ProtocolLimits
{
    /// <summary>The only API version this engine speaks. Additive changes keep it at 1.</summary>
    public const int ApiVersion = 1;

    /// <summary>The pipe name without the <c>\\.\pipe\</c> prefix.</summary>
    public const string PipeName = "dms-freeze-v1";

    /// <summary>Largest request frame the server accepts (bytes of JSON, excluding the 4 byte length prefix).</summary>
    public const int MaxRequestBytes = 1024 * 1024;

    /// <summary>Largest response frame the client accepts.</summary>
    public const int MaxResponseBytes = 16 * 1024 * 1024;

    public const int MaxIdLength = 128;
    public const int MaxSecretLength = 512;
}

/// <summary>Optional credentials of a request: the local console password and/or a console session token.</summary>
public sealed class AuthEnvelope
{
    [JsonPropertyName("password")] public string? Password { get; set; }

    /// <summary>Token from redeeming an <c>unlock_console_60m</c> recovery code.</summary>
    [JsonPropertyName("recovery_token")] public string? RecoveryToken { get; set; }
}

/// <summary>Request envelope: <c>{ "api_version": 1, "id": "uuid", "op": "string", "args": {} }</c> plus optional <c>auth</c>.</summary>
public sealed class EngineRequest
{
    [JsonPropertyName("api_version")] public int ApiVersion { get; set; } = ProtocolLimits.ApiVersion;

    [JsonPropertyName("id")] public string Id { get; set; } = Guid.NewGuid().ToString();

    [JsonPropertyName("op")] public string Op { get; set; } = string.Empty;

    [JsonPropertyName("args")] public JsonElement? Args { get; set; }

    [JsonPropertyName("auth")]
    [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)]
    public AuthEnvelope? Auth { get; set; }
}

/// <summary>Error part of a response.</summary>
public sealed class EngineError
{
    [JsonPropertyName("code")] public string Code { get; set; } = ErrorCodes.InternalError;

    [JsonPropertyName("message")] public string Message { get; set; } = string.Empty;

    /// <summary>Optional machine readable details (never secrets).</summary>
    [JsonPropertyName("details")]
    [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)]
    public Dictionary<string, object?>? Details { get; set; }
}

/// <summary>Response envelope: <c>{ "api_version": 1, "id": "uuid", "ok": true, "result": {}, "error": { "code": "...", "message": "..." } }</c>.</summary>
public sealed class EngineResponse
{
    [JsonPropertyName("api_version")] public int ApiVersion { get; set; } = ProtocolLimits.ApiVersion;

    [JsonPropertyName("id")] public string? Id { get; set; }

    [JsonPropertyName("ok")] public bool Ok { get; set; }

    [JsonPropertyName("result")]
    [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)]
    public object? Result { get; set; }

    [JsonPropertyName("error")]
    [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)]
    public EngineError? Error { get; set; }

    public static EngineResponse Success(string? id, object? result) => new() { Id = id, Ok = true, Result = result ?? new object() };

    public static EngineResponse Failure(string? id, string code, string message, IReadOnlyDictionary<string, object?>? details = null) => new()
    {
        Id = id,
        Ok = false,
        Error = new EngineError { Code = code, Message = message, Details = details is null ? null : new Dictionary<string, object?>(details) },
    };
}

/// <summary>Who may call an operation and what they must present.</summary>
public enum OpAccess
{
    /// <summary>Any authorised caller (SYSTEM or elevated Administrator). No password. For example <c>hello</c>.</summary>
    Public,

    /// <summary>Read-only. SYSTEM or elevated Administrator; no password. For example <c>get_status</c>.</summary>
    ReadOnly,

    /// <summary>Changes state. SYSTEM is trusted by identity; an interactive Administrator also needs the local password when one is configured.</summary>
    Privileged,

    /// <summary>Carries its own proof (a recovery code). SYSTEM or elevated Administrator; no password.</summary>
    SelfAuthenticating,
}

/// <summary>The operation names of the local API and their access class.</summary>
public static class EngineOps
{
    public const string Hello = "hello";
    public const string GetStatus = "get_status";
    public const string SetMode = "set_mode";
    public const string Configure = "configure";
    public const string BeginMaintenance = "begin_maintenance";
    public const string UpdateMaintenance = "update_maintenance";
    public const string EndMaintenance = "end_maintenance";
    public const string DiscardMaintenance = "discard_maintenance";
    public const string GetEvents = "get_events";
    public const string AckEvents = "ack_events";
    public const string AckRecoveryKey = "ack_recovery_key";
    public const string RecoveryChallenge = "recovery_challenge";
    public const string RecoveryRedeem = "recovery_redeem";
    public const string SetLocalPassword = "set_local_password";
    public const string Diagnostics = "diagnostics";
    public const string ScheduleRestart = "schedule_restart";
    public const string CancelRestart = "cancel_restart";
    public const string CommitFile = "commit_file";
    public const string CommitRegistry = "commit_registry";

    public static readonly IReadOnlyDictionary<string, OpAccess> Access = new Dictionary<string, OpAccess>(StringComparer.Ordinal)
    {
        [Hello] = OpAccess.Public,
        [GetStatus] = OpAccess.ReadOnly,
        [GetEvents] = OpAccess.ReadOnly,
        [Diagnostics] = OpAccess.ReadOnly,
        [RecoveryChallenge] = OpAccess.ReadOnly,
        [RecoveryRedeem] = OpAccess.SelfAuthenticating,
        [SetMode] = OpAccess.Privileged,
        [Configure] = OpAccess.Privileged,
        [BeginMaintenance] = OpAccess.Privileged,
        [UpdateMaintenance] = OpAccess.Privileged,
        [EndMaintenance] = OpAccess.Privileged,
        [DiscardMaintenance] = OpAccess.Privileged,
        [AckEvents] = OpAccess.Privileged,
        [AckRecoveryKey] = OpAccess.Privileged,
        [SetLocalPassword] = OpAccess.Privileged,
        [ScheduleRestart] = OpAccess.Privileged,
        [CancelRestart] = OpAccess.Privileged,
        [CommitFile] = OpAccess.Privileged,
        [CommitRegistry] = OpAccess.Privileged,
    };

    public static IReadOnlyList<string> All => Access.Keys.OrderBy(k => k, StringComparer.Ordinal).ToList();
}
