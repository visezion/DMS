using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Xunit;
using Xunit.Abstractions;

namespace Dms.Agent.Tests.Hardening;

/// <summary>Audit section 5: the inventory is sent in full on a slow schedule and as deltas or a light heartbeat in between.</summary>
public sealed class InventoryPlannerTests(ITestOutputHelper output)
{
    private static readonly DateTimeOffset T0 = new(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);
    private DateTimeOffset _now = T0;
    private static readonly TimeSpan Full = TimeSpan.FromHours(6);
    private static readonly TimeSpan Collect = TimeSpan.FromMinutes(5);

    private InventoryReportPlanner Planner() => new(() => _now);

    private static int Size(object? value) => Encoding.UTF8.GetByteCount(JsonSerializer.Serialize(value));

    private InventoryReport Step(InventoryReportPlanner planner, Dictionary<string, object?> inventory, bool delta = true)
    {
        InventoryPlan plan = planner.Plan(delta, Full, Collect);
        InventoryReport report = planner.Build(plan, plan.Collect ? inventory : null, delta);
        planner.Commit(report);
        return report;
    }

    [Fact]
    public void ALegacyServer_AlwaysGetsTheFullInventory()
    {
        InventoryReportPlanner planner = Planner();
        Dictionary<string, object?> inventory = SyntheticInventory.Create();

        for (int i = 0; i < 3; i++)
        {
            InventoryReport report = Step(planner, inventory, delta: false);
            Assert.Equal(InventoryMode.Full, report.Mode);
            Assert.Same(inventory, report.Sections);
            Assert.Null(report.Hashes);
            _now = _now.AddMinutes(1);
        }
    }

    [Fact]
    public void WithDeltaSupport_TheFirstIsFull_ThenHeartbeats_ThenDeltas_ThenFullOnTheSlowSchedule()
    {
        InventoryReportPlanner planner = Planner();
        Dictionary<string, object?> inventory = SyntheticInventory.Create();

        Assert.Equal(InventoryMode.Full, Step(planner, inventory).Mode);

        _now = _now.AddMinutes(1);
        InventoryReport heartbeat = Step(planner, inventory);
        Assert.Equal(InventoryMode.Unchanged, heartbeat.Mode);
        Assert.Null(heartbeat.Sections);
        Assert.NotEmpty(heartbeat.Hashes!);

        _now = _now.AddMinutes(6);
        InventoryReport unchanged = Step(planner, SyntheticInventory.Create());
        Assert.Equal(InventoryMode.Delta, unchanged.Mode);
        Assert.Empty(unchanged.Sections!); // nothing but live samples differed

        Dictionary<string, object?> changed = SyntheticInventory.Create(software: 501);
        _now = _now.AddMinutes(6);
        InventoryReport delta = Step(planner, changed);
        Assert.Equal(InventoryMode.Delta, delta.Mode);
        Assert.Equal(["installed_software"], delta.Sections!.Keys);

        _now = _now.AddHours(7);
        Assert.Equal(InventoryMode.Full, Step(planner, changed).Mode);
    }

    [Fact]
    public void ALiveSampleAlone_NeverCausesADelta_ButAChangeInASlowPartOfTheTelemetryDoes_AndOnlyThatPart()
    {
        InventoryReportPlanner planner = Planner();
        Step(planner, SyntheticInventory.Create());

        Dictionary<string, object?> next = SyntheticInventory.Create(processes: 250); // another process list, other event rows
        ((Dictionary<string, object?>)next["windows_telemetry"]!)["security_posture"] = new Dictionary<string, object?> { ["defender"] = new Dictionary<string, object?> { ["enabled"] = false } };
        _now = _now.AddMinutes(6);

        InventoryReport report = Step(planner, next);

        Assert.Equal(["windows_telemetry"], report.Sections!.Keys);
        var parts = (Dictionary<string, object?>)report.Sections["windows_telemetry"]!;
        Assert.Equal(["security_posture"], parts.Keys); // only the part that changed, not the whole telemetry blob
    }

    [Fact]
    public void ADeltaThatTheServerDidNotAccept_IsSentAgain()
    {
        InventoryReportPlanner planner = Planner();
        Step(planner, SyntheticInventory.Create());
        _now = _now.AddMinutes(6);
        Dictionary<string, object?> changed = SyntheticInventory.Create(software: 501);

        InventoryPlan plan = planner.Plan(true, Full, Collect);
        InventoryReport lost = planner.Build(plan, changed, true); // the check-in failed: Commit is never called
        Assert.Equal(["installed_software"], lost.Sections!.Keys);

        InventoryPlan retryPlan = planner.Plan(true, Full, Collect);
        InventoryReport retry = planner.Build(retryPlan, changed, true);
        Assert.Equal(["installed_software"], retry.Sections!.Keys);
    }

