using Xunit;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Stub;
using Dms.Freeze.Tests.Support;

namespace Dms.Freeze.Tests.Providers;

/// <summary>The provider catalog, the behaviour hooks that replaced the hard-coded "uwf"/"native" checks, the unchanged <c>auto</c> order and the stub providers.</summary>
public sealed class ProviderCatalogTests
{
    [Fact]
    public void The_catalog_lists_the_four_providers_with_their_names_and_stability()
    {
        Assert.Equal(new[] { "uwf", "native", "vhdx", "recovery" }, ProviderCatalog.All.Select(d => d.Id).ToArray());
        Assert.Equal("Microsoft UWF Provider", ProviderCatalog.Find("uwf")!.DisplayName);
        Assert.Equal("DMS Kernel Protection Provider", ProviderCatalog.Find("native")!.DisplayName);
        Assert.Equal("DMS Native Protection Provider", ProviderCatalog.Find("vhdx")!.DisplayName);
        Assert.Equal("DMS Recovery Provider", ProviderCatalog.Find("recovery")!.DisplayName);
        Assert.Equal(ProviderStability.Production, ProviderCatalog.Find("uwf")!.Stability);
        Assert.Equal(ProviderStability.Research, ProviderCatalog.Find("native")!.Stability);
        Assert.Equal("experimental", ProviderCatalog.Find("vhdx")!.StabilityWire);
        Assert.Equal("experimental", ProviderCatalog.Find("recovery")!.StabilityWire);
        Assert.Equal("native", ProviderCatalog.Native); // the wire id of the kernel provider never changes
    }

    [Fact]
    public void Auto_order_is_uwf_then_native_and_never_includes_vhdx_or_recovery()
    {
        Assert.Equal(new[] { "uwf", "native" }, ProviderCatalog.AutoOrderIds.ToArray());
        Assert.False(ProviderCatalog.Find("vhdx")!.AutoEligible);
        Assert.False(ProviderCatalog.Find("recovery")!.AutoEligible);
    }

    [Theory]
    [InlineData("auto", true)]
    [InlineData("uwf", true)]
    [InlineData("native", true)]
    [InlineData("vhdx", true)]
    [InlineData("recovery", true)]
    [InlineData("kernel", false)]
    [InlineData("UWF", false)]
    [InlineData("", false)]
    [InlineData(null, false)]
    public void Preferences_are_validated_against_the_catalog(string? value, bool valid)
    {
        Assert.Equal(valid, ProviderSelector.IsValidPreference(value));
        Assert.Equal(valid, ProviderCatalog.IsValidPreference(value));
    }

    [Fact]
    public async Task An_unknown_provider_error_lists_every_catalog_id()
    {
        var selector = new ProviderSelector([new FakeProvider("uwf")]);
        FreezeException ex = await Assert.ThrowsAsync<FreezeException>(() => selector.SelectAsync("kernel", CancellationToken.None));
        Assert.Equal(ErrorCodes.InvalidRequest, ex.Code);
        Assert.Contains("Use auto, uwf, native, vhdx or recovery.", ex.Message);
    }

    [Fact]
    public void Behaviour_of_uwf_matches_what_the_engine_used_to_hard_code()
    {
        ProviderBehavior b = ProviderCatalog.BehaviorFor("uwf");
        Assert.False(b.AdvisoryInPreflight);                       // an unavailable UWF fails the preflight
        Assert.True(b.ProbesWriteFilterSideEffects);               // uwfRelevant
        Assert.Equal(ProviderReason.FeatureNotInstalled, b.PrerequisiteReason);
        Assert.Equal("Client-UnifiedWriteFilter", b.PrerequisiteName);
        Assert.False(b.InstallOnModeChange);                       // set_mode only auto-installs for native
        Assert.False(b.InstallRequiresExplicitSelection);          // auto or uwf
        Assert.False(b.InstallRequiresBundledPackage);
        Assert.False(b.InstallOnlyWhenProtecting);
        Assert.Null(b.ThawServedWhenReason);
    }

    [Fact]
    public void Behaviour_of_native_matches_what_the_engine_used_to_hard_code()
    {
        ProviderBehavior b = ProviderCatalog.BehaviorFor("native");
        Assert.True(b.AdvisoryInPreflight);                        // an unavailable driver is a warning
        Assert.False(b.ProbesWriteFilterSideEffects);
        Assert.Equal(ProviderReason.DriverNotInstalled, b.PrerequisiteReason);
        Assert.Equal("DmsFreezeFlt driver", b.PrerequisiteName);
        Assert.True(b.InstallOnModeChange);
        Assert.True(b.InstallRequiresExplicitSelection);           // only when "native" is requested
        Assert.True(b.InstallRequiresBundledPackage);
        Assert.True(b.InstallOnlyWhenProtecting);
        Assert.Equal(ProviderReason.DriverNotInstalled, b.ThawServedWhenReason);
    }

