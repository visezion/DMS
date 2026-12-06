using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Uwf;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// Samples in this file are SYNTHETIC, based on the documented UWF WMI classes (Microsoft Learn: UWF_Filter, UWF_Volume,
/// UWF_Overlay, UWF_OverlayConfig, UWF_RegistryFilter, UWF_Servicing) wrapped in the section format our own read script produces.
/// They were not captured from a UWF-enabled machine.
/// </summary>
internal static class UwfSamples
{
    public const string HealthyFrozen = """
        {
          "namespace": "root\\standardcimv2\\embedded",
          "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "CurrentEnabled": true, "NextEnabled": true } ] },
          "volumes": { "ok": true, "items": [
            { "CurrentSession": true,  "DriveLetter": "C:", "VolumeName": "\\\\?\\Volume{11111111-1111-1111-1111-111111111111}\\", "Protected": true, "BindByDriveLetter": true,
              "ExclusionsOk": true, "ExclusionsError": null, "Exclusions": [ "\\ProgramData\\DMS\\Freeze\\state" ] },
            { "CurrentSession": false, "DriveLetter": "C:", "VolumeName": "\\\\?\\Volume{11111111-1111-1111-1111-111111111111}\\", "Protected": true, "BindByDriveLetter": true,
              "ExclusionsOk": true, "ExclusionsError": null, "Exclusions": [ "\\ProgramData\\DMS\\Freeze\\state", "\\ProgramData\\DMS\\Telemetry" ] }
          ] },
          "overlay": { "ok": true, "items": [ { "OverlayConsumption": 312, "AvailableSpace": 3784, "CriticalOverlayThreshold": 3584, "WarningOverlayThreshold": 3072 } ] },
          "overlay_config": { "ok": true, "items": [
            { "CurrentSession": true,  "Type": 1, "MaximumSize": 4096 },
            { "CurrentSession": false, "Type": 1, "MaximumSize": 8192 }
          ] },
          "registry": { "ok": true, "items": [
            { "CurrentSession": true,  "PersistDomainSecretKey": true,  "PersistTSCAL": true, "ExclusionsOk": true, "ExclusionsError": null, "Exclusions": [ "HKEY_LOCAL_MACHINE\\SOFTWARE\\Vendor" ] },
            { "CurrentSession": false, "PersistDomainSecretKey": false, "PersistTSCAL": true, "ExclusionsOk": true, "ExclusionsError": null, "Exclusions": [ ] }
          ] },
          "servicing": { "ok": true, "items": [
            { "CurrentSession": true,  "ServicingEnabled": false },
            { "CurrentSession": false, "ServicingEnabled": true }
          ] }
        }
        """;

    public const string FilterOnlyOkOthersFailed = """
        {
          "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "CurrentEnabled": true, "NextEnabled": false } ] },
          "volumes": { "ok": false, "error": { "type": "CimException", "message": "Access is denied", "native": "AccessDenied" } },
          "overlay": { "ok": false, "error": { "type": "CimException", "message": "boom", "native": "Failed" } },
          "overlay_config": { "ok": false, "error": { "type": "CimException", "message": "boom", "native": "Failed" } },
          "registry": { "ok": false, "error": { "type": "CimException", "message": "boom", "native": "Failed" } },
          "servicing": { "ok": false, "error": { "type": "CimException", "message": "boom", "native": "Failed" } }
        }
        """;

    public const string ClassAbsent = """
        { "namespace": "root\\standardcimv2\\embedded",
          "filter": { "ok": false, "error": { "type": "CimException", "message": "Invalid class ", "native": "InvalidClass" } },
          "volumes": { "ok": false, "error": { "type": "CimException", "message": "Invalid class ", "native": "InvalidClass" } } }
        """;

    public const string AccessDenied = """
        { "filter": { "ok": false, "error": { "type": "CimException", "message": "Access is denied", "native": "AccessDenied" } } }
        """;

