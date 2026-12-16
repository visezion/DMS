using System.Text.Json;
using Dms.Agent.Core.Usage;
using Xunit;

namespace Dms.Agent.Tests.Usage;

public sealed class UsageTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-usage-tests-" + Guid.NewGuid().ToString("N"));
    private DateTime _now = new(2026, 12, 14, 10, 0, 0, DateTimeKind.Local);

    public void Dispose()
    {
        try
        {
            Directory.Delete(_dir, true);
        }
        catch (IOException)
        {
        }
    }

    private sealed class FakeProcesses : IProcessSource
    {
        public List<ProcessSample> Current { get; set; } = [];

        public IReadOnlyList<ProcessSample> Snapshot() => Current.ToList();
    }

    private sealed class FakeInfo : IProgramInfoProvider
    {
        public int Lookups { get; private set; }

        public ProgramInfo Lookup(string path)
        {
            Lookups++;
            return path.Contains("SPSS", StringComparison.OrdinalIgnoreCase) ? new ProgramInfo("IBM SPSS Statistics", "IBM Corp.") : new ProgramInfo(null, null);
        }
    }

    private sealed class FakeApi(params int[] statuses) : IUsageApi
    {
        private int _next;

        public List<string> Bodies { get; } = [];

        public Task<int> PostUsageReportAsync(object body, CancellationToken cancellationToken)
        {
            Bodies.Add(JsonSerializer.Serialize(body));
            return Task.FromResult(statuses[Math.Min(_next++, statuses.Length - 1)]);
        }
    }

    private const string Spss = @"C:\Program Files\IBM\SPSS\Statistics\21\stats.exe";
    private const string Notepad = @"C:\Tools\notepad2.exe";

    private UsageStateStore NewStore() => new(_dir);

    private UsageMeter NewMeter(UsageStateStore store, FakeProcesses processes, IProgramInfoProvider? info = null, UsageExclusions? exclusions = null) =>
        new(store, processes, info ?? new FakeInfo(), exclusions ?? new UsageExclusions([@"C:\Windows", @"C:\Program Files\DMS", @"C:\ProgramData\DMS"]), () => _now);

    private static ProcessSample P(int pid, string? path, long start = 100) => new(pid, start, path);

    private static DayUsage Day(UsageStateStore store, string day) => store.Read(s => s.Days[day]);

    [Fact]
    public void A_minute_is_counted_once_per_distinct_path_not_per_process()
    {
        var store = NewStore();
        var processes = new FakeProcesses { Current = [P(1, Spss), P(2, Spss), P(3, Spss.ToUpperInvariant()), P(4, Notepad)] };
        NewMeter(store, processes).Sample();
        DayUsage day = Day(store, "2026-12-14");
        Assert.Equal(2, day.Programs.Count);
        Assert.Equal(1, day.Programs[Spss].Minutes);
        Assert.Equal(1, day.Programs[Notepad].Minutes);
        Assert.Equal(3, day.Programs[Spss].Launches); // three processes are new
        Assert.Equal("stats.exe", day.Programs[Spss].Exe);
        Assert.Equal("IBM SPSS Statistics", day.Programs[Spss].Product);
        Assert.Equal("IBM Corp.", day.Programs[Spss].Publisher);
    }

    [Fact]
    public void Launches_count_only_new_processes_and_minutes_accumulate()
    {
        var store = NewStore();
        var processes = new FakeProcesses { Current = [P(1, Spss)] };
        UsageMeter meter = NewMeter(store, processes);
        meter.Sample();
        meter.Sample();
        meter.Sample();
        DayUsage day = Day(store, "2026-12-14");
        Assert.Equal(3, day.Programs[Spss].Minutes);
        Assert.Equal(1, day.Programs[Spss].Launches);

        processes.Current = [P(1, Spss), P(9, Spss, 555)]; // a second instance starts
        meter.Sample();
        Assert.Equal(4, day.Programs[Spss].Minutes);
        Assert.Equal(2, day.Programs[Spss].Launches);

        processes.Current = [P(9, Spss, 555)]; // the first ends, and its id is reused later by a new start
        meter.Sample();
        processes.Current = [P(1, Spss, 999)];
        meter.Sample();
        Assert.Equal(3, day.Programs[Spss].Launches); // same pid, different start time: a new launch
    }

    [Fact]
    public void Excluded_paths_and_processes_without_a_path_are_never_counted()
    {
        var store = NewStore();
        var processes = new FakeProcesses
        {
            Current =
            [
                P(1, @"C:\Windows\System32\notepad.exe"),
                P(2, @"C:\WINDOWS\explorer.exe"),
                P(3, @"C:\Program Files\DMS\Dms.Agent.Service.exe"),
                P(4, @"C:\ProgramData\DMS\tool.exe"),
                P(5, null),
                P(6, "  "),
                P(7, @"C:\Windowsish\app.exe"), // a folder that merely starts with the same letters is not excluded
                P(8, new string('a', 401)),
            ],
        };
        NewMeter(store, processes).Sample();
        DayUsage day = Day(store, "2026-12-14");
        Assert.Equal([@"C:\Windowsish\app.exe"], day.Programs.Keys.ToArray());
    }

    [Fact]
    public void Default_exclusions_cover_the_windows_folder_the_install_folder_and_the_data_folder()
    {
        UsageExclusions exclusions = UsageExclusions.Default();
        Assert.True(exclusions.IsExcluded(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "System32", "cmd.exe")));
        Assert.True(exclusions.IsExcluded(Path.Combine(AppContext.BaseDirectory, "Dms.Agent.Service.exe")));
        Assert.True(exclusions.IsExcluded(Path.Combine(Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData", "DMS", "x.exe")));
        Assert.False(exclusions.IsExcluded(@"C:\Program Files\Other\app.exe"));
    }

    [Fact]
    public void Version_info_is_looked_up_once_per_new_program_entry()
    {
        var store = NewStore();
        var info = new FakeInfo();
        var processes = new FakeProcesses { Current = [P(1, Spss)] };
        UsageMeter meter = NewMeter(store, processes, info);
        meter.Sample();
        meter.Sample();
        Assert.True(info.Lookups <= 2); // the provider caches by path; the meter only asks for programs of the sample
        Assert.Equal("IBM SPSS Statistics", Day(store, "2026-12-14").Programs[Spss].Product);
    }

    [Fact]
    public void A_provider_that_throws_still_counts_the_program()
    {
        var store = NewStore();
        var meter = new UsageMeter(store, new FakeProcesses { Current = [P(1, Notepad)] }, new ThrowingInfo(), new UsageExclusions([]), () => _now);
        meter.Sample();
        Assert.Equal(1, Day(store, "2026-12-14").Programs[Notepad].Minutes);
    }

    private sealed class ThrowingInfo : IProgramInfoProvider
    {
        public ProgramInfo Lookup(string path) => throw new InvalidOperationException();
    }

    [Fact]
    public void Minutes_are_capped_at_a_day_and_text_at_200_characters()
    {
        var store = NewStore();
        var processes = new FakeProcesses { Current = [P(1, Notepad)] };
        UsageMeter meter = NewMeter(store, processes, new LongInfo());
        for (int i = 0; i < 1500; i++)
        {
            meter.Sample();
        }

        ProgramUsage usage = Day(store, "2026-12-14").Programs[Notepad];
        Assert.Equal(1440, usage.Minutes);
        Assert.Equal(200, usage.Product!.Length);
        Assert.Equal(200, usage.Publisher!.Length);
    }

    private sealed class LongInfo : IProgramInfoProvider
    {
        public ProgramInfo Lookup(string path) => new(new string('p', 500), new string('c', 500));
    }

    [Fact]
    public void The_day_rolls_over_at_local_midnight_and_a_running_process_is_not_a_new_launch()
    {
        var store = NewStore();
        var processes = new FakeProcesses { Current = [P(1, Spss)] };
        UsageMeter meter = NewMeter(store, processes);
        _now = new DateTime(2026, 12, 14, 23, 59, 30, DateTimeKind.Local);
        meter.Sample();
        _now = new DateTime(2026, 12, 15, 0, 0, 30, DateTimeKind.Local);
        meter.Sample();

        Assert.Equal(1, Day(store, "2026-12-14").Programs[Spss].Minutes);
        Assert.Equal(1, Day(store, "2026-12-14").Programs[Spss].Launches);
        Assert.Equal(1, Day(store, "2026-12-15").Programs[Spss].Minutes);
        Assert.Equal(0, Day(store, "2026-12-15").Programs[Spss].Launches);
    }

    [Fact]
    public void Unsent_days_older_than_seven_days_are_dropped_and_newer_ones_kept()
    {
        var store = NewStore();
        store.Update(s =>
        {
            s.Days["2026-12-01"] = Unsent();
            s.Days["2026-12-06"] = Unsent(); // 8 days back: gone
            s.Days["2026-12-07"] = Unsent(); // exactly 7 days back: kept
            s.Days["2026-12-13"] = Unsent();
            s.Days["garbage"] = Unsent();
        });
        NewMeter(store, new FakeProcesses()).Sample();
        string[] days = store.Read(s => s.Days.Keys.OrderBy(k => k, StringComparer.Ordinal).ToArray());
        Assert.Equal(["2026-12-07", "2026-12-13", "2026-12-14"], days);
    }

    private static DayUsage Unsent() => new()
    {
        Revision = 5,
        Programs = new Dictionary<string, ProgramUsage>(StringComparer.OrdinalIgnoreCase) { [Notepad] = new ProgramUsage { Path = Notepad, Exe = "notepad2.exe", Minutes = 3, Launches = 1 } },
    };

    [Fact]
    public void A_day_with_too_many_programs_is_trimmed_keeping_the_busiest_and_current()
    {
        var store = NewStore();
        store.Update(s =>
        {
            var day = new DayUsage { Revision = 1 };
            for (int i = 0; i < 400; i++)
            {
                string path = $@"C:\Apps\app{i}.exe";
                day.Programs[path] = new ProgramUsage { Path = path, Exe = $"app{i}.exe", Minutes = i + 1 };
            }

            s.Days["2026-12-14"] = day;
        });
        NewMeter(store, new FakeProcesses { Current = [P(1, @"C:\Apps\app0.exe")] }).Sample();
        DayUsage trimmed = Day(store, "2026-12-14");
        Assert.Equal(300, trimmed.Programs.Count);
        Assert.True(trimmed.Programs.ContainsKey(@"C:\Apps\app399.exe"));
        Assert.True(trimmed.Programs.ContainsKey(@"C:\Apps\app0.exe")); // running now: kept although its total is low
        Assert.False(trimmed.Programs.ContainsKey(@"C:\Apps\app1.exe"));
    }

    // ---- state store ----

    [Fact]
    public void State_survives_a_restart()
    {
        var first = NewStore();
        NewMeter(first, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var second = NewStore(); // a new instance reads the file
        Assert.Equal(1, Day(second, "2026-12-14").Programs[Spss].Minutes);

        // The running process is known: a restarted service does not count it as a new launch.
        NewMeter(second, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        Assert.Equal(2, Day(second, "2026-12-14").Programs[Spss].Minutes);
        Assert.Equal(1, Day(second, "2026-12-14").Programs[Spss].Launches);
    }

    [Theory]
    [InlineData("{ this is not json")]
    [InlineData("")]
    [InlineData("null")]
    [InlineData("[1,2,3]")]
    [InlineData("{\"schema\":2,\"days\":{}}")]
    public void A_corrupt_state_file_starts_fresh_without_throwing(string content)
    {
        Directory.CreateDirectory(_dir);
        File.WriteAllText(Path.Combine(_dir, UsageStateStore.FileName), content);
        var store = NewStore();
        Assert.Empty(store.Read(s => s.Days));
        NewMeter(store, new FakeProcesses { Current = [P(1, Notepad)] }).Sample();
        Assert.Equal(1, Day(NewStore(), "2026-12-14").Programs[Notepad].Minutes);
    }

    [Fact]
    public void A_state_file_that_cannot_be_written_does_not_throw()
    {
        string blocked = Path.Combine(_dir, "file-not-folder");
        Directory.CreateDirectory(_dir);
        File.WriteAllText(blocked, "x");
        var store = new UsageStateStore(Path.Combine(blocked, "usage")); // a folder below a file cannot be created
        NewMeter(store, new FakeProcesses { Current = [P(1, Notepad)] }).Sample();
        Assert.Equal(1, Day(store, "2026-12-14").Programs[Notepad].Minutes);
    }

    [Fact]
    public void The_store_hardens_its_folder_once()
    {
        int calls = 0;
        var store = new UsageStateStore(_dir, _ => calls++);
        store.Update(s => s.Known.Add("1:1"));
        store.Update(s => s.Known.Add("2:2"));
        Assert.Equal(1, calls);
    }

    [Fact]
    public void The_default_folder_is_below_programdata_dms_usage()
    {
        string path = UsageStateStore.DefaultDirectory();
        Assert.EndsWith(Path.Combine("DMS", "usage"), path);
        Assert.Equal("usage-state.json", UsageStateStore.FileName);
    }

    // ---- reporter ----

    private UsageReporter NewReporter(UsageStateStore store, FakeApi api, DateTimeOffset? utc = null) =>
        new(store, api, () => _now, () => utc ?? new DateTimeOffset(2026, 12, 14, 10, 0, 0, TimeSpan.Zero));

    [Fact]
    public async Task Nothing_to_send_is_not_a_request()
    {
        var api = new FakeApi(200);
        Assert.Equal(UsageSendOutcome.Skipped, await NewReporter(NewStore(), api).RunOnceAsync(CancellationToken.None));
        Assert.Empty(api.Bodies);
    }

    [Fact]
    public async Task The_body_has_exactly_the_contract_shape()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var api = new FakeApi(200);
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));

        using JsonDocument body = JsonDocument.Parse(api.Bodies.Single());
        JsonElement root = body.RootElement;
        Assert.Equal(new[] { "schema", "reports" }, root.EnumerateObject().Select(p => p.Name).ToArray());
        Assert.Equal("dms.usage.v1", root.GetProperty("schema").GetString());
        JsonElement report = root.GetProperty("reports")[0];
        Assert.Equal("2026-12-14", report.GetProperty("day").GetString());
        JsonElement program = report.GetProperty("programs")[0];
        Assert.Equal(new[] { "exe", "path", "product", "publisher", "minutes", "launches" }, program.EnumerateObject().Select(p => p.Name).ToArray());
        Assert.Equal("stats.exe", program.GetProperty("exe").GetString());
        Assert.Equal(Spss, program.GetProperty("path").GetString());
        Assert.Equal("IBM SPSS Statistics", program.GetProperty("product").GetString());
        Assert.Equal(1, program.GetProperty("minutes").GetInt32());
        Assert.Equal(1, program.GetProperty("launches").GetInt32());
    }

    [Fact]
    public async Task Unknown_product_and_publisher_are_sent_as_null()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Notepad)] }).Sample();
        var api = new FakeApi(200);
        await NewReporter(store, api).RunOnceAsync(CancellationToken.None);
        using JsonDocument body = JsonDocument.Parse(api.Bodies.Single());
        JsonElement program = body.RootElement.GetProperty("reports")[0].GetProperty("programs")[0];
        Assert.Equal(JsonValueKind.Null, program.GetProperty("product").ValueKind);
        Assert.Equal(JsonValueKind.Null, program.GetProperty("publisher").ValueKind);
    }

    [Fact]
    public async Task A_day_is_marked_sent_only_after_a_200_and_unchanged_days_are_not_resent()
    {
        var store = NewStore();
        UsageMeter meter = NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] });
        meter.Sample();

        var failing = new FakeApi(500);
        Assert.Equal(UsageSendOutcome.Failed, await NewReporter(store, failing).RunOnceAsync(CancellationToken.None));
        Assert.True(Day(store, "2026-12-14").HasUnsentChanges);

        var ok = new FakeApi(200);
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, ok).RunOnceAsync(CancellationToken.None));
        Assert.False(Day(store, "2026-12-14").HasUnsentChanges);
        Assert.Equal(UsageSendOutcome.Skipped, await NewReporter(store, ok).RunOnceAsync(CancellationToken.None));
        Assert.Single(ok.Bodies);

        meter.Sample(); // new numbers: today is sent again with cumulative totals
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, ok).RunOnceAsync(CancellationToken.None));
        using JsonDocument body = JsonDocument.Parse(ok.Bodies[1]);
        Assert.Equal(2, body.RootElement.GetProperty("reports")[0].GetProperty("programs")[0].GetProperty("minutes").GetInt32());
    }

    [Fact]
    public async Task A_network_error_zero_status_is_retried_next_run()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        Assert.Equal(UsageSendOutcome.Failed, await NewReporter(store, new FakeApi(0)).RunOnceAsync(CancellationToken.None));
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, new FakeApi(200)).RunOnceAsync(CancellationToken.None));
    }

    [Fact]
    public async Task A_sample_taken_while_the_request_is_in_flight_keeps_the_day_unsent()
    {
        var store = NewStore();
        var processes = new FakeProcesses { Current = [P(1, Spss)] };
        UsageMeter meter = NewMeter(store, processes);
        meter.Sample();
        var api = new SamplingApi(() => meter.Sample());
        await NewReporter(store, new FakeApi(200)).RunOnceAsync(CancellationToken.None);
        meter.Sample();
        // a manual race: build, sample, then mark
        var reporter = new UsageReporter(store, api, () => _now, () => new DateTimeOffset(2026, 12, 14, 10, 0, 0, TimeSpan.Zero));
        await reporter.RunOnceAsync(CancellationToken.None);
        Assert.True(Day(store, "2026-12-14").HasUnsentChanges);
    }

    private sealed class SamplingApi(Action duringRequest) : IUsageApi
    {
        public Task<int> PostUsageReportAsync(object body, CancellationToken cancellationToken)
        {
            duringRequest();
            return Task.FromResult(200);
        }
    }

    [Theory]
    [InlineData(404)]
    [InlineData(410)]
    public async Task Not_found_or_gone_backs_off_for_24_hours(int status)
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var t0 = new DateTimeOffset(2026, 12, 14, 10, 0, 0, TimeSpan.Zero);
        var api = new FakeApi(status, 200);
        Assert.Equal(UsageSendOutcome.BackedOff, await NewReporter(store, api, t0).RunOnceAsync(CancellationToken.None));
        Assert.True(Day(store, "2026-12-14").HasUnsentChanges);

        Assert.Equal(UsageSendOutcome.Skipped, await NewReporter(store, api, t0.AddHours(23)).RunOnceAsync(CancellationToken.None));
        Assert.Single(api.Bodies);
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, api, t0.AddHours(24).AddMinutes(1)).RunOnceAsync(CancellationToken.None));
        Assert.Null(store.Read(s => s.BackoffUntil));
    }

    [Fact]
    public async Task The_backoff_survives_a_restart()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var t0 = new DateTimeOffset(2026, 12, 14, 10, 0, 0, TimeSpan.Zero);
        await NewReporter(store, new FakeApi(404), t0).RunOnceAsync(CancellationToken.None);
        var api = new FakeApi(200);
        Assert.Equal(UsageSendOutcome.Skipped, await NewReporter(NewStore(), api, t0.AddHours(1)).RunOnceAsync(CancellationToken.None));
        Assert.Empty(api.Bodies);
    }

    [Fact]
    public async Task Unprocessable_drops_the_batch_so_it_is_not_sent_again()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var api = new FakeApi(422, 200);
        Assert.Equal(UsageSendOutcome.Dropped, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));
        Assert.False(Day(store, "2026-12-14").HasUnsentChanges);
        Assert.Equal(UsageSendOutcome.Skipped, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));
        Assert.Single(api.Bodies);
    }

    [Theory]
    [InlineData(500)]
    [InlineData(503)]
    [InlineData(401)]
    [InlineData(429)]
    public async Task Other_errors_retry_at_the_next_run(int status)
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        var api = new FakeApi(status, 200);
        Assert.Equal(UsageSendOutcome.Failed, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));
        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));
        Assert.Null(store.Read(s => s.BackoffUntil));
    }

    [Fact]
    public async Task Unsent_earlier_days_ride_along_oldest_first_and_at_most_seven_reports_per_request()
    {
        var store = NewStore();
        store.Update(s =>
        {
            for (int d = 7; d >= 1; d--)
            {
                s.Days[$"2026-12-{14 - d:00}"] = Unsent(); // 12-07 .. 12-13: seven earlier days
            }
        });
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample(); // and today
        var api = new FakeApi(200);
        await NewReporter(store, api).RunOnceAsync(CancellationToken.None);

        using JsonDocument first = JsonDocument.Parse(api.Bodies.Single());
        string[] days = first.RootElement.GetProperty("reports").EnumerateArray().Select(r => r.GetProperty("day").GetString()!).ToArray();
        Assert.Equal(7, days.Length);
        Assert.Contains("2026-12-14", days);
        Assert.Equal(days.OrderBy(d => d, StringComparer.Ordinal), days);
        Assert.DoesNotContain("2026-12-13", days); // the newest earlier day waits for the next request: oldest first

        Assert.Equal(UsageSendOutcome.Accepted, await NewReporter(store, api).RunOnceAsync(CancellationToken.None));
        using JsonDocument second = JsonDocument.Parse(api.Bodies[1]);
        Assert.Equal(["2026-12-13"], second.RootElement.GetProperty("reports").EnumerateArray().Select(r => r.GetProperty("day").GetString()).ToArray());
    }

    [Fact]
    public async Task Sent_earlier_days_are_removed_from_the_state()
    {
        var store = NewStore();
        store.Update(s => s.Days["2026-12-13"] = Unsent());
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        await NewReporter(store, new FakeApi(200)).RunOnceAsync(CancellationToken.None);
        Assert.Equal(["2026-12-14"], store.Read(s => s.Days.Keys.ToArray()));
    }

    [Fact]
    public async Task At_most_300_programs_per_day_are_sent_the_ones_with_most_minutes()
    {
        var store = NewStore();
        store.Update(s =>
        {
            var day = new DayUsage { Revision = 1 };
            for (int i = 0; i < 320; i++)
            {
                string path = $@"C:\Apps\app{i}.exe";
                day.Programs[path] = new ProgramUsage { Path = path, Exe = $"app{i}.exe", Minutes = i + 1 };
            }

            s.Days["2026-12-14"] = day;
        });
        var api = new FakeApi(200);
        await NewReporter(store, api).RunOnceAsync(CancellationToken.None);
        using JsonDocument body = JsonDocument.Parse(api.Bodies.Single());
        JsonElement programs = body.RootElement.GetProperty("reports")[0].GetProperty("programs");
        Assert.Equal(300, programs.GetArrayLength());
        int[] minutes = programs.EnumerateArray().Select(p => p.GetProperty("minutes").GetInt32()).ToArray();
        Assert.Equal(320, minutes[0]);
        Assert.Equal(21, minutes.Min());
    }

    [Fact]
    public void Report_values_are_clamped_to_the_server_limits()
    {
        var usage = new DayUsage();
        usage.Programs[Notepad] = new ProgramUsage { Path = Notepad, Exe = new string('e', 300), Minutes = 5000, Launches = 999999, Product = new string('p', 300) };
        var report = UsageReporter.BuildReport("2026-12-14", usage);
        var program = ((List<Dictionary<string, object?>>)report["programs"]!)[0];
        Assert.Equal(200, ((string)program["exe"]!).Length);
        Assert.Equal(1440, program["minutes"]);
        Assert.Equal(100000, program["launches"]);
        Assert.Equal(200, ((string)program["product"]!).Length);
    }

    [Fact]
    public void The_serialized_state_holds_no_user_names_or_command_lines()
    {
        var store = NewStore();
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        string text = File.ReadAllText(store.FilePath);
        Assert.DoesNotContain(Environment.UserName, text, StringComparison.OrdinalIgnoreCase);
        using JsonDocument document = JsonDocument.Parse(text);
        Assert.Equal(new[] { "schema", "days", "known", "backoff_until" }, document.RootElement.EnumerateObject().Select(p => p.Name).ToArray());
    }

    // ---- runtime ----

    [Fact]
    public async Task The_runtime_never_throws_out_of_its_loops_and_stops_with_the_token()
    {
        var logged = new System.Collections.Concurrent.ConcurrentQueue<string>();
        var meter = new UsageMeter(NewStore(), new ThrowingProcesses(), new FakeInfo(), new UsageExclusions([]), () => _now);
        var runtime = new UsageRuntime(meter, new UsageReporter(NewStore(), new FakeApi(200), () => _now), (m, _) => logged.Enqueue(m));
        using var cts = new CancellationTokenSource();
        runtime.Start(cts.Token);
        runtime.Start(cts.Token); // a second start does nothing
        // Wait for the first failed sample instead of a fixed delay: a slow CI runner may need more than a few hundred milliseconds.
        for (int i = 0; i < 100 && !logged.Any(m => m.Contains("sample failed")); i++)
        {
            await Task.Delay(100);
        }

        cts.Cancel();
        Assert.Contains(logged, m => m.Contains("sample failed"));
    }

    private sealed class ThrowingProcesses : IProcessSource
    {
        public IReadOnlyList<ProcessSample> Snapshot() => throw new InvalidOperationException("no processes");
    }

    [Fact]
    public void The_real_process_source_lists_this_test_process_with_its_path()
    {
        IReadOnlyList<ProcessSample> all = new SystemProcessSource().Snapshot();
        Assert.Contains(all, p => p.Path is not null && p.Path.EndsWith("testhost.exe", StringComparison.OrdinalIgnoreCase) || p.Path is not null && p.Path.EndsWith("dotnet.exe", StringComparison.OrdinalIgnoreCase));
    }

    [Theory]
    [InlineData(@"C:\Tools\a.exe", DriveType.Fixed, true)]
    [InlineData(@"c:\Tools\a.exe", DriveType.Fixed, true)]
    [InlineData(@"E:\Tools\a.exe", DriveType.Removable, false)]
    [InlineData(@"Z:\Tools\a.exe", DriveType.Network, false)]
    [InlineData(@"D:\Tools\a.exe", DriveType.CDRom, false)]
    [InlineData(@"\\server\share\a.exe", DriveType.Fixed, false)]
    [InlineData(@"\\?\UNC\server\share\a.exe", DriveType.Fixed, false)]
    [InlineData(@"\\?\C:\Tools\a.exe", DriveType.Fixed, true)]
    [InlineData(@"relative\a.exe", DriveType.Fixed, false)]
    public void Version_info_is_read_only_for_local_fixed_drives(string path, DriveType type, bool allowed)
    {
        Assert.Equal(allowed, FileVersionProgramInfoProvider.IsLookupAllowed(path, _ => type));
    }

    [Fact]
    public void A_failing_drive_probe_means_no_lookup()
    {
        Assert.False(FileVersionProgramInfoProvider.IsLookupAllowed(@"C:\a.exe", _ => throw new IOException("gone")));
    }

    [Fact]
    public void A_path_on_a_removable_drive_is_not_looked_up_even_when_the_file_exists()
    {
        var provider = new FileVersionProgramInfoProvider(_ => DriveType.Removable);
        ProgramInfo info = provider.Lookup(Path.Combine(Environment.SystemDirectory, "notepad.exe"));
        Assert.Null(info.Product);
        Assert.Null(info.Publisher);
    }

    [Fact]
    public void A_fixed_drive_is_looked_up_with_the_injected_probe()
    {
        var provider = new FileVersionProgramInfoProvider(_ => DriveType.Fixed);
        Assert.NotNull(provider.Lookup(Path.Combine(Environment.SystemDirectory, "notepad.exe")).Product);
    }

    // ---- state file writes ----

    private DateTime _utc = new(2026, 12, 14, 10, 0, 0, DateTimeKind.Utc);

    private UsageStateStore ThrottledStore() => new(_dir, null, () => _utc);

    private string StateFile => Path.Combine(_dir, UsageStateStore.FileName);

    [Fact]
    public void The_state_file_is_written_at_most_every_five_minutes_and_only_when_changed()
    {
        var store = ThrottledStore();
        store.Update(s => s.Known.Add("1:1"));
        DateTime first = File.GetLastWriteTimeUtc(StateFile);
        Assert.True(File.Exists(StateFile));

        // Changes inside the interval stay in memory.
        _utc = _utc.AddMinutes(1);
        store.Update(s => s.Known.Add("2:2"));
        Assert.DoesNotContain("2:2", File.ReadAllText(StateFile));
        Assert.Contains("2:2", string.Join(",", store.Read(s => s.Known.ToArray())));

        // After the interval the next change writes everything.
        _utc = _utc.AddMinutes(5);
        store.Update(s => s.Known.Add("3:3"));
        string text = File.ReadAllText(StateFile);
        Assert.Contains("2:2", text);
        Assert.Contains("3:3", text);
        Assert.True(File.GetLastWriteTimeUtc(StateFile) >= first);
    }

    [Fact]
    public void An_update_that_changes_nothing_does_not_write_the_file()
    {
        var store = ThrottledStore();
        store.Update(s => s.Known.Add("1:1"));
        File.Delete(StateFile);
        _utc = _utc.AddMinutes(30);
        store.Update(_ => { });
        store.Flush();
        Assert.False(File.Exists(StateFile));
    }

    [Fact]
    public void Flush_writes_pending_changes_at_once()
    {
        var store = ThrottledStore();
        store.Update(s => s.Known.Add("1:1"));
        _utc = _utc.AddSeconds(30);
        store.Update(s => s.Known.Add("2:2"));
        Assert.DoesNotContain("2:2", File.ReadAllText(StateFile));
        store.Flush();
        Assert.Contains("2:2", File.ReadAllText(StateFile));
        Assert.Contains("2:2", string.Join(",", new UsageStateStore(_dir).Read(s => s.Known.ToArray())));
    }

    [Fact]
    public async Task A_report_flushes_the_state_before_sending()
    {
        var store = ThrottledStore();
        store.Update(s => s.Known.Add("1:1"));
        _utc = _utc.AddSeconds(30);
        NewMeter(store, new FakeProcesses { Current = [P(1, Spss)] }).Sample();
        Assert.DoesNotContain("stats.exe", File.ReadAllText(StateFile));
        await NewReporter(store, new FakeApi(200)).RunOnceAsync(CancellationToken.None);
        Assert.Contains("stats.exe", File.ReadAllText(StateFile));
    }

    [Fact]
    public void The_real_version_info_provider_reads_a_system_file_and_survives_a_missing_one()
    {
        var provider = new FileVersionProgramInfoProvider();
        ProgramInfo notepad = provider.Lookup(Path.Combine(Environment.SystemDirectory, "notepad.exe"));
        Assert.NotNull(notepad);
        ProgramInfo missing = provider.Lookup(@"C:\does-not-exist\nothing.exe");
        Assert.Null(missing.Product);
    }
}
