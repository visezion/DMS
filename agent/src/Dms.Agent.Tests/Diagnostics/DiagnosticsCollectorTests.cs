using System.Text.Json;
using Dms.Agent.Core.Diagnostics;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.Diagnostics;

public sealed class DiagnosticsCollectorTests
{
    private static readonly DateTimeOffset Now = new(2026, 12, 14, 21, 0, 0, TimeSpan.Zero);
    private static readonly DiagnosticsRequest AllRequest = new(new HashSet<string>(DiagnosticsSections.All), 24);

    private sealed class FakeReboot(bool wu = false, bool cbs = false, bool rename = false, bool throwOnRename = false) : IRebootSignals
    {
        public bool ComponentServicingRebootPending() => cbs;

        public bool WindowsUpdateRebootRequired() => wu;

        public bool PendingFileRenameOperations() => throwOnRename ? throw new UnauthorizedAccessException("no") : rename;
    }

    private sealed class FakeEvents(Func<string, IReadOnlyCollection<int>, IReadOnlyList<RawEvent>> read) : IEventLogSource
    {
        public List<(string Log, int[] Levels, DateTimeOffset Since, int MaxScan)> Calls { get; } = [];

        public IReadOnlyList<RawEvent> Read(string log, IReadOnlyCollection<int> levels, DateTimeOffset since, int maxScan, CancellationToken cancellationToken)
        {
            Calls.Add((log, levels.ToArray(), since, maxScan));
            return read(log, levels);
        }
    }

    private sealed class FakeProbe(bool dns = true, bool tcp = true) : INetworkProbe
    {
        public List<string> Calls { get; } = [];

        public Task<(bool Ok, long Milliseconds)> ResolveAsync(string host, TimeSpan timeout, CancellationToken cancellationToken)
        {
            Calls.Add($"dns {host} {timeout.TotalSeconds}");
            return Task.FromResult((dns, 3L));
        }

        public Task<(bool Ok, long Milliseconds)> ConnectAsync(string host, int port, TimeSpan timeout, CancellationToken cancellationToken)
        {
            Calls.Add($"tcp {host}:{port} {timeout.TotalSeconds}");
            return Task.FromResult((tcp, 5L));
        }
    }

    private static T Collect<T>(IDiagnosticsSection section, DiagnosticsRequest? request = null) where T : class =>
        Assert.IsType<T>(section.CollectAsync(request ?? AllRequest, CancellationToken.None).GetAwaiter().GetResult());

    [Fact]
    public void Agent_section_reports_version_start_outbox_and_bypass()
    {
        var map = Collect<Dictionary<string, object?>>(new AgentSection(() => new AgentFacts("1.14.0", Now.AddHours(-2), 3, true)));
        Assert.Equal("1.14.0", map["version"]);
        Assert.Equal("2026-12-14T19:00:00Z", map["service_started_at"]);
        Assert.Equal(3, map["outbox_pending"]);
        Assert.Equal(true, map["signature_bypass"]);
    }

    [Fact]
    public void Os_section_reports_all_three_reboot_reasons_in_contract_names()
    {
        var map = Collect<Dictionary<string, object?>>(new OsSection(() => new OsFacts("Windows 11 Pro", "26100", Now.AddHours(-5.2)), new FakeReboot(true, true, true), () => Now));
        Assert.Equal("Windows 11 Pro", map["caption"]);
        Assert.Equal("26100", map["build"]);
        Assert.Equal(5.2, map["uptime_hours"]);
        Assert.Equal(true, map["pending_reboot"]);
        Assert.Equal(new[] { "windows_update", "component_servicing", "file_rename" }, (List<string>)map["pending_reboot_reasons"]!);
        Assert.Equal("2026-12-14T15:48:00Z", map["last_boot_at"]);
    }

    [Fact]
    public void Os_section_without_signals_is_not_pending_and_never_names_files()
    {
        var map = Collect<Dictionary<string, object?>>(new OsSection(() => new OsFacts("W", "1", Now.AddHours(-1)), new FakeReboot(), () => Now));
        Assert.Equal(false, map["pending_reboot"]);
        Assert.Empty((List<string>)map["pending_reboot_reasons"]!);
    }

