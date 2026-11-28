using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Events;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Persistence;

public sealed class Doc
{
    public string Name { get; set; } = string.Empty;

    public int Counter { get; set; }
}

public class SlotFileStoreTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeClock _clock = new();

    public void Dispose() => _temp.Dispose();

    private SlotFileStore<Doc> Create() => new(_temp.Path, "doc", _clock);

    private string SlotA => _temp.Combine("doc.a.json");

    private string SlotB => _temp.Combine("doc.b.json");

    [Fact]
    public void A_fresh_directory_is_empty_not_corrupt()
    {
        SlotLoadResult<Doc> result = Create().Load();
        Assert.Equal(SlotLoadStatus.Empty, result.Status);
        Assert.Null(result.Value);
    }

    [Fact]
    public void Writes_alternate_between_the_two_slots_and_load_returns_the_newest()
    {
        SlotFileStore<Doc> store = Create();
        Assert.Equal(1, store.Write(new Doc { Name = "one", Counter = 1 }));
        Assert.True(File.Exists(SlotA));
        Assert.False(File.Exists(SlotB));

        Assert.Equal(2, store.Write(new Doc { Name = "two", Counter = 2 }));
        Assert.True(File.Exists(SlotB));

        Assert.Equal(3, store.Write(new Doc { Name = "three", Counter = 3 }));

        SlotLoadResult<Doc> loaded = Create().Load();
        Assert.Equal(SlotLoadStatus.Ok, loaded.Status);
        Assert.Equal("three", loaded.Value!.Name);
        Assert.Equal(3, loaded.Sequence);
        Assert.False(loaded.RecoveredFromBackup);
    }

    [Fact]
    public void The_sequence_continues_after_a_reload()
    {
        SlotFileStore<Doc> first = Create();
        first.Write(new Doc { Name = "a" });
        first.Write(new Doc { Name = "b" });

        SlotFileStore<Doc> second = Create();
        Assert.Equal(3, second.NextSequence);
        Assert.Equal(3, second.Write(new Doc { Name = "c" }));
        Assert.Equal("c", Create().Load().Value!.Name);
    }

    [Fact]
    public void A_truncated_newest_slot_falls_back_to_the_previous_generation()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "good", Counter = 1 });
        store.Write(new Doc { Name = "newest", Counter = 2 });

        byte[] bytes = File.ReadAllBytes(SlotB);
        File.WriteAllBytes(SlotB, bytes[..(bytes.Length / 2)]);

        SlotLoadResult<Doc> loaded = Create().Load();
        Assert.Equal(SlotLoadStatus.Ok, loaded.Status);
        Assert.Equal("good", loaded.Value!.Name);
        Assert.True(loaded.RecoveredFromBackup);
        Assert.Contains(loaded.Problems, p => p.Contains("slot b"));
    }

    [Theory]
    [InlineData("truncated-header")]
    [InlineData("garbage")]
    [InlineData("empty")]
    [InlineData("bad-hash")]
    [InlineData("extra-trailing-bytes")]
    [InlineData("wrong-format")]
    [InlineData("payload-wrong-type")]
    public void Every_kind_of_damage_to_one_slot_is_survived_by_the_other(string damage)
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "good" });
        store.Write(new Doc { Name = "newest" });

        string text = File.ReadAllText(SlotB);
        switch (damage)
        {
            case "truncated-header": File.WriteAllText(SlotB, text[..20]); break;
            case "garbage": File.WriteAllBytes(SlotB, new byte[] { 0xFF, 0x00, 0xFE, 0x10, 0x0A, 0x7B }); break;
            case "empty": File.WriteAllBytes(SlotB, Array.Empty<byte>()); break;
            case "bad-hash": File.WriteAllText(SlotB, text.Replace("\"newest\"", "\"hacked\"")); break;
            case "extra-trailing-bytes": File.AppendAllText(SlotB, "trailing"); break;
            case "wrong-format": File.WriteAllText(SlotB, text.Replace(SlotFileStore<Doc>.Format, "other-format")); break;
            case "payload-wrong-type":
                {
                    string payload = "{\"name\":123,\"counter\":\"x\"}";
                    string hash = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(Encoding.UTF8.GetBytes(payload))).ToLowerInvariant();
                    File.WriteAllText(SlotB, $"{{\"format\":\"{SlotFileStore<Doc>.Format}\",\"seq\":2,\"length\":{payload.Length},\"sha256\":\"{hash}\"}}\n{payload}");
                    break;
                }
        }

        SlotLoadResult<Doc> loaded = Create().Load();
        Assert.Equal(SlotLoadStatus.Ok, loaded.Status);
        Assert.Equal("good", loaded.Value!.Name);
    }

    [Fact]
    public void When_both_slots_are_damaged_the_result_is_corrupt_and_no_value_is_returned()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "a" });
        store.Write(new Doc { Name = "b" });
        File.WriteAllText(SlotA, "not a state file");
        File.WriteAllBytes(SlotB, new byte[10]);

        SlotLoadResult<Doc> loaded = Create().Load();

        Assert.Equal(SlotLoadStatus.Corrupt, loaded.Status);
        Assert.Null(loaded.Value);
        Assert.Equal(2, loaded.Problems.Count);
    }

    [Fact]
    public void The_next_write_after_a_fallback_overwrites_the_damaged_slot_and_never_the_good_one()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "good" });
        store.Write(new Doc { Name = "newest" });
        File.WriteAllBytes(SlotB, new byte[] { 1, 2, 3 });
        string goodBefore = File.ReadAllText(SlotA);

        SlotFileStore<Doc> reborn = Create();
        Assert.Equal("good", reborn.Load().Value!.Name);
        reborn.Write(new Doc { Name = "recovered" });

        // The good slot A stays valid until the new generation is complete; the damaged slot B took the write.
        Assert.Equal(goodBefore, File.ReadAllText(SlotA));
        Assert.Equal("recovered", Create().Load().Value!.Name);
    }

    [Fact]
    public void A_crash_in_the_middle_of_a_write_only_damages_the_older_generation()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "committed", Counter = 1 });

        // Simulate a power loss while writing generation 2 into slot B: a partial file is left behind.
        string payload = FreezeJson.Serialize(new Doc { Name = "half written", Counter = 2 });
        File.WriteAllText(SlotB, "{\"format\":\"" + SlotFileStore<Doc>.Format + "\",\"seq\":2,\"length\":" + payload.Length + ",\"sha256\":\"abc\"}\n" + payload[..5]);

        Assert.Equal("committed", Create().Load().Value!.Name);
    }

    [Fact]
    public void Quarantine_keeps_the_damaged_files_and_keeps_the_sequence_monotonic_when_headers_survive()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "a" });
        store.Write(new Doc { Name = "b" });

        // Truncate the payloads but leave the headers (and so the sequence numbers) readable.
        foreach (string slot in new[] { SlotA, SlotB })
        {
            byte[] bytes = File.ReadAllBytes(slot);
            int headerEnd = Array.IndexOf(bytes, (byte)10);
            File.WriteAllBytes(slot, bytes[..(headerEnd + 3)]);
        }

        SlotFileStore<Doc> reborn = Create();
        Assert.Equal(SlotLoadStatus.Corrupt, reborn.Load().Status);
        reborn.QuarantineCorrupt();

        Assert.Equal(2, Directory.GetFiles(_temp.Path, "doc.*.json.corrupt-*").Length);
        Assert.False(File.Exists(SlotA));
        Assert.False(File.Exists(SlotB));

        long sequence = reborn.Write(new Doc { Name = "fresh" });
        Assert.True(sequence > 2, "sequence numbers must not restart when the old headers are readable");
        Assert.Equal("fresh", Create().Load().Value!.Name);
    }

    [Fact]
    public void Quarantine_of_unreadable_garbage_still_keeps_the_files()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "a" });
        File.WriteAllText(SlotA, "junk");

        SlotFileStore<Doc> reborn = Create();
        Assert.Equal(SlotLoadStatus.Corrupt, reborn.Load().Status);
        reborn.QuarantineCorrupt();

        Assert.Single(Directory.GetFiles(_temp.Path, "doc.a.json.corrupt-*"));
        reborn.Write(new Doc { Name = "fresh" });
        Assert.Equal("fresh", Create().Load().Value!.Name);
    }

    [Fact]
    public void The_payload_is_integrity_checked_so_a_valid_looking_edit_is_detected()
    {
        SlotFileStore<Doc> store = Create();
        store.Write(new Doc { Name = "original", Counter = 7 });
        File.WriteAllText(SlotA, File.ReadAllText(SlotA).Replace("\"counter\":7", "\"counter\":8"));

        Assert.Equal(SlotLoadStatus.Corrupt, Create().Load().Status);
    }
}

