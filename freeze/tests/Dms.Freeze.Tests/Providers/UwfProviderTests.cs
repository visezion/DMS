using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Uwf;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

internal sealed class UwfHarness
{
    public UwfHarness(string? edition = "Enterprise", UwfProviderOptions? options = null)
    {
        Registry = edition is null ? new FakeRegistry() : FakeRegistry.ForEdition(edition);
        Provider = new UwfProtectionProvider(Runner, Registry, Platform, Fs, Clock, options);
    }

    public FakeProcessRunner Runner { get; } = new();

    public FakeRegistry Registry { get; }

    public FakePlatform Platform { get; } = new();

    public FakeFileSystem Fs { get; } = new();

    public FakeClock Clock { get; } = new();

    public UwfProtectionProvider Provider { get; }

    public int PowerShellCalls => Runner.Requests.Count(FakeProcessRunner.IsPowerShell);

    public IEnumerable<ProcessRequest> Uwfmgr => Runner.Requests.Where(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase));

    public static bool IsRead(ProcessRequest r) => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("$result.filter");

    public static bool IsFeature(ProcessRequest r) => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("Get-WindowsOptionalFeature");

    public static Func<ProcessRequest, bool> Script(string marker) =>
        r => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains(marker);

    public void CimReturns(string json) => Runner.When(IsRead, FakeProcessRunner.PowerShellOutput(json));

    public void FeatureReturns(string state) => Runner.When(IsFeature, FakeProcessRunner.PowerShellOutput(new { state, restart_needed = false }));

    public void StepsReturn(string marker, params (string Step, bool Ok, string Detail)[] steps) =>
        Runner.When(Script(marker), FakeProcessRunner.PowerShellOutput(new
        {
            steps = steps.Select(s => new { step = s.Step, ok = s.Ok, detail = s.Detail }).ToArray(),
        }));

    public void UwfmgrSucceeds() =>
        Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase), new ProcessResult(0, "The command completed successfully.", string.Empty));

    public static JsonElement InputOf(ProcessRequest r) => FakeProcessRunner.InputOf(r)!.Value;
}

