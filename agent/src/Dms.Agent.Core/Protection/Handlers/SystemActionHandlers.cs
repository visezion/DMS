using System.Globalization;
using System.Net;
using System.Net.Sockets;
using System.Text;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Abstractions;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Handlers;

/// <summary>Outcome of showing a message to the signed-in users.</summary>
public sealed record NotifyOutcome(int Displayable, int Delivered, int Failed, string? Error)
{
    /// <summary>Delivered to at least one session, or nobody to tell.</summary>
    public bool Succeeded => Error is null && (Displayable == 0 || Delivered > 0);
}

/// <summary>Shows a message to every active session with <c>WTSSendMessage</c>. Shared by <c>notify_users</c> and the maintenance orchestrator.</summary>
public static class UserNotifier
{
    public const int MaxTitleLength = 120;
    public const int MaxMessageLength = 1000;

    public static NotifyOutcome Notify(IWtsApi wts, string title, string message, int timeoutSeconds, Func<WtsSession, bool>? only = null)
    {
        IReadOnlyList<WtsSession> sessions;
        try
        {
            sessions = wts.EnumerateSessions();
        }
        catch (Exception ex)
        {
            return new NotifyOutcome(0, 0, 0, $"The sessions could not be enumerated: {ex.Message}");
        }

        string safeTitle = Clip(title, MaxTitleLength);
        string safeMessage = Clip(message, MaxMessageLength);
        int displayable = 0, delivered = 0, failed = 0;
        foreach (WtsSession session in sessions.Where(s => s.CanDisplay && (only is null || only(s))))
        {
            displayable++;
            bool sent;
            try
            {
                sent = wts.SendMessage(session.SessionId, safeTitle, safeMessage, timeoutSeconds);
            }
            catch (Exception)
            {
                sent = false;
            }

            if (sent)
            {
                delivered++;
            }
            else
            {
                failed++;
            }
        }

        return new NotifyOutcome(displayable, delivered, failed, null);
    }

    private static string Clip(string text, int max)
    {
        string clean = new(text.Select(c => char.IsControl(c) && c is not ('\r' or '\n') ? ' ' : c).ToArray());
        clean = clean.Trim();
        return clean.Length <= max ? clean : clean[..max];
    }
}

/// <summary>
/// <c>notify_users</c>: <c>WTSSendMessage</c> to each active session. The result carries <c>sessions</c> (the number of sessions that
/// received it); no session present is a success with <c>sessions = 0</c>.
/// </summary>
public sealed class NotifyUsersHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public override string JobType => ProtectionJobTypes.NotifyUsers;

    protected override bool IdempotentByCommandId => true;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string title = payload.RequireString("title");
        string message = payload.RequireString("message");
        int timeout = payload.GetInt("timeout_seconds") ?? 0;
        if (timeout is < 0 or > 3600)
        {
            throw new PayloadException("'timeout_seconds' must be between 0 and 3600.");
        }

        NotifyOutcome outcome = UserNotifier.Notify(Runtime.Wts, title, message, timeout);
        var response = new Dictionary<string, object?>
        {
            ["sessions"] = outcome.Delivered,
            ["sessions_total"] = outcome.Displayable,
            ["failed_sessions"] = outcome.Failed,
        };

        if (!outcome.Succeeded)
        {
            string reason = outcome.Error ?? "The message could not be delivered to any session.";
            return await FailAsync(FreezeErrors.InternalError, reason, cancellationToken, extra: response).ConfigureAwait(false);
        }

        response["message"] = outcome.Displayable == 0
            ? "No user is signed in; nobody was notified."
            : $"The message was delivered to {outcome.Delivered} of {outcome.Displayable} session(s).";
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }
}

