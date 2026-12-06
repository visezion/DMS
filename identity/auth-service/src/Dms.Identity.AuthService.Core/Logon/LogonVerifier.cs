using System.Diagnostics;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Logon;

/// <summary>
/// The logon algorithm of the contract (section 3): rate limit, verify the password against OpenLDAP, make sure the Samba AD
/// account exists and carries the same password, and report the outcome. It never logs, returns or stores a password.
/// </summary>
public sealed class LogonVerifier(
    ISettingsProvider settings,
    IOpenLdapDirectory openLdap,
    ISambaDirectory samba,
    RateLimiter rateLimiter,
    IEventSink events,
    ILogger<LogonVerifier> log,
    TimeProvider? time = null)
{
    private const int MaxUsernameLength = 256;
    private const int MaxPasswordLength = 512;
    private const int MaxEventTextLength = 190;
    private readonly TimeProvider _time = time ?? TimeProvider.System;

    /// <param name="request">The parsed request. The caller has already authenticated the device.</param>
    /// <param name="deviceId">Device id taken from the client certificate (not from the body).</param>
    /// <param name="requestTimeout">Upper bound for the whole verification.</param>
    public async Task<VerifyResponse> VerifyAsync(VerifyRequest request, string deviceId, TimeSpan requestTimeout, CancellationToken ct)
    {
        var started = Stopwatch.StartNew();
        var response = new VerifyResponse { RequestId = request.RequestId };
        var current = settings.Current;
        try
        {
            using var cts = CancellationTokenSource.CreateLinkedTokenSource(ct);
            cts.CancelAfter(requestTimeout);
            await RunAsync(request, deviceId, current, response, cts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            Set(response, LogonStatus.Unavailable, "timeout");
        }
        catch (DirectoryException ex)
        {
            // The kind and our own message are safe to log; they never contain a password.
            Set(response, LogonStatus.Unavailable, "directory_" + ex.Kind.ToString().ToLowerInvariant());
            log.LogWarning("Directory problem for request {RequestId}: {Kind} {Message}", request.RequestId, ex.Kind, ex.Message);
        }
        catch (Exception ex)
        {
            Set(response, LogonStatus.Unavailable, "internal_error");
            log.LogError(ex, "Unexpected failure for request {RequestId}", request.RequestId);
        }

        long total = started.ElapsedMilliseconds;
        response.TimingsMs["total"] = total;
        log.LogInformation(
            "logon request_id={RequestId} username={Username} device={Device} op={Op} status={Status} reason={Reason} total_ms={TotalMs} ldap_bind_ms={LdapBindMs} ad_check_ms={AdCheckMs} ad_write_ms={AdWriteMs}",
            request.RequestId, Printable(request.Username, 64), deviceId, request.Op, response.Status, response.Reason, total,
            response.TimingsMs.GetValueOrDefault("ldap_bind"), response.TimingsMs.GetValueOrDefault("ad_check"), response.TimingsMs.GetValueOrDefault("ad_write"));

        events.Enqueue(new LogonEvent
        {
            At = _time.GetUtcNow(),
            RequestId = request.RequestId,
            // The backend refuses a whole batch for one field over its limit (190), and the shipper would then retry that batch forever.
            Username = Printable(request.Username, MaxEventTextLength),
            Computer = request.Computer is null ? null : Printable(request.Computer, MaxEventTextLength),
            DeviceId = deviceId,
            Op = request.Op,
            Result = response.Status,
            Reason = response.Reason,
            LatencyMs = total,
            TimingsMs = new Dictionary<string, long>(response.TimingsMs),
            BridgeId = current.BridgeId,
        });
        return response;
    }

    private async Task RunAsync(VerifyRequest req, string deviceId, EffectiveSettings s, VerifyResponse res, CancellationToken ct)
    {
        string op = req.Op;
        bool isChange = op == "change_password";
        if (op is not ("logon" or "unlock" or "change_password")
            || string.IsNullOrWhiteSpace(req.Username) || req.Username.Length > MaxUsernameLength || req.Username.Any(char.IsControl)
            || string.IsNullOrEmpty(req.Password) || req.Password.Length > MaxPasswordLength
            || (isChange && (string.IsNullOrEmpty(req.NewPassword) || req.NewPassword.Length > MaxPasswordLength)))
        {
            // An empty password must never reach a bind: LDAP treats it as an anonymous bind that "succeeds".
            Set(res, LogonStatus.Denied, "invalid_request");
            return;
        }

        if (!s.Configured)
        {
            Set(res, LogonStatus.Unavailable, "service_not_configured");
            return;
        }

        // 1. Rate limit per username and per device.
        var wait = rateLimiter.TryAdmit(req.Username, s.RateLimit.PerUsernamePerMinute, deviceId, s.RateLimit.PerDevicePerMinute);
        if (wait is not null)
        {
            Set(res, LogonStatus.Denied, "rate_limited");
            res.RetryAfterSeconds = (int)Math.Ceiling(Math.Max(1, wait.Value.TotalSeconds));
            return;
        }

        // 2. Find the OpenLDAP entry and bind as the user.
        var watch = Stopwatch.StartNew();
        var user = await openLdap.FindUserAsync(req.Username.Trim(), ct).ConfigureAwait(false);
        if (user is null)
        {
            res.TimingsMs["ldap_bind"] = watch.ElapsedMilliseconds;
            Set(res, LogonStatus.Denied, "invalid_credentials"); // same answer as a wrong password: no user enumeration
            return;
        }

        var bind = await openLdap.BindUserAsync(user, req.Password, ct).ConfigureAwait(false);
        res.TimingsMs["ldap_bind"] = watch.ElapsedMilliseconds;

        // For a password change the old password merely has to be right; expired or must-change accounts are exactly who changes it.
        bool verified = bind.Succeeded || (isChange && bind.Outcome is BindOutcome.PasswordExpired or BindOutcome.MustChangePassword);
        if (!verified)
        {
            switch (bind.Outcome)
            {
                case BindOutcome.AccountLocked: Set(res, LogonStatus.Locked, "account_locked"); break;
                case BindOutcome.PasswordExpired: Set(res, LogonStatus.Expired, "password_expired"); break;
                case BindOutcome.MustChangePassword: Set(res, LogonStatus.MustChange, "must_change_password"); break;
                case BindOutcome.Unavailable: Set(res, LogonStatus.Unavailable, "openldap_unavailable"); break;
                default: Set(res, LogonStatus.Denied, "invalid_credentials"); break;
            }

            return;
        }

        if (user.Disabled)
        {
            Set(res, LogonStatus.Disabled, "account_disabled");
            return;
        }

        // 3. Map the name; refuse instead of renaming.
        if (!SamAccountNameMapper.TryMap(user.Username, out string sam, out string mapReason))
        {
            Set(res, LogonStatus.NotProvisioned, mapReason);
            return;
        }

        res.SamAccountName = sam;
        res.NetbiosDomain = s.Samba.NetbiosDomain;
        res.Realm = s.Samba.Realm;

        string passwordForAd = req.Password;
        if (isChange)
        {
            try
            {
                await openLdap.ChangePasswordAsync(user, req.Password, req.NewPassword!, ct).ConfigureAwait(false);
            }
            catch (DirectoryException ex) when (ex.Kind is DirectoryErrorKind.ConstraintViolation or DirectoryErrorKind.InsufficientRights)
            {
                Set(res, LogonStatus.Denied, "new_password_rejected");
                return;
            }
            catch (DirectoryException ex) when (ex.Kind == DirectoryErrorKind.InvalidCredentials)
            {
                Set(res, LogonStatus.Denied, "invalid_credentials");
                return;
            }

            passwordForAd = req.NewPassword!;
            // Re-read so the marker carries the pwdChangedTime that OpenLDAP just set. OpenLDAP already has the new password, so a failing
            // re-read must not turn the change into an error: the stale marker makes the next sign-in realign AD.
            try
            {
                user = await openLdap.FindUserAsync(user.Username, ct).ConfigureAwait(false) ?? user;
            }
            catch (DirectoryException ex)
            {
                log.LogWarning("Could not re-read the OpenLDAP entry after a password change ({Kind}); AD alignment uses the previous marker.", ex.Kind);
            }
        }

        await AlignAsync(s, user, sam, passwordForAd, isChange, res, ct).ConfigureAwait(false);
    }

    /// <summary>Steps 3 to 5 of the algorithm: find or create the AD user, check the marker, write the password if needed.</summary>
    private async Task AlignAsync(EffectiveSettings s, OpenLdapUser user, string sam, string password, bool afterChange, VerifyResponse res, CancellationToken ct)
    {
        res.WriteDc = s.Samba.WriteDc;
        var watch = Stopwatch.StartNew();
        try
        {
            var adUser = await samba.FindUserAsync(sam, ct).ConfigureAwait(false);
            bool created = false;
            bool completing = false; // a half-provisioned account that is being finished
            if (adUser is null)
            {
                if (!s.Samba.AutoProvision)
                {
                    res.TimingsMs["ad_check"] = watch.ElapsedMilliseconds;
                    Set(res, LogonStatus.NotProvisioned, "no_matching_ad_account");
                    return;
                }

                try
                {
                    adUser = await samba.CreateUserAsync(sam, user, ct).ConfigureAwait(false);
                    created = true;
                }
                catch (DirectoryException ex) when (ex.Kind is DirectoryErrorKind.AlreadyExists or DirectoryErrorKind.ConstraintViolation)
                {
                    res.TimingsMs["ad_check"] = watch.ElapsedMilliseconds;
                    Set(res, LogonStatus.NotProvisioned, "ad_name_in_use_or_refused");
                    return;
                }
            }
            else if (adUser.Disabled)
            {
                // A disabled account is refused unless it is provably the leftover of our own creation: tagged as created by DMS and with an
                // empty marker (creation makes it disabled, the password + marker + enable write is the second step). Any marker (dms-off:... from
                // the lifecycle job, dms-pwd:... or an administrator's own text) or a missing creation tag means somebody disabled it on purpose.
                if (!IsHalfProvisioned(adUser))
                {
                    res.TimingsMs["ad_check"] = watch.ElapsedMilliseconds;
                    Set(res, LogonStatus.Disabled, "ad_account_disabled");
                    return;
                }

                completing = true;
                log.LogInformation("Completing the half-provisioned AD account {Sam} (created by DMS, disabled, no marker).", sam);
            }

            if (created || completing)
            {
                // Before the first password: the fine-grained policy applies through this group. Failure is tolerated (logged by the directory);
                // the password write may then be refused, which is the normal ad_rejected_password path.
                await samba.EnsurePasswordPolicyMembershipAsync(adUser, ct).ConfigureAwait(false);
            }

            string? expected = user.PwdChangedTime is { Length: > 0 } t ? "dms-pwd:" + t : null;
            if (!created && !completing && !afterChange)
            {
                bool inSync = expected is not null
                    ? string.Equals(adUser.Marker, expected, StringComparison.Ordinal)
                    : await samba.TestBindAsync(adUser, password, ct).ConfigureAwait(false); // no ppolicy: ask the DC itself
                if (inSync)
                {
                    res.TimingsMs["ad_check"] = watch.ElapsedMilliseconds;
                    Set(res, LogonStatus.InSync, null);
                    return;
                }
            }

            res.TimingsMs["ad_check"] = watch.ElapsedMilliseconds;

            var write = Stopwatch.StartNew();
            string markerValue = expected ?? "dms-pwd:unknown";
            bool enable = created || adUser.Disabled;
            try
            {
                await samba.SetPasswordAsync(adUser, password, markerValue, enableAccount: enable, ct).ConfigureAwait(false);
            }
            catch (DirectoryException ex) when (ex.Kind is DirectoryErrorKind.ConstraintViolation)
            {
                res.TimingsMs["ad_write"] = write.ElapsedMilliseconds;
                Set(res, LogonStatus.Unavailable, afterChange ? "ad_rejected_password_after_change" : "ad_rejected_password");
                return;
            }
            catch (DirectoryException ex) when (ex.Kind is DirectoryErrorKind.InsufficientRights)
            {
                res.TimingsMs["ad_write"] = write.ElapsedMilliseconds;
                Set(res, LogonStatus.Unavailable, "ad_permission_denied");
                return;
            }

            res.TimingsMs["ad_write"] = write.ElapsedMilliseconds;

            // Best effort on the other writable DCs, so Kerberos does not meet a DC that has not replicated the new password yet.
            // It never fails the sign-in: the primary write already succeeded and replication is the fallback. Counts only, never the password.
            var replicas = await AlignReplicasSafeAsync(adUser, password, markerValue, enable, ct).ConfigureAwait(false);
            if (replicas.Attempted > 0)
            {
                res.TimingsMs["ad_replica_write"] = replicas.ElapsedMs;
                res.TimingsMs["ad_replicas_ok"] = replicas.Succeeded;
                res.TimingsMs["ad_replicas_failed"] = replicas.Failed;
                if (replicas.Failed > 0)
                {
                    log.LogWarning("Password aligned on {Ok} of {Total} other domain controllers for {Sam}; the rest rely on replication.", replicas.Succeeded, replicas.Attempted, sam);
                }
            }

            Set(res, afterChange ? LogonStatus.Changed : LogonStatus.Aligned, completing ? "half_provisioned_completed" : null);
        }
        catch (DirectoryException ex) when (afterChange)
        {
            // OpenLDAP already has the new password; the next sign-in aligns AD because the marker no longer matches.
            Set(res, LogonStatus.Unavailable, "ad_align_failed_after_change");
            log.LogWarning("AD alignment failed after a password change ({Kind}); it will be repaired at the next sign-in.", ex.Kind);
        }
    }

    /// <summary>Disabled, created by DMS and never aligned: the marker is empty or whitespace. Nothing else qualifies.</summary>
    internal static bool IsHalfProvisioned(SambaUser user) => user.Disabled && user.ProvisionedByDms && string.IsNullOrWhiteSpace(user.Marker);

    private async Task<ReplicaAlignment> AlignReplicasSafeAsync(SambaUser user, string password, string marker, bool enable, CancellationToken ct)
    {
        try
        {
            return await samba.AlignReplicasAsync(user, password, marker, enable, ct).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is DirectoryException or OperationCanceledException)
        {
            return ReplicaAlignment.None; // the contract of AlignReplicasAsync is "never throws"; this is only the belt to its braces
        }
    }

    /// <summary>The text without control characters (no forged log lines), cut to <paramref name="max"/> characters.</summary>
    internal static string Printable(string? value, int max)
    {
        if (string.IsNullOrEmpty(value))
        {
            return string.Empty;
        }

        string text = value.Length > max ? value[..max] : value;
        return text.Any(char.IsControl) ? new string(text.Select(c => char.IsControl(c) ? '?' : c).ToArray()) : text;
    }

    private static void Set(VerifyResponse res, string status, string? reason)
    {
        res.Status = status;
        res.Reason = reason;
    }
}