public class UwfDetectionTests
{
    [Fact]
    public async Task Not_windows_is_reported_without_running_anything()
    {
        var h = new UwfHarness();
        h.Platform.IsWindows = false;

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.NotWindows, capability.Reason);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task An_unreadable_edition_is_probe_failed_never_available()
    {
        var h = new UwfHarness(edition: null);

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.ProbeFailed, capability.Reason);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task Windows_Pro_is_edition_unsupported_and_nothing_is_run()
    {
        var h = new UwfHarness("Professional");

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.EditionUnsupported, capability.Reason);
        Assert.Equal(ProviderFeatures.None, capability.Features);
        Assert.Equal("Professional", capability.Details["edition_id"]);
        Assert.Contains("Enterprise", (string[])capability.Details["supported_edition_ids"]!);
        Assert.Empty(h.Runner.Requests);
    }

    [Theory]
    [InlineData("Professional")]
    [InlineData("ProfessionalEducation")]
    [InlineData("ProfessionalWorkstation")]
    [InlineData("Core")]
    [InlineData("ServerRdsh")]
    [InlineData("WeirdFutureSku")]
    public async Task Every_edition_outside_the_allowlist_is_unavailable_even_if_the_filter_would_answer(string edition)
    {
        var h = new UwfHarness(edition);
        h.CimReturns(UwfSamples.HealthyFrozen); // would "prove" the filter exists; the edition gate must still win

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.EditionUnsupported, capability.Reason);
        Assert.Empty(h.Runner.Requests);
    }

    [Theory]
    [InlineData("Enterprise")]
    [InlineData("EnterpriseS")]
    [InlineData("Education")]
    [InlineData("IoTEnterprise")]
    public async Task An_allowlisted_edition_with_a_readable_filter_is_available(string edition)
    {
        var h = new UwfHarness(edition);
        h.CimReturns(UwfSamples.HealthyFrozen);

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal(ProviderReason.Ok, capability.Reason);
        Assert.Equal("cim", capability.Details["source"]);
        Assert.True(capability.Features.HasFlag(ProviderFeatures.SafeRestart));
        Assert.True(capability.Features.HasFlag(ProviderFeatures.DomainSecretPersistence));
    }

    [Theory]
    [InlineData("Disabled", ProviderReason.FeatureNotInstalled)]
    [InlineData("Absent", ProviderReason.FeatureNotInstalled)]
    [InlineData("EnablePending", ProviderReason.FeaturePendingRestart)]
    [InlineData("DisablePending", ProviderReason.FeaturePendingRestart)]
    [InlineData("Enabled", ProviderReason.ProbeFailed)]
    [InlineData("SomethingElse", ProviderReason.ProbeFailed)]
    public async Task When_the_classes_are_absent_the_feature_state_explains_why(string featureState, ProviderReason expected)
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns(featureState);

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(expected, capability.Reason);
    }

    [Fact]
    public async Task An_unknown_feature_name_means_not_installed()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.Runner.When(UwfHarness.IsFeature, FakeProcessRunner.PowerShellFatal("PowerShellException", "Feature name Client-UnifiedWriteFilter is unknown."));

        Assert.Equal(ProviderReason.FeatureNotInstalled, (await h.Provider.DetectAsync(CancellationToken.None)).Reason);
    }

    [Fact]
    public async Task An_elevation_error_while_querying_the_feature_is_not_elevated()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.Runner.When(UwfHarness.IsFeature, FakeProcessRunner.PowerShellFatal("COMException", "The requested operation requires elevation."));

        Assert.Equal(ProviderReason.NotElevated, (await h.Provider.DetectAsync(CancellationToken.None)).Reason);
    }

    [Fact]
    public async Task Access_denied_on_the_filter_class_is_not_elevated()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.AccessDenied);

        Assert.Equal(ProviderReason.NotElevated, (await h.Provider.DetectAsync(CancellationToken.None)).Reason);
    }

    [Fact]
    public async Task When_powershell_cannot_run_and_uwfmgr_is_missing_the_tool_is_missing()
    {
        var h = new UwfHarness();

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.ToolMissing, capability.Reason);
        Assert.Equal(false, capability.Details["uwfmgr_present"]);
    }

    [Fact]
    public async Task When_powershell_cannot_run_and_uwfmgr_output_is_not_understood_the_probe_failed()
    {
        var h = new UwfHarness();
        h.Fs.WithFile(@"C:\Windows\System32\uwfmgr.exe");
        h.Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase), new ProcessResult(0, "gibberish", string.Empty));

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.ProbeFailed, capability.Reason);
    }

    [Fact]
    public async Task When_powershell_cannot_run_but_uwfmgr_answers_the_provider_is_available_through_the_tool()
    {
        var h = new UwfHarness();
        h.Fs.WithFile(@"C:\Windows\System32\uwfmgr.exe");
        h.Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase),
            new ProcessResult(0, "Current Session Settings\nFilter state: ON\nNext Session Settings\nFilter state: ON\n", string.Empty));

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal("uwfmgr", capability.Details["source"]);
        Assert.False(capability.Features.HasFlag(ProviderFeatures.DomainSecretPersistence));
    }

    [Fact]
    public async Task A_powershell_timeout_is_not_taken_as_evidence_that_uwf_is_missing()
    {
        var h = new UwfHarness();
        h.Runner.When(UwfHarness.IsRead, new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true));

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.NotEqual(ProviderReason.FeatureNotInstalled, capability.Reason);
        Assert.NotEqual(ProviderReason.EditionUnsupported, capability.Reason);
    }

    [Fact]
    public async Task Capability_detection_is_cached_for_a_short_time()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.HealthyFrozen);

        await h.Provider.DetectAsync(CancellationToken.None);
        await h.Provider.DetectAsync(CancellationToken.None);
        Assert.Equal(1, h.PowerShellCalls);

        h.Clock.Advance(TimeSpan.FromSeconds(31));
        await h.Provider.DetectAsync(CancellationToken.None);
        Assert.Equal(2, h.PowerShellCalls);
    }

    [Theory]
    [InlineData("Enabled", UwfFeatureState.Enabled)]
    [InlineData("enabled", UwfFeatureState.Enabled)]
    [InlineData("Disabled", UwfFeatureState.Disabled)]
    [InlineData("Absent", UwfFeatureState.Disabled)]
    [InlineData("EnablePending", UwfFeatureState.EnablePending)]
    [InlineData("DisablePending", UwfFeatureState.DisablePending)]
    [InlineData("???", UwfFeatureState.Failed)]
    [InlineData(null, UwfFeatureState.Failed)]
    public void Feature_state_names_from_powershell(string? text, UwfFeatureState expected) =>
        Assert.Equal(expected, UwfProtectionProvider.MapFeatureState(text));

    [Theory]
    [InlineData(0, "Feature Name : Client-UnifiedWriteFilter\r\nState : Enabled\r\n", UwfFeatureState.Enabled)]
    [InlineData(0, "State : Disabled", UwfFeatureState.Disabled)]
    [InlineData(0, "State : Enable Pending", UwfFeatureState.EnablePending)]
    [InlineData(0, "State : Disable Pending", UwfFeatureState.DisablePending)]
    [InlineData(740, "Error: 740\r\nElevated permissions are required to run DISM.", UwfFeatureState.ElevationRequired)]
    [InlineData(-2146498548, "Error: 0x800f080c\r\nFeature name Client-UnifiedWriteFilter is unknown.", UwfFeatureState.UnknownFeature)]
    [InlineData(0, "Status : Aktiviert", UwfFeatureState.Failed)]
    [InlineData(1, "State : Enabled", UwfFeatureState.Failed)]
    [InlineData(0, "", UwfFeatureState.Failed)]
    public void Dism_output_parsing(int exitCode, string output, UwfFeatureState expected) =>
        Assert.Equal(expected, UwfProtectionProvider.ParseDismFeatureInfo(new ProcessResult(exitCode, output, string.Empty)));

    [Fact]
    public void A_timed_out_or_unstartable_dism_is_failed()
    {
        Assert.Equal(UwfFeatureState.Failed, UwfProtectionProvider.ParseDismFeatureInfo(new ProcessResult(-1, "", "", TimedOut: true)));
        Assert.Equal(UwfFeatureState.Failed, UwfProtectionProvider.ParseDismFeatureInfo(new ProcessResult(-1, "", "", StartError: "no")));
    }
}

