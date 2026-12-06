using System.Diagnostics;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Config;
using Dms.Identity.LogonService.Grace;
using Dms.Identity.LogonService.Protocol;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService;

/// <summary>Receives the outcome of each request for the agent's health report (no secrets, no usernames).</summary>
public interface IStatusSink
{
    void Record(string result, long latencyMs, bool bridgeReachable);
}

public sealed class NullStatusSink : IStatusSink
{
    public void Record(string result, long latencyMs, bool bridgeReachable)
    {
    }
}

/// <summary>
/// Turns a validated tile request into a verdict: tries the configured bridges in order within a bounded budget, maps the bridge status to a tile
/// result (contract sections 2 and 3) and applies the degraded-mode policy when no bridge could give an answer. Never contacts the DMS backend.
/// Logging contains request id, user name, operation, result and timings only: never a password, never an exception message from the transport.
/// </summary>
public sealed class LogonCoordinator
{
    private readonly ILogonConfigProvider _config;
    private readonly IBridgeClient _bridge;
    private readonly IDeviceIdentityProvider _device;
    private readonly ILogger<LogonCoordinator> _logger;
    private readonly IStatusSink _status;
    private readonly string _computer;
    private readonly IOfflineGraceStore _grace;

    public LogonCoordinator(ILogonConfigProvider config, IBridgeClient bridge, IDeviceIdentityProvider device, ILogger<LogonCoordinator> logger, IStatusSink? status = null, string? computerName = null, IOfflineGraceStore? grace = null)
    {
        _grace = grace ?? new NullGraceStore();
        _config = config;
        _bridge = bridge;
        _device = device;
        _logger = logger;
        _status = status ?? new NullStatusSink();
        _computer = computerName ?? Environment.MachineName;
    }

    public async Task<LogonResponse> HandleAsync(LogonRequest request, CancellationToken cancellationToken)
    {
        long started = Stopwatch.GetTimestamp();
        LogonServiceConfig config = _config.Current;

        // Break-glass local accounts (".\name" or "<this computer>\name", for example the DMS-managed LAPS administrator) never depend on DMS:
        // the tile already keeps them off the pipe, and this is the same rule in the service, so a local account works in every policy.
        if (TryLocalAccount(request.Username, _computer, out string localUser))
        {
            LogonResponse local = request.Op == "change_password"
                ? Plain(request.RequestId, "error", "Local accounts: change the password in Windows settings.")
                : new LogonResponse(request.RequestId, "ok", "Signing in.", new LogonIdentity(_computer, localUser, null), 0, null);
            _status.Record(local.Result, (long)Stopwatch.GetElapsedTime(started).TotalMilliseconds, true);
            _logger.LogInformation("logon request_id={RequestId} op={Op} result={Result} local_account=true", request.RequestId, request.Op, local.Result);
            return local with { ServiceMs = (long)Stopwatch.GetElapsedTime(started).TotalMilliseconds };
        }

        BridgeReply? reply = null;
        string failure = "no_bridge_configured";
        long? bridgeMs = null;

        DeviceIdentity? identity = null;
        try
        {
            identity = _device.Get();
        }
        catch (Exception ex) when (ex is System.Security.Cryptography.CryptographicException or IOException)
        {
            // treated as "no certificate"
        }

        if (identity is null)
        {
            failure = "no_device_certificate";
        }
        else if (config.Bridges.Count > 0)
        {
            var bridgeRequest = new BridgeRequest(request, identity.DeviceId, _computer);
            foreach (Uri bridge in config.Bridges)
            {
                TimeSpan remaining = TimeSpan.FromMilliseconds(config.TotalBudgetMs) - Stopwatch.GetElapsedTime(started);
                if (remaining < TimeSpan.FromMilliseconds(200))
                {
                    failure = "budget_exhausted";
                    break;
                }

                TimeSpan timeout = TimeSpan.FromMilliseconds(Math.Min(config.BridgeTimeoutMs, remaining.TotalMilliseconds));
                try
                {
                    BridgeReply answer = await _bridge.VerifyAsync(bridge, bridgeRequest, timeout, cancellationToken).ConfigureAwait(false);
                    bridgeMs = answer.ElapsedMs;
                    if (answer.Status == "unavailable")
                    {
                        failure = "bridge_backend_unavailable"; // its directory is down: another node may work
                        continue;
                    }

                    reply = answer;
                    break;
                }
                catch (BridgeTransportException ex)
                {
                    failure = ex.Message;
                }
                catch (Exception ex) when (ex is not OperationCanceledException && ex is not OutOfMemoryException)
                {
                    // An unexpected fault inside one bridge call (for example an unusable pinned CA) is a bridge failure like any other: the
                    // degraded-mode policy decides, the request is never dropped. Only the type is kept (messages may name internal hosts).
                    failure = "bridge_internal_error";
                }
            }
        }

        bool graceHit = false;
        LogonResponse response;
        if (reply is not null)
        {
            response = FromBridge(request, reply, config);
            if (response.Result == "ok")
            {
                // DMS itself just verified this user on this device: remember it for the offline grace window (no password, only an HMAC and a time).
                _grace.RecordSuccess(request.Username);
            }
        }
        else
        {
            graceHit = config.OnBridgeUnavailable == BridgeUnavailablePolicy.OfflineGrace && request.Op != "change_password"
                && _grace.WasVerifiedWithin(request.Username, TimeSpan.FromHours(config.OfflineGraceHours));
            response = Degraded(request, config, failure, graceHit);
        }

        response = response with { ServiceMs = (long)Stopwatch.GetElapsedTime(started).TotalMilliseconds, BridgeMs = bridgeMs };

        _status.Record(response.Result, response.ServiceMs, reply is not null);
        if (reply is null)
        {
            // One warning per fallback, so a broken bridge setup is not mistaken for a wrong password. No user name, no password.
            _logger.LogWarning(
                "bridge unavailable, falling back request_id={RequestId} op={Op} failure_kind={FailureKind} policy={Policy} grace_hit={GraceHit} result={Result}",
                request.RequestId, request.Op, failure, config.OnBridgeUnavailable.ToString().ToLowerInvariant(), graceHit, response.Result);
        }

        _logger.LogInformation(
            "logon request_id={RequestId} user={User} op={Op} result={Result} bridge_status={BridgeStatus} degraded_reason={Reason} service_ms={ServiceMs} bridge_ms={BridgeMs}",
            request.RequestId, Sanitize(request.Username), request.Op, response.Result, reply?.Status ?? "none", reply is null ? failure : "none", response.ServiceMs, bridgeMs);
        return response;
    }

