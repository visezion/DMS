using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Tests.Protocol;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// Overlay type and size can only change while the write filter is off in the current session (finding S-7). Pushing a rule again to a
/// protected device must work when the overlay it carries is already in place, and a rule that really changes type or size must be
/// refused BEFORE anything else (fast startup, exclusions, thresholds, servicing) is touched.
/// <para>
/// The fake provider is stricter than the real one here: while the filter is on it refuses any request that carries a type or a size,
/// equal to the configured value or not. A test that passes therefore proves the engine itself never asks the provider for them.
/// </para>
/// </summary>
public class EngineOverlayReapplyTests
{
    private const string FastStartupKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    private const string CustomExclusion = @"C:\ProgramData\DMS\Custom";

    /// <summary>A device configured with a 4096 MB disk overlay, frozen and restarted: the write filter is on in this session.</summary>
    private static async Task<TestEngineHost> ProtectedDeviceAsync()
    {
        TestEngineHost host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(RequestedMode.Frozen, r => r.Overlay = new OverlayConfig
        {
            Type = OverlayType.Disk,
            MaxSizeMb = 4096,
            WarningThresholdMb = 3072,
            CriticalThresholdMb = 3584,
        });
        await host.RebootAsync();

        Assert.True(host.Uwf.FilterCurrent);
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
        return host;
    }

    private static Task<ConfigureResult> ConfigureAsync(TestEngineHost host, Action<ConfigureRequest> adjust)
    {
        var request = new ConfigureRequest
        {
            Provider = "auto",
            Volumes = [new VolumeConfig { Volume = "C:", Protect = true }],
            ExclusionPresets = [],
        };
        adjust(request);
        return host.Engine.ConfigureAsync(request, CancellationToken.None);
    }

    private static IEnumerable<string> CallsSince(TestEngineHost host, int count) =>
        host.Uwf.Calls.Skip(count).Where(c => !c.StartsWith("commit_file", StringComparison.Ordinal));

    // ----- the filter is on in this session -------------------------------------------------------------------------------

    /// <summary>The rule of the catalog preset "Workstation Protection: Freeze C:" as the server sends it.</summary>
    private const string CatalogPreset = """
        {"provider":"auto","volumes":[{"volume":"C:","protect":true}],
         "overlay":{"type":"disk","max_size_mb":4096,"warning_threshold_mb":3072,"critical_threshold_mb":3584},
         "exclusion_presets":["dms_agent_state","domain_trust"],"disable_fast_startup":true,"initial_mode":"frozen"}
        """;

