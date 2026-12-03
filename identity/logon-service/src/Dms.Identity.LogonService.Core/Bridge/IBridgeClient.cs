using Dms.Identity.LogonService.Protocol;

namespace Dms.Identity.LogonService.Bridge;

/// <summary>Transport-level failure talking to one bridge (connect, TLS, timeout, 5xx, unreadable answer). Never carries request content.</summary>
public sealed class BridgeTransportException : Exception
{
    public BridgeTransportException(string reason, Exception? inner = null) : base(reason, inner)
    {
    }
}

public sealed record BridgeRequest(LogonRequest Logon, string DeviceId, string Computer);

/// <summary>The parsed <c>POST /v1/logon/verify</c> answer (contract section 3).</summary>
public sealed record BridgeReply(string Status, string? SamAccountName, string? NetbiosDomain, string? Realm, long ElapsedMs)
{
    public static readonly IReadOnlySet<string> KnownStatuses = new HashSet<string>
    {
        "in_sync", "aligned", "changed", "denied", "locked", "disabled", "expired", "must_change", "not_provisioned", "unavailable",
    };
}

public interface IBridgeClient
{
    /// <summary>Calls one bridge. Throws <see cref="BridgeTransportException"/> on any transport failure or timeout.</summary>
    Task<BridgeReply> VerifyAsync(Uri bridge, BridgeRequest request, TimeSpan timeout, CancellationToken cancellationToken);
}
