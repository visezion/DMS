using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Uwf;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>Contract amendment C-8: the side effects Microsoft documents for enabling UWF are reported and preflight warns about them.</summary>
public class UwfSideEffectsTests
{
    private const string MemoryManagement = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management";
    private const string SessionPower = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";

    private static FakeRegistry Everything(bool enabled)
    {
        var registry = new FakeRegistry();
        registry.Set(MemoryManagement, "PagingFiles", enabled ? new[] { @"?:\pagefile.sys" } : Array.Empty<string>());
        registry.Set(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SystemRestore", "RPSessionInterval", enabled ? 1 : 0);
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\SysMain", "Start", enabled ? 2 : 4);
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\WSearch", "Start", enabled ? 2 : 4);
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\defragsvc", "Start", enabled ? 3 : 4);
        registry.Set(SessionPower, "HiberbootEnabled", enabled ? 1 : 0);
        return registry;
    }

    [Fact]
    public void The_first_enable_changes_are_the_ones_microsoft_documents()
    {
        Assert.Equal(
            new[] { "paging_files", "system_restore", "sysmain", "search_indexing", "fast_boot", "defrag", "bootstatuspolicy" },
            UwfSideEffects.FirstEnableChanges.Select(c => c.Id).ToArray());
        Assert.Equal(
            new[] { "windows_update", "store_update", "registry_reorganization", "maintenance_hour" },
            UwfSideEffects.BlockedOutsideServicing.Select(c => c.Id).ToArray());
    }

    [Fact]
    public void The_description_says_the_changes_are_not_restored_and_the_blocked_features_return_with_servicing()
    {
        Dictionary<string, object?> details = UwfSideEffects.Describe(null);

        var changed = (List<Dictionary<string, object?>>)details["changed_when_the_filter_is_first_enabled"]!;
        Assert.Equal(7, changed.Count);
        Assert.All(changed, c => Assert.Equal(false, c["restored_when_the_filter_is_disabled"]));
        Assert.Equal(4, ((List<Dictionary<string, object?>>)details["blocked_outside_servicing_mode"]!).Count);
        Assert.Contains("NOT undone", (string)details["note"]!);
        Assert.Contains("Microsoft Learn", (string)details["source"]!);
        Assert.False(details.ContainsKey("currently_enabled")); // no registry given: no current state
    }

    [Fact]
    public void Features_that_are_on_are_reported_as_currently_enabled()
    {
        Dictionary<string, object?> details = UwfSideEffects.Describe(Everything(enabled: true));

        Assert.Equal(
            new[] { "paging_files", "system_restore", "sysmain", "search_indexing", "fast_boot", "defrag" },
            ((List<string>)details["currently_enabled"]!).ToArray());
        Assert.Empty((List<string>)details["currently_disabled"]!);
        Assert.Empty((List<string>)details["currently_unknown"]!);
    }

    [Fact]
    public void Features_that_are_off_are_reported_as_currently_disabled()
    {
        Dictionary<string, object?> details = UwfSideEffects.Describe(Everything(enabled: false));

        Assert.Empty((List<string>)details["currently_enabled"]!);
        Assert.Equal(6, ((List<string>)details["currently_disabled"]!).Count);
    }

    [Fact]
    public void Anything_that_cannot_be_read_is_unknown_never_assumed_off()
    {
        IReadOnlyList<SideEffectState> probes = UwfSideEffects.Probe(new FakeRegistry());

        Assert.Equal(6, probes.Count);
        Assert.All(probes, p => Assert.Null(p.Enabled));
    }

    [Theory]
    [InlineData(new[] { @"?:\pagefile.sys" }, true)]
    [InlineData(new[] { @"C:\pagefile.sys 1024 2048" }, true)]
    [InlineData(new[] { "" }, false)]
    [InlineData(new string[0], false)]
    [InlineData(new[] { "  " }, false)]
    public void Paging_files_are_on_when_a_paging_file_is_configured(string[] pagingFiles, bool expected)
    {
        var registry = new FakeRegistry().Set(MemoryManagement, "PagingFiles", pagingFiles);
        Assert.Equal(expected, UwfSideEffects.Probe(registry).Single(p => p.Id == "paging_files").Enabled);
    }

    [Fact]
    public void A_single_string_paging_value_is_understood()
    {
        var registry = new FakeRegistry().Set(MemoryManagement, "PagingFiles", @"?:\pagefile.sys");
        Assert.True(UwfSideEffects.Probe(registry).Single(p => p.Id == "paging_files").Enabled);
    }

    [Theory]
    [InlineData(4, false)]
    [InlineData(3, true)]
    [InlineData(2, true)]
    [InlineData(0, true)]
    public void Services_are_on_unless_their_start_type_is_disabled(int start, bool expected)
    {
        var registry = new FakeRegistry()
            .Set(@"HKLM\SYSTEM\CurrentControlSet\Services\SysMain", "Start", start)
            .Set(@"HKLM\SYSTEM\CurrentControlSet\Services\WSearch", "Start", start)
            .Set(@"HKLM\SYSTEM\CurrentControlSet\Services\defragsvc", "Start", start);

        IReadOnlyList<SideEffectState> probes = UwfSideEffects.Probe(registry);

        Assert.Equal(expected, probes.Single(p => p.Id == "sysmain").Enabled);
        Assert.Equal(expected, probes.Single(p => p.Id == "search_indexing").Enabled);
        Assert.Equal(expected, probes.Single(p => p.Id == "defrag").Enabled);
    }

    [Theory]
    [InlineData(null, 0, null, false)]
    [InlineData(null, 1, null, true)]
    [InlineData(null, 2, null, true)]
    [InlineData(1, 1, null, false)]
    [InlineData(null, null, null, null)]
    public void System_restore_follows_the_policy_then_the_session_interval(int? disableSr, int? interval, object? _, bool? expected)
    {
        var registry = new FakeRegistry();
        if (disableSr is { } policy)
        {
            registry.Set(@"HKLM\SOFTWARE\Policies\Microsoft\Windows NT\SystemRestore", "DisableSR", policy);
        }

        if (interval is { } value)
        {
            registry.Set(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SystemRestore", "RPSessionInterval", value);
        }

        Assert.Equal(expected, UwfSideEffects.Probe(registry).Single(p => p.Id == "system_restore").Enabled);
    }

    [Fact]
    public void Fast_boot_prefers_the_group_policy_value()
    {
        var registry = new FakeRegistry()
            .Set(SessionPower, "HiberbootEnabled", 0)
            .Set(@"HKLM\SOFTWARE\Policies\Microsoft\Windows\System", "HiberbootEnabled", 1);

        Assert.True(UwfSideEffects.Probe(registry).Single(p => p.Id == "fast_boot").Enabled);
    }

    [Fact]
    public async Task The_uwf_provider_reports_the_side_effects_in_its_details_for_a_supported_edition()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.HealthyFrozen);
        h.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\SysMain", "Start", 2);

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        var effects = Assert.IsType<Dictionary<string, object?>>(capability.Details["first_enable_side_effects"]);
        Assert.Contains("sysmain", (List<string>)effects["currently_enabled"]!);
        string json = FreezeJson.Serialize(capability.ToReport());
        Assert.Contains("\"first_enable_side_effects\"", json);
        Assert.Contains("changed_when_the_filter_is_first_enabled", json);
    }