    [Fact]
    public void An_unreadable_reboot_signal_does_not_hide_the_others()
    {
        var map = Collect<Dictionary<string, object?>>(new OsSection(() => new OsFacts("W", "1", Now), new FakeReboot(wu: true, throwOnRename: true), () => Now));
        Assert.Equal(new[] { "windows_update" }, (List<string>)map["pending_reboot_reasons"]!);
    }

    [Fact]
    public void Disks_section_uses_contract_names()
    {
        var list = Collect<List<Dictionary<string, object?>>>(new DisksSection(() => [new DiskFacts("C:", 500, 200)]));
        Assert.Equal("C:", list[0]["drive"]);
        Assert.Equal(500L, list[0]["total_bytes"]);
        Assert.Equal(200L, list[0]["free_bytes"]);
    }

    [Fact]
    public void Services_section_keeps_only_the_wanted_ones()
    {
        ServiceFacts[] all =
        [
            new("Spooler", "Print Spooler", "running", "automatic"),
            new("wuauserv", "Windows Update", "stopped", "manual"),
            new("DMSAgent", "DMS Agent", "running", "automatic"),
            new("DmsFreeze", "DMS Freeze", "running", "automatic"),
            new("DmsSomethingNew", "x", "running", "manual"),
            new("Fax", "Fax", "stopped", "manual"),
            new("BITS", "BITS", "running", "manual"),
        ];
        var list = Collect<List<Dictionary<string, object?>>>(new ServicesSection(() => all));
        string[] names = list.Select(m => (string)m["name"]!).ToArray();
        Assert.DoesNotContain("Fax", names);
        Assert.Contains("DMSAgent", names);
        Assert.Contains("DmsSomethingNew", names);
        Assert.Contains("Spooler", names);
        Assert.Equal(6, names.Length);
        Dictionary<string, object?> spooler = list.Single(m => (string)m["name"]! == "Spooler");
        Assert.Equal(new[] { "name", "display_name", "status", "start_type" }, spooler.Keys.ToArray());
    }

    [Theory]
    [InlineData("https://dms.example.org", "dms.example.org", 443)]
    [InlineData("http://10.1.2.3:8080/api/v1/", "10.1.2.3", 8080)]
    [InlineData("https://dms.example.org:8443/api", "dms.example.org", 8443)]
    [InlineData("http://lab-server/api", "lab-server", 80)]
    public void Network_section_probes_the_host_and_port_of_the_configured_url_with_3_second_timeouts(string url, string host, int port)
    {
        var probe = new FakeProbe();
        var map = Collect<Dictionary<string, object?>>(new NetworkSection(() => url, probe));
        Assert.Equal(host, map["server_host"]);
        Assert.Equal(true, map["dns_ok"]);
        Assert.Equal(3L, map["dns_ms"]);
        Assert.Equal(true, map["tcp_ok"]);
        Assert.Equal(5L, map["tcp_ms"]);
        Assert.Equal([$"dns {host} 3", $"tcp {host}:{port} 3"], probe.Calls);
    }

    [Fact]
    public void Network_section_skips_tcp_when_dns_fails()
    {
        var probe = new FakeProbe(dns: false);
        var map = Collect<Dictionary<string, object?>>(new NetworkSection(() => "https://dms.example.org", probe));
        Assert.Equal(false, map["dns_ok"]);
        Assert.Equal(false, map["tcp_ok"]);
        Assert.Single(probe.Calls);
    }

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    [InlineData("not a url")]
    public void Network_section_fails_clearly_without_a_server_url(string? url)
    {
        Assert.Throws<InvalidOperationException>(() => new NetworkSection(() => url, new FakeProbe()).CollectAsync(AllRequest, CancellationToken.None).GetAwaiter().GetResult());
    }