    public const string FilterOffNothingListed = """
        {
          "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "CurrentEnabled": false, "NextEnabled": false } ] },
          "volumes": { "ok": true, "items": [ ] },
          "overlay": { "ok": true, "items": [ { "OverlayConsumption": 0, "AvailableSpace": 1024, "CriticalOverlayThreshold": 1024, "WarningOverlayThreshold": 512 } ] },
          "overlay_config": { "ok": true, "items": [ { "CurrentSession": true, "Type": 0, "MaximumSize": 1024 }, { "CurrentSession": false, "Type": 0, "MaximumSize": 1024 } ] },
          "registry": { "ok": true, "items": [
            { "CurrentSession": true,  "PersistDomainSecretKey": true, "PersistTSCAL": true, "ExclusionsOk": true, "Exclusions": [ ] },
            { "CurrentSession": false, "PersistDomainSecretKey": true, "PersistTSCAL": true, "ExclusionsOk": true, "Exclusions": [ ] }
          ] },
          "servicing": { "ok": true, "items": [ { "CurrentSession": true, "ServicingEnabled": false }, { "CurrentSession": false, "ServicingEnabled": false } ] }
        }
        """;

    public static JsonElement Parse(string json)
    {
        using JsonDocument doc = JsonDocument.Parse(json);
        return doc.RootElement.Clone();
    }
}

public class UwfEditionPolicyTests
{
    [Theory]
    [InlineData("Enterprise", true)]
    [InlineData("EnterpriseN", true)]
    [InlineData("EnterpriseS", true)]
    [InlineData("EnterpriseSN", true)]
    [InlineData("Education", true)]
    [InlineData("EducationN", true)]
    [InlineData("IoTEnterprise", true)]
    [InlineData("IoTEnterpriseS", true)]
    [InlineData("enterprise", true)]
    [InlineData("  Enterprise  ", true)]
    [InlineData("Professional", false)]
    [InlineData("ProfessionalN", false)]
    [InlineData("ProfessionalEducation", false)]
    [InlineData("ProfessionalEducationN", false)]
    [InlineData("ProfessionalWorkstation", false)]
    [InlineData("ServerRdsh", false)]
    [InlineData("ServerStandard", false)]
    [InlineData("ServerDatacenter", false)]
    [InlineData("Core", false)]
    [InlineData("CoreN", false)]
    [InlineData("CoreSingleLanguage", false)]
    [InlineData("CloudEdition", false)]
    [InlineData("IoTEnterpriseK", false)]
    [InlineData("EnterpriseG", false)]
    [InlineData("SomethingNew2030", false)]
    [InlineData("Pro Education", false)]
    [InlineData("Enterprise LTSC", false)]
    [InlineData("", false)]
    [InlineData("   ", false)]
    [InlineData(null, false)]
    public void Edition_allowlist_matrix(string? editionId, bool supported) =>
        Assert.Equal(supported, UwfEditionPolicy.IsSupported(editionId));

    [Fact]
    public void Matching_is_exact_not_a_substring_match()
    {
        // The previous implementation matched "enterprise", "education" or "iot" anywhere in the product name,
        // which accepted "Pro Education" and "Pro for Workstations". None of these may pass.
        foreach (string name in new[] { "ProfessionalEducation", "EnterpriseEvaluation", "EducationPro", "IoTCore", "Windows 10 Pro Education", "Pro Education" })
        {
            Assert.False(UwfEditionPolicy.IsSupported(name), name);
        }
    }

    [Fact]
    public void The_allowlist_is_exactly_the_documented_editions_and_nothing_else()
    {
        // Enterprise, Education and IoT Enterprise (with their N and LTSC variants): an exact EditionID match, never a substring.
        Assert.Equal(
            new[] { "Education", "EducationN", "Enterprise", "EnterpriseN", "EnterpriseS", "EnterpriseSN", "IoTEnterprise", "IoTEnterpriseS" },
            UwfEditionPolicy.SupportedEditionIds.OrderBy(e => e, StringComparer.Ordinal).ToArray());
    }

    [Theory]
    [InlineData("ProfessionalEducation")]
    [InlineData("ProfessionalEducationN")]
    [InlineData("ServerRdsh")]
    [InlineData("ServerStandard")]
    [InlineData("ServerDatacenter")]
    [InlineData("ServerStandardCore")]
    [InlineData("ServerSolution")]
    [InlineData("EnterpriseEval")]
    [InlineData("EnterpriseSEval")]
    [InlineData("EducationEval")]
    [InlineData("IoTEnterpriseEval")]
    public void Pro_Education_multi_session_server_and_unverified_variants_are_unsupported(string editionId)
    {
        Assert.False(UwfEditionPolicy.IsSupported(editionId));
    }

