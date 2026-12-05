using System.Security.Cryptography;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Identity;

internal static class IdentityJobSupport
{
    public static readonly Regex LocalName = new(@"^[^\\/\[\]:;|=,+*?<>""@\s][^\\/\[\]:;|=,+*?<>""@]{0,19}$", RegexOptions.Compiled);
    public static readonly Regex DomainName = new(@"^[A-Za-z0-9][A-Za-z0-9._-]{0,62}\\[^\\/\[\]:;|=,+*?<>""@\s][^\\/\[\]:;|=,+*?<>""@]{0,63}$", RegexOptions.Compiled);
    private static readonly string[] Builtin = ["system", "guest", "defaultaccount", "wdagutilityaccount", "administrator"];

    public static (string, int, object?) Failed(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error"] = code, ["message"] = message });

    public static bool IsBuiltin(string name)
    {
        string bare = name.Contains('\\') ? name[(name.LastIndexOf('\\') + 1)..] : name;
        return Builtin.Contains(bare.ToLowerInvariant());
    }
}

/// <summary>
/// <c>local_admin_rotate</c>: sets a new random password on one local account (the DMS-managed administrator) and returns it sealed to the server key.
/// Payload: <c>account</c>, <c>generation</c>, <c>key_id</c>, <c>server_public_key</c> (base64 DER SPKI), optional <c>password_length</c>.
/// The password is generated here, never travels in the job, and never appears in logs or in the result in clear text. A repeated delivery of the same
/// command id returns the first answer. If the server never receives a result, the next rotation (scheduled, or "change now") simply sets another password.
/// </summary>
public sealed class LocalAdminRotateHandler(IdentityStore store, ILocalAccountApi api, Func<DateTimeOffset> clock, IProtectionStateSource? protection = null) : IJobHandler
{
    public const int KeepRecords = 25;

    public string JobType => "local_admin_rotate";