    [Fact]
    public void Events_section_groups_by_log_source_and_id_orders_by_count_and_limits_to_40()
    {
        var events = new List<RawEvent>();
        for (int i = 0; i < 4; i++)
        {
            events.Add(new RawEvent("Application", "SideBySide", 33, 2, Now.AddMinutes(-i), i == 0 ? null : "Activation context generation failed"));
        }

        events.Add(new RawEvent("System", "Disk", 7, 1, Now.AddMinutes(-9), "bad block"));
        for (int id = 1000; id < 1060; id++)
        {
            events.Add(new RawEvent("System", "Noise", id, 2, Now.AddMinutes(-id), "n"));
        }

        var source = new FakeEvents((log, _) => events.Where(e => e.Log == log).ToList());
        var list = Collect<List<Dictionary<string, object?>>>(new EventsSection(source, () => Now), new DiagnosticsRequest(new HashSet<string> { "events" }, 6));

        Assert.Equal(40, list.Count);
        Dictionary<string, object?> top = list[0];
        Assert.Equal("Application", top["log"]);
        Assert.Equal("SideBySide", top["source"]);
        Assert.Equal(33, top["event_id"]);
        Assert.Equal("error", top["level"]);
        Assert.Equal(4, top["count"]);
        Assert.Equal("2026-12-14T21:00:00Z", top["last_at"]);
        Assert.Equal("Activation context generation failed", top["message"]); // first group message that exists, the newest record had none
        Assert.Equal(new[] { "log", "source", "event_id", "level", "count", "last_at", "message" }, top.Keys.ToArray());
    }

    [Fact]
    public void Events_section_asks_for_critical_and_error_only_within_the_hours_and_bounded_scan()
    {
        var source = new FakeEvents((_, _) => []);
        Collect<List<Dictionary<string, object?>>>(new EventsSection(source, () => Now), new DiagnosticsRequest(new HashSet<string> { "events" }, 6));
        Assert.Equal(["System", "Application"], source.Calls.Select(c => c.Log).ToArray());
        Assert.All(source.Calls, c =>
        {
            Assert.Equal([1, 2], c.Levels);
            Assert.Equal(Now.AddHours(-6), c.Since);
            Assert.Equal(5000, c.MaxScan);
        });
    }

    [Fact]
    public void Events_section_marks_critical_groups_and_redacts_and_truncates_messages()
    {
        string message = "Service failed with password=Hunter2 " + new string('x', 600);
        var source = new FakeEvents((log, _) => log == "System" ? [new RawEvent("System", "Service Control Manager", 7000, 1, Now, message)] : []);
        var list = Collect<List<Dictionary<string, object?>>>(new EventsSection(source, () => Now));
        Assert.Equal("critical", list[0]["level"]);
        var text = (string)list[0]["message"]!;
        Assert.True(text.Length <= 300);
        Assert.DoesNotContain("Hunter2", text);
    }

    [Fact]
    public void Events_section_survives_one_unreadable_log_but_fails_when_none_can_be_read()
    {
        var partial = new FakeEvents((log, _) => log == "System" ? throw new UnauthorizedAccessException("denied") : [new RawEvent("Application", "A", 1, 2, Now, "m")]);
        Assert.Single(Collect<List<Dictionary<string, object?>>>(new EventsSection(partial, () => Now)));

        var none = new FakeEvents((_, _) => throw new InvalidOperationException("no logs"));
        Assert.Throws<InvalidOperationException>(() => new EventsSection(none, () => Now).CollectAsync(AllRequest, CancellationToken.None).GetAwaiter().GetResult());
    }

    [Fact]
    public void Agent_log_keeps_the_last_50_agent_warnings_and_errors_only()
    {
        var events = new List<RawEvent>();
        for (int i = 0; i < 80; i++)
        {
            events.Add(new RawEvent("Application", ".NET Runtime", 1000 + i, i % 2 == 0 ? 2 : 3, Now.AddMinutes(-i), "Dms.Agent.Service line " + i));
        }

        events.Add(new RawEvent("Application", "Contoso Backup", 1, 2, Now, "not ours"));
        var source = new FakeEvents((_, _) => events);
        var list = Collect<List<Dictionary<string, object?>>>(new AgentLogSection(source, () => Now));
        Assert.Equal(50, list.Count);
        Assert.Equal("Dms.Agent.Service line 0", list[0]["message"]);
        Assert.Equal("error", list[0]["level"]);
        Assert.Equal("warning", list[1]["level"]);
        Assert.DoesNotContain(list, m => (string)m["message"]! == "not ours");
        Assert.Equal(new[] { "at", "level", "message" }, list[0].Keys.ToArray());
        Assert.Equal([1, 2, 3], source.Calls[0].Levels);
    }