    [Fact]
    public async Task The_catalog_preset_pushed_a_second_time_to_the_device_it_protects_succeeds()
    {
        using TestEngineHost host = await TestEngineHost.CreateAsync();
        await host.Engine.ConfigureAsync(FreezeJson.Deserialize<ConfigureRequest>(CatalogPreset)!, CancellationToken.None);
        await host.RebootAsync();
        Assert.True(host.Uwf.FilterCurrent);   // frozen: the write filter is on in this session
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult again = await host.Engine.ConfigureAsync(FreezeJson.Deserialize<ConfigureRequest>(CatalogPreset)!, CancellationToken.None);

        Assert.Contains("fast startup already disabled", again.Applied);
        Assert.Contains("overlay", again.Applied);
        Assert.Contains(again.Applied, a => a.Contains("overlay type and size already as requested", StringComparison.Ordinal));
        Assert.Contains("re-asserted mode frozen", again.Applied);
        Assert.Equal("overlay type=- max=- warn=3072 crit=3584", Assert.Single(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal)));
        Assert.Empty(again.Warnings);
        Assert.False(again.RestartRequired);
        Assert.Equal(RequestedMode.Frozen, again.RequestedMode);
    }

    [Fact]
    public async Task The_same_overlay_pushed_again_to_a_protected_device_succeeds_and_the_provider_is_not_asked_for_type_or_size()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        host.Registry.Set(FastStartupKey, "HiberbootEnabled", 1);
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult result = await ConfigureAsync(host, r =>
        {
            r.DisableFastStartup = true;
            r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096, WarningThresholdMb = 2048, CriticalThresholdMb = 3000 };
        });

        // The provider heard about the thresholds only.
        string overlayCall = Assert.Single(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal));
        Assert.Equal("overlay type=- max=- warn=2048 crit=3000", overlayCall);
        Assert.Equal(2048, host.Uwf.WarningThreshold);
        Assert.Equal(3000, host.Uwf.CriticalThreshold);

        // Type and size are what they were, and the rest of the configuration was applied.
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
        Assert.Contains("fast startup disabled", result.Applied);
        Assert.Contains("overlay", result.Applied);
        Assert.Contains(result.Applied, a => a.Contains("overlay type and size already as requested", StringComparison.Ordinal));
        Assert.Contains("re-asserted mode frozen", result.Applied);
        Assert.Equal(RequestedMode.Frozen, result.RequestedMode);
        Assert.Empty(result.Warnings);
        Assert.Equal(0, host.Registry.GetDword(FastStartupKey, "HiberbootEnabled"));
    }

    [Fact]
    public async Task A_configuration_that_only_repeats_the_overlay_type_and_size_makes_no_overlay_call_at_all()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096 });

        Assert.DoesNotContain(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal));
        Assert.Contains("overlay", result.Applied);
        Assert.Contains(result.Applied, a => a.Contains("overlay type and size already as requested", StringComparison.Ordinal));
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
    }

    [Theory]
    [InlineData(null, 4096)]
    [InlineData(OverlayType.Disk, null)]
    public async Task Repeating_only_the_type_or_only_the_size_is_also_accepted(OverlayType? type, int? size)
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = type, MaxSizeMb = size });

        Assert.DoesNotContain(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal));
        Assert.Contains(result.Applied, a => a.Contains("overlay type and size already as requested", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Thresholds_alone_are_still_applied_to_a_protected_device()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { WarningThresholdMb = 2000, CriticalThresholdMb = 2500 });

        Assert.Equal("overlay type=- max=- warn=2000 crit=2500", Assert.Single(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal)));
        Assert.Equal(2000, host.Uwf.WarningThreshold);
        Assert.Equal(2500, host.Uwf.CriticalThreshold);
        Assert.Contains("overlay", result.Applied);
        Assert.DoesNotContain(result.Applied, a => a.Contains("already as requested", StringComparison.Ordinal));
    }

    public static TheoryData<OverlayType?, int?> DifferentOverlays => new()
    {
        { null, 8192 },               // the size differs
        { OverlayType.Ram, null },    // the type differs
        { OverlayType.Ram, 8192 },    // both differ
        { OverlayType.Disk, 8192 },   // the type is the same, the size differs
        { OverlayType.Ram, 4096 },    // the type differs, the size is the same
    };

    [Theory]
    [MemberData(nameof(DifferentOverlays))]
    public async Task A_different_overlay_type_or_size_is_refused_on_a_protected_device_before_anything_is_changed(OverlayType? type, int? size)
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        host.Registry.Set(FastStartupKey, "HiberbootEnabled", 1);
        int registryWrites = host.Registry.Writes.Count;
        int callsBefore = host.Uwf.Calls.Count;
        int appliedEvents = host.CountEvents("configuration_applied");
        string configurationBefore = FreezeJson.Serialize(host.Engine.State.Configuration);
        List<string> filesBefore = host.Uwf.FilesNext.ToList();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => ConfigureAsync(host, r =>
        {
            r.DisableFastStartup = true;
            r.FileExclusions = [CustomExclusion];
            r.ServicingMode = true;
            r.Overlay = new OverlayConfig { Type = type, MaxSizeMb = size, WarningThresholdMb = 2048, CriticalThresholdMb = 3000 };
        }), ErrorCodes.StateConflict);

        Assert.Contains("write filter is off in the current session", ex.Message, StringComparison.Ordinal);
        Assert.Contains("maintenance window", ex.Message, StringComparison.Ordinal);
        Assert.NotNull(ex.Details);
        Assert.Equal(true, ex.Details["filter_enabled_in_current_session"]);

        // Fast startup, exclusions, thresholds, servicing, type and size: all exactly as they were.
        Assert.Equal(registryWrites, host.Registry.Writes.Count);
        Assert.Equal(1, host.Registry.GetDword(FastStartupKey, "HiberbootEnabled"));
        Assert.Empty(CallsSince(host, callsBefore));
        Assert.Equal(filesBefore, host.Uwf.FilesNext);
        Assert.DoesNotContain(host.Uwf.FilesNext, p => p == CustomExclusion);
        Assert.DoesNotContain(host.FileSystem.CreatedDirectories, d => d.EndsWith("Custom", StringComparison.Ordinal));
        Assert.False(host.Uwf.ServicingNext);
        Assert.Equal(3072, host.Uwf.WarningThreshold);
        Assert.Equal(3584, host.Uwf.CriticalThreshold);
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
        Assert.Equal(configurationBefore, FreezeJson.Serialize(host.Engine.State.Configuration));
        Assert.Equal(appliedEvents, host.CountEvents("configuration_applied"));
    }

    [Fact]
    public async Task The_refusal_names_what_differs()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 8192 }),
            ErrorCodes.StateConflict);

        Assert.Contains("type ram (the next session has disk)", ex.Message, StringComparison.Ordinal);
        Assert.Contains("size 8192 MB (the next session has 4096 MB)", ex.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Over_the_wire_the_refusal_is_state_conflict_with_the_differences_as_details_and_the_same_overlay_is_accepted()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        var dispatcher = new OpDispatcher(host.Engine);

        async Task<JsonElement> ConfigureOverTheWireAsync(object overlay)
        {
            object args = new { provider = "auto", volumes = new[] { new { volume = "C:", protect = true } }, exclusion_presets = Array.Empty<string>(), overlay };
            byte[] response = await dispatcher.HandleRawAsync(DispatcherFixture.Request("configure", args), CallerInfo.System, CancellationToken.None);
            using JsonDocument document = JsonDocument.Parse(response);
            return document.RootElement.Clone();
        }

        // What the agent sees when the type differs ...
        JsonElement error = WireAssert.Error(await ConfigureOverTheWireAsync(new { type = "ram", max_size_mb = 4096 }), ErrorCodes.StateConflict);
        Assert.Contains("maintenance window", error.GetProperty("message").GetString(), StringComparison.Ordinal);
        JsonElement details = error.GetProperty("details");
        Assert.True(details.GetProperty("filter_enabled_in_current_session").GetBoolean());
        JsonElement conflict = Assert.Single(details.GetProperty("conflicts").EnumerateArray());
        Assert.Equal("type", conflict.GetProperty("setting").GetString());
        Assert.Equal("ram", conflict.GetProperty("requested").GetString());
        Assert.Equal("disk", conflict.GetProperty("next_session").GetString());

        // ... and when the same rule is sent again.
        JsonElement result = WireAssert.Ok(await ConfigureOverTheWireAsync(new { type = "disk", max_size_mb = 4096 }));
        Assert.Contains("overlay", result.GetProperty("applied").EnumerateArray().Select(e => e.GetString()));
        Assert.True(result.GetProperty("next_session_verified").GetBoolean());
    }

    [Fact]
    public async Task An_overlay_that_cannot_be_compared_is_refused_on_a_protected_device_before_anything_is_changed()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        host.Registry.Set(FastStartupKey, "HiberbootEnabled", 1);
        host.Uwf.OverlayNextUnknown = true;
        int registryWrites = host.Registry.Writes.Count;
        int callsBefore = host.Uwf.Calls.Count;

        // The requested values are the configured ones, but the engine cannot see that: unknown is never "unchanged".
        FreezeException ex = await EngineTestExtensions.ThrowsAsync(() => ConfigureAsync(host, r =>
        {
            r.DisableFastStartup = true;
            r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096 };
        }), ErrorCodes.StateConflict);

        Assert.Contains("could not be read", ex.Message, StringComparison.Ordinal);
        Assert.Equal(registryWrites, host.Registry.Writes.Count);
        Assert.Equal(1, host.Registry.GetDword(FastStartupKey, "HiberbootEnabled"));
        Assert.Empty(CallsSince(host, callsBefore));
    }

    [Fact]
    public async Task A_refused_configuration_can_be_sent_again_without_the_type_and_size()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        await EngineTestExtensions.ThrowsAsync(
            () => ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 8192, WarningThresholdMb = 2048 }),
            ErrorCodes.StateConflict);

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { WarningThresholdMb = 2048 });

        Assert.Contains("overlay", result.Applied);
        Assert.Equal(2048, host.Uwf.WarningThreshold);
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeNext);
        Assert.Equal(4096, host.Uwf.OverlayMaxNext);
    }

    // ----- the filter is off in this session (or nobody can say) ---------------------------------------------------------

    [Fact]
    public async Task While_the_filter_is_off_in_the_current_session_type_and_size_are_applied_as_before()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        await host.RebootAsync();
        Assert.False(host.Uwf.FilterCurrent);

        // Nothing special happens for a value that is already configured: it goes to the provider like any other.
        int callsBefore = host.Uwf.Calls.Count;
        ConfigureResult same = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096 });
        Assert.Equal("overlay type=Disk max=4096 warn=- crit=-", Assert.Single(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal)));
        Assert.DoesNotContain(same.Applied, a => a.Contains("already as requested", StringComparison.Ordinal));

        // A real change is applied to the next session and verified.
        ConfigureResult changed = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 8192 });
        Assert.Contains("overlay", changed.Applied);
        Assert.Equal(OverlayType.Ram, host.Uwf.OverlayTypeNext);
        Assert.Equal(8192, host.Uwf.OverlayMaxNext);
        Assert.Equal(OverlayType.Disk, host.Uwf.OverlayTypeCurrent);   // the current session keeps what it started with
        Assert.True(changed.RestartRequired);
    }

    [Fact]
    public async Task When_nobody_can_say_whether_the_filter_is_on_the_provider_decides_as_before()
    {
        using TestEngineHost host = await ProtectedDeviceAsync();
        await host.SetModeAsync(RequestedMode.Thawed);
        await host.RebootAsync();
        host.Uwf.FilterCurrent = null;
        int callsBefore = host.Uwf.Calls.Count;

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 8192 });

        Assert.Equal("overlay type=Ram max=8192 warn=- crit=-", Assert.Single(CallsSince(host, callsBefore), c => c.StartsWith("overlay", StringComparison.Ordinal)));
        Assert.DoesNotContain(result.Applied, a => a.Contains("already as requested", StringComparison.Ordinal));
        Assert.Equal(OverlayType.Ram, host.Uwf.OverlayTypeNext);
    }

    [Fact]
    public async Task A_device_that_is_not_protected_yet_takes_its_first_overlay_as_before()
    {
        using TestEngineHost host = await TestEngineHost.CreateAsync();

        ConfigureResult result = await ConfigureAsync(host, r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 4096, WarningThresholdMb = 3072, CriticalThresholdMb = 3584 });

        Assert.Contains("overlay", result.Applied);
        Assert.DoesNotContain(result.Applied, a => a.Contains("already as requested", StringComparison.Ordinal));
        Assert.Equal("overlay type=Disk max=4096 warn=3072 crit=3584", Assert.Single(host.Uwf.Calls, c => c.StartsWith("overlay", StringComparison.Ordinal)));
    }
}