    /// <summary>Response for a request that could not even be parsed (no request id is known).</summary>
    public static LogonResponse BadRequest(string reason) =>
        LogonResponse.Error("", "The sign-in request was not understood.") with { Message = reason == "message_too_large" ? "The sign-in request was too large." : "The sign-in request was not understood." };

    internal static LogonResponse FromBridge(LogonRequest request, BridgeReply reply, LogonServiceConfig config)
    {
        string id = request.RequestId;
        switch (reply.Status)
        {
            case "in_sync":
            case "aligned":
            case "changed":
                string domain = FirstNonEmpty(reply.NetbiosDomain, config.NetbiosDomain);
                if (domain.Length == 0)
                {
                    return new LogonResponse(id, "error", "The sign-in service is not configured with a domain.", null, 0, null);
                }

                string user = FirstNonEmpty(reply.SamAccountName, request.Username);
                string realm = FirstNonEmpty(reply.Realm, config.Realm);
                string? upn = realm.Length > 0 ? $"{user}@{realm.ToLowerInvariant()}" : null;
                string message = reply.Status == "changed" ? "Your password was changed." : "Signing in.";
                return new LogonResponse(id, "ok", message, new LogonIdentity(domain, user, upn), 0, null);
            case "denied":
                return Plain(id, "denied", "The user name or password is incorrect.");
            case "locked":
                return Plain(id, "locked", "This account is locked. Try again later or contact your administrator.");
            case "disabled":
                return Plain(id, "disabled", "This account is disabled. Contact your administrator.");
            case "expired":
                return Plain(id, "expired", "Your password has expired. Contact your administrator.");
            case "must_change":
                return Plain(id, "must_change", "You must change your password before signing in.");
            case "not_provisioned":
                return Plain(id, "denied", "Your account is not set up for this computer. Contact your administrator.");
            default:
                return Plain(id, "error", "Sign-in could not be completed. Please try again.");
        }
    }

    /// <summary>Same classification as the credential provider's <c>ClassifyLocalAccount</c>: ".\name" or "&lt;computer&gt;\name", no further separator or control character.</summary>
    internal static bool TryLocalAccount(string typed, string computer, out string localUser)
    {
        localUser = "";
        int slash = typed.IndexOf('\\');
        if (slash <= 0 || slash + 1 >= typed.Length)
        {
            return false;
        }

        string prefix = typed[..slash];
        if (prefix != "." && !(computer.Length > 0 && string.Equals(prefix, computer, StringComparison.OrdinalIgnoreCase)))
        {
            return false;
        }

        string name = typed[(slash + 1)..];
        if (name.Any(c => c < 0x20 || c is '\\' or '/'))
        {
            return false;
        }

        localUser = name;
        return true;
    }

    internal static LogonResponse Degraded(LogonRequest request, LogonServiceConfig config, string reason, bool graceHit = false)
    {
        _ = reason;
        string id = request.RequestId;
        // Changing a password needs the bridge (OpenLDAP is the authority): there is no native fallback for it, in any policy.
        bool allowed = request.Op != "change_password" && config.NetbiosDomain.Length > 0
            && (config.OnBridgeUnavailable == BridgeUnavailablePolicy.Native || (config.OnBridgeUnavailable == BridgeUnavailablePolicy.OfflineGrace && graceHit));
        if (!allowed)
        {
            string message = config.OnBridgeUnavailable == BridgeUnavailablePolicy.OfflineGrace && request.Op != "change_password"
                ? $"The DMS sign-in service is unavailable. Offline sign-in is only possible if you signed in successfully on this computer in the last {config.OfflineGraceHours} hours."
                : "The DMS sign-in service is unavailable, so you cannot sign in right now. Try again in a moment or contact your administrator.";
            return Plain(id, "unavailable", message);
        }

        string? upn = config.Realm.Length > 0 ? $"{request.Username}@{config.Realm.ToLowerInvariant()}" : null;
        return new LogonResponse(id, "ok", "Signing in.", new LogonIdentity(config.NetbiosDomain, request.Username, upn), 0, null);
    }

    private static LogonResponse Plain(string id, string result, string message) => new(id, result, message, null, 0, null);

    private static string FirstNonEmpty(string? first, string second) => string.IsNullOrWhiteSpace(first) ? second : first.Trim();

    private static string Sanitize(string value) => value.Length > 64 ? value[..64] : value;
}