    [Fact]
    public void ARequestedFullInventory_OrAReset_ForcesFull()
    {
        InventoryReportPlanner planner = Planner();
        Step(planner, SyntheticInventory.Create());
        _now = _now.AddMinutes(1);

        Assert.Equal(InventoryMode.Full, planner.Plan(true, Full, Collect, forceFull: true).Mode);
        planner.Reset();
        Assert.Equal(InventoryMode.Full, planner.Plan(true, Full, Collect).Mode);
    }

    [Fact]
    public void MeasuredPayloadSizes_OfTheSyntheticWorkstation_BeforeAndAfter()
    {
        InventoryReportPlanner planner = Planner();
        Dictionary<string, object?> inventory = SyntheticInventory.Create();
        int legacyEveryCheckin = Size(Step(Planner(), inventory, delta: false).Sections);

        int fullWithHashes = Size(new { inventory = Step(planner, inventory).Sections });
        _now = _now.AddMinutes(1);
        InventoryReport heartbeat = Step(planner, inventory);
        int heartbeatSize = Size(new { inventory_mode = "unchanged", inventory_hashes = heartbeat.Hashes });
        _now = _now.AddMinutes(6);
        InventoryReport noChange = Step(planner, SyntheticInventory.Create());
        int noChangeSize = Size(new { inventory = noChange.Sections, inventory_mode = "delta", inventory_hashes = noChange.Hashes });
        _now = _now.AddMinutes(6);
        InventoryReport oneProgram = Step(planner, SyntheticInventory.Create(software: 501));
        int oneProgramSize = Size(new { inventory = oneProgram.Sections, inventory_mode = "delta", inventory_hashes = oneProgram.Hashes });

        output.WriteLine("Synthetic fixture: 500 programs, 200 processes, 300 services, 600 event rows, 40 startup entries, 120 tasks (made-up data, not a real device).");
        output.WriteLine($"MEASURED legacy check-in inventory (every check-in) : {legacyEveryCheckin,9:N0} bytes");
        output.WriteLine($"MEASURED delta-mode full inventory (every 6 h)      : {fullWithHashes,9:N0} bytes");
        output.WriteLine($"MEASURED delta-mode heartbeat (inventory part)      : {heartbeatSize,9:N0} bytes");
        output.WriteLine($"MEASURED delta-mode compare, nothing changed        : {noChangeSize,9:N0} bytes");
        output.WriteLine($"MEASURED delta-mode compare, one program installed  : {oneProgramSize,9:N0} bytes");
        double perHourLegacy = 60.0 * legacyEveryCheckin; // 60 s check-in interval
        double perHourDelta = (fullWithHashes / 6.0) + 60 * heartbeatSize;
        output.WriteLine($"MEASURED per hour at a 60 s interval: legacy {perHourLegacy:N0} bytes, delta mode {perHourDelta:N0} bytes (ratio {perHourLegacy / perHourDelta:N1}x)");

        Assert.True(heartbeatSize < legacyEveryCheckin / 20, "a heartbeat must be a small fraction of the full inventory");
        Assert.True(noChangeSize < legacyEveryCheckin / 20);
        Assert.True(oneProgramSize < legacyEveryCheckin / 2, "one new program must not resend everything");
        Assert.True(perHourDelta < perHourLegacy / 10);
    }

    [Fact]
    public void TheGeolocationCallToAThirdPartyService_IsGoneFromTheAgent()
    {
        // The compiled agent must not contain the address of the third-party geolocation service that used to be called every minute.
        byte[] assembly = File.ReadAllBytes(typeof(ApiClient).Assembly.Location);
        Assert.Equal(-1, assembly.AsSpan().IndexOf(Encoding.Unicode.GetBytes("ip-api.com")));
        Assert.Equal(-1, assembly.AsSpan().IndexOf(Encoding.UTF8.GetBytes("ip-api.com")));
    }
}