    [Theory]
    [InlineData("ProfessionalEducation")]
    [InlineData("ServerRdsh")]
    [InlineData("ServerStandard")]
    [InlineData("ServerDatacenter")]
    public async Task Those_editions_are_reported_through_the_provider_as_edition_unsupported(string editionId)
    {
        var h = new UwfHarness(editionId);

        ProviderCapability capability = await h.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.EditionUnsupported, capability.Reason);
        Assert.Empty(h.Runner.Requests);
    }

    [Fact]
    public void Pro_is_never_supported()
    {
        Assert.DoesNotContain("Professional", UwfEditionPolicy.SupportedEditionIds);
        Assert.DoesNotContain("ProfessionalEducation", UwfEditionPolicy.SupportedEditionIds);
        Assert.DoesNotContain("Core", UwfEditionPolicy.SupportedEditionIds);
    }
}

public class UwfCimParserTests
{
    [Fact]
    public void A_healthy_frozen_machine_reads_back_confirmed_state_for_both_sessions()
    {
        UwfReadResult result = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]);
        ProviderState state = result.State;

        Assert.Equal(ProbeOutcome.Ok, state.Outcome);
        Assert.Equal("cim", state.Source);
        Assert.True(state.FilterCurrent);
        Assert.True(state.FilterNext);

        VolumeProviderState volume = Assert.Single(state.Volumes);
        Assert.Equal("C:", volume.Volume);
        Assert.True(volume.ProtectedCurrent);
        Assert.True(volume.ProtectedNext);
        Assert.True(volume.Listed);
        Assert.True(ProviderStateAnalysis.ProtectedCurrent(state, "C:"));
        Assert.True(ProviderStateAnalysis.ProtectedNext(state, "C:"));
    }

    [Fact]
    public void Overlay_consumption_available_space_thresholds_and_type_are_read()
    {
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]).State;
        OverlayProviderState overlay = state.Overlay!;

        Assert.Equal(312, overlay.ConsumptionMb);
        Assert.Equal(3784, overlay.AvailableMb);
        Assert.Equal(3072, overlay.WarningThresholdMb);
        Assert.Equal(3584, overlay.CriticalThresholdMb);
        Assert.Equal(OverlayType.Disk, overlay.CurrentType);
        Assert.Equal(OverlayType.Disk, overlay.NextType);
        Assert.Equal(4096, overlay.CurrentMaxSizeMb);
        Assert.Equal(8192, overlay.NextMaxSizeMb);
        Assert.Equal(OverlayStatus.Normal, OverlayAnalysis.Status(overlay));
    }

    [Fact]
    public void Exclusions_are_read_per_session_and_turned_into_canonical_paths()
    {
        ExclusionProviderState e = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]).State.Exclusions;

        Assert.Equal(new[] { @"C:\ProgramData\DMS\Freeze\state" }, e.FilesCurrent);
        Assert.Equal(new[] { @"C:\ProgramData\DMS\Freeze\state", @"C:\ProgramData\DMS\Telemetry" }, e.FilesNext);
    }

    [Fact]
    public void The_machine_account_secret_setting_shows_up_as_the_secret_key_in_the_exclusion_list()
    {
        ExclusionProviderState e = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]).State.Exclusions;

        Assert.True(e.PersistDomainSecretCurrent);
        Assert.False(e.PersistDomainSecretNext);
        Assert.Contains(@"HKLM\SOFTWARE\Vendor", e.RegistryCurrent!);
        Assert.Contains(@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC", e.RegistryCurrent!);
        Assert.DoesNotContain(@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC", e.RegistryNext!);
    }

    [Fact]
    public void Servicing_mode_is_read_for_both_sessions()
    {
        ServicingProviderState servicing = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]).State.Servicing!;
        Assert.False(servicing.Current);
        Assert.True(servicing.Next);
    }

    [Fact]
    public void Restart_required_is_derived_from_a_difference_between_the_sessions()
    {
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.HealthyFrozen), ["C:"]).State;
        // Filter and volume are equal, but overlay size (4096 vs 8192), servicing and exclusions differ.
        Assert.True(ProviderStateAnalysis.RestartRequired(state));
    }

    [Fact]
    public void A_volume_that_uwf_does_not_list_is_confirmed_unprotected_when_the_list_was_read()
    {
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.FilterOffNothingListed), ["C:"]).State;

        VolumeProviderState volume = Assert.Single(state.Volumes);
        Assert.False(volume.ProtectedCurrent);
        Assert.False(volume.ProtectedNext);
        Assert.False(volume.Listed);
        Assert.False(state.FilterCurrent);
        Assert.Equal(false, ProviderStateAnalysis.RestartRequired(state));
    }

    [Fact]
    public void A_section_that_could_not_be_read_yields_unknown_never_false()
    {
        UwfReadResult result = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.FilterOnlyOkOthersFailed), ["C:"]);
        ProviderState state = result.State;

        Assert.Equal(ProbeOutcome.Partial, state.Outcome);
        Assert.True(state.FilterCurrent);
        Assert.False(state.FilterNext);

        VolumeProviderState volume = Assert.Single(state.Volumes);
        Assert.Null(volume.ProtectedCurrent);
        Assert.Null(volume.ProtectedNext);
        Assert.Null(ProviderStateAnalysis.ProtectedCurrent(state, "C:"));
        Assert.Null(state.Overlay);
        Assert.Null(state.Exclusions.FilesCurrent);
        Assert.Null(state.Exclusions.RegistryNext);
        Assert.Null(state.Servicing);
        Assert.Equal(5, state.Issues.Count);
    }

    [Fact]
    public void Unknown_comparisons_make_restart_required_unknown_not_false()
    {
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.FilterOnlyOkOthersFailed), ["C:"]).State;
        // Filter current (true) differs from next (false): a known difference wins over the unknowns.
        Assert.True(ProviderStateAnalysis.RestartRequired(state));

        var unknown = new ProviderState { ProviderId = "uwf", Outcome = ProbeOutcome.Partial, FilterCurrent = true, FilterNext = true };
        Assert.Null(ProviderStateAnalysis.RestartRequired(unknown));
    }

    [Fact]
    public void A_missing_class_means_the_feature_is_not_there()
    {
        UwfReadResult result = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.ClassAbsent), ["C:"]);

        Assert.True(result.ClassesAbsent);
        Assert.False(result.AccessDenied);
        Assert.Equal(ProbeOutcome.Failed, result.State.Outcome);
        Assert.Null(result.State.FilterCurrent);
    }

    [Fact]
    public void Access_denied_is_reported_as_such()
    {
        UwfReadResult result = UwfCimParser.Parse(UwfSamples.Parse(UwfSamples.AccessDenied), ["C:"]);

        Assert.True(result.AccessDenied);
        Assert.False(result.ClassesAbsent);
        Assert.Equal(ProbeOutcome.Failed, result.State.Outcome);
    }

    [Theory]
    [InlineData("[]")]
    [InlineData("\"text\"")]
    [InlineData("42")]
    [InlineData("{}")]
    [InlineData("{\"filter\":{\"ok\":true,\"items\":[]}}")]
    public void Unusable_documents_are_failures_not_guesses(string json)
    {
        UwfReadResult result = UwfCimParser.Parse(UwfSamples.Parse(json), ["C:"]);
        Assert.Equal(ProbeOutcome.Failed, result.State.Outcome);
        Assert.Null(result.State.FilterCurrent);
        Assert.Null(result.State.FilterNext);
    }

    [Fact]
    public void A_filter_instance_with_a_missing_property_leaves_that_value_unknown()
    {
        string json = """{ "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "NextEnabled": true } ] }, "volumes": { "ok": true, "items": [] } }""";
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(json), ["C:"]).State;

        Assert.Null(state.FilterCurrent);
        Assert.True(state.FilterNext);
    }

    [Fact]
    public void A_single_item_that_powershell_unwrapped_from_its_array_is_still_read()
    {
        string json = """{ "filter": { "ok": true, "items": { "Id": "UWF_Filter", "CurrentEnabled": true, "NextEnabled": true } }, "volumes": { "ok": true, "items": [] } }""";
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(json), ["C:"]).State;

        Assert.True(state.FilterCurrent);
        Assert.True(state.FilterNext);
    }

    [Fact]
    public void Boolean_looking_strings_are_not_accepted_as_booleans()
    {
        string json = """{ "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "CurrentEnabled": "True", "NextEnabled": 1 } ] }, "volumes": { "ok": true, "items": [] } }""";
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(json), ["C:"]).State;

        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FilterNext);
    }

    [Fact]
    public void Unexcluded_and_excluded_exclusion_read_failures_make_only_that_list_unknown()
    {
        string json = """
            { "filter": { "ok": true, "items": [ { "Id": "UWF_Filter", "CurrentEnabled": true, "NextEnabled": true } ] },
              "volumes": { "ok": true, "items": [
                { "CurrentSession": true,  "DriveLetter": "C:", "Protected": true, "ExclusionsOk": false, "ExclusionsError": "boom", "Exclusions": [] },
                { "CurrentSession": false, "DriveLetter": "C:", "Protected": true, "ExclusionsOk": true,  "Exclusions": [ "\\a" ] } ] } }
            """;
        ProviderState state = UwfCimParser.Parse(UwfSamples.Parse(json), ["C:"]).State;

        Assert.Null(state.Exclusions.FilesCurrent);
        Assert.Equal(new[] { @"C:\a" }, state.Exclusions.FilesNext);
        Assert.Contains(state.Issues, i => i.Contains("could not be read"));
        Assert.True(ProviderStateAnalysis.ProtectedCurrent(state, "C:"));
    }

    [Theory]
    [InlineData("C:", "\\Windows\\Temp", @"C:\Windows\Temp")]
    [InlineData("c:", "Windows\\Temp\\", @"C:\Windows\Temp")]
    [InlineData("C:", "C:\\Windows\\Temp", @"C:\Windows\Temp")]
    [InlineData("C:", "\\", @"C:\")]
    public void Canonical_file_paths(string drive, string relative, string expected) =>
        Assert.Equal(expected, UwfCimParser.CanonicalFilePath(drive, relative));

    [Theory]
    [InlineData(@"HKEY_LOCAL_MACHINE\SOFTWARE\X", @"HKLM\SOFTWARE\X")]
    [InlineData(@"HKLM\SOFTWARE\X", @"HKLM\SOFTWARE\X")]
    [InlineData(@"not a key", @"not a key")]
    public void Canonical_registry_keys(string raw, string expected) =>
        Assert.Equal(expected, UwfCimParser.CanonicalRegistryKey(raw));
}

public class UwfmgrTextParserTests
{
    // SYNTHETIC samples: the output format of uwfmgr.exe is not documented by Microsoft; these follow the layout described
    // by community posts ("Current Session Settings" / "Next Session Settings" headings with "Label: Value" lines).
    private const string Sample = """
        Unified Write Filter Configuration

        Current Session Settings

        FILTER SETTINGS
          Filter state: ON

        OVERLAY SETTINGS
          Type: RAM
          Maximum size: 1024 MB
          Warning threshold: 512 MB
          Critical threshold: 1024 MB

        VOLUME SETTINGS
          C:
            Volume state: Protected

        Next Session Settings

        FILTER SETTINGS
          Filter state: OFF

        OVERLAY SETTINGS
          Type: DISK
          Maximum size: 2048 MB

        VOLUME SETTINGS
          C:
            Volume state: Unprotected
        """;

    [Fact]
    public void The_synthetic_sample_is_understood_per_session()
    {
        UwfmgrConfig config = UwfmgrTextParser.Parse(Sample);

        Assert.True(config.FilterCurrent);
        Assert.False(config.FilterNext);
        Assert.Equal(OverlayType.Ram, config.OverlayTypeCurrent);
        Assert.Equal(OverlayType.Disk, config.OverlayTypeNext);
        Assert.Equal(1024, config.OverlayMaxCurrent);
        Assert.Equal(2048, config.OverlayMaxNext);
        Assert.Equal(512, config.WarningThresholdCurrent);
        Assert.Equal(1024, config.CriticalThresholdCurrent);
        Assert.Equal((true, false), config.Volumes["C:"]);
    }

    [Theory]
    [InlineData("")]
    [InlineData("   ")]
    [InlineData("The system cannot find the file specified.")]
    [InlineData("Access is denied. Turn it off and on again; it is enabled, true, protected.")]
    [InlineData("on off enabled disabled true false protected unprotected")]
    public void Output_it_cannot_anchor_yields_nothing_it_never_picks_the_first_on_off_word(string text)
    {
        UwfmgrConfig config = UwfmgrTextParser.Parse(text);

        Assert.Null(config.FilterCurrent);
        Assert.Null(config.FilterNext);
        Assert.Empty(config.Volumes);
    }

    [Fact]
    public void Labels_outside_a_session_heading_are_ignored()
    {
        UwfmgrConfig config = UwfmgrTextParser.Parse("Filter state: ON\nVolume state: Protected");
        Assert.Null(config.FilterCurrent);
        Assert.Empty(config.Volumes);
    }

    [Theory]
    [InlineData("Current Session Settings\nFilter state: maybe", null)]
    [InlineData("Current Session Settings\nFilter state: ON, but pending", null)]
    [InlineData("Current Session Settings\nFilter state: Enabled", null)]
    [InlineData("Current Session Settings\nFilter state: true", null)]
    [InlineData("Current Session Settings\nFilter state: on", true)]
    [InlineData("Current Session Settings\nFilter state: OFF.", false)]
    [InlineData("Current Session Settings\nSome other filter state: ON", null)]
    public void Only_exact_value_tokens_are_accepted(string text, bool? expected) =>
        Assert.Equal(expected, UwfmgrTextParser.Parse(text).FilterCurrent);

    [Theory]
    [InlineData("Protected", true)]
    [InlineData("protected", true)]
    [InlineData("Unprotected", false)]
    [InlineData("Not protected", false)]
    [InlineData("Partially protected", null)]
    [InlineData("", null)]
    [InlineData(null, null)]
    public void Protection_tokens(string? token, bool? expected) => Assert.Equal(expected, UwfmgrTextParser.ParseProtected(token));

    [Theory]
    [InlineData("1024", 1024)]
    [InlineData("1024 MB", 1024)]
    [InlineData("1024mb", 1024)]
    [InlineData("1,024 MB", null)]
    [InlineData("1024 GB", null)]
    [InlineData("lots", null)]
    [InlineData("", null)]
    public void Megabyte_values(string text, int? expected) => Assert.Equal(expected, UwfmgrTextParser.ParseMegabytes(text));

    [Fact]
    public async Task The_fallback_reader_fails_closed_when_nothing_can_be_parsed()
    {
        var runner = new Support.FakeProcessRunner();
        runner.When(_ => true, new Dms.Freeze.Core.Abstractions.ProcessResult(0, "Some completely different text", string.Empty));
        var fallback = new UwfmgrFallback(runner, new Support.FakePlatform());

        ProviderState state = await fallback.ReadAsync(["C:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        Assert.Null(state.FilterCurrent);
        Assert.NotNull(state.Error);
    }

    [Fact]
    public async Task The_fallback_reader_reports_partial_state_with_exclusions_unknown()
    {
        var runner = new Support.FakeProcessRunner();
        runner.When(r => r.Arguments.SequenceEqual(["get-config"]), new Dms.Freeze.Core.Abstractions.ProcessResult(0, Sample, string.Empty));
        runner.When(r => r.Arguments.SequenceEqual(["volume", "get-config", "C:"]), new Dms.Freeze.Core.Abstractions.ProcessResult(0, Sample, string.Empty));
        var fallback = new UwfmgrFallback(runner, new Support.FakePlatform());

        ProviderState state = await fallback.ReadAsync(["C:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Partial, state.Outcome);
        Assert.Equal("uwfmgr", state.Source);
        Assert.True(state.FilterCurrent);
        Assert.False(state.FilterNext);
        Assert.Null(state.Exclusions.FilesNext);
        Assert.Contains(state.Issues, i => i.Contains("not documented"));
        VolumeProviderState volume = Assert.Single(state.Volumes);
        Assert.True(volume.ProtectedCurrent);
        Assert.False(volume.ProtectedNext);
    }

    [Fact]
    public async Task The_fallback_reader_never_turns_a_failed_command_into_unprotected()
    {
        var runner = new Support.FakeProcessRunner();
        runner.When(_ => true, new Dms.Freeze.Core.Abstractions.ProcessResult(5, string.Empty, "Access is denied."));
        var fallback = new UwfmgrFallback(runner, new Support.FakePlatform());

        ProviderState state = await fallback.ReadAsync(["C:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        Assert.Null(state.FilterCurrent);
    }
}