/// <summary>
/// <c>power_action</c>: restart / shutdown through <c>shutdown.exe</c> (<c>/t</c>, <c>/c</c>, and <c>/f</c> only when <c>force</c> is set),
/// logoff and lock through the WTS APIs. <c>only_if_no_users</c> refuses with <c>state_conflict</c> while anybody is signed in (or when the
/// sessions cannot be enumerated: unknown is treated as "somebody is there"). A delayed logoff or lock is announced to the users and
/// carried out in the background so that the check-in loop is never blocked; it does not survive an agent restart.
/// </summary>
public sealed class PowerActionHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public const int AlreadyScheduledExitCode = 1190;
    public const int MaxMessageLength = 512;

    private readonly object _pendingGate = new();
    private readonly List<Task> _pending = [];

    public override string JobType => ProtectionJobTypes.PowerAction;

    protected override bool IdempotentByCommandId => true;

    /// <summary>Completes when every delayed logoff / lock scheduled so far has run (tests await it).</summary>
    public Task WhenIdleAsync()
    {
        lock (_pendingGate)
        {
            return Task.WhenAll(_pending.ToArray());
        }
    }

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        string action = payload.RequireString("action").ToLowerInvariant();
        if (action is not ("restart" or "shutdown" or "logoff" or "lock"))
        {
            throw new PayloadException("'action' must be restart, shutdown, logoff or lock.");
        }

        int delay = payload.GetInt("delay_seconds") ?? 0;
        if (delay is < 0 or > 3600)
        {
            throw new PayloadException("'delay_seconds' must be between 0 and 3600.");
        }

        string? message = payload.GetString("message");
        bool onlyIfNoUsers = payload.GetBool("only_if_no_users") ?? false;
        bool force = payload.GetBool("force") ?? false;
        // logoff of one person only (account lifecycle). Matched on the user name, with or without the domain.
        string? user = payload.GetString("user")?.Trim();
        if (user is { Length: > 0 } && action != "logoff")
        {
            throw new PayloadException("'user' is only allowed with logoff.");
        }

        IReadOnlyList<WtsSession>? sessions = null;
        string? enumerationError = null;
        if (onlyIfNoUsers || action is "logoff" or "lock")
        {
            try
            {
                sessions = Runtime.Wts.EnumerateSessions();
            }
            catch (Exception ex)
            {
                enumerationError = ex.Message;
            }
        }

        if (onlyIfNoUsers && (sessions is null || sessions.Any(s => s.HasUser)))
        {
            int signedIn = sessions?.Count(s => s.HasUser) ?? 0;
            string reason = sessions is null
                ? "The signed-in users could not be determined, so only_if_no_users refuses the action."
                : $"{signedIn} user session(s) are signed in and only_if_no_users is set.";
            return await FailAsync(
                FreezeErrors.StateConflict, reason, cancellationToken,
                extra: new Dictionary<string, object?> { ["action"] = action, ["sessions"] = signedIn }).ConfigureAwait(false);
        }

        return action switch
        {
            "restart" or "shutdown" => await RunShutdownAsync(action, delay, Math.Max(delay, RestartPolicy.MinDelaySeconds), message, force, cancellationToken).ConfigureAwait(false),
            _ => await RunSessionActionAsync(action, delay, message, user is { Length: > 0 } ? sessions?.Where(s => IsUser(s, user)).ToArray() : sessions, enumerationError, cancellationToken, user).ConfigureAwait(false),
        };
    }

    private async Task<(string Status, int ExitCode, object? Result)> RunShutdownAsync(
        string action, int requestedDelay, int delay, string? message, bool force, CancellationToken cancellationToken)
    {
        string text = string.IsNullOrWhiteSpace(message)
            ? (action == "restart" ? "DMS: this computer will restart." : "DMS: this computer will shut down.")
            : message;
        var arguments = new List<string>
        {
            action == "restart" ? "/r" : "/s",
            "/t", delay.ToString(CultureInfo.InvariantCulture),
            "/c", SanitizeMessage(text),
        };
        if (force)
        {
            arguments.Add("/f");
        }

        ProcessResult run = await Runtime.Processes.RunAsync(
            new ProcessRequest(Runtime.Paths.ShutdownExe, arguments, TimeSpan.FromSeconds(30)), cancellationToken).ConfigureAwait(false);

        var response = new Dictionary<string, object?>
        {
            ["action"] = action,
            ["delay_seconds"] = delay, // never less than RestartPolicy.MinDelaySeconds, so that this result can be posted before the machine goes down
            ["requested_delay_seconds"] = requestedDelay,
            ["force"] = force,
        };

        if (!run.Started)
        {
            return await FailAsync(FreezeErrors.InternalError, $"shutdown.exe could not be started: {run.StartError}", cancellationToken, extra: response).ConfigureAwait(false);
        }

        if (run.TimedOut)
        {
            return await FailAsync(FreezeErrors.Timeout, "shutdown.exe did not finish in time.", cancellationToken, extra: response).ConfigureAwait(false);
        }

        if (run.ExitCode == 0 || run.ExitCode == AlreadyScheduledExitCode)
        {
            response["scheduled"] = true;
            response["already_scheduled"] = run.ExitCode == AlreadyScheduledExitCode;
            response["message"] = run.ExitCode == AlreadyScheduledExitCode
                ? "A shutdown or restart was already scheduled on this computer."
                : $"The {action} is scheduled in {delay} second(s).";
            return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
        }

        string detail = (run.StandardError + " " + run.StandardOutput).Trim();
        response["exit_code"] = run.ExitCode;
        return await FailAsync(
            FreezeErrors.InternalError,
            $"shutdown.exe failed with exit code {run.ExitCode}{(detail.Length > 0 ? ": " + Truncate(detail, 300) : string.Empty)}",
            cancellationToken, extra: response).ConfigureAwait(false);
    }

    private async Task<(string Status, int ExitCode, object? Result)> RunSessionActionAsync(
        string action, int delay, string? message, IReadOnlyList<WtsSession>? sessions, string? enumerationError, CancellationToken cancellationToken, string? user = null)
    {
        var response = new Dictionary<string, object?> { ["action"] = action, ["delay_seconds"] = delay };
        if (user is { Length: > 0 })
        {
            response["user"] = user;
        }
        if (sessions is null)
        {
            return await FailAsync(
                FreezeErrors.InternalError, $"The sessions could not be enumerated: {enumerationError}", cancellationToken, extra: response).ConfigureAwait(false);
        }

        // "Lock" disconnects a session that is on screen; a disconnected session is already on the sign-in screen.
        WtsSession[] targets = sessions.Where(s => s.HasUser && (action == "logoff" || s.State is WtsConnectState.Active or WtsConnectState.Connected)).ToArray();
        response["sessions"] = targets.Length;
        if (targets.Length == 0)
        {
            response["message"] = "No user session to act on.";
            return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
        }

        if (delay > 0)
        {
            string notice = string.IsNullOrWhiteSpace(message)
                ? $"DMS: your session will be {(action == "lock" ? "locked" : "signed out")} in {delay} second(s)."
                : message;
            UserNotifier.Notify(Runtime.Wts, "DMS", notice, Math.Min(delay, 3600), user is { Length: > 0 } ? s => IsUser(s, user) : null);
            ScheduleBackground(async () =>
            {
                await Runtime.Delay(TimeSpan.FromSeconds(delay), CancellationToken.None).ConfigureAwait(false);
                ApplyToSessions(action, targets);
            });
            response["scheduled"] = true;
            response["message"] = $"The {action} of {targets.Length} session(s) is scheduled in {delay} second(s).";
            return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
        }

        (int done, int failed) = ApplyToSessions(action, targets);
        response["failed_sessions"] = failed;
        if (done == 0)
        {
            return await FailAsync(FreezeErrors.InternalError, $"The {action} failed for every session.", cancellationToken, extra: response).ConfigureAwait(false);
        }

        response["executed"] = true;
        response["message"] = $"The {action} was applied to {done} of {targets.Length} session(s).";
        return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>The session belongs to <paramref name="user"/> (<c>name</c> or <c>DOMAIN\name</c>, case-insensitive).</summary>
    internal static bool IsUser(WtsSession session, string user)
    {
        int slash = user.LastIndexOf('\\');
        string name = slash >= 0 ? user[(slash + 1)..] : user;
        string? domain = slash > 0 ? user[..slash] : null;
        return string.Equals(session.UserName, name, StringComparison.OrdinalIgnoreCase)
            && (domain is null || string.Equals(session.Domain, domain, StringComparison.OrdinalIgnoreCase));
    }

    private (int Done, int Failed) ApplyToSessions(string action, IEnumerable<WtsSession> targets)
    {
        int done = 0, failed = 0;
        foreach (WtsSession session in targets)
        {
            bool ok;
            try
            {
                ok = action == "logoff" ? Runtime.Wts.Logoff(session.SessionId) : Runtime.Wts.Disconnect(session.SessionId);
            }
            catch (Exception ex)
            {
                Runtime.Log.Warning($"power_action {action} failed for session {session.SessionId}: {ex.Message}");
                ok = false;
            }

            if (ok)
            {
                done++;
            }
            else
            {
                failed++;
            }
        }

        return (done, failed);
    }

    private void ScheduleBackground(Func<Task> work)
    {
        Task task = Task.Run(async () =>
        {
            try
            {
                await work().ConfigureAwait(false);
            }
            catch (Exception ex)
            {
                Runtime.Log.Warning($"A delayed power action failed: {ex.Message}");
            }
        });

        lock (_pendingGate)
        {
            _pending.RemoveAll(t => t.IsCompleted);
            _pending.Add(task);
        }
    }

    /// <summary>Removes control characters (the text becomes one <c>shutdown.exe /c</c> argument) and caps the length at the tool's limit.</summary>
    public static string SanitizeMessage(string text)
    {
        var builder = new StringBuilder(text.Length);
        foreach (char c in text)
        {
            builder.Append(char.IsControl(c) ? ' ' : c);
        }

        string clean = builder.ToString().Trim();
        return clean.Length <= MaxMessageLength ? clean : clean[..MaxMessageLength];
    }
}