/// <summary>Audit finding T10: one canonical service name, a restrictive service descriptor, honest detection.</summary>
public class ServiceHardeningTests
{
    [Fact]
    public void ThereIsOneCanonicalName_AndTheLegacyOneIsStillHandled()
    {
        Assert.Equal("DMSAgent", AgentServiceNames.Canonical);
        Assert.Equal(new[] { "DMSAgent", "DMS Agent" }, AgentServiceNames.All);
        Assert.Equal("DMSAgent", AgentServiceNames.Configured(_ => null));
        Assert.Equal("Custom", AgentServiceNames.Configured(_ => " Custom "));
        Assert.Equal("DMSAgent", AgentServiceNames.ResolveInstalled(n => n == "DMSAgent" || n == "DMS Agent"));
        Assert.Equal("DMS Agent", AgentServiceNames.ResolveInstalled(n => n == "DMS Agent")); // an installation from before the rename
        Assert.Equal("DMSAgent", AgentServiceNames.ResolveInstalled(_ => false));
    }

    [Fact]
    public void TheServiceDescriptor_GivesStandardUsersNoRightToStopStartOrReconfigure()
    {
        IReadOnlyDictionary<string, int> masks = ServiceSecurity.ParseAllowedMasks();

        string system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null).Value;
        string admins = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null).Value;
        string interactive = new SecurityIdentifier(WellKnownSidType.InteractiveSid, null).Value;
        string serviceUsers = new SecurityIdentifier(WellKnownSidType.ServiceSid, null).Value;
        Assert.Equal(new[] { system, admins, interactive, serviceUsers }.OrderBy(x => x), masks.Keys.OrderBy(x => x));
        Assert.DoesNotContain("S-1-5-11", masks.Keys); // Authenticated Users get nothing
        Assert.DoesNotContain("S-1-1-0", masks.Keys); // Everyone gets nothing
        Assert.Equal(0, masks[interactive] & ServiceSecurity.ForbiddenForUsers);
        Assert.Equal(0, masks[serviceUsers] & ServiceSecurity.ForbiddenForUsers);
        Assert.NotEqual(0, masks[interactive] & 0x4); // they may query the status
        Assert.Equal(ServiceSecurity.ForbiddenForUsers, masks[admins] & ServiceSecurity.ForbiddenForUsers); // administrators keep control (honest limit)
        Assert.Equal(0x0010 | 0x0020 | 0x0040, masks[system] & (0x0010 | 0x0020 | 0x0040)); // SYSTEM may start, stop and pause
    }

    [Fact]
    public async Task TheDescriptor_IsAppliedWithScSdset_ThroughAnInjectedRunner()
    {
        var calls = new List<(string File, string Args)>();

        Dictionary<string, object?> result = await ServiceSecurity.ApplyAsync((file, args, _) =>
        {
            calls.Add((file, args));
            return Task.FromResult((0, "[SC] SetServiceObjectSecurity SUCCESS", string.Empty));
        }, "DMSAgent", CancellationToken.None);

        Assert.Equal(true, result["success"]);
        (string file, string arguments) = Assert.Single(calls);
        Assert.Equal("sc.exe", file);
        Assert.StartsWith("sdset \"DMSAgent\" \"D:", arguments);
        Assert.Equal("sdset \"DMSAgent\" \"" + ServiceSecurity.Sddl + "\"", ServiceSecurity.BuildSdsetArguments("DMSAgent"));
        Assert.DoesNotContain("\"\"", ServiceSecurity.BuildSdsetArguments("bad\"name")); // a quote in the name cannot break the command line
    }

    [Fact]
    public async Task AFailedSdset_IsReported_NotHidden()
    {
        Dictionary<string, object?> result = await ServiceSecurity.ApplyAsync(
            (_, _, _) => Task.FromResult((5, string.Empty, "Access is denied.")), "DMSAgent", CancellationToken.None);

        Assert.Equal(false, result["success"]);
        Assert.Equal(5, result["exit_code"]);
    }

    [Theory]
    [InlineData(0, 60, false)]
    [InlineData(4, 60, false)] // a normal pause
    [InlineData(6, 60, true)] // longer than five minutes
    [InlineData(10, 300, false)] // three check-in intervals of 300 s = 15 min allowed
    [InlineData(20, 300, true)]
    public void AnUnexplainedGapInTheHeartbeat_IsDetected(int minutesAgo, int intervalSeconds, bool expectedGap)
    {
        var now = new DateTimeOffset(2026, 12, 1, 10, 0, 0, TimeSpan.Zero);

        TimeSpan? gap = HeartbeatGapDetector.Evaluate(now.AddMinutes(-minutesAgo), now, intervalSeconds);

        Assert.Equal(expectedGap, gap.HasValue);
    }

    [Fact]
    public void WithNoPreviousHeartbeat_ThereIsNothingToReport()
    {
        Assert.Null(HeartbeatGapDetector.Evaluate(null, DateTimeOffset.UtcNow, 60));
    }
}
