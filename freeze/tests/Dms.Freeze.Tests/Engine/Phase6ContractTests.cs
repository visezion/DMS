using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>The wire shape of the Phase 6 report additions (PHASE6_DESIGN.md section 9) and the small rules around them.</summary>
public class Phase6ContractTests
{
    [Fact]
    public void The_volume_report_carries_the_protocol_3_fields_with_the_documented_names_and_omits_them_when_unknown()
    {
        var volume = new VolumeReport
        {
            Volume = "C:",
            IsSystem = true,
            OverlayType = "disk",
            SessionMode = "frozen",
            NextMode = "thawed_restarts",
            ThawRestartsRemaining = 2,
            ControlStatus = "ok",
            OverlayEncrypted = true,
            PassThroughMb = 4352.5,
            LayoutValid = true,
        };

        using JsonDocument document = JsonDocument.Parse(FreezeJson.Serialize(volume));
        JsonElement root = document.RootElement;

        Assert.True(root.GetProperty("is_system").GetBoolean());
        Assert.Equal("disk", root.GetProperty("overlay_type").GetString());
        Assert.Equal("frozen", root.GetProperty("session_mode").GetString());
        Assert.Equal("thawed_restarts", root.GetProperty("next_mode").GetString());
        Assert.Equal(2, root.GetProperty("thaw_restarts_remaining").GetInt32());
        Assert.Equal("ok", root.GetProperty("control_status").GetString());
        Assert.True(root.GetProperty("overlay_encrypted").GetBoolean());
        Assert.Equal(4352.5, root.GetProperty("pass_through_mb").GetDouble());
        Assert.True(root.GetProperty("layout_valid").GetBoolean());

        string plain = FreezeJson.Serialize(new VolumeReport { Volume = "D:" });
        foreach (string name in new[] { "is_system", "overlay_type", "session_mode", "next_mode", "thaw_restarts_remaining", "control_status", "overlay_encrypted", "pass_through_mb", "layout_valid" })
        {
            Assert.DoesNotContain("\"" + name + "\"", plain);
        }
    }

    [Fact]
    public void A_persistent_space_report_has_host_volume_and_kind_and_the_status_names_of_the_contract()
    {
        var space = new PersistentSpaceReport
        {
            Id = "data",
            Label = "Data",
            DriveLetter = "P:",
            SizeMb = 128,
            Hidden = false,
            Status = PersistentSpaceStatus.Attached,
            HostVolume = "C:",
            Kind = "user",
        };

        using JsonDocument document = JsonDocument.Parse(FreezeJson.Serialize(space));
        JsonElement root = document.RootElement;

        Assert.Equal("data", root.GetProperty("id").GetString());
        Assert.Equal("P:", root.GetProperty("drive_letter").GetString());
        Assert.Equal(128, root.GetProperty("size_mb").GetDouble());
        Assert.Equal("attached", root.GetProperty("status").GetString());
        Assert.Equal("C:", root.GetProperty("host_volume").GetString());
        Assert.Equal("user", root.GetProperty("kind").GetString());
        Assert.Equal("missing", JsonSerializer.Deserialize<JsonElement>(FreezeJson.Serialize(new PersistentSpaceReport { Status = PersistentSpaceStatus.Missing })).GetProperty("status").GetString());
    }

    [Fact]
    public void The_new_error_codes_are_part_of_the_contract()
    {
        Assert.Equal("layout_moved", ErrorCodes.LayoutMoved);
        Assert.Equal("state_space_unavailable", ErrorCodes.StateSpaceUnavailable);
        Assert.True(ErrorCodes.IsKnown("layout_moved"));
        Assert.True(ErrorCodes.IsKnown("state_space_unavailable"));
    }