    [Fact]
    public void A_provider_the_catalog_does_not_know_behaves_like_the_default()
    {
        Assert.Same(ProviderBehavior.Default, ProviderCatalog.BehaviorFor("something_new"));
        Assert.Null(ProviderBehavior.Default.PrerequisiteReason);
        Assert.False(ProviderBehavior.Default.AdvisoryInPreflight);
        Assert.Null(ProviderBehavior.Default.ThawServedWhenReason);
        Assert.Equal(int.MaxValue, ProviderCatalog.AutoOrderOf("something_new")); // eligible, sorts after uwf and native
    }

    [Fact]
    public void The_provider_hook_defaults_come_from_the_catalog_by_id()
    {
        Assert.Equal(ProviderCatalog.BehaviorFor("native"), ((IProtectionProvider)new FakeProvider("native", available: false)).Behavior);
        Assert.Equal(ProviderCatalog.BehaviorFor("uwf"), ((IProtectionProvider)new FakeProvider("uwf")).Behavior);
        Assert.Same(ProviderBehavior.Default, ((IProtectionProvider)new FakeProvider("other")).Behavior);
    }

    [Fact]
    public async Task Auto_picks_uwf_first_then_native_regardless_of_registration_order()
    {
        var uwf = new FakeProvider("uwf");
        var native = new FakeProvider("native");
        Assert.Same(uwf, (await new ProviderSelector([uwf, native]).SelectAsync("auto", CancellationToken.None)).Active);
        Assert.Same(uwf, (await new ProviderSelector([native, uwf]).SelectAsync("auto", CancellationToken.None)).Active);

        var uwfDown = new FakeProvider("uwf", available: false);
        ProviderSelection second = await new ProviderSelector([uwfDown, native]).SelectAsync("auto", CancellationToken.None);
        Assert.Same(native, second.Active);
        Assert.Equal("uwf", second.PrimaryCapability!.Id); // the report's primary reason is still the first provider's
    }

    [Fact]
    public async Task Auto_never_chooses_recovery_and_an_available_vhdx_is_authoritative_because_Windows_runs_from_its_layout()
    {
        var vhdx = new FakeProvider("vhdx");
        var recovery = new FakeProvider("recovery");
        var selector = new ProviderSelector([new FakeProvider("uwf", available: false), new FakeProvider("native", available: false), vhdx, recovery]);

        ProviderSelection auto = await selector.SelectAsync("auto", CancellationToken.None);
        Assert.Same(vhdx, auto.Active); // available = Windows is running from the DMS layout
        Assert.Null(auto.OverriddenRequest);
        Assert.Equal(4, auto.Capabilities.Count);
        Assert.Same(vhdx, (await selector.SelectAsync("recovery", CancellationToken.None)).Active); // the layout still wins

        var without = new ProviderSelector([new FakeProvider("uwf", available: false), new FakeProvider("native", available: false), new FakeProvider("vhdx", available: false), recovery]);
        Assert.Null((await without.SelectAsync("auto", CancellationToken.None)).Active); // recovery is never chosen by auto
        Assert.Same(recovery, (await without.SelectAsync("recovery", CancellationToken.None)).Active);
    }

    [Theory]
    [InlineData("uwf")]
    [InlineData("native")]
    public async Task A_configured_provider_that_conflicts_with_the_active_dms_layout_is_overridden_and_remembered(string requested)
    {
        var vhdx = new FakeProvider("vhdx");
        ProviderSelection selection = await new ProviderSelector([new FakeProvider("uwf"), new FakeProvider("native"), vhdx]).SelectAsync(requested, CancellationToken.None);

        Assert.Same(vhdx, selection.Active);
        Assert.Equal(requested, selection.OverriddenRequest);
        Assert.Equal("vhdx", selection.PrimaryCapability!.Id);
        Assert.True(ProviderCatalog.BehaviorFor("vhdx").AuthoritativeWhenAvailable);
        Assert.False(ProviderCatalog.BehaviorFor("uwf").AuthoritativeWhenAvailable);

        ProviderSelection explicitVhdx = await new ProviderSelector([new FakeProvider("uwf"), new FakeProvider("native"), vhdx]).SelectAsync("vhdx", CancellationToken.None);
        Assert.Null(explicitVhdx.OverriddenRequest);
    }