    /// <summary>
    /// On a DMS-frozen PC a new password would be discarded at the next restart while the server keeps it, so the escrowed password would
    /// stop working. Rotation is therefore deferred (same rule as patch installs) and happens inside a maintenance window.
    /// </summary>
    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (protection is not null)
        {
            ProtectionSnapshot? snapshot = null;
            try
            {
                snapshot = await protection.GetSnapshotAsync(TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch
            {
            }

            Patch.PatchGuardDecision decision = Patch.PatchGuard.EvaluateProtection(snapshot);
            if (!decision.Allowed)
            {
                return Patch.PatchPayload.Deferred(decision);
            }
        }

        return Execute(envelope);
    }

    internal (string Status, int ExitCode, object? Result) Execute(CommandEnvelopeDto envelope)
    {
        string account, keyId;
        byte[] serverKey;
        int generation, length;
        try
        {
            var payload = PayloadReader.From(envelope);
            account = payload.RequireString("account").Trim();
            keyId = payload.RequireString("key_id");
            generation = payload.GetInt("generation") ?? 1;
            length = payload.GetInt("password_length") ?? 24;
            serverKey = Convert.FromBase64String(payload.RequireString("server_public_key"));
        }
        catch (Exception ex) when (ex is PayloadException or FormatException)
        {
            return IdentityJobSupport.Failed("E_PAYLOAD", ex.Message);
        }

        if (!IdentityJobSupport.LocalName.IsMatch(account))
        {
            return IdentityJobSupport.Failed("E_ACCOUNT_FORMAT", "The account must be a plain local account name (up to 20 characters, no domain).");
        }

        if (!Regex.IsMatch(keyId, "^[0-9a-f]{8,32}$"))
        {
            return IdentityJobSupport.Failed("E_PAYLOAD", "'key_id' is not valid.");
        }

        lock (store.Gate)
        {
            RotationRecord? done = store.LoadRotations().FirstOrDefault(r => r.CommandId == envelope.CommandId);
            if (done is not null)
            {
                return Success(done);
            }
        }

        try
        {
            if (!api.UserExists(account))
            {
                return IdentityJobSupport.Failed("E_ACCOUNT_MISSING", $"The local account '{account}' does not exist on this computer.");
            }

            string password = PasswordGenerator.Generate(length);
            string sealedSecret;
            try
            {
                // Seal first: if the server key is unusable the account is left untouched.
                sealedSecret = SealedSecret.Seal(password, serverKey, keyId, envelope.DeviceId, account);
            }
            catch (Exception ex) when (ex is CryptographicException or ArgumentException)
            {
                return IdentityJobSupport.Failed("E_SEAL_FAILED", "The server key could not be used: " + ex.GetType().Name);
            }

            api.SetPassword(account, password);
            var record = new RotationRecord { CommandId = envelope.CommandId, Account = account, Generation = generation, KeyId = keyId, Sealed = sealedSecret, RotatedAt = clock() };
            lock (store.Gate)
            {
                List<RotationRecord> all = store.LoadRotations();
                all.Add(record);
                store.SaveRotations(all.OrderByDescending(r => r.RotatedAt).Take(KeepRecords).ToList());
            }

            return Success(record);
        }
        catch (AccountApiException ex)
        {
            return IdentityJobSupport.Failed(ex.Code, ex.Message);
        }
    }

    private static (string, int, object?) Success(RotationRecord r) => ("success", 0, new Dictionary<string, object?>
    {
        ["account"] = r.Account,
        ["generation"] = r.Generation,
        ["key_id"] = r.KeyId,
        ["sealed"] = r.Sealed,
        ["rotated_at"] = r.RotatedAt.ToString("O"),
    });
}

/// <summary>
/// <c>local_admin_grant</c>: adds an account to the local Administrators group for a limited time. Payload: <c>grant_id</c>, <c>account</c>
/// (<c>name</c> for a local account or <c>DOMAIN\name</c>), <c>minutes</c> (5 to 1440). The expiry is written to disk before the account is added, so the right
/// is removed on time even if the server is unreachable or the computer restarts in between. An account that is already an administrator is refused:
/// the agent only ever removes rights it added itself.
/// </summary>
public sealed class LocalAdminGrantHandler(IdentityStore store, ILocalAccountApi api, Func<DateTimeOffset> clock, IdentityRuntime runtime) : IJobHandler
{
    public const int MinMinutes = 5;
    public const int MaxMinutes = 1440;

    public string JobType => "local_admin_grant";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        => Task.FromResult(Execute(envelope));