    [Fact]
    public void Last_boot_uses_the_wmi_value_and_falls_back_to_the_tick_count()
    {
        DateTimeOffset real = Now.AddDays(-2);
        Assert.Equal(real, WindowsDiagnosticsFacts.ReadLastBoot(TimeSpan.FromSeconds(2), () => real, Now));

        // The fallback reads the tick count itself a moment later than this test does, so compare with a tolerance.
        DateTimeOffset tick = Now - TimeSpan.FromMilliseconds(Environment.TickCount64);
        AssertNear(tick, WindowsDiagnosticsFacts.ReadLastBoot(TimeSpan.FromSeconds(2), () => null, Now));
        AssertNear(tick, WindowsDiagnosticsFacts.ReadLastBoot(TimeSpan.FromSeconds(2), () => throw new InvalidOperationException("wmi"), Now));
        AssertNear(tick, WindowsDiagnosticsFacts.ReadLastBoot(TimeSpan.FromSeconds(2), () => Now.AddDays(1), Now)); // a boot in the future is rejected

        var watch = System.Diagnostics.Stopwatch.StartNew();
        DateTimeOffset slow = WindowsDiagnosticsFacts.ReadLastBoot(TimeSpan.FromMilliseconds(100), () => { Thread.Sleep(3000); return real; }, Now);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(2));
        AssertNear(tick, slow);
    }

    private static void AssertNear(DateTimeOffset expected, DateTimeOffset actual)
    {
        Assert.True((expected - actual).Duration() < TimeSpan.FromSeconds(5), $"expected about {expected:O}, got {actual:O}");
    }

    [Fact]
    public void The_real_os_facts_report_a_boot_time_in_the_past()
    {
        OsFacts facts = WindowsDiagnosticsFacts.ReadOs();
        Assert.True(facts.LastBootAt < DateTimeOffset.UtcNow);
    }

    [Fact]
    public void Agent_log_takes_dotnet_runtime_events_only_when_they_mention_the_agent()
    {
        var source = new FakeEvents((_, _) =>
        [
            new RawEvent("Application", ".NET Runtime", 1026, 2, Now, "Application: Contoso.Billing.exe Unhandled Exception"),
            new RawEvent("Application", ".NET Runtime", 1026, 2, Now.AddMinutes(-1), "Application: Dms.Agent.Service.exe Unhandled Exception"),
            new RawEvent("Application", ".NET Runtime", 1026, 2, Now.AddMinutes(-2), "at Dms.Agent.Core.Foo()"),
        ]);
        var list = Collect<List<Dictionary<string, object?>>>(new AgentLogSection(source, () => Now));
        Assert.Equal(2, list.Count);
        Assert.DoesNotContain(list, m => ((string)m["message"]!).Contains("Contoso"));
    }

    [Fact]
    public void Event_and_agent_log_messages_hide_profile_names_and_sids()
    {
        const string Text = @"Failed in C:\Users\Ayse Kaya\AppData\x for S-1-5-21-1111-2222-3333-1001. Account Name: akaya";
        var source = new FakeEvents((_, _) => [new RawEvent("Application", "DMSAgent", 1, 2, Now, Text)]);
        var agent = (string)Collect<List<Dictionary<string, object?>>>(new AgentLogSection(source, () => Now))[0]["message"]!;
        var events = (string)Collect<List<Dictionary<string, object?>>>(new EventsSection(source, () => Now))[0]["message"]!;
        foreach (string text in new[] { agent, events })
        {
            Assert.DoesNotContain("Kaya", text);
            Assert.DoesNotContain("S-1-5-21", text);
            Assert.DoesNotContain("akaya", text);
            Assert.Contains(@"C:\Users\<user>\AppData", text);
        }
    }

    [Fact]
    public void Agent_log_redacts_messages()
    {
        var source = new FakeEvents((_, _) => [new RawEvent("Application", "DMSAgent", 1, 2, Now, "Request failed: Authorization: Bearer abcdef123456 token=zzz")]);
        var list = Collect<List<Dictionary<string, object?>>>(new AgentLogSection(source, () => Now));
        var text = (string)list[0]["message"]!;
        Assert.DoesNotContain("abcdef123456", text);
        Assert.DoesNotContain("zzz", text);
    }

    [Fact]
    public async Task Protection_section_passes_the_status_through_and_may_be_null()
    {
        var withStatus = new ProtectionSection(_ => Task.FromResult<object?>(new Dictionary<string, object?> { ["state"] = "protected" }));
        Assert.NotNull(await withStatus.CollectAsync(AllRequest, CancellationToken.None));
        var none = new ProtectionSection(_ => Task.FromResult<object?>(null));
        Assert.Null(await none.CollectAsync(AllRequest, CancellationToken.None));
    }

    [Fact]
    public void Printing_summary_has_counts_only()
    {
        Dictionary<string, object?> map = PrintingSection.Summarize([("smb", true), ("smb", false), ("tcp", true)], true, 2, true);
        Assert.Equal(3, map["managed_printers"]);
        Assert.Equal(1, map["settings_not_kept"]);
        Assert.Equal(true, map["default_printer_managed"]);
        Assert.Equal(2, map["papercut_keys"]);
        Assert.Equal(true, map["desired_state_present"]);
        var kinds = (Dictionary<string, object?>)map["by_kind"]!;
        Assert.Equal(2, kinds["smb"]);
        Assert.Equal(1, kinds["tcp"]);
    }

    [Fact]
    public void Printing_section_without_a_ledger_is_null()
    {
        Assert.Null(new PrintingSection(() => null).CollectAsync(AllRequest, CancellationToken.None).GetAwaiter().GetResult());
    }

    // ---- handler ----

    private sealed class StubSection(string name, Func<DiagnosticsRequest, CancellationToken, Task<object?>> run, TimeSpan? budget = null) : IDiagnosticsSection
    {
        public string Name => name;

        public TimeSpan Budget => budget ?? TimeSpan.FromSeconds(5);

        public Task<object?> CollectAsync(DiagnosticsRequest request, CancellationToken cancellationToken) => run(request, cancellationToken);
    }

    private static CommandEnvelopeDto Envelope(Dictionary<string, object?>? payload) =>
        new() { Type = CollectDiagnosticsHandler.Type, CommandId = "c1", Payload = payload ?? [] };

    private static Dictionary<string, object?> AsMap(object? result) => Assert.IsType<Dictionary<string, object?>>(result);

    [Fact]
    public async Task Handler_returns_success_with_schema_collected_at_and_only_the_asked_sections()
    {
        var handler = new CollectDiagnosticsHandler(
            [new StubSection("agent", (_, _) => Task.FromResult<object?>("A")), new StubSection("os", (_, _) => Task.FromResult<object?>("O"))],
            () => Now);
        var (status, exit, result) = await handler.ExecuteAsync(Envelope(new Dictionary<string, object?> { ["sections"] = new[] { "os" } }), CancellationToken.None);
        Assert.Equal("success", status);
        Assert.Equal(0, exit);
        Dictionary<string, object?> map = AsMap(result);
        Assert.Equal("dms.diagnostics.v1", map["schema"]);
        Assert.Equal("2026-12-14T21:00:00Z", map["collected_at"]);
        Assert.Equal("O", map["os"]);
        Assert.False(map.ContainsKey("agent"));
        Assert.Empty((List<Dictionary<string, object?>>)map["errors"]!);
    }

    [Fact]
    public async Task Handler_with_no_payload_collects_every_section()
    {
        var sections = DiagnosticsSections.All.Select(n => (IDiagnosticsSection)new StubSection(n, (_, _) => Task.FromResult<object?>(n))).ToList();
        var (_, _, result) = await new CollectDiagnosticsHandler(sections, () => Now).ExecuteAsync(Envelope(null), CancellationToken.None);
        Dictionary<string, object?> map = AsMap(result);
        foreach (string name in DiagnosticsSections.All)
        {
            Assert.Equal(name, map[name]);
        }
    }

    [Fact]
    public async Task A_failing_section_is_listed_in_errors_and_the_job_still_succeeds()
    {
        var handler = new CollectDiagnosticsHandler(
        [
            new StubSection("agent", (_, _) => throw new InvalidOperationException("boom password=abc")),
            new StubSection("os", (_, _) => Task.FromResult<object?>("O")),
        ], () => Now);
        var (status, _, result) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        Assert.Equal("success", status);
        Dictionary<string, object?> map = AsMap(result);
        Assert.Equal("O", map["os"]);
        Assert.False(map.ContainsKey("agent"));
        var errors = (List<Dictionary<string, object?>>)map["errors"]!;
        Assert.Equal("agent", errors.Single()["section"]);
        var message = (string)errors.Single()["message"]!;
        Assert.DoesNotContain("abc", message);
        Assert.Equal(new[] { "section", "message" }, errors.Single().Keys.ToArray());
    }

    [Fact]
    public async Task A_section_that_hangs_is_stopped_at_its_budget_and_the_next_one_runs()
    {
        var handler = new CollectDiagnosticsHandler(
        [
            new StubSection("agent", async (_, _) => { await Task.Delay(TimeSpan.FromSeconds(30)); return "late"; }, TimeSpan.FromMilliseconds(200)),
            new StubSection("os", (_, _) => Task.FromResult<object?>("O")),
        ], () => Now);
        var watch = System.Diagnostics.Stopwatch.StartNew();
        var (_, _, result) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(5));
        Dictionary<string, object?> map = AsMap(result);
        Assert.Equal("O", map["os"]);
        Assert.Equal("agent", ((List<Dictionary<string, object?>>)map["errors"]!).Single()["section"]);
    }

    [Fact]
    public async Task A_section_that_blocks_its_thread_cannot_hold_the_job_back()
    {
        var handler = new CollectDiagnosticsHandler(
            [new StubSection("agent", (_, _) => { Thread.Sleep(3000); return Task.FromResult<object?>("x"); }, TimeSpan.FromMilliseconds(200))],
            () => Now);
        var watch = System.Diagnostics.Stopwatch.StartNew();
        var (status, _, _) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        Assert.Equal("success", status);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(2.5));
    }

    [Fact]
    public async Task The_total_budget_skips_the_remaining_sections()
    {
        var handler = new CollectDiagnosticsHandler(
        [
            // Ignores its token on purpose, like a collector stuck in a Windows call: only the job limit can end it.
            new StubSection("agent", async (_, _) => { await Task.Delay(TimeSpan.FromSeconds(10)); return "x"; }, TimeSpan.FromSeconds(10)),
            new StubSection("os", (_, _) => Task.FromResult<object?>("O")),
            new StubSection("disks", (_, _) => Task.FromResult<object?>("D")),
        ], () => Now, TimeSpan.FromMilliseconds(300));
        var watch = System.Diagnostics.Stopwatch.StartNew();
        var (status, _, result) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        Assert.Equal("success", status);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(3));
        var errors = (List<Dictionary<string, object?>>)AsMap(result)["errors"]!;
        Assert.Equal(3, errors.Count);
    }

    [Fact]
    public async Task Cancelling_the_job_cancels_it()
    {
        using var cts = new CancellationTokenSource();
        cts.Cancel();
        var handler = new CollectDiagnosticsHandler([new StubSection("agent", (_, _) => Task.FromResult<object?>("x"))], () => Now);
        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => handler.ExecuteAsync(Envelope(null), cts.Token));
    }

    [Fact]
    public async Task The_sections_receive_the_request()
    {
        DiagnosticsRequest? seen = null;
        var handler = new CollectDiagnosticsHandler([new StubSection("events", (r, _) => { seen = r; return Task.FromResult<object?>(null); })], () => Now);
        await handler.ExecuteAsync(Envelope(new Dictionary<string, object?> { ["event_hours"] = 6 }), CancellationToken.None);
        Assert.Equal(6, seen!.EventHours);
    }

    // ---- payload parsing ----

    [Fact]
    public void Defaults_are_all_sections_and_24_hours()
    {
        DiagnosticsRequest request = CollectDiagnosticsHandler.ParseRequest(null);
        Assert.Equal(24, request.EventHours);
        Assert.Equal(DiagnosticsSections.All.OrderBy(s => s), request.Sections.OrderBy(s => s));
    }

    [Theory]
    [InlineData(0, 1)]
    [InlineData(-5, 1)]
    [InlineData(1, 1)]
    [InlineData(24, 24)]
    [InlineData(168, 168)]
    [InlineData(169, 168)]
    [InlineData(100000, 168)]
    public void Event_hours_are_clamped_to_1_through_168(int given, int expected)
    {
        Assert.Equal(expected, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["event_hours"] = given }).EventHours);
    }

    [Theory]
    [InlineData("abc")]
    [InlineData(true)]
    public void Event_hours_of_the_wrong_type_fall_back_to_24(object given)
    {
        Assert.Equal(24, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["event_hours"] = given }).EventHours);
    }

    [Fact]
    public void Event_hours_may_arrive_as_a_decimal_or_a_string_number()
    {
        Assert.Equal(12, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["event_hours"] = 12.9 }).EventHours);
        Assert.Equal(48, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["event_hours"] = "48" }).EventHours);
        Assert.Equal(168, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["event_hours"] = "9000" }).EventHours);
    }

    [Fact]
    public void Unknown_and_malformed_section_names_are_ignored()
    {
        var payload = new Dictionary<string, object?> { ["sections"] = new object?[] { "os", "bogus", 5, null, "DISKS", " events ", new { a = 1 } } };
        DiagnosticsRequest request = CollectDiagnosticsHandler.ParseRequest(payload);
        Assert.Equal(new[] { "disks", "events", "os" }, request.Sections.OrderBy(s => s));
    }

    [Theory]
    [InlineData("os")]
    [InlineData(5)]
    public void A_sections_value_that_is_not_a_list_means_all(object given)
    {
        DiagnosticsRequest request = CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["sections"] = given });
        Assert.Equal(DiagnosticsSections.All.Count, request.Sections.Count);
    }

    [Fact]
    public void A_list_with_no_valid_name_or_an_empty_list_means_all()
    {
        Assert.Equal(DiagnosticsSections.All.Count, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["sections"] = new[] { "x", "y" } }).Sections.Count);
        Assert.Equal(DiagnosticsSections.All.Count, CollectDiagnosticsHandler.ParseRequest(new Dictionary<string, object?> { ["sections"] = Array.Empty<string>() }).Sections.Count);
    }

    [Fact]
    public void Payload_values_that_arrive_as_json_elements_are_read_too()
    {
        using JsonDocument document = JsonDocument.Parse("""{"sections":["network","os"],"event_hours":72}""");
        var payload = document.RootElement.EnumerateObject().ToDictionary(p => p.Name, p => (object?)p.Value.Clone());
        DiagnosticsRequest request = CollectDiagnosticsHandler.ParseRequest(payload);
        Assert.Equal(72, request.EventHours);
        Assert.Equal(new[] { "network", "os" }, request.Sections.OrderBy(s => s));
    }

    // ---- wire shape ----

    [Fact]
    public async Task The_serialized_result_has_exactly_the_contract_field_names()
    {
        var handler = new CollectDiagnosticsHandler(
        [
            new AgentSection(() => new AgentFacts("1.14.0", Now, 0, false)),
            new OsSection(() => new OsFacts("Windows 11 Pro", "26100", Now.AddHours(-1)), new FakeReboot(true), () => Now),
            new DisksSection(() => [new DiskFacts("C:", 1, 1)]),
            new ServicesSection(() => [new ServiceFacts("Spooler", "Print Spooler", "running", "automatic")]),
            new NetworkSection(() => "https://dms.example.org", new FakeProbe()),
            new EventsSection(new FakeEvents((_, _) => [new RawEvent("System", "S", 1, 2, Now, "m")]), () => Now),
            new AgentLogSection(new FakeEvents((_, _) => [new RawEvent("Application", ".NET Runtime", 1, 3, Now, "Dms.Agent.Service m")]), () => Now),
            new ProtectionSection(_ => Task.FromResult<object?>(null)),
            new PrintingSection(() => null),
        ], () => Now);
        var (_, _, result) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        using JsonDocument json = JsonDocument.Parse(JsonSerializer.Serialize(result));
        JsonElement root = json.RootElement;

        Assert.Equal(
            new[] { "schema", "collected_at", "agent", "os", "disks", "services", "network", "events", "agent_log", "protection", "printing", "errors" },
            root.EnumerateObject().Select(p => p.Name).ToArray());
        Assert.Equal(new[] { "version", "service_started_at", "outbox_pending", "signature_bypass" }, Names(root.GetProperty("agent")));
        Assert.Equal(new[] { "caption", "build", "last_boot_at", "uptime_hours", "pending_reboot", "pending_reboot_reasons" }, Names(root.GetProperty("os")));
        Assert.Equal(new[] { "drive", "total_bytes", "free_bytes" }, Names(root.GetProperty("disks")[0]));
        Assert.Equal(new[] { "name", "display_name", "status", "start_type" }, Names(root.GetProperty("services")[0]));
        Assert.Equal(new[] { "server_host", "dns_ok", "dns_ms", "tcp_ok", "tcp_ms" }, Names(root.GetProperty("network")));
        Assert.Equal(new[] { "log", "source", "event_id", "level", "count", "last_at", "message" }, Names(root.GetProperty("events")[0]));
        Assert.Equal(new[] { "at", "level", "message" }, Names(root.GetProperty("agent_log")[0]));
        Assert.Equal(JsonValueKind.Null, root.GetProperty("protection").ValueKind);
        Assert.Equal(JsonValueKind.Null, root.GetProperty("printing").ValueKind);
        Assert.Equal(JsonValueKind.Array, root.GetProperty("errors").ValueKind);
        Assert.Equal(JsonValueKind.True, root.GetProperty("os").GetProperty("pending_reboot").ValueKind);
    }

    private static string[] Names(JsonElement element) => element.EnumerateObject().Select(p => p.Name).ToArray();

    [Fact]
    public void The_handler_is_a_plain_read_only_job_type()
    {
        var handler = new CollectDiagnosticsHandler([]);
        Assert.Equal("collect_diagnostics", handler.JobType);
        Assert.False(Dms.Agent.Core.Protection.ProtectionJobTypes.IsProtectionJob(handler.JobType));
        Assert.DoesNotContain("collect_diagnostics", Dms.Agent.Core.Protection.ProtectionJobTypes.MaintenanceTaskTypes);
    }

    [Fact]
    public void The_job_processor_registers_collect_diagnostics_with_a_short_time_limit()
    {
        using var h = new Dms.Agent.Tests.Protection.NativeHarness();
        var processor = new Dms.Agent.Core.Jobs.JobProcessor(new Dms.Agent.Tests.Protection.FakeJobApi(), new Dms.Agent.Core.Jobs.JobProcessorOptions { Runtime = h.Env.Runtime });
        Assert.True(processor.Handlers.ContainsKey("collect_diagnostics"));
        Assert.IsType<CollectDiagnosticsHandler>(processor.Handlers["collect_diagnostics"]);
        Assert.True(Dms.Agent.Core.Jobs.JobProcessor.DefaultJobTimeout("collect_diagnostics") <= TimeSpan.FromMinutes(2));
    }

    [Fact]
    public async Task The_real_sources_collect_on_this_pc_within_the_time_limit()
    {
        var handlers = DiagnosticsHandlers.Create(() => "https://localhost:9", null, () => false, _ => Task.FromResult<object?>(null), null);
        var handler = (CollectDiagnosticsHandler)handlers.Single();
        var watch = System.Diagnostics.Stopwatch.StartNew();
        var (status, _, result) = await handler.ExecuteAsync(Envelope(null), CancellationToken.None);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(60), watch.Elapsed.ToString());
        Assert.Equal("success", status);
        Dictionary<string, object?> map = AsMap(result);
        var errors = (List<Dictionary<string, object?>>)map["errors"]!;
        Assert.True(errors.Count == 0, string.Join("; ", errors.Select(e => e["section"] + ": " + e["message"])));
        var os = (Dictionary<string, object?>)map["os"]!;
        Assert.StartsWith("Windows", (string)os["caption"]!);
        Assert.NotEmpty((List<Dictionary<string, object?>>)map["disks"]!);
        Assert.Equal("localhost", ((Dictionary<string, object?>)map["network"]!)["server_host"]);
        Assert.Contains((List<Dictionary<string, object?>>)map["services"]!, m => (string)m["name"]! == "Spooler" || (string)m["name"]! == "Dnscache");
        _ = JsonSerializer.Serialize(result);
        Console.WriteLine("diag-ms=" + watch.ElapsedMilliseconds + " events=" + ((List<Dictionary<string, object?>>)map["events"]!).Count + " agent_log=" + ((List<Dictionary<string, object?>>)map["agent_log"]!).Count + " reboot=" + os["pending_reboot"]);
    }
}
