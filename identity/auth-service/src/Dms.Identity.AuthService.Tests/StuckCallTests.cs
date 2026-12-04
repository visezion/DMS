using System.DirectoryServices.Protocols;
using System.Net;
using Dms.Identity.AuthService.Directory;
using DirectoryException = Dms.Identity.AuthService.Directory.DirectoryException;
using SearchScope = Dms.Identity.AuthService.Directory.SearchScope;

namespace Dms.Identity.AuthService.Tests;

/// <summary>
/// A library call that never returns (a STARTTLS handshake or bind the server never answers) must not take the service down:
/// the caller gets "unavailable" on time, the session is not closed under the blocked call, and the stuck calls are counted
/// so new ones are refused and the watchdog can restart the process.
/// </summary>
public sealed class StuckCallTests
{
    /// <summary>A transport whose bind blocks until the test releases it.</summary>
    private sealed class BlockingTransport : ILdapTransport
    {
        public ManualResetEventSlim Gate { get; } = new(false);
        public int Binds;
        public bool Disposed;
        public bool DisposedWhileBlocked;
        public bool RanOnThreadPool;
        private volatile bool _blocked;

        public void StartTls() { }

        public void Bind(NetworkCredential credential)
        {
            Interlocked.Increment(ref Binds);
            RanOnThreadPool = Thread.CurrentThread.IsThreadPoolThread;
            _blocked = true;
            Gate.Wait(TimeSpan.FromSeconds(30));
            _blocked = false;
        }

        public DirectoryResponse Send(DirectoryRequest request, TimeSpan timeout) => null!;

        public void Dispose()
        {
            DisposedWhileBlocked |= _blocked;
            Disposed = true;
        }
    }

    private static readonly DirectoryEndpoint Endpoint = new(new[] { "dc1" }, 636, DirectoryEncryption.Ldaps, null,
        TimeSpan.FromMilliseconds(100), TimeSpan.FromMilliseconds(100));

    private static async Task<bool> EventuallyAsync(Func<bool> condition)
    {
        for (int i = 0; i < 100 && !condition(); i++) await Task.Delay(20);
        return condition();
    }

    [Fact]
    public async Task A_call_the_library_never_returns_from_times_out_and_is_counted()
    {
        var tracker = new StuckCallTracker();
        var transport = new BlockingTransport();
        using var connection = new LdapDirectoryConnection(Endpoint, transport, tracker);

        var watch = System.Diagnostics.Stopwatch.StartNew();
        var ex = await Assert.ThrowsAsync<DirectoryException>(() => connection.BindAsync("cn=svc", "pw", CancellationToken.None));
        Assert.Equal(DirectoryErrorKind.Unavailable, ex.Kind);
        Assert.True(watch.ElapsedMilliseconds < 5000);
        Assert.Equal(1, tracker.Count);
        Assert.False(transport.RanOnThreadPool); // its own thread: stuck calls cannot starve the thread pool

        transport.Gate.Set();
        Assert.True(await EventuallyAsync(() => tracker.Count == 0));
    }

    [Fact]
    public async Task The_session_is_never_closed_under_a_blocked_call_only_after_it_returns()
    {
        var tracker = new StuckCallTracker();
        var transport = new BlockingTransport();
        var connection = new LdapDirectoryConnection(Endpoint, transport, tracker);

        await Assert.ThrowsAsync<DirectoryException>(() => connection.BindAsync("cn=svc", "pw", CancellationToken.None));
        connection.Dispose();
        Assert.False(transport.Disposed);

        transport.Gate.Set();
        Assert.True(await EventuallyAsync(() => transport.Disposed));
        Assert.False(transport.DisposedWhileBlocked);
    }

    [Fact]
    public async Task A_connection_with_an_abandoned_call_is_not_used_again()
    {
        var transport = new BlockingTransport();
        using var connection = new LdapDirectoryConnection(Endpoint, transport, new StuckCallTracker());

        await Assert.ThrowsAsync<DirectoryException>(() => connection.BindAsync("cn=svc", "pw", CancellationToken.None));
        var ex = await Assert.ThrowsAsync<DirectoryException>(() => connection.SearchAsync("dc=x", SearchScope.Base, "(objectClass=*)", Array.Empty<string>(), 1, CancellationToken.None));
        Assert.Equal(DirectoryErrorKind.Unavailable, ex.Kind);
        Assert.Equal(1, transport.Binds);
        transport.Gate.Set();
    }

    [Fact]
    public async Task Past_the_limit_new_calls_are_refused_at_once_without_touching_the_library()
    {
        var tracker = new StuckCallTracker(limit: 1);
        var first = new BlockingTransport();
        using var stuck = new LdapDirectoryConnection(Endpoint, first, tracker);
        await Assert.ThrowsAsync<DirectoryException>(() => stuck.BindAsync("cn=svc", "pw", CancellationToken.None));
        Assert.True(tracker.Saturated);

        var second = new BlockingTransport();
        second.Gate.Set();
        using var fresh = new LdapDirectoryConnection(Endpoint, second, tracker);
        var watch = System.Diagnostics.Stopwatch.StartNew();
        var ex = await Assert.ThrowsAsync<DirectoryException>(() => fresh.BindAsync("cn=svc", "pw", CancellationToken.None));
        Assert.Equal(DirectoryErrorKind.Unavailable, ex.Kind);
        Assert.Equal(0, second.Binds);
        Assert.True(watch.ElapsedMilliseconds < 100);

        // Once the stuck call returns, new calls go through again.
        first.Gate.Set();
        Assert.True(await EventuallyAsync(() => !tracker.Saturated));
        using var later = new LdapDirectoryConnection(Endpoint, second, tracker);
        Assert.True((await later.BindAsync("cn=svc", "pw", CancellationToken.None)).Succeeded);
    }

    [Fact]
    public async Task A_finished_call_disposes_normally_and_counts_nothing()
    {
        var tracker = new StuckCallTracker();
        var transport = new BlockingTransport();
        transport.Gate.Set();
        var connection = new LdapDirectoryConnection(Endpoint, transport, tracker);

        Assert.True((await connection.BindAsync("cn=svc", "pw", CancellationToken.None)).Succeeded);
        connection.Dispose();
        Assert.True(transport.Disposed);
        Assert.Equal(0, tracker.Count);
    }

    private sealed class ManualTime : TimeProvider
    {
        public DateTimeOffset Now { get; set; } = new(2026, 12, 4, 12, 0, 0, TimeSpan.Zero);

        public override DateTimeOffset GetUtcNow() => Now;
    }

    [Fact]
    public void The_tracker_reports_wedged_only_after_a_call_stays_stuck_long_enough()
    {
        var time = new ManualTime();
        var tracker = new StuckCallTracker(time);
        Assert.False(tracker.IsWedged(TimeSpan.FromMinutes(5)));

        long ticket = tracker.Add();
        time.Now += TimeSpan.FromMinutes(4);
        Assert.False(tracker.IsWedged(TimeSpan.FromMinutes(5)));
        time.Now += TimeSpan.FromMinutes(2);
        Assert.True(tracker.IsWedged(TimeSpan.FromMinutes(5)));
        Assert.Equal(TimeSpan.FromMinutes(6), tracker.OldestAge);

        tracker.Release(ticket);
        Assert.False(tracker.IsWedged(TimeSpan.FromMinutes(5)));
    }
}
