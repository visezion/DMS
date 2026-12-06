using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Threading;
using System.Threading.Tasks;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Agent.Tests.Hardening;
using Xunit;

namespace Dms.Agent.Tests;

public class ResultOutboxTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-outbox-test-" + Guid.NewGuid().ToString("N"));

    public void Dispose()
    {
        try
        {
            if (Directory.Exists(_dir))
            {
                Directory.Delete(_dir, true);
            }
        }
        catch
        {
            // Cleanup best-effort.
        }
    }

    private ResultOutbox NewOutbox(int? maxEntries = null, long? maxBytes = null, TimeSpan? maxAge = null)
    {
        return new ResultOutbox(_dir, new SecretFileStore(new FakeProtector(), null), maxEntries, maxBytes, maxAge);
    }

    private static void Enqueue(ResultOutbox outbox, string id, object? payload = null)
    {
        outbox.Enqueue(id, "success", 0, payload ?? new { stdout = "ok" }, new Dictionary<string, object?> { ["idempotency_key"] = id + ":1:success:0" });
    }

    [Fact]
    public async Task ResultIsPersistedAcrossRestartWhileOffline()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-1");
        int delivered = await outbox.ReplayAsync((_, _) => throw new HttpRequestException("offline"), CancellationToken.None);

        Assert.Equal(0, delivered);
        Assert.Equal(1, outbox.PendingCount());

        // A brand new instance (service restart) still sees the queued result and delivers it.
        var restarted = NewOutbox();
        var sent = new List<OutboxResult>();
        delivered = await restarted.ReplayAsync((e, _) => { sent.Add(e); return Task.CompletedTask; }, CancellationToken.None, DateTimeOffset.UtcNow.AddHours(1));

        Assert.Equal(1, delivered);
        Assert.Equal("job-1", sent.Single().JobRunId);
        Assert.Equal("job-1:1:success:0", sent.Single().ResultMeta!["idempotency_key"].GetString());
        Assert.Equal("ok", sent.Single().ResultPayload!.Value.GetProperty("stdout").GetString());
        Assert.Equal(0, restarted.PendingCount());
        Assert.Equal(1, restarted.Stats().ReplayedTotal);
    }

    [Fact]
    public void EntriesAreProtectedAtRest()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-1", new { recovery_key = "RECOVERY-KEY-123456" });

        byte[] raw = File.ReadAllBytes(Directory.EnumerateFiles(_dir, "*.result.json").Single());

        Assert.True(SecretFileStore.IsProtectedBlob(raw));
        Assert.DoesNotContain("RECOVERY-KEY-123456", System.Text.Encoding.UTF8.GetString(raw));
    }

    [Fact]
    public async Task ReplayedObjectPayloadKeepsTheShapeTheRecoveryKeyGuardExpects()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-1", new { protection = new { recovery_key = new { id = "k" } } });

        object? sent = null;
        await outbox.ReplayAsync((e, _) => { sent = e.SendablePayload(); return Task.CompletedTask; }, CancellationToken.None);

        var map = Assert.IsAssignableFrom<IDictionary<string, object?>>(sent);
        Assert.IsType<System.Text.Json.JsonElement>(map["protection"]);
    }

    [Fact]
    public async Task ReplaysInOrderOldestFirst()
    {
        var outbox = NewOutbox();
        for (int i = 1; i <= 5; i++)
        {
            Enqueue(outbox, $"job-{i}");
        }

        var order = new List<string>();
        int delivered = await outbox.ReplayAsync((e, _) => { order.Add(e.JobRunId); return Task.CompletedTask; }, CancellationToken.None);

        Assert.Equal(5, delivered);
        Assert.Equal(new[] { "job-1", "job-2", "job-3", "job-4", "job-5" }, order);
    }

    [Fact]
    public async Task StopsAtFirstFailureToPreserveOrderAndBacksOff()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-1");
        Enqueue(outbox, "job-2");

        var attempts = new List<string>();
        DateTimeOffset now = DateTimeOffset.UtcNow;
        int delivered = await outbox.ReplayAsync((e, _) => { attempts.Add(e.JobRunId); throw new HttpRequestException("503", null, HttpStatusCode.ServiceUnavailable); }, CancellationToken.None, now);
        Assert.Equal(0, delivered);
        Assert.Equal(new[] { "job-1" }, attempts);

        // Still inside the backoff window: nothing is attempted.
        attempts.Clear();
        await outbox.ReplayAsync((e, _) => { attempts.Add(e.JobRunId); return Task.CompletedTask; }, CancellationToken.None, now.AddSeconds(5));
        Assert.Empty(attempts);

        // After the backoff both go out, still in order.
        await outbox.ReplayAsync((e, _) => { attempts.Add(e.JobRunId); return Task.CompletedTask; }, CancellationToken.None, now.AddMinutes(10));
        Assert.Equal(new[] { "job-1", "job-2" }, attempts);
    }

    [Fact]
    public void BackoffGrowsAndIsCapped()
    {
        Assert.Equal(TimeSpan.FromSeconds(15), ResultOutbox.Backoff(1));
        Assert.Equal(TimeSpan.FromSeconds(30), ResultOutbox.Backoff(2));
        Assert.Equal(TimeSpan.FromSeconds(1800), ResultOutbox.Backoff(50));
    }

    [Fact]
    public async Task PermanentlyRejectedResultIsDroppedSoItCannotBlockTheQueue()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-bad");
        Enqueue(outbox, "job-good");

        var delivered = new List<string>();
        int count = await outbox.ReplayAsync((e, _) =>
        {
            if (e.JobRunId == "job-bad")
            {
                throw new HttpRequestException("404", null, HttpStatusCode.NotFound);
            }
            delivered.Add(e.JobRunId);
            return Task.CompletedTask;
        }, CancellationToken.None);

        Assert.Equal(1, count);
        Assert.Equal(new[] { "job-good" }, delivered);
        Assert.Equal(0, outbox.PendingCount());
        Assert.Equal(1, outbox.Stats().RejectedTotal);
    }

    [Fact]
    public void EntryCapDropsOldestFirstAndCountsThem()
    {
        var outbox = NewOutbox(maxEntries: 3);
        for (int i = 1; i <= 5; i++)
        {
            Enqueue(outbox, $"job-{i}");
        }

        Assert.Equal(3, outbox.PendingCount());
        Assert.Equal(2, outbox.Stats().DroppedTotal);
        Assert.NotNull(outbox.Stats().LastDropUtc);
    }

    [Fact]
    public async Task EntryCapKeepsTheNewestResults()
    {
        var outbox = NewOutbox(maxEntries: 2);
        for (int i = 1; i <= 4; i++)
        {
            Enqueue(outbox, $"job-{i}");
        }

        var order = new List<string>();
        await outbox.ReplayAsync((e, _) => { order.Add(e.JobRunId); return Task.CompletedTask; }, CancellationToken.None);
        Assert.Equal(new[] { "job-3", "job-4" }, order);
    }

    [Fact]
    public void ByteCapDropsOldestFirst()
    {
        var outbox = NewOutbox(maxBytes: 2500);
        string big = new('x', 800);
        for (int i = 1; i <= 6; i++)
        {
            Enqueue(outbox, $"job-{i}", new { stdout = big });
        }

        Assert.True(outbox.PendingCount() < 6);
        Assert.True(outbox.PendingCount() >= 1);
        Assert.True(outbox.Stats().DroppedTotal >= 1);
        long total = Directory.EnumerateFiles(_dir, "*.result.json").Sum(f => new FileInfo(f).Length);
        Assert.True(total <= 2500);
    }

    [Fact]
    public async Task AgeCapDropsExpiredResultsBeforeReplay()
    {
        var outbox = NewOutbox(maxAge: TimeSpan.FromMilliseconds(50));
        Enqueue(outbox, "job-old");
        await Task.Delay(200);

        var sent = new List<string>();
        int delivered = await outbox.ReplayAsync((e, _) => { sent.Add(e.JobRunId); return Task.CompletedTask; }, CancellationToken.None);

        Assert.Equal(0, delivered);
        Assert.Empty(sent);
        Assert.Equal(1, outbox.Stats().DroppedTotal);
    }

    [Fact]
    public async Task CorruptEntryIsDiscardedAndCounted()
    {
        var outbox = NewOutbox();
        Enqueue(outbox, "job-1");
        string file = Directory.EnumerateFiles(_dir, "*.result.json").Single();
        await File.WriteAllTextAsync(file, "{not json");

        int delivered = await outbox.ReplayAsync((_, _) => Task.CompletedTask, CancellationToken.None);

        Assert.Equal(0, delivered);
        Assert.Equal(0, outbox.PendingCount());
        Assert.Equal(1, outbox.Stats().RejectedTotal);
    }
}