    [Fact]
    public void A_configuration_round_trips_persistent_spaces_and_remove_layout()
    {
        ConfigureRequest request = FreezeJson.Deserialize<ConfigureRequest>(
            """{"volumes":[{"volume":"C:","protect":false,"remove_layout":true}],"persistent_spaces":[{"id":"data","label":"Data","size_mb":256,"drive_letter":"P:","hidden":false,"host_volume":"C:"}]}""")!;

        Assert.True(request.Volumes[0].RemoveLayout);
        PersistentSpaceConfig space = Assert.Single(request.PersistentSpaces);
        Assert.Equal("data", space.Id);
        Assert.Equal(256, space.SizeMb);
        Assert.Equal("P:", space.DriveLetter);
        Assert.Equal("C:", space.HostVolume);

        ProtectionConfiguration copy = request.Clone();
        Assert.Equal("data", Assert.Single(copy.PersistentSpaces).Id);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Durability through the state space
    // ------------------------------------------------------------------------------------------------------------

    private static ProviderState FrozenSystem(IReadOnlyList<string> durable) => new()
    {
        ProviderId = "native",
        Outcome = ProbeOutcome.Ok,
        FilterCurrent = true,
        FilterNext = true,
        Volumes = [new VolumeProviderState("C:", true, true)],
        Exclusions = new ExclusionProviderState { FilesCurrent = [], FilesNext = [] },
        DurablePathsCurrent = durable,
    };

    [Fact]
    public void An_engine_directory_on_a_frozen_volume_is_durable_only_when_it_is_a_junction_into_the_state_space()
    {
        string[] directories = [@"C:\ProgramData\DMS\Freeze\state", @"C:\ProgramData\DMS\Freeze\secrets"];

        StateDurabilityResult none = StateDurability.Evaluate(FrozenSystem([]), directories);
        Assert.False(none.Durable);
        Assert.Equal(2, none.NotExcluded.Count);

        StateDurabilityResult partial = StateDurability.Evaluate(FrozenSystem([@"C:\ProgramData\DMS\Freeze\state\"]), directories);
        Assert.False(partial.Durable);
        Assert.Equal([@"C:\ProgramData\DMS\Freeze\secrets"], partial.NotExcluded);

        StateDurabilityResult all = StateDurability.Evaluate(FrozenSystem(directories), directories);
        Assert.True(all.Durable);
    }

    private static ProtectionReport ReportFor(ProviderState state) => ReportBuilder.Build(new ReportInputs
    {
        Now = DateTimeOffset.UnixEpoch,
        Source = ReportSource.Engine,
        Engine = new EngineInfo(),
        ProviderState = state,
    });

    [Fact]
    public void The_report_carries_the_durable_paths_of_a_state_space_provider_sorted_and_serialised_as_durable_paths_current()
    {
        ProtectionReport report = ReportFor(FrozenSystem([@"C:\ProgramData\DMS\Freeze\state", @"C:\ProgramData\DMS\Agent\state"]));

        Assert.Equal([@"C:\ProgramData\DMS\Agent\state", @"C:\ProgramData\DMS\Freeze\state"], report.Exclusions.DurablePathsCurrent);
        Assert.Empty(report.Exclusions.FilesCurrent!);
        string json = FreezeJson.Serialize(report.Exclusions).Replace(" ", string.Empty);
        Assert.Contains("\"durable_paths_current\":[\"C:\\\\ProgramData\\\\DMS\\\\Agent\\\\state\"", json);
    }

    [Fact]
    public void The_durable_paths_are_an_empty_list_when_there_are_none_and_omitted_when_the_provider_state_could_not_be_read()
    {
        ProtectionReport none = ReportFor(FrozenSystem([]));
        Assert.Empty(none.Exclusions.DurablePathsCurrent!);
        Assert.Contains("\"durable_paths_current\":[]", FreezeJson.Serialize(none.Exclusions).Replace(" ", string.Empty));

        ProtectionReport failed = ReportFor(new ProviderState { ProviderId = "native", Outcome = ProbeOutcome.Failed, DurablePathsCurrent = [@"C:\x"] });
        Assert.Null(failed.Exclusions.DurablePathsCurrent);
        Assert.DoesNotContain("durable_paths_current", FreezeJson.Serialize(failed.Exclusions));
    }

    [Fact]
    public void A_disk_overlay_type_that_differs_from_the_current_one_is_not_a_pending_change_while_nothing_is_protected()
    {
        var state = new ProviderState
        {
            ProviderId = "native",
            Outcome = ProbeOutcome.Ok,
            FilterCurrent = false,
            FilterNext = false,
            Overlay = new OverlayProviderState
            {
                CurrentType = OverlayType.Ram,
                NextType = OverlayType.Disk,
                CurrentMaxSizeMb = 0,
                NextMaxSizeMb = 4096,
                IgnoreSizeInRestartCheck = true,
            },
            Exclusions = new ExclusionProviderState { FilesCurrent = [], FilesNext = [], RegistryCurrent = [], RegistryNext = [], PersistDomainSecretCurrent = false, PersistDomainSecretNext = false },
        };

        Assert.False(ProviderStateAnalysis.RestartRequired(state));
        Assert.True(ProviderStateAnalysis.RestartRequired(new ProviderState
        {
            ProviderId = "native",
            Outcome = ProbeOutcome.Ok,
            FilterCurrent = false,
            FilterNext = false,
            Overlay = state.Overlay with { IgnoreSizeInRestartCheck = false },
            Exclusions = state.Exclusions,
        }));
    }

    [Fact]
    public async Task The_report_lists_the_state_space_as_a_persistent_space_of_kind_state()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();

        ProtectionReport report = await rig.Host.StatusAsync();

        PersistentSpaceReport state = Assert.Single(report.PersistentSpaces, s => s.Kind == "state");
        Assert.Equal("state", state.Id);
        Assert.Equal(rig.System, state.HostVolume);
        Assert.Equal(256, state.SizeMb);
        Assert.Equal(PersistentSpaceStatus.Attached, state.Status);
        Assert.True(state.Hidden);
        ProviderReport native = Assert.Single(report.Providers, p => p.Id == "native");
        var details = (IReadOnlyDictionary<string, object?>)native.Details["state_space"]!;
        Assert.Equal("attached", details["status"]);
        Assert.Equal(256.0, details["size_mb"]);
    }
}
