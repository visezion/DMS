using System.Text.Json;

namespace Dms.Identity.LogonService.Protocol;

/// <summary>The identity the tile packs for Winlogon.</summary>
public sealed record LogonIdentity(string Domain, string Username, string? Upn);

/// <summary>The verdict returned to the tile (contract section 2). Contains no secret and no internal detail.</summary>
public sealed record LogonResponse(string RequestId, string Result, string Message, LogonIdentity? Logon, long ServiceMs, long? BridgeMs)
{
    public static readonly IReadOnlySet<string> Results = new HashSet<string>
    {
        "ok", "denied", "locked", "disabled", "expired", "must_change", "unavailable", "error",
    };

    public byte[] ToJsonBytes()
    {
        using var stream = new MemoryStream();
        using (var writer = new Utf8JsonWriter(stream))
        {
            writer.WriteStartObject();
            writer.WriteNumber("v", 1);
            writer.WriteString("request_id", RequestId);
            writer.WriteString("result", Result);
            writer.WriteString("message", Message);
            if (Logon is not null)
            {
                writer.WriteStartObject("logon");
                writer.WriteString("domain", Logon.Domain);
                writer.WriteString("username", Logon.Username);
                if (Logon.Upn is not null)
                {
                    writer.WriteString("upn", Logon.Upn);
                }

                writer.WriteEndObject();
            }

            writer.WriteStartObject("timings_ms");
            writer.WriteNumber("service", ServiceMs);
            if (BridgeMs is { } bridge)
            {
                writer.WriteNumber("bridge", bridge);
            }

            writer.WriteEndObject();
            writer.WriteEndObject();
        }

        return stream.ToArray();
    }

    public static LogonResponse Error(string requestId, string message) => new(requestId, "error", message, null, 0, null);
}