public class UwfStateReadTests
{
    [Fact]
    public async Task An_unavailable_provider_reads_as_a_failure_without_touching_the_machine()
    {
        var h = new UwfHarness("Professional");

        ProviderState state = await h.Provider.ReadStateAsync(["C:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        Assert.Null(state.FilterCurrent);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task A_healthy_machine_is_read_through_cim()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.HealthyFrozen);

        ProviderState state = await h.Provider.ReadStateAsync(["C:"], CancellationToken.None);

        Assert.Equal("cim", state.Source);
        Assert.True(state.FilterCurrent);
        Assert.True(ProviderStateAnalysis.ProtectedCurrent(state, "C:"));
    }

    [Fact]
    public async Task When_cim_fails_the_uwfmgr_fallback_is_used_and_the_issue_is_recorded()
    {
        var h = new UwfHarness();
        int reads = 0;
        h.Runner.When(UwfHarness.IsRead, _ => ++reads == 1
            ? FakeProcessRunner.PowerShellOutput(UwfSamples.HealthyFrozen)          // capability detection succeeds
            : new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true));    // the state read then times out
        h.Fs.WithFile(@"C:\Windows\System32\uwfmgr.exe");
        const string text = "Current Session Settings\nFilter state: ON\nNext Session Settings\nFilter state: OFF\n";
        h.Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase), new ProcessResult(0, text, string.Empty));

        ProviderState state = await h.Provider.ReadStateAsync(["C:"], CancellationToken.None);

