namespace Dms.Agent.Core.Policies;

/// <summary>The server side of <see cref="SignedInUsersReporter"/>; the agent's API client implements it, tests use a fake.</summary>
public interface ISignedInUsersApi
{
    /// <summary>POST /device/signed-in-users. True when the server took the list.</summary>
    Task<bool> PostSignedInUsersAsync(IReadOnlyList<string> accounts, CancellationToken cancellationToken);
}

/// <summary>
/// Tells the server which domain accounts are signed in on this PC, so it can send the DMS policies assigned to those people
/// (per-person policies: per-user registry settings that follow a person to every managed PC). It sends the list when it changed
/// and otherwise every <see cref="Refresh"/>; names only (DOMAIN\user), never anything else about the session.
/// </summary>
public sealed class SignedInUsersReporter(ISignedInUsersApi api, Func<IReadOnlyList<string>>? accounts = null)
{
    public static readonly TimeSpan Refresh = TimeSpan.FromMinutes(30);

    private readonly Func<IReadOnlyList<string>> _accounts = accounts ?? UserRegistryHives.SignedInDomainAccounts;
    private string? _lastSent;
    private DateTimeOffset _lastSentAt = DateTimeOffset.MinValue;

    /// <summary>Sends the list when it changed or the refresh time passed. Returns whether it was sent.</summary>
    public async Task<bool> RunOnceAsync(CancellationToken cancellationToken, DateTimeOffset? now = null)
    {
        DateTimeOffset at = now ?? DateTimeOffset.UtcNow;
        IReadOnlyList<string> current = _accounts();
        string fingerprint = string.Join("\n", current.Select(a => a.ToLowerInvariant()).OrderBy(a => a, StringComparer.Ordinal));
        if (fingerprint == _lastSent && at - _lastSentAt < Refresh)
        {
            return false;
        }

        bool ok;
        try
        {
            ok = await api.PostSignedInUsersAsync(current, cancellationToken);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            ok = false;
        }

        if (ok)
        {
            _lastSent = fingerprint;
            _lastSentAt = at;
        }

        return ok;
    }
}