    internal (string Status, int ExitCode, object? Result) Execute(CommandEnvelopeDto envelope)
    {
        string grantId, account;
        int minutes;
        try
        {
            var payload = PayloadReader.From(envelope);
            grantId = payload.RequireString("grant_id");
            account = payload.RequireString("account").Trim();
            minutes = payload.GetInt("minutes") ?? throw new PayloadException("'minutes' is required.");
        }
        catch (PayloadException ex)
        {
            return IdentityJobSupport.Failed("E_PAYLOAD", ex.Message);
        }

        if (minutes is < MinMinutes or > MaxMinutes)
        {
            return IdentityJobSupport.Failed("E_PAYLOAD", $"'minutes' must be between {MinMinutes} and {MaxMinutes}.");
        }

        if (!(IdentityJobSupport.LocalName.IsMatch(account) || IdentityJobSupport.DomainName.IsMatch(account)))
        {
            return IdentityJobSupport.Failed("E_ACCOUNT_FORMAT", "Use a local account name or DOMAIN\\name.");
        }

        if (IdentityJobSupport.IsBuiltin(account))
        {
            return IdentityJobSupport.Failed("E_ACCOUNT_REFUSED", "Built-in accounts cannot be given temporary rights.");
        }

        lock (store.Gate)
        {
            List<TemporaryGrant> grants = store.LoadGrants();
            TemporaryGrant? existing = grants.FirstOrDefault(g => g.GrantId == grantId);
            if (existing is not null)
            {
                // Delivered twice (retry): same answer, same expiry.
                return existing.Status == "active"
                    ? Started(existing)
                    : IdentityJobSupport.Failed("E_GRANT_ENDED", "This grant already ended.");
            }

            try
            {
                if (!account.Contains('\\') && !api.UserExists(account))
                {
                    return IdentityJobSupport.Failed("E_NO_SUCH_ACCOUNT", $"The local account '{account}' does not exist on this computer.");
                }

                string group = api.AdministratorsGroupName();
                DateTimeOffset now = clock();
                var grant = new TemporaryGrant { GrantId = grantId, Account = account, Group = group, GrantedAt = now, ExpiresAt = now.AddMinutes(minutes), Status = "active" };

                // Persist the intent first: whatever happens next, the sweep knows to remove this account at the end time.
                grants.Add(grant);
                store.SaveGrants(grants);
                GroupChange change;
                try
                {
                    change = api.AddToGroup(group, account);
                }
                catch (Exception)
                {
                    grants.Remove(grant);
                    store.SaveGrants(grants);
                    throw;
                }

                if (change == GroupChange.NoChange)
                {
                    // Already an administrator: not ours to remove later.
                    grants.Remove(grant);
                    store.SaveGrants(grants);

                    return IdentityJobSupport.Failed("E_ALREADY_ADMIN", $"'{account}' is already an administrator on this computer, so there is nothing to grant (and nothing the agent could safely take away).");
                }

                runtime.Start();

                return Started(grant);
            }
            catch (AccountApiException ex)
            {
                return IdentityJobSupport.Failed(ex.Code, ex.Message);
            }
        }
    }

    private static (string, int, object?) Started(TemporaryGrant g) => ("success", 0, new Dictionary<string, object?>
    {
        ["grant_id"] = g.GrantId,
        ["account"] = g.Account,
        ["group"] = g.Group,
        ["granted_at"] = g.GrantedAt.ToString("O"),
        ["expires_at"] = g.ExpiresAt.ToString("O"),
    });
}

/// <summary>
/// <c>local_admin_revoke</c>: removes a temporary right now (early revoke, or the server's safety net after expiry). Payload: <c>grant_id</c>.
/// Only a grant this agent recorded can be revoked; anything else is answered with success and <c>status = not_active</c> (idempotent), so the
/// server is never left retrying, and a standing administrator is never demoted by a mistaken revoke.
/// </summary>
public sealed class LocalAdminRevokeHandler(IdentityStore store, ILocalAccountApi api, Func<DateTimeOffset> clock) : IJobHandler
{
    public string JobType => "local_admin_revoke";

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        => Task.FromResult(Execute(envelope));

    internal (string Status, int ExitCode, object? Result) Execute(CommandEnvelopeDto envelope)
    {
        string grantId;
        try
        {
            grantId = PayloadReader.From(envelope).RequireString("grant_id");
        }
        catch (PayloadException ex)
        {
            return IdentityJobSupport.Failed("E_PAYLOAD", ex.Message);
        }

        lock (store.Gate)
        {
            List<TemporaryGrant> grants = store.LoadGrants();
            TemporaryGrant? grant = grants.FirstOrDefault(g => g.GrantId == grantId);
            if (grant is null || grant.Status != "active")
            {
                return ("success", 0, new Dictionary<string, object?> { ["grant_id"] = grantId, ["status"] = "not_active" });
            }

            try
            {
                api.RemoveFromGroup(grant.Group, grant.Account);
            }
            catch (AccountApiException ex)
            {
                return IdentityJobSupport.Failed(ex.Code, ex.Message); // stays active; the sweep also keeps trying
            }

            grant.Status = "revoked";
            grant.EndedAt = clock();
            store.SaveGrants(grants);

            return ("success", 0, new Dictionary<string, object?> { ["grant_id"] = grantId, ["status"] = "revoked", ["account"] = grant.Account });
        }
    }
}