    [Fact]
    public async Task The_details_are_present_even_when_the_feature_is_not_installed_yet_so_the_server_can_warn_before_enabling()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns("Disabled");

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.Equal(ProviderReason.FeatureNotInstalled, capability.Reason);
        Assert.True(capability.Details.ContainsKey("first_enable_side_effects"));
    }

    [Fact]
    public async Task An_unsupported_edition_does_not_carry_them()
    {
        var h = new UwfHarness("Professional");

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Details.ContainsKey("first_enable_side_effects"));
    }
}

public class SideEffectPreflightTests
{
    [Fact]
    public async Task Preflight_warns_when_features_the_filter_turns_off_are_currently_on()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\SysMain", "Start", 2);
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\WSearch", "Start", 2);

        DiagnosticsResult diagnostics = await host.Engine.DiagnosticsAsync(new DiagnosticsRequest(), CancellationToken.None);

        PreflightCheck check = diagnostics.Preflight.Single(c => c.Check == "uwf_side_effects");
        Assert.Equal("warn", check.Status);
        Assert.Contains("SuperFetch", check.Detail);
        Assert.Contains("Windows Search", check.Detail);
        Assert.Contains("does NOT restore", check.Detail);
        Assert.Contains("Windows Update", check.Detail);
    }

    [Fact]
    public async Task Preflight_passes_when_none_of_them_is_on()
    {
        using var host = await TestEngineHost.CreateAsync();
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\SysMain", "Start", 4);
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\WSearch", "Start", 4);
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Services\defragsvc", "Start", 4);
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management", "PagingFiles", Array.Empty<string>());
        host.Registry.Set(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SystemRestore", "RPSessionInterval", 0);
        host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power", "HiberbootEnabled", 0);

        DiagnosticsResult diagnostics = await host.Engine.DiagnosticsAsync(new DiagnosticsRequest(), CancellationToken.None);

        Assert.Equal("pass", diagnostics.Preflight.Single(c => c.Check == "uwf_side_effects").Status);
    }

    [Fact]
    public async Task Preflight_does_not_mention_the_write_filter_side_effects_on_an_unsupported_edition()
    {
        using var host = await TestEngineHost.CreateAsync(h =>
        {
            h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
            h.SystemInfo.Facts = h.SystemInfo.Facts with { EditionId = "Professional" };
        });

        DiagnosticsResult diagnostics = await host.Engine.DiagnosticsAsync(new DiagnosticsRequest(), CancellationToken.None);

        Assert.DoesNotContain(diagnostics.Preflight, c => c.Check == "uwf_side_effects");
    }
}
