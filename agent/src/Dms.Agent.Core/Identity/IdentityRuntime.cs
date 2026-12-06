using Dms.Agent.Core.Jobs;

namespace Dms.Agent.Core.Identity;

/// <summary>
/// The identity part of the agent: the three job handlers (<c>local_admin_rotate</c>, <c>local_admin_grant</c>, <c>local_admin_revoke</c>)
/// and the enforcement of temporary administrator rights. <see cref="SweepExpired"/> removes every right whose time is over; it runs at
/// start (so a restart cannot extend a grant), before every check-in, and on a short timer, all without needing the server.
/// </summary>
public sealed class IdentityRuntime : IDisposable
{
    public static readonly TimeSpan SweepInterval = TimeSpan.FromSeconds(30);

    private readonly IdentityStore _store;
    private readonly ILocalAccountApi _api;
    private readonly Func<DateTimeOffset> _clock;
    private readonly bool _timerEnabled;
    private Timer? _timer;

    public IdentityRuntime(IdentityStore store, ILocalAccountApi? api = null, Func<DateTimeOffset>? clock = null, bool timerEnabled = true,
        Dms.Agent.Core.Protection.IProtectionStateSource? protection = null)
    {
        _timerEnabled = timerEnabled;
        _store = store;
        _api = api ?? new Win32LocalAccountApi();
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        Handlers =
        [
            new LocalAdminRotateHandler(_store, _api, _clock, protection),
            new LocalAdminGrantHandler(_store, _api, _clock, this),
            new LocalAdminRevokeHandler(_store, _api, _clock),
        ];
    }

    public IReadOnlyList<IJobHandler> Handlers { get; }

    public IdentityStore Store => _store;

    /// <summary>Starts the periodic sweep and does one now. Safe to call more than once.</summary>
    public void Start()
    {
        if (_timerEnabled)
        {
            _timer ??= new Timer(_ => SweepExpired(), null, TimeSpan.Zero, SweepInterval);
        }
    }

    /// <summary>Takes away every temporary right whose time is over. A right that cannot be removed now is retried on the next sweep. Never throws.</summary>
    /// <returns>The number of rights removed.</returns>
    public int SweepExpired()
    {
        int ended = 0;
        try
        {
            lock (_store.Gate)
            {
                List<TemporaryGrant> grants = _store.LoadGrants();
                DateTimeOffset now = _clock();
                bool dirty = false;
                foreach (TemporaryGrant g in grants.Where(g => g.Status == "active" && g.ExpiresAt <= now))
                {
                    try
                    {
                        _api.RemoveFromGroup(g.Group, g.Account);
                        g.Status = "expired";
                        g.EndedAt = now;
                        ended++;
                    }
                    catch (Exception)
                    {
                        g.RemovalAttempts++; // keep it active so the next sweep tries again
                    }

                    dirty = true;
                }

                // Finished grants are only history: keep a week of it.
                int removed = grants.RemoveAll(g => g.Status != "active" && g.EndedAt is { } e && now - e > TimeSpan.FromDays(7));
                if (dirty || removed > 0)
                {
                    _store.SaveGrants(grants);
                }
            }
        }
        catch (Exception)
        {
            // Enforcement must never take the agent down; the next sweep tries again.
        }

        return ended;
    }

    public void Dispose()
    {
        _timer?.Dispose();
        _timer = null;
    }
}
