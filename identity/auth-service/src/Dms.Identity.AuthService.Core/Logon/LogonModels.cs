using System.Text;
using System.Text.Json.Serialization;

namespace Dms.Identity.AuthService.Logon;

/// <summary>The status words of the contract (section 3). Plain strings on the wire.</summary>
public static class LogonStatus
{
    public const string InSync = "in_sync";
    public const string Aligned = "aligned";
    public const string Changed = "changed";
    public const string Denied = "denied";
    public const string Locked = "locked";
    public const string Disabled = "disabled";
    public const string Expired = "expired";
    public const string MustChange = "must_change";
    public const string NotProvisioned = "not_provisioned";
    public const string Unavailable = "unavailable";
}

/// <summary>Body of <c>POST /v1/logon/verify</c>. The passwords exist only in this object; <see cref="ToString"/> leaves them out so they cannot reach a log by accident.</summary>
public sealed record VerifyRequest
{
    [JsonPropertyName("request_id")] public string RequestId { get; init; } = "";
    [JsonPropertyName("op")] public string Op { get; init; } = "logon";
    [JsonPropertyName("username")] public string Username { get; init; } = "";
    [JsonPropertyName("password")] public string Password { get; init; } = "";
    [JsonPropertyName("new_password")] public string? NewPassword { get; init; }
    [JsonPropertyName("device_id")] public string? DeviceId { get; init; }
    [JsonPropertyName("computer")] public string? Computer { get; init; }

    // Records print every property by default; replace that with the harmless fields only.
    private bool PrintMembers(StringBuilder builder)
    {
        builder.Append("RequestId = ").Append(RequestId).Append(", Op = ").Append(Op).Append(", Username = ").Append(Username)
            .Append(", DeviceId = ").Append(DeviceId).Append(", Computer = ").Append(Computer);
        return true;
    }
}

/// <summary>Body of the verify response. Never contains a password.</summary>
public sealed class VerifyResponse
{
    [JsonPropertyName("request_id")] public string RequestId { get; set; } = "";
    [JsonPropertyName("status")] public string Status { get; set; } = LogonStatus.Unavailable;
    [JsonPropertyName("sam_account_name"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? SamAccountName { get; set; }
    [JsonPropertyName("netbios_domain"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? NetbiosDomain { get; set; }
    [JsonPropertyName("realm"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? Realm { get; set; }
    [JsonPropertyName("write_dc"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? WriteDc { get; set; }
    [JsonPropertyName("timings_ms")] public Dictionary<string, long> TimingsMs { get; set; } = new();

    /// <summary>Short machine-readable reason (for example <c>rate_limited</c>, <c>invalid_sam_account_name</c>). Never reveals whether a user exists.</summary>
    [JsonPropertyName("reason"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public string? Reason { get; set; }

    /// <summary>Set with <c>rate_limited</c>.</summary>
    [JsonPropertyName("retry_after_seconds"), JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public int? RetryAfterSeconds { get; set; }
}

/// <summary>One sign-in attempt as reported to the backend (contract section 4). No secrets.</summary>
public sealed record LogonEvent
{
    [JsonPropertyName("at")] public DateTimeOffset At { get; init; }
    [JsonPropertyName("request_id")] public string RequestId { get; init; } = "";
    [JsonPropertyName("username")] public string Username { get; init; } = "";
    [JsonPropertyName("computer")] public string? Computer { get; init; }
    [JsonPropertyName("device_id")] public string? DeviceId { get; init; }
    [JsonPropertyName("op")] public string Op { get; init; } = "";
    [JsonPropertyName("result")] public string Result { get; init; } = "";
    [JsonPropertyName("reason")] public string? Reason { get; init; }
    [JsonPropertyName("latency_ms")] public long LatencyMs { get; init; }
    [JsonPropertyName("timings_ms")] public Dictionary<string, long> TimingsMs { get; init; } = new();
    [JsonPropertyName("bridge_id")] public string? BridgeId { get; init; }
}

/// <summary>Receives finished sign-in events. Must never block or throw: logons do not wait for the backend.</summary>
public interface IEventSink
{
    void Enqueue(LogonEvent logonEvent);
}