        Assert.Equal("uwfmgr", state.Source);
        Assert.True(state.FilterCurrent);
        Assert.False(state.FilterNext);
        Assert.Contains(state.Issues, i => i.Contains("uwfmgr fallback"));
    }

    [Fact]
    public async Task When_everything_fails_the_state_is_a_failure_never_unprotected()
    {
        var h = new UwfHarness();
        int reads = 0;
        h.Runner.When(UwfHarness.IsRead, _ => ++reads == 1
            ? FakeProcessRunner.PowerShellOutput(UwfSamples.HealthyFrozen)
            : new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true));
        h.Fs.WithFile(@"C:\Windows\System32\uwfmgr.exe");
        h.Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase), new ProcessResult(5, string.Empty, "Access is denied."));

        ProviderState state = await h.Provider.ReadStateAsync(["C:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FilterNext);
        Assert.Empty(state.Volumes);
        Assert.Contains("CIM read failed", state.Error);
    }
}

public class UwfMutationTests
{
    [Fact]
    public async Task Configuring_the_next_session_sends_validated_data_through_the_environment_only()
    {
        var h = new UwfHarness();
        h.StepsReturn("'Protect'", ("volume.protect C:", true, "0x00000000"), ("filter.enable", true, "0x00000000"));

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["c:"] = true }), CancellationToken.None);

        Assert.True(result.Success);
        Assert.Equal(2, result.Steps.Count);
        ProcessRequest request = h.Runner.Requests.Single();
        JsonElement input = UwfHarness.InputOf(request);
        Assert.True(input.GetProperty("filter").GetBoolean());
        JsonElement volume = input.GetProperty("volumes")[0];
        Assert.Equal("C:", volume.GetProperty("drive").GetString());
        Assert.True(volume.GetProperty("protect").GetBoolean());

        // The command line carries only the constant script.
        Assert.EndsWith("powershell.exe", request.FileName);
        Assert.Contains("-NoProfile", request.Arguments);
        Assert.Contains("-NonInteractive", request.Arguments);
        Assert.DoesNotContain(request.Arguments, a => a.Contains("C:"));
    }

    [Fact]
    public async Task Hostile_exclusion_text_cannot_reach_the_script_text()
    {
        var h = new UwfHarness();
        h.StepsReturn("AddExclusion", ("ok", true, "0x00000000"));
        const string hostile = @"C:\x'; Remove-Item C:\ -Recurse -Force #";

        await h.Provider.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.File, hostile)], CancellationToken.None);

        ProcessRequest request = h.Runner.Requests.Single();
        Assert.DoesNotContain("Remove-Item", FakeProcessRunner.ScriptOf(request));
        Assert.DoesNotContain(request.Arguments, a => a.Contains("Remove-Item"));
        Assert.Contains("Remove-Item", UwfHarness.InputOf(request).GetProperty("items")[0].GetProperty("path").GetString());
    }

    [Theory]
    [InlineData("C")]
    [InlineData("CC:")]
    [InlineData("C: ; evil")]
    [InlineData("")]
    public async Task A_malformed_drive_is_rejected_before_anything_runs(string drive)
    {
        var h = new UwfHarness();

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { [drive] = true }), CancellationToken.None);

        // "C" and "C:\" are not accepted at this level (the engine normalises them first).
        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task A_generic_cim_failure_is_retried_with_uwfmgr()
    {
        var h = new UwfHarness();
        h.StepsReturn("'Protect'", ("volume.protect C:", true, "ok"), ("filter.enable", false, "0x80041001"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), CancellationToken.None);

        // CIM failed generically, so the same changes were repeated with uwfmgr.exe, which succeeded.
        Assert.True(result.Success);
        Assert.Contains(h.Uwfmgr, r => r.Arguments.SequenceEqual(["volume", "protect", "C:"]));
        Assert.Contains(h.Uwfmgr, r => r.Arguments.SequenceEqual(["filter", "enable"]));
    }

    [Fact]
    public async Task When_uwfmgr_also_fails_the_failure_is_reported()
    {
        var h = new UwfHarness();
        h.StepsReturn("'Protect'", ("filter.enable", false, "0x80041001"));
        h.Runner.When(r => r.FileName.EndsWith("uwfmgr.exe", StringComparison.OrdinalIgnoreCase), new ProcessResult(1, string.Empty, "The filter could not be enabled."));

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InternalError, result.ErrorCode);
        Assert.Contains("could not be enabled", result.Message);
    }

    [Fact]
    public async Task Access_denied_is_not_elevated_and_does_not_fall_back_to_uwfmgr()
    {
        var h = new UwfHarness();
        h.StepsReturn("'Protect'", ("volume.protect C:", false, "Access is denied."));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.NotElevated, result.ErrorCode);
        Assert.Empty(h.Uwfmgr);
    }

    [Fact]
    public async Task When_powershell_cannot_start_the_changes_are_made_with_uwfmgr()
    {
        var h = new UwfHarness();
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(false, new Dictionary<string, bool> { ["C:"] = false }), CancellationToken.None);

        Assert.True(result.Success);
        Assert.Contains(h.Uwfmgr, r => r.Arguments.SequenceEqual(["volume", "unprotect", "C:"]));
        Assert.Contains(h.Uwfmgr, r => r.Arguments.SequenceEqual(["filter", "disable"]));
    }

    [Fact]
    public async Task Overlay_type_and_size_changes_are_refused_while_the_filter_is_on()
    {
        var h = new UwfHarness();
        h.StepsReturn("overlay.config", ("overlay.config", false, "filter_enabled_in_current_session: UWF is enabled in the current session"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Disk, 4096, null, null), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.StateConflict, result.ErrorCode);
        Assert.Empty(h.Uwfmgr);
    }

    [Fact]
    public async Task An_unchanged_overlay_step_is_a_success_and_nothing_falls_back_to_uwfmgr()
    {
        // While the filter is on, the script reports a type and size that equal the next-session values as a successful "unchanged" step.
        var h = new UwfHarness();
        h.StepsReturn("overlay.config", ("overlay.config", true, "unchanged: the requested overlay type and size are already configured for the next session"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Disk, 4096, null, null), CancellationToken.None);

        Assert.True(result.Success);
        Assert.Contains(result.Steps, s => s.Ok && s.Detail!.StartsWith("unchanged", StringComparison.Ordinal));
        Assert.Empty(h.Uwfmgr);
        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.Equal(1, input.GetProperty("type").GetInt32());
        Assert.Equal(4096, input.GetProperty("max_size_mb").GetInt32());
    }

    [Fact]
    public async Task Overlay_settings_are_mapped_to_the_documented_values()
    {
        var h = new UwfHarness();
        h.StepsReturn("overlay.config", ("overlay.SetMaximumSize", true, "0x0"), ("overlay.SetType", true, "0x0"));

        ProviderOpResult result = await h.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Disk, 4096, 3072, 3584), CancellationToken.None);

        Assert.True(result.Success);
        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.Equal(1, input.GetProperty("type").GetInt32()); // 0 = RAM, 1 = DISK
        Assert.Equal(4096, input.GetProperty("max_size_mb").GetInt32());
        Assert.Equal(3072, input.GetProperty("warning_mb").GetInt32());
        Assert.Equal(3584, input.GetProperty("critical_mb").GetInt32());

        var ram = new UwfHarness();
        ram.StepsReturn("overlay.config", ("overlay.SetType", true, "0x0"));
        await ram.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Ram, null, null, null), CancellationToken.None);
        Assert.Equal(0, UwfHarness.InputOf(ram.Runner.Requests.Single()).GetProperty("type").GetInt32());
    }

    [Fact]
    public async Task An_overlay_request_with_nothing_to_change_does_nothing()
    {
        var h = new UwfHarness();
        Assert.True((await h.Provider.ConfigureOverlayAsync(new OverlayRequest(null, null, null, null), CancellationToken.None)).Success);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task File_exclusions_are_sent_as_drive_plus_volume_relative_path()
    {
        var h = new UwfHarness();
        h.StepsReturn("AddExclusion", ("file.AddExclusion C:\\ProgramData\\DMS\\Telemetry", true, "0x0"));

        ProviderOpResult result = await h.Provider.AddExclusionsAsync(
            [new ExclusionEntry(ExclusionKind.File, @"C:\ProgramData\DMS\Telemetry")], CancellationToken.None);

        Assert.True(result.Success);
        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.False(input.GetProperty("remove").GetBoolean());
        JsonElement item = input.GetProperty("items")[0];
        Assert.Equal("C:", item.GetProperty("drive").GetString());
        Assert.Equal(@"\ProgramData\DMS\Telemetry", item.GetProperty("path").GetString());
    }

    [Fact]
    public async Task Exclusions_can_be_removed()
    {
        var h = new UwfHarness();
        h.StepsReturn("RemoveExclusion", ("file.RemoveExclusion x", true, "0x0"));

        await h.Provider.RemoveExclusionsAsync([new ExclusionEntry(ExclusionKind.File, @"C:\Data\Old")], CancellationToken.None);

        Assert.True(UwfHarness.InputOf(h.Runner.Requests.Single()).GetProperty("remove").GetBoolean());
    }

    [Theory]
    [InlineData(@"C:\")]
    [InlineData(@"C:")]
    [InlineData(@"Windows\Temp")]
    [InlineData("")]
    public async Task A_file_exclusion_that_is_not_canonical_is_rejected(string path)
    {
        var h = new UwfHarness();
        ProviderOpResult result = await h.Provider.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.File, path)], CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task Registry_exclusions_use_the_HKEY_LOCAL_MACHINE_spelling()
    {
        var h = new UwfHarness();
        h.StepsReturn("registry.", ("registry.AddExclusion", true, "0x0"));

        await h.Provider.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.Registry, @"HKLM\SOFTWARE\Vendor\App")], CancellationToken.None);

        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.Equal(@"HKEY_LOCAL_MACHINE\SOFTWARE\Vendor\App", input.GetProperty("keys")[0].GetString());
        Assert.Equal(JsonValueKind.Null, input.GetProperty("persist_domain_secret").ValueKind);
    }

    [Fact]
    public async Task The_machine_account_secret_is_persisted_through_the_dedicated_setting_never_as_a_key_exclusion()
    {
        var h = new UwfHarness();
        h.StepsReturn("registry.", ("registry.PersistDomainSecretKey=True", true, "set"));

        await h.Provider.AddExclusionsAsync(
            [new ExclusionEntry(ExclusionKind.Registry, ExclusionPolicy_DomainSecret)], CancellationToken.None);

        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.True(input.GetProperty("persist_domain_secret").GetBoolean());
        Assert.Equal(0, input.GetProperty("keys").GetArrayLength());
        Assert.DoesNotContain("MACHINE.ACC", input.GetRawText());
    }

    private const string ExclusionPolicy_DomainSecret = @"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC";

    [Fact]
    public async Task Removing_the_machine_account_secret_entry_turns_the_setting_off()
    {
        var h = new UwfHarness();
        h.StepsReturn("registry.", ("registry.PersistDomainSecretKey=False", true, "set"));

        await h.Provider.RemoveExclusionsAsync([new ExclusionEntry(ExclusionKind.Registry, ExclusionPolicy_DomainSecret)], CancellationToken.None);

        Assert.False(UwfHarness.InputOf(h.Runner.Requests.Single()).GetProperty("persist_domain_secret").GetBoolean());
    }

    [Fact]
    public async Task There_is_no_uwfmgr_fallback_for_the_domain_secret_setting()
    {
        var h = new UwfHarness();
        h.StepsReturn("registry.", ("registry.PersistDomainSecretKey=True", false, "some failure"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.AddExclusionsAsync([new ExclusionEntry(ExclusionKind.Registry, ExclusionPolicy_DomainSecret)], CancellationToken.None);

        Assert.False(result.Success);
        Assert.Empty(h.Uwfmgr);
    }

    [Fact]
    public async Task File_commit_uses_the_volume_relative_path_and_falls_back_to_uwfmgr()
    {
        var h = new UwfHarness();
        h.StepsReturn("'CommitFile'", ("file.commit", false, "weird failure"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.CommitFileAsync(@"C:\Data\settings.json", CancellationToken.None);

        Assert.True(result.Success);
        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.First(FakeProcessRunner.IsPowerShell));
        Assert.Equal("C:", input.GetProperty("drive").GetString());
        Assert.Equal(@"\Data\settings.json", input.GetProperty("path").GetString());
        Assert.Contains(h.Uwfmgr, r => r.Arguments.SequenceEqual(["file", "commit", @"C:\Data\settings.json"]));
    }

    [Fact]
    public async Task Registry_commit_converts_the_key_and_passes_the_value_name()
    {
        var h = new UwfHarness();
        h.StepsReturn("'CommitRegistry'", ("registry.commit", true, "0x0"));

        ProviderOpResult result = await h.Provider.CommitRegistryAsync(@"HKLM\SOFTWARE\Vendor", "Setting", CancellationToken.None);

        Assert.True(result.Success);
        JsonElement input = UwfHarness.InputOf(h.Runner.Requests.Single());
        Assert.Equal(@"HKEY_LOCAL_MACHINE\SOFTWARE\Vendor", input.GetProperty("key").GetString());
        Assert.Equal("Setting", input.GetProperty("value").GetString());
    }

    [Fact]
    public async Task Servicing_mode_and_safe_restart_run_their_scripts()
    {
        var h = new UwfHarness();
        h.StepsReturn("servicing.disable", ("servicing.enable", true, "0x0"));
        h.StepsReturn("RestartSystem", ("filter.RestartSystem", true, "0x0"));

        Assert.True((await h.Provider.SetServicingModeAsync(true, CancellationToken.None)).Success);
        Assert.True(UwfHarness.InputOf(h.Runner.Requests.Single()).GetProperty("enabled").GetBoolean());
        Assert.True((await h.Provider.SafeRestartAsync(CancellationToken.None)).Success);
    }

    [Fact]
    public async Task A_script_that_crashes_is_reported_not_swallowed()
    {
        var h = new UwfHarness();
        h.Runner.When(UwfHarness.Script("'Protect'"), FakeProcessRunner.PowerShellFatal("RuntimeException", "something broke"));
        h.UwfmgrSucceeds();

        ProviderOpResult result = await h.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), CancellationToken.None);

        // A generic script failure is retried with uwfmgr.
        Assert.True(result.Success);
        Assert.NotEmpty(h.Uwfmgr);
    }

    [Fact]
    public void Steps_are_interpreted_from_the_script_result()
    {
        PowerShellResult ok = PowerShellRunner_Parse("""{"steps":[{"step":"a","ok":true,"detail":"x"},{"step":"b","ok":true,"detail":null}]}""");
        ProviderOpResult good = UwfProtectionProvider.InterpretSteps(ok);
        Assert.True(good.Success);
        Assert.Equal(2, good.Steps.Count);

        PowerShellResult single = PowerShellRunner_Parse("""{"steps":{"step":"only","ok":true,"detail":"unwrapped single object"}}""");
        Assert.True(UwfProtectionProvider.InterpretSteps(single).Success);

        PowerShellResult bad = PowerShellRunner_Parse("""{"steps":[{"step":"a","ok":true},{"step":"b","ok":false,"detail":"Access is denied."}]}""");
        ProviderOpResult failed = UwfProtectionProvider.InterpretSteps(bad);
        Assert.False(failed.Success);
        Assert.Equal(ErrorCodes.NotElevated, failed.ErrorCode);
        Assert.Contains("b failed", failed.Message);

        PowerShellResult none = PowerShellRunner_Parse("""{"nothing":true}""");
        Assert.Equal(ErrorCodes.InternalError, UwfProtectionProvider.InterpretSteps(none).ErrorCode);
    }

    private static PowerShellResult PowerShellRunner_Parse(string json) =>
        Dms.Freeze.Core.Platform.PowerShellRunner.Parse(FakeProcessRunner.PowerShellOutput(json));

    [Theory]
    [InlineData("Access is denied.", ErrorCodes.NotElevated)]
    [InlineData("0x80070005", ErrorCodes.NotElevated)]
    [InlineData("Invalid class ", ErrorCodes.ProviderUnavailable)]
    [InlineData("UWF_Filter instance not found", ErrorCodes.ProviderUnavailable)]
    [InlineData("filter_enabled_in_current_session: x", ErrorCodes.StateConflict)]
    [InlineData("something unexpected", ErrorCodes.InternalError)]
    public void Failure_details_map_to_contract_error_codes(string detail, string expected) =>
        Assert.Equal(expected, UwfProtectionProvider.MapFailureCode(detail));
}