/// <summary>
/// <c>wake_on_lan</c>: this (relay) device sends UDP magic packets (6 x 0xFF followed by the MAC 16 times) to the given broadcast
/// address, or 255.255.255.255, on the given port (default 9). MACs and addresses are validated and every target gets its own result;
/// the job succeeds only when every packet was sent.
/// </summary>
public sealed class WakeOnLanHandler(ProtectionRuntime runtime) : ProtectionHandlerBase(runtime)
{
    public const int MaxTargets = 2000;

    public override string JobType => ProtectionJobTypes.WakeOnLan;

    protected override bool IdempotentByCommandId => true;

    protected override async Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken)
    {
        IReadOnlyList<PayloadReader> targets = payload.GetObjectArray("targets");
        if (targets.Count == 0)
        {
            throw new PayloadException("'targets' must contain at least one target.");
        }

        if (targets.Count > MaxTargets)
        {
            throw new PayloadException($"'targets' may contain at most {MaxTargets} targets.");
        }

        var results = new List<Dictionary<string, object?>>();
        foreach (PayloadReader target in targets)
        {
            cancellationToken.ThrowIfCancellationRequested();
            results.Add(await SendOneAsync(target, cancellationToken).ConfigureAwait(false));
        }

        int sent = results.Count(r => Equals(r["status"], "sent"));
        var response = new Dictionary<string, object?>
        {
            ["targets"] = results,
            ["sent"] = sent,
            ["failed"] = results.Count - sent,
        };

        if (sent == results.Count)
        {
            response["message"] = $"Magic packets sent for {sent} target(s).";
            return await SuccessAsync(response, cancellationToken).ConfigureAwait(false);
        }

        string firstCode = results.Where(r => !Equals(r["status"], "sent")).Select(r => r["error_code"]?.ToString()).FirstOrDefault() ?? FreezeErrors.InternalError;
        return await FailAsync(firstCode, $"{results.Count - sent} of {results.Count} target(s) could not be woken.", cancellationToken, extra: response).ConfigureAwait(false);
    }

    private async Task<Dictionary<string, object?>> SendOneAsync(PayloadReader target, CancellationToken cancellationToken)
    {
        string? deviceId = SafeString(target, "device_id");
        string? macText = SafeString(target, "mac");
        var row = new Dictionary<string, object?> { ["device_id"] = deviceId, ["mac"] = macText };

        if (!TryParseMac(macText, out byte[] mac))
        {
            return Failed(row, FreezeErrors.InvalidRequest, "The MAC address is not valid.");
        }

        row["mac"] = FormatMac(mac);

        int port;
        try
        {
            port = target.GetInt("port") ?? 9;
        }
        catch (PayloadException)
        {
            return Failed(row, FreezeErrors.InvalidRequest, "The port must be an integer.");
        }

        if (port is < 1 or > 65535)
        {
            return Failed(row, FreezeErrors.InvalidRequest, "The port must be between 1 and 65535.");
        }

        row["port"] = port;

        IPAddress address;
        string? broadcast = SafeString(target, "broadcast");
        if (string.IsNullOrWhiteSpace(broadcast))
        {
            address = IPAddress.Broadcast;
        }
        else if (!IPAddress.TryParse(broadcast.Trim(), out IPAddress? parsed) || parsed.AddressFamily != AddressFamily.InterNetwork || !IsUsableDestination(parsed))
        {
            return Failed(row, FreezeErrors.InvalidRequest, "The broadcast address must be an IPv4 address.");
        }
        else
        {
            address = parsed;
        }

        row["broadcast"] = address.ToString();

        try
        {
            await Runtime.Udp.SendAsync(BuildMagicPacket(mac), new IPEndPoint(address, port), cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            return Failed(row, FreezeErrors.InternalError, $"The packet could not be sent: {ex.Message}");
        }

        row["status"] = "sent";
        return row;
    }

    private static Dictionary<string, object?> Failed(Dictionary<string, object?> row, string code, string message)
    {
        row["status"] = "failed";
        row["error_code"] = code;
        row["message"] = message;
        return row;
    }

    private static string? SafeString(PayloadReader reader, string name)
    {
        try
        {
            return reader.GetString(name);
        }
        catch (PayloadException)
        {
            return null;
        }
    }

    private static bool IsUsableDestination(IPAddress address)
    {
        byte first = address.GetAddressBytes()[0];
        return first is not (0 or >= 224) || address.Equals(IPAddress.Broadcast);
    }

    /// <summary>6 x 0xFF followed by the MAC address 16 times (102 bytes).</summary>
    public static byte[] BuildMagicPacket(byte[] mac)
    {
        var packet = new byte[6 + 16 * 6];
        Array.Fill(packet, (byte)0xFF, 0, 6);
        for (int i = 0; i < 16; i++)
        {
            Buffer.BlockCopy(mac, 0, packet, 6 + i * 6, 6);
        }

        return packet;
    }

    /// <summary>Accepts AA-BB-CC-DD-EE-FF, AA:BB:CC:DD:EE:FF, AABB.CCDD.EEFF and AABBCCDDEEFF. All-zero and all-ones addresses are not valid targets.</summary>
    public static bool TryParseMac(string? text, out byte[] mac)
    {
        mac = [];
        if (string.IsNullOrWhiteSpace(text))
        {
            return false;
        }

        string hex = new(text.Trim().Where(c => c is not ('-' or ':' or '.')).ToArray());
        if (hex.Length != 12 || !hex.All(Uri.IsHexDigit))
        {
            return false;
        }

        // Separators, when present, must be consistent (one kind, in the usual places).
        string separators = new(text.Trim().Where(c => c is '-' or ':' or '.').ToArray());
        if (separators.Length > 0 && separators.Distinct().Count() != 1)
        {
            return false;
        }

        byte[] bytes = Convert.FromHexString(hex);
        if (bytes.All(b => b == 0) || bytes.All(b => b == 0xFF))
        {
            return false;
        }

        mac = bytes;
        return true;
    }

    public static string FormatMac(byte[] mac) => string.Join("-", mac.Select(b => b.ToString("X2", CultureInfo.InvariantCulture)));
}