    [Fact]
    public async Task Explicit_uwf_or_native_selection_is_unchanged()
    {
        var uwf = new FakeProvider("uwf");
        var native = new FakeProvider("native");
        var selector = new ProviderSelector([uwf, native]);
        Assert.Same(native, (await selector.SelectAsync("native", CancellationToken.None)).Active);
        Assert.Same(uwf, (await selector.SelectAsync("uwf", CancellationToken.None)).Active);
        Assert.Same(uwf, (await selector.SelectAsync(null, CancellationToken.None)).Active);
        Assert.Equal("auto", (await selector.SelectAsync("  ", CancellationToken.None)).Requested);
    }

    [Theory]
    [InlineData("vhdx")]
    [InlineData("recovery")]
    public async Task A_stub_reports_unavailable_with_not_implemented_and_never_claims_protection(string id)
    {
        var stub = new StubProtectionProvider(id);
        ProviderCapability capability = await stub.DetectAsync(CancellationToken.None);
        Assert.Equal(id, capability.Id);
        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.NotImplemented, capability.Reason);
        Assert.Equal("not_implemented", capability.Reason.ToWire());
        Assert.Equal(ProviderFeatures.None, capability.Features);
        Assert.Equal("experimental", capability.Details["stability"]);
        Assert.Equal(ProviderCatalog.Find(id)!.DisplayName, capability.Details["display_name"]);

        ProviderState state = await stub.ReadStateAsync(["C:"], CancellationToken.None);
        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FilterNext);
    }

    [Fact]
    public async Task A_stub_refuses_every_mutating_call_with_provider_unavailable()
    {
        IProtectionProvider stub = new StubProtectionProvider("vhdx");
        CancellationToken ct = CancellationToken.None;
        var spaces = new PersistentSpacesRequest([], []);
        ProviderOpResult[] results =
        [
            await stub.ConfigureNextSessionAsync(new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), ct),
            await stub.ConfigureOverlayAsync(new OverlayRequest(null, 1024, null, null), ct),
            await stub.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.File, @"C:\x")], ct),
            await stub.RemoveExclusionsAsync([new ExclusionEntry(ExclusionKind.File, @"C:\x")], ct),
            await stub.CommitFileAsync(@"C:\x", ct),
            await stub.CommitRegistryAsync(@"HKLM\SOFTWARE\x", null, ct),
            await stub.SetServicingModeAsync(true, ct),
            await stub.EnsureFeatureInstalledAsync(ct),
            await stub.SafeRestartAsync(ct),
            await stub.PreflightProtectionAsync(["C:"], ct),
            await stub.ConfigurePersistentSpacesAsync(spaces, ct),
            await stub.ReleaseVolumeAsync("C:", ct),
        ];
        Assert.All(results, r =>
        {
            Assert.False(r.Success);
            Assert.Equal(ErrorCodes.ProviderUnavailable, r.ErrorCode);
        });
    }

    [Fact]
    public async Task Selecting_a_stub_explicitly_fails_with_provider_unavailable_and_leaves_auto_alone()
    {
        var uwf = new FakeProvider("uwf");
        var selector = new ProviderSelector([uwf, new FakeProvider("native", available: false), new StubProtectionProvider("vhdx"), new StubProtectionProvider("recovery")]);

        Assert.Same(uwf, (await selector.SelectAsync("auto", CancellationToken.None)).Active);

        ProviderSelection explicitVhdx = await selector.SelectAsync("vhdx", CancellationToken.None);
        Assert.Null(explicitVhdx.Active);
        Assert.Equal(ProviderReason.NotImplemented, explicitVhdx.FailureReason);
        FreezeException ex = Assert.Throws<FreezeException>(() => explicitVhdx.RequireProvider());
        Assert.Equal(ErrorCodes.ProviderUnavailable, ex.Code);
    }

    [Fact]
    public void Stub_providers_are_advisory_in_the_preflight_and_count_as_definitive_unsupported_reasons()
    {
        Assert.True(ProviderCatalog.BehaviorFor("vhdx").AdvisoryInPreflight);
        Assert.True(ProviderCatalog.BehaviorFor("recovery").AdvisoryInPreflight);
        Assert.Equal(ErrorCodes.ProviderUnavailable, ProviderReason.NotImplemented.ToErrorCode());
        Assert.Equal(ErrorCodes.ProviderUnavailable, ProviderReason.ExperimentalDisabled.ToErrorCode());
        Assert.Equal("experimental_disabled", ProviderReason.ExperimentalDisabled.ToWire());
    }
}