public class UwfFeatureInstallTests
{
    private static ProcessResult Dism(int exit) => new(exit, "Deployment Image Servicing and Management tool", string.Empty);

    private static bool IsDism(ProcessRequest r) => r.FileName.EndsWith("dism.exe", StringComparison.OrdinalIgnoreCase);

    [Fact]
    public async Task Nothing_is_done_when_the_filter_already_works()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.HealthyFrozen);

        ProviderOpResult result = await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.True(result.Success);
        Assert.DoesNotContain(h.Runner.Requests, IsDism);
    }

    [Fact]
    public async Task An_unsupported_edition_is_never_enabled()
    {
        var h = new UwfHarness("Professional");

        ProviderOpResult result = await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.EditionUnsupported, result.ErrorCode);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public async Task A_pending_restart_is_reported_without_running_dism()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns("EnablePending");

        ProviderOpResult result = await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.Equal(ErrorCodes.RestartRequired, result.ErrorCode);
        Assert.DoesNotContain(h.Runner.Requests, IsDism);
    }

    [Theory]
    [InlineData(3010, ErrorCodes.RestartRequired)]
    [InlineData(740, ErrorCodes.NotElevated)]
    [InlineData(1, ErrorCodes.InstallFailed)]
    public async Task Enabling_the_feature_maps_the_dism_exit_code(int exitCode, string expectedCode)
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns("Disabled");
        h.Runner.When(IsDism, Dism(exitCode));

        ProviderOpResult result = await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(expectedCode, result.ErrorCode);
        ProcessRequest dism = h.Runner.Requests.Single(IsDism);
        Assert.Equal(new[] { "/online", "/Enable-Feature", "/FeatureName:Client-UnifiedWriteFilter", "/All", "/NoRestart" }, dism.Arguments.ToArray());
    }

    [Fact]
    public async Task Exit_code_zero_without_a_working_filter_still_needs_a_restart()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns("Disabled");
        h.Runner.When(IsDism, Dism(0));

        ProviderOpResult result = await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.Equal(ErrorCodes.RestartRequired, result.ErrorCode);
    }

    [Fact]
    public async Task A_dism_that_cannot_start_is_an_install_failure()
    {
        var h = new UwfHarness();
        h.CimReturns(UwfSamples.ClassAbsent);
        h.FeatureReturns("Disabled");
        h.Runner.When(IsDism, new ProcessResult(-1, "", "", StartError: "not found"));

        Assert.Equal(ErrorCodes.InstallFailed, (await h.Provider.EnsureFeatureInstalledAsync(CancellationToken.None)).ErrorCode);
    }
}