public class EventStoreTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeClock _clock = new();

    public void Dispose() => _temp.Dispose();

    private EventStore Create() => new(_temp.Combine("events"), _clock);

    [Fact]
    public void Events_get_a_uuid_id_a_severity_and_a_timestamp()
    {
        EventStore store = Create();
        EngineEvent evt = store.Append("overlay_warning", EventSeverity.Warning, new Dictionary<string, object?> { ["used_mb"] = 600 });

        Assert.True(Guid.TryParse(evt.Id, out _));
        Assert.Equal("overlay_warning", evt.Type);
        Assert.Equal(EventSeverity.Warning, evt.Severity);
        Assert.Equal(_clock.UtcNow, evt.OccurredAt);
        Assert.Equal(600, ((System.Text.Json.JsonElement)Create().GetUnacked()[0].Details["used_mb"]!).GetInt32());
    }

    [Fact]
    public void Events_are_persisted_and_reloaded_with_stable_ids()
    {
        EventStore store = Create();
        EngineEvent first = store.Append("a", EventSeverity.Info);
        EngineEvent second = store.Append("b", EventSeverity.Critical);

        EventStore reloaded = Create();
        IReadOnlyList<EngineEvent> events = reloaded.GetUnacked();
        Assert.Equal(new[] { first.Id, second.Id }, events.Select(e => e.Id).ToArray());
        Assert.Equal(EventSeverity.Critical, events[1].Severity);
    }

    [Fact]
    public void Unacknowledged_events_are_capped_at_100_and_delivered_oldest_first()
    {
        EventStore store = Create();
        var ids = Enumerable.Range(0, 130).Select(i => store.Append("e" + i, EventSeverity.Info).Id).ToList();

        IReadOnlyList<EngineEvent> batch = store.GetUnacked();
        Assert.Equal(100, batch.Count);
        Assert.Equal(ids.Take(100), batch.Select(e => e.Id));

        store.Ack(batch.Select(e => e.Id));
        IReadOnlyList<EngineEvent> rest = store.GetUnacked();
        Assert.Equal(30, rest.Count);
        Assert.Equal(ids.Skip(100), rest.Select(e => e.Id));
    }

    [Fact]
    public void An_acknowledged_event_is_no_longer_delivered_and_the_ack_survives_a_restart()
    {
        EventStore store = Create();
        EngineEvent a = store.Append("a", EventSeverity.Info);
        EngineEvent b = store.Append("b", EventSeverity.Info);

        Assert.Equal(1, store.Ack([a.Id]));
        Assert.Equal(new[] { b.Id }, store.GetUnacked().Select(e => e.Id).ToArray());
        Assert.True(store.IsAcked(a.Id));

        Assert.Equal(new[] { b.Id }, Create().GetUnacked().Select(e => e.Id).ToArray());
    }

    [Fact]
    public void Acknowledging_is_idempotent_and_ignores_unknown_ids()
    {
        EventStore store = Create();
        EngineEvent a = store.Append("a", EventSeverity.Info);

        Assert.Equal(1, store.Ack([a.Id]));
        Assert.Equal(0, store.Ack([a.Id]));
        Assert.Equal(0, store.Ack([Guid.NewGuid().ToString(), "", "not-an-id"]));
        Assert.Empty(store.GetUnacked());
        Assert.Equal(0, store.UnackedCount);
    }

    [Fact]
    public void Acknowledged_events_stay_in_the_history()
    {
        EventStore store = Create();
        EngineEvent a = store.Append("a", EventSeverity.Info);
        store.Ack([a.Id]);

        Assert.Single(store.GetRecent(10, includeAcked: true));
        Assert.Empty(store.GetRecent(10, includeAcked: false));
    }

    [Fact]
    public void A_torn_last_line_is_ignored_and_the_next_append_starts_on_a_new_line()
    {
        EventStore store = Create();
        EngineEvent first = store.Append("first", EventSeverity.Info);

        // Power loss in the middle of an append: half a JSON line without a newline.
        File.AppendAllText(store.EventsPath, "{\"id\":\"half\",\"type\":\"tor");

        EventStore reloaded = Create();
        Assert.Equal(new[] { first.Id }, reloaded.GetUnacked().Select(e => e.Id).ToArray());

        EngineEvent next = reloaded.Append("next", EventSeverity.Warning);
        EventStore again = Create();
        Assert.Equal(new[] { first.Id, next.Id }, again.GetUnacked().Select(e => e.Id).ToArray());
    }

    [Fact]
    public void Oversized_details_are_truncated_and_marked()
    {
        EventStore store = Create();
        EngineEvent evt = store.Append("big", EventSeverity.Info, new Dictionary<string, object?> { ["blob"] = new string('x', 20_000) });

        Assert.True((bool)evt.Details["truncated"]!);
        Assert.True(new FileInfo(store.EventsPath).Length < 8_000);
    }

    [Fact]
    public void The_events_file_is_append_only()
    {
        EventStore store = Create();
        store.Append("a", EventSeverity.Info);
        long before = new FileInfo(store.EventsPath).Length;
        string head = File.ReadAllText(store.EventsPath);

        store.Append("b", EventSeverity.Info);
        store.Ack(store.GetUnacked().Select(e => e.Id));

        Assert.True(new FileInfo(store.EventsPath).Length > before);
        Assert.StartsWith(head, File.ReadAllText(store.EventsPath), StringComparison.Ordinal);
    }

    [Fact]
    public void The_serialised_event_matches_the_report_event_shape()
    {
        EventStore store = Create();
        store.Append("maintenance_deadline_enforced", EventSeverity.Warning, new Dictionary<string, object?> { ["maintenance_id"] = "m1" });

        using var doc = System.Text.Json.JsonDocument.Parse(File.ReadAllLines(store.EventsPath)[0]);
        var keys = doc.RootElement.EnumerateObject().Select(p => p.Name).OrderBy(n => n).ToArray();
        Assert.Equal(new[] { "details", "id", "occurred_at", "severity", "type" }, keys);
        Assert.Equal("warning", doc.RootElement.GetProperty("severity").GetString());
        Assert.EndsWith("Z", doc.RootElement.GetProperty("occurred_at").GetString());
    }
}