public class UwfmgrFallbackInterpretationTests
{
    [Fact]
    public void Exit_zero_is_success()
    {
        Assert.True(UwfmgrFallback.Interpret("filter enable", new ProcessResult(0, "ok", string.Empty)).Success);
    }

    [Theory]
    [InlineData(5)]
    public void Access_denied_exit_codes_are_not_elevated(int exitCode)
    {
        ProviderOpResult result = UwfmgrFallback.Interpret("filter enable", new ProcessResult(exitCode, string.Empty, "Access is denied."));
        Assert.Equal(ErrorCodes.NotElevated, result.ErrorCode);
    }

    [Fact]
    public void An_already_present_exclusion_is_not_an_error()
    {
        ProviderOpResult result = UwfmgrFallback.Interpret("file add-exclusion C:\\x", new ProcessResult(1, "The exclusion already exists.", string.Empty));
        Assert.True(result.Success);

        ProviderOpResult other = UwfmgrFallback.Interpret("file commit C:\\x", new ProcessResult(1, "already", string.Empty));
        Assert.False(other.Success);
    }

    [Fact]
    public void Timeouts_and_start_failures_are_reported()
    {
        Assert.Equal(ErrorCodes.Timeout, UwfmgrFallback.Interpret("x", new ProcessResult(-1, "", "", TimedOut: true)).ErrorCode);
        Assert.Equal(ErrorCodes.ProviderUnavailable, UwfmgrFallback.Interpret("x", new ProcessResult(-1, "", "", StartError: "gone")).ErrorCode);
    }
}
