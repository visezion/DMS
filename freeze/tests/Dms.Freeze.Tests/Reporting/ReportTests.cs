using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Reporting;

public class ReportShapeTests
{
    // The example from INTEGRATION_CONTRACT.md section 2, verbatim.
    private const string ContractExample = """
        {
          "schema": "dms.protection-report.v1",
          "collected_at": "2026-11-27T10:00:00Z",
          "source": "engine",
          "engine": { "installed": true, "reachable": true, "version": "0.1.0", "api_version": 1, "install_id": "uuid", "operating_mode": "managed" },
          "active_provider": "uwf",
          "providers": [
            { "id": "uwf", "available": true, "reason": "ok", "details": {} },
            { "id": "native", "available": false, "reason": "driver_not_installed", "details": {} }
          ],
          "requested_mode": "frozen",
          "effective_state": "protected",
          "restart_required": false,
          "pending": null,
          "thaw_restarts_remaining": null,
          "maintenance": null,
          "volumes": [ { "volume": "C:", "protected_current": true, "protected_next": true, "filesystem": "NTFS", "size_bytes": 255000000000, "free_bytes": 90000000000 } ],
          "overlay": { "type": "disk", "max_size_mb": 4096, "used_mb": 312.5, "available_mb": 3783.5, "warning_threshold_mb": 3072, "critical_threshold_mb": 3584, "status": "normal" },
          "exclusions": { "files": [ "C:\\ProgramData\\DMS\\Freeze\\state" ], "registry": [] },
          "persistent_spaces": [],
          "compatibility": { "os_caption": "Microsoft Windows 11 Enterprise", "edition_id": "Enterprise", "build": "26100", "architecture": "x64", "firmware": "uefi", "secure_boot": true,
                             "bitlocker": { "C:": "on" }, "fast_startup_enabled": false, "hibernation_enabled": false, "domain_joined": true },
          "recovery_key": null,
          "events": [],
          "errors": [],
          "state_revision": 42
        }
        """;

    private static readonly string[] AdditiveKeys = ["files_current", "registry_current", "durable_paths_current", "next_type", "next_max_size_mb"];

    private static readonly HashSet<string> ReasonValues =
    [
        "ok", "not_windows", "edition_unsupported", "feature_not_installed", "feature_pending_restart", "tool_missing", "not_elevated",
        "probe_failed", "driver_not_installed", "driver_version_mismatch", "disabled_by_policy", "not_implemented", "experimental_disabled", "boot_environment_not_ready", "operation_only",
    ];

    private static async Task<JsonElement> FullReportAsync(TestEngineHost host)
    {
        await host.FreezeAndRebootAsync();
        host.Uwf.OverlayConsumption = 312.5;
        host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = "thaw_next_restart" });
        ProtectionReport report = await host.StatusAsync(includeKey: true);
        return JsonDocument.Parse(FreezeJson.Serialize(report)).RootElement.Clone();
    }

    private static string[] Keys(JsonElement element) => element.EnumerateObject().Select(p => p.Name).ToArray();

    [Fact]
    public async Task The_top_level_keys_are_exactly_the_contract_keys()
    {
        using var host = await TestEngineHost.CreateAsync();
        JsonElement report = await FullReportAsync(host);

        using JsonDocument contract = JsonDocument.Parse(ContractExample);
        Assert.Equal(Keys(contract.RootElement).OrderBy(k => k), Keys(report).OrderBy(k => k));
    }

    [Fact]
    public async Task Every_nested_object_has_at_least_the_contract_keys_and_only_documented_additive_ones()
    {
        using var host = await TestEngineHost.CreateAsync();
        JsonElement report = await FullReportAsync(host);
        using JsonDocument contract = JsonDocument.Parse(ContractExample);

        CompareKeys(contract.RootElement, report, "$");
    }

    private static void CompareKeys(JsonElement expected, JsonElement actual, string path)
    {
        if (expected.ValueKind == JsonValueKind.Object && actual.ValueKind == JsonValueKind.Object)
        {
            foreach (string key in Keys(expected))
            {
                Assert.True(actual.TryGetProperty(key, out JsonElement child), $"{path}.{key} is missing");
                if (key is "details" or "bitlocker")
                {
                    continue; // free form objects
                }

                CompareKeys(expected.GetProperty(key), child, $"{path}.{key}");
            }

            foreach (string extra in Keys(actual).Except(Keys(expected)))
            {
                Assert.Contains(extra, AdditiveKeys);
            }
        }
        else if (expected.ValueKind == JsonValueKind.Array && actual.ValueKind == JsonValueKind.Array && expected.GetArrayLength() > 0 && actual.GetArrayLength() > 0)
        {
            CompareKeys(expected[0], actual[0], path + "[0]");
        }
    }

    [Fact]
    public async Task Values_use_the_documented_types_and_enum_spellings()
    {
        using var host = await TestEngineHost.CreateAsync();
        JsonElement report = await FullReportAsync(host);

        Assert.Equal("dms.protection-report.v1", report.GetProperty("schema").GetString());
        Assert.Matches(@"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$", report.GetProperty("collected_at").GetString());
        Assert.Equal("engine", report.GetProperty("source").GetString());
        Assert.Equal("frozen", report.GetProperty("requested_mode").GetString());
        Assert.Equal("protected", report.GetProperty("effective_state").GetString());
        Assert.Equal(JsonValueKind.False, report.GetProperty("restart_required").ValueKind);
        Assert.Equal(JsonValueKind.Null, report.GetProperty("pending").ValueKind);
        Assert.Equal(JsonValueKind.Null, report.GetProperty("thaw_restarts_remaining").ValueKind);
        Assert.Equal(JsonValueKind.Null, report.GetProperty("maintenance").ValueKind);
        Assert.Equal(JsonValueKind.Array, report.GetProperty("persistent_spaces").ValueKind);
        Assert.Equal(JsonValueKind.Number, report.GetProperty("state_revision").ValueKind);

        JsonElement engine = report.GetProperty("engine");
        Assert.True(engine.GetProperty("installed").GetBoolean());
        Assert.True(engine.GetProperty("reachable").GetBoolean());
        Assert.Equal(1, engine.GetProperty("api_version").GetInt32());
        Assert.Equal("standalone", engine.GetProperty("operating_mode").GetString());

        Assert.Equal("uwf", report.GetProperty("active_provider").GetString());
        foreach (JsonElement provider in report.GetProperty("providers").EnumerateArray())
        {
            Assert.Contains(provider.GetProperty("reason").GetString()!, (IEnumerable<string>)ReasonValues);
            Assert.Equal(JsonValueKind.Object, provider.GetProperty("details").ValueKind);
        }

        Assert.Equal("driver_not_installed", report.GetProperty("providers")[1].GetProperty("reason").GetString());

        JsonElement overlay = report.GetProperty("overlay");
        Assert.Equal("ram", overlay.GetProperty("type").GetString());
        Assert.Equal(312.5, overlay.GetProperty("used_mb").GetDouble());
        Assert.Equal("normal", overlay.GetProperty("status").GetString());

        JsonElement volume = report.GetProperty("volumes").EnumerateArray().Single(v => v.GetProperty("volume").GetString() == "C:");
        Assert.True(volume.GetProperty("protected_current").GetBoolean());
        Assert.Equal("NTFS", volume.GetProperty("filesystem").GetString());
        Assert.Equal(255_000_000_000, volume.GetProperty("size_bytes").GetInt64());

        JsonElement compat = report.GetProperty("compatibility");
        Assert.Equal("Enterprise", compat.GetProperty("edition_id").GetString());
        Assert.Equal("uefi", compat.GetProperty("firmware").GetString());
        Assert.Equal("off", compat.GetProperty("bitlocker").GetProperty("C:").GetString());
        Assert.False(compat.GetProperty("fast_startup_enabled").GetBoolean());

        JsonElement key = report.GetProperty("recovery_key");
        Assert.Equal(new[] { "key_id", "secret_b64" }, Keys(key));
        Assert.Equal(32, Convert.FromBase64String(key.GetProperty("secret_b64").GetString()!).Length);

        JsonElement evt = report.GetProperty("events")[0];
        Assert.Equal(new[] { "id", "type", "severity", "occurred_at", "details" }, Keys(evt));
        Assert.Matches(@"Z$", evt.GetProperty("occurred_at").GetString());
        Assert.Contains(evt.GetProperty("severity").GetString(), new[] { "info", "warning", "critical" });
    }

    [Fact]
    public async Task The_maintenance_and_pending_objects_have_the_documented_shape()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(45, r => r.TasksTotal = 3);

        JsonElement report = JsonDocument.Parse(FreezeJson.Serialize(await host.StatusAsync())).RootElement;

        JsonElement maintenance = report.GetProperty("maintenance");
        Assert.Equal(new[] { "id", "phase", "started_at", "deadline_at", "tasks_total", "tasks_completed", "last_error" }, Keys(maintenance));
        Assert.Equal("thaw_requested", maintenance.GetProperty("phase").GetString());
        Assert.Equal(3, maintenance.GetProperty("tasks_total").GetInt32());
        Assert.Equal(JsonValueKind.Null, maintenance.GetProperty("last_error").ValueKind);
        Assert.True(Guid.TryParse(maintenance.GetProperty("id").GetString(), out _));

        JsonElement pending = report.GetProperty("pending");
        Assert.Equal(new[] { "mode", "reason" }, Keys(pending));
        Assert.Equal("maintenance", pending.GetProperty("mode").GetString());
        Assert.True(report.GetProperty("restart_required").GetBoolean());
        Assert.Equal("maintenance", report.GetProperty("requested_mode").GetString());
    }

    [Fact]
    public async Task The_error_objects_have_the_documented_shape()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.ReadFails = true;

        JsonElement report = JsonDocument.Parse(FreezeJson.Serialize(await host.StatusAsync())).RootElement;

        JsonElement error = report.GetProperty("errors")[0];
        Assert.Equal(new[] { "code", "message", "severity" }, Keys(error));
        Assert.Contains(error.GetProperty("code").GetString(), ErrorCodes.All);
        Assert.Contains(error.GetProperty("severity").GetString(), new[] { "warning", "critical" });
    }

    [Fact]
    public void Every_enum_value_serialises_to_its_contract_spelling()
    {
        Assert.Equal(
            new[] { "protected", "unprotected", "partial", "maintenance", "error", "unsupported", "unknown" },
            Enum.GetValues<EffectiveState>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(
            new[] { "frozen", "thawed", "thawed_locked", "thawed_restarts", "maintenance", "audit_only", "emergency_recovery" },
            Enum.GetValues<RequestedMode>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(ReasonValues.OrderBy(x => x), Enum.GetValues<ProviderReason>().Select(v => FreezeJson.Serialize(v).Trim('"')).OrderBy(x => x));
        Assert.Equal(new[] { "normal", "warning", "critical", "exhausted", "unknown" }, Enum.GetValues<OverlayStatus>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(
            new[] { "preflight", "thaw_requested", "thawed_verified", "executing", "refreeze_requested", "verifying", "completed", "failed", "cancelled", "timed_out" },
            Enum.GetValues<MaintenancePhase>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(new[] { "info", "warning", "critical" }, Enum.GetValues<EventSeverity>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(new[] { "engine", "agent_probe" }, Enum.GetValues<ReportSource>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(new[] { "none", "now", "if_no_users" }, Enum.GetValues<RestartWhen>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(new[] { "ram", "disk" }, Enum.GetValues<OverlayType>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
        Assert.Equal(new[] { "attached", "detached", "missing", "error" }, Enum.GetValues<PersistentSpaceStatus>().Select(v => FreezeJson.Serialize(v).Trim('"')).ToArray());
    }

    [Fact]
    public void Timestamps_are_utc_with_a_Z_suffix_and_second_precision()
    {
        var report = new ProtectionReport { CollectedAt = new DateTimeOffset(2026, 11, 27, 12, 0, 0, 999, TimeSpan.FromHours(2)) };
        JsonElement json = JsonDocument.Parse(FreezeJson.Serialize(report)).RootElement;
        Assert.Equal("2026-11-27T10:00:00Z", json.GetProperty("collected_at").GetString());
    }

    [Fact]
    public void The_contract_example_deserialises_into_the_report_model_and_back_to_the_same_keys()
    {
        ProtectionReport report = FreezeJson.Deserialize<ProtectionReport>(ContractExample)!;

        Assert.Equal(ReportSource.Engine, report.Source);
        Assert.Equal(RequestedMode.Frozen, report.RequestedMode);
        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
        Assert.Equal(ProviderReason.DriverNotInstalled, report.Providers[1].Reason);
        Assert.Equal(312.5, report.Overlay!.UsedMb);
        Assert.Equal("on", report.Compatibility.Bitlocker!["C:"]);
        Assert.Equal(42, report.StateRevision);

        using JsonDocument original = JsonDocument.Parse(ContractExample);
        JsonElement roundTripped = JsonDocument.Parse(FreezeJson.Serialize(report)).RootElement;
        CompareKeys(original.RootElement, roundTripped, "$");
    }

    [Fact]
    public async Task A_failed_probe_serialises_unknown_values_as_null_never_as_false()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        host.Uwf.ReadFails = true;

        JsonElement report = JsonDocument.Parse(FreezeJson.Serialize(await host.StatusAsync())).RootElement;

        Assert.Equal("error", report.GetProperty("effective_state").GetString());
        JsonElement volume = report.GetProperty("volumes").EnumerateArray().Single(v => v.GetProperty("volume").GetString() == "C:");
        Assert.Equal(JsonValueKind.Null, volume.GetProperty("protected_current").ValueKind);
        Assert.Equal(JsonValueKind.Null, volume.GetProperty("protected_next").ValueKind);
        Assert.Equal(JsonValueKind.Null, report.GetProperty("overlay").ValueKind);
        Assert.Empty(report.GetProperty("exclusions").GetProperty("files").EnumerateArray());
    }

    [Fact]
    public async Task Compatibility_facts_that_are_unknown_are_null()
    {
        using var host = await TestEngineHost.CreateAsync(h => h.SystemInfo.Facts = new SystemFacts { EditionId = "Enterprise" });
        host.SystemInfo.BitLocker = null;

        JsonElement compat = JsonDocument.Parse(FreezeJson.Serialize(await host.StatusAsync())).RootElement.GetProperty("compatibility");

        Assert.Equal("Enterprise", compat.GetProperty("edition_id").GetString());
        foreach (string key in new[] { "os_caption", "build", "architecture", "firmware", "secure_boot", "bitlocker", "fast_startup_enabled", "hibernation_enabled", "domain_joined" })
        {
            Assert.Equal(JsonValueKind.Null, compat.GetProperty(key).ValueKind);
        }
    }

    [Fact]
    public async Task The_report_never_contains_the_recovery_secret_unless_it_was_asked_for()
    {
        using var host = await TestEngineHost.CreateAsync();
        string secret = (await host.StatusAsync(includeKey: true)).RecoveryKey!.SecretB64;

        string withoutKey = FreezeJson.Serialize(await host.StatusAsync(includeKey: false));

        Assert.DoesNotContain(secret, withoutKey);
        Assert.Contains("\"recovery_key\":null", withoutKey);
    }

    [Fact]
    public async Task Configured_exclusions_and_the_ones_in_force_are_reported_separately()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(null, r => { r.FileExclusions = [@"C:\ProgramData\DMS\Custom"]; r.Volumes = [new VolumeConfig { Volume = "C:", Protect = true }]; });

        ExclusionsReport exclusions = (await host.StatusAsync()).Exclusions;

        Assert.Contains(exclusions.Files, f => f == @"C:\ProgramData\DMS\Custom");
        Assert.Empty(exclusions.FilesCurrent!); // not in force until the restart
        await host.RebootAsync();
        Assert.Contains((await host.StatusAsync()).Exclusions.FilesCurrent!, f => f == @"C:\ProgramData\DMS\Custom");
    }
}

public class EffectiveStateCalculatorTests
{
    private static ProviderCapability Active(string id = "uwf") => new(id, true, ProviderReason.Ok, null, FakeProvider.AllFeatures);

    private static ProviderState State(bool? filterCurrent, bool? volumeCurrent, bool? filterNext = null, bool? volumeNext = null, OverlayProviderState? overlay = null) => new()
    {
        ProviderId = "uwf",
        Outcome = ProbeOutcome.Ok,
        FilterCurrent = filterCurrent,
        FilterNext = filterNext ?? filterCurrent,
        Volumes = [new VolumeProviderState("C:", volumeCurrent, volumeNext ?? volumeCurrent)],
        Overlay = overlay ?? new OverlayProviderState { ConsumptionMb = 10, CurrentMaxSizeMb = 1024, AvailableMb = 1000, WarningThresholdMb = 512, CriticalThresholdMb = 900 },
        Exclusions = new ExclusionProviderState { FilesCurrent = [], FilesNext = [], RegistryCurrent = [], RegistryNext = [], PersistDomainSecretCurrent = false, PersistDomainSecretNext = false },
        Servicing = new ServicingProviderState(false, false),
    };

    private static EffectiveStateResult Compute(ProviderState? state, ReportSource source = ReportSource.Engine, bool corrupt = false,
        MaintenanceSession? maintenance = null, IReadOnlyList<string>? volumes = null, ProviderCapability? active = null,
        IReadOnlyList<ProviderCapability>? capabilities = null) =>
        EffectiveStateCalculator.Compute(new EffectiveStateInputs
        {
            Source = source,
            StateCorrupt = corrupt,
            ProviderState = state,
            ActiveCapability = active ?? Active(),
            Capabilities = capabilities ?? [Active()],
            ConfiguredVolumes = volumes ?? ["C:"],
            Maintenance = maintenance,
        });

    [Fact]
    public void Protected_needs_the_provider_to_confirm_the_filter_and_the_volume()
    {
        Assert.Equal(EffectiveState.Protected, Compute(State(true, true)).State);
    }

    [Theory]
    [InlineData(true, true, EffectiveState.Protected)]
    [InlineData(true, false, EffectiveState.Unprotected)]
    [InlineData(false, true, EffectiveState.Unprotected)]
    [InlineData(false, false, EffectiveState.Unprotected)]
    [InlineData(null, true, EffectiveState.Error)]
    [InlineData(true, null, EffectiveState.Error)]
    [InlineData(null, null, EffectiveState.Error)]
    [InlineData(null, false, EffectiveState.Error)]
    [InlineData(false, null, EffectiveState.Unprotected)]
    public void Tri_state_matrix_for_the_engine(bool? filter, bool? volume, EffectiveState expected)
    {
        // filter off is confirmed unprotected regardless of the volume flag; anything unknown is an error, never protected.
        EffectiveStateResult result = Compute(State(filter, volume));
        // The volume status is "filter AND volume" (tri-state): filter=false makes it false even when the volume is unknown.
        Assert.Equal(expected, result.State);
    }

    [Theory]
    [InlineData(null, true)]
    [InlineData(true, null)]
    [InlineData(null, null)]
    public void The_same_unknowns_are_unknown_not_error_for_the_read_only_probe(bool? filter, bool? volume)
    {
        Assert.Equal(EffectiveState.Unknown, Compute(State(filter, volume), ReportSource.AgentProbe).State);
    }

    [Fact]
    public void Protected_is_never_the_result_when_anything_is_unknown()
    {
        foreach (bool? filter in new bool?[] { null, false, true })
        {
            foreach (bool? volume in new bool?[] { null, false, true })
            {
                EffectiveState state = Compute(State(filter, volume)).State;
                Assert.Equal(filter == true && volume == true, state == EffectiveState.Protected);
            }
        }
    }

    [Fact]
    public void Some_volumes_protected_is_partial()
    {
        ProviderState two = new()
        {
            ProviderId = "uwf",
            Outcome = ProbeOutcome.Ok,
            FilterCurrent = true,
            FilterNext = true,
            Volumes = [new VolumeProviderState("C:", true, true), new VolumeProviderState("D:", false, false)],
        };

        Assert.Equal(EffectiveState.Partial, Compute(two, volumes: ["C:", "D:"]).State);
        Assert.Equal(EffectiveState.Protected, Compute(two, volumes: ["C:"]).State);
    }

    [Fact]
    public void A_failed_provider_read_is_an_error_for_the_engine_and_unknown_for_the_probe()
    {
        ProviderState failed = ProviderState.Failure("uwf", "boom");

        EffectiveStateResult engine = Compute(failed);
        Assert.Equal(EffectiveState.Error, engine.State);
        Assert.Equal(EventSeverity.Critical, engine.Errors.Single().Severity);
        Assert.Equal(ErrorCodes.VerificationFailed, engine.Errors.Single().Code);

        EffectiveStateResult probe = Compute(failed, ReportSource.AgentProbe);
        Assert.Equal(EffectiveState.Unknown, probe.State);
        Assert.Equal(EventSeverity.Warning, probe.Errors.Single().Severity);

        Assert.Equal(EffectiveState.Error, Compute(null).State);
    }

    [Fact]
    public void A_corrupt_state_is_an_error_whatever_the_provider_says()
    {
        EffectiveStateResult result = Compute(State(true, true), corrupt: true);
        Assert.Equal(EffectiveState.Error, result.State);
        Assert.Contains(result.Errors, e => e.Code == ErrorCodes.InternalError && e.Severity == EventSeverity.Critical);
    }

    [Fact]
    public void Maintenance_is_reported_only_when_the_current_session_is_confirmed_thawed()
    {
        var session = new MaintenanceSession();
        Assert.Equal(EffectiveState.Maintenance, Compute(State(false, false), maintenance: session).State);
        Assert.Equal(EffectiveState.Protected, Compute(State(true, true), maintenance: session).State);
        Assert.Equal(EffectiveState.Error, Compute(State(null, null), maintenance: session).State);
    }

    [Fact]
    public void An_exhausted_overlay_turns_protected_into_error_and_a_critical_one_adds_a_warning()
    {
        var exhausted = new OverlayProviderState { ConsumptionMb = 1024, CurrentMaxSizeMb = 1024, AvailableMb = 0 };
        EffectiveStateResult error = Compute(State(true, true, overlay: exhausted));
        Assert.Equal(EffectiveState.Error, error.State);
        Assert.Contains(error.Errors, e => e.Code == ErrorCodes.OverlayExhausted && e.Severity == EventSeverity.Critical);

        var critical = new OverlayProviderState { ConsumptionMb = 950, CurrentMaxSizeMb = 1024, AvailableMb = 74, CriticalThresholdMb = 900, WarningThresholdMb = 500 };
        EffectiveStateResult warn = Compute(State(true, true, overlay: critical));
        Assert.Equal(EffectiveState.Protected, warn.State);
        Assert.Contains(warn.Errors, e => e.Code == ErrorCodes.OverlayCritical && e.Severity == EventSeverity.Warning);

        // An exhausted overlay of an unprotected session does not matter.
        Assert.Equal(EffectiveState.Unprotected, Compute(State(false, false, overlay: exhausted)).State);
    }

    [Fact]
    public void Restart_required_reflects_a_difference_between_the_sessions()
    {
        Assert.True(Compute(State(false, false, filterNext: true, volumeNext: true)).RestartRequired);
        Assert.False(Compute(State(true, true)).RestartRequired);
    }

    [Fact]
    public void Without_configured_volumes_the_providers_protected_volumes_or_the_system_drive_are_evaluated()
    {
        ProviderState state = new()
        {
            ProviderId = "uwf",
            Outcome = ProbeOutcome.Ok,
            FilterCurrent = true,
            FilterNext = true,
            Volumes = [new VolumeProviderState("D:", true, true), new VolumeProviderState("E:", false, false)],
        };

        EffectiveStateResult listed = EffectiveStateCalculator.Compute(new EffectiveStateInputs
        {
            Source = ReportSource.AgentProbe, ActiveCapability = Active(), Capabilities = [Active()], ProviderState = state,
        });
        Assert.Equal(new[] { "D:" }, listed.EvaluatedVolumes);
        Assert.Equal(EffectiveState.Protected, listed.State);

        ProviderState empty = new() { ProviderId = "uwf", Outcome = ProbeOutcome.Ok, FilterCurrent = false, FilterNext = false };
        EffectiveStateResult systemDrive = EffectiveStateCalculator.Compute(new EffectiveStateInputs
        {
            Source = ReportSource.AgentProbe, ActiveCapability = Active(), Capabilities = [Active()], ProviderState = empty, SystemDrive = "c:",
        });
        Assert.Equal(new[] { "C:" }, systemDrive.EvaluatedVolumes);
        Assert.Equal(EffectiveState.Unprotected, systemDrive.State);
    }

    [Theory]
    [InlineData(ProviderReason.EditionUnsupported, ProviderReason.DriverNotInstalled, EffectiveState.Unsupported)]
    [InlineData(ProviderReason.NotWindows, ProviderReason.NotWindows, EffectiveState.Unsupported)]
    [InlineData(ProviderReason.EditionUnsupported, ProviderReason.DriverVersionMismatch, EffectiveState.Unsupported)]
    [InlineData(ProviderReason.FeatureNotInstalled, ProviderReason.DriverNotInstalled, EffectiveState.Unprotected)]
    [InlineData(ProviderReason.FeaturePendingRestart, ProviderReason.DriverNotInstalled, EffectiveState.Unprotected)]
    [InlineData(ProviderReason.ProbeFailed, ProviderReason.DriverNotInstalled, EffectiveState.Error)]
    [InlineData(ProviderReason.NotElevated, ProviderReason.DriverNotInstalled, EffectiveState.Error)]
    [InlineData(ProviderReason.ToolMissing, ProviderReason.ProbeFailed, EffectiveState.Error)]
    public void When_no_provider_is_usable_the_reasons_decide(ProviderReason uwf, ProviderReason native, EffectiveState expected)
    {
        var capabilities = new[] { new ProviderCapability("uwf", false, uwf), new ProviderCapability("native", false, native) };
        var input = new EffectiveStateInputs { Source = ReportSource.Engine, Capabilities = capabilities, ActiveCapability = null };

        EffectiveStateResult result = EffectiveStateCalculator.Compute(input);

        Assert.Equal(expected, result.State);
        Assert.Equal(uwf == ProviderReason.FeaturePendingRestart, result.RestartRequired);
    }

    [Fact]
    public void An_unprobeable_device_is_unknown_for_the_probe_and_error_for_the_engine()
    {
        var capabilities = new[] { new ProviderCapability("uwf", false, ProviderReason.ProbeFailed), new ProviderCapability("native", false, ProviderReason.DriverNotInstalled) };

        Assert.Equal(EffectiveState.Unknown,
            EffectiveStateCalculator.Compute(new EffectiveStateInputs { Source = ReportSource.AgentProbe, Capabilities = capabilities }).State);
        Assert.Equal(EffectiveState.Error,
            EffectiveStateCalculator.Compute(new EffectiveStateInputs { Source = ReportSource.Engine, Capabilities = capabilities }).State);
    }

    [Fact]
    public void No_registered_provider_at_all_is_not_unsupported()
    {
        // Nothing was probed, so nothing is known.
        Assert.NotEqual(EffectiveState.Unsupported,
            EffectiveStateCalculator.Compute(new EffectiveStateInputs { Source = ReportSource.Engine }).State);
    }

    [Theory]
    [InlineData(null, OverlayStatus.Unknown)]
    public void Overlay_status_for_missing_data(object? _, OverlayStatus expected) =>
        Assert.Equal(expected, OverlayAnalysis.Status(null));

    [Theory]
    [InlineData(100, 1024, 900, 512, 924, OverlayStatus.Normal)]
    [InlineData(511.9, 1024, 900, 512, 600, OverlayStatus.Normal)]
    [InlineData(512, 1024, 900, 512, 500, OverlayStatus.Warning)]
    [InlineData(899, 1024, 900, 512, 100, OverlayStatus.Warning)]
    [InlineData(900, 1024, 900, 512, 100, OverlayStatus.Critical)]
    [InlineData(1023, 1024, 1024, 512, 1, OverlayStatus.Warning)]
    [InlineData(1024, 1024, 1024, 512, 0, OverlayStatus.Exhausted)]
    [InlineData(200, 1024, 900, 512, 0, OverlayStatus.Exhausted)]
    public void Overlay_status_thresholds(double used, int max, int critical, int warning, double available, OverlayStatus expected)
    {
        var overlay = new OverlayProviderState { ConsumptionMb = used, CurrentMaxSizeMb = max, CriticalThresholdMb = critical, WarningThresholdMb = warning, AvailableMb = available };
        Assert.Equal(expected, OverlayAnalysis.Status(overlay));
    }

    [Fact]
    public void Overlay_status_is_unknown_without_a_consumption_reading()
    {
        Assert.Equal(OverlayStatus.Unknown, OverlayAnalysis.Status(new OverlayProviderState { CurrentMaxSizeMb = 1024 }));
    }
}

public class ProtectionProbeTests
{
    private sealed class HangingProvider : IReadOnlyProtectionProvider
    {
        public string Id => "uwf";

        public Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken) =>
            Task.FromResult(new ProviderCapability("uwf", true, ProviderReason.Ok, null, FakeProvider.AllFeatures));

        public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
        {
            await Task.Delay(Timeout.Infinite, cancellationToken);
            throw new InvalidOperationException("unreachable");
        }
    }

    private static (ProtectionProbe Probe, FakeSystemInfo Info, FakeRegistry Registry) Create(params IReadOnlyProtectionProvider[] providers)
    {
        var clock = new FakeClock();
        var info = new FakeSystemInfo(clock);
        var registry = new FakeRegistry();
        return (new ProtectionProbe(providers, info, registry, new FakePlatform(), clock), info, registry);
    }

    [Fact]
    public async Task A_windows_pro_device_is_reported_unsupported_with_the_reasons()
    {
        var uwf = new FakeProvider("uwf") { Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported) };
        var native = new FakeProvider("native", available: false);
        (ProtectionProbe probe, _, _) = Create(uwf, native);

        ProtectionReport report = await probe.CollectAsync();

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.Equal(EffectiveState.Unsupported, report.EffectiveState);
        Assert.Null(report.ActiveProvider);
        Assert.Equal(new[] { ProviderReason.EditionUnsupported, ProviderReason.DriverNotInstalled }, report.Providers.Select(p => p.Reason).ToArray());
        Assert.False(report.Engine.Installed);
        Assert.False(report.Engine.Reachable);
        Assert.Null(report.Engine.Version);
        Assert.Null(report.Engine.InstallId);
    }

    [Fact]
    public async Task The_probe_reports_engine_owned_fields_as_empty()
    {
        var uwf = new FakeProvider("uwf");
        uwf.SetFrozenEverywhere();
        (ProtectionProbe probe, _, _) = Create(uwf);

        ProtectionReport report = await probe.CollectAsync();

        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
        Assert.Null(report.RequestedMode);
        Assert.Null(report.Pending);
        Assert.Null(report.ThawRestartsRemaining);
        Assert.Null(report.Maintenance);
        Assert.Null(report.RecoveryKey);
        Assert.Empty(report.Events);
        Assert.Null(report.StateRevision);
        Assert.Equal("C:", report.Volumes.Single().Volume);
        Assert.True(report.Volumes.Single().ProtectedCurrent);
    }

    [Fact]
    public async Task Whether_the_engine_is_installed_comes_from_the_service_registration()
    {
        (ProtectionProbe probe, _, FakeRegistry registry) = Create(new FakeProvider("uwf"));
        Assert.False((await probe.CollectAsync()).Engine.Installed);

        registry.AddKey(@"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreeze");
        ProtectionReport report = await probe.CollectAsync();
        Assert.True(report.Engine.Installed);
        Assert.False(report.Engine.Reachable);
    }

    [Fact]
    public async Task The_probe_never_calls_a_mutating_provider_method()
    {
        var uwf = new FakeProvider("uwf");
        uwf.SetFrozenEverywhere();
        (ProtectionProbe probe, _, _) = Create(uwf);

        await probe.CollectAsync();

        Assert.Empty(uwf.MutatingCalls);
        Assert.True(uwf.ReadCount >= 1);
    }

    [Fact]
    public async Task A_failed_read_is_unknown_never_unprotected()
    {
        var uwf = new FakeProvider("uwf") { ReadFails = true };
        (ProtectionProbe probe, _, _) = Create(uwf);

        ProtectionReport report = await probe.CollectAsync();

        Assert.Equal(EffectiveState.Unknown, report.EffectiveState);
        Assert.Null(report.Volumes.Single().ProtectedCurrent);
        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.VerificationFailed && e.Severity == EventSeverity.Warning);
    }

    [Fact]
    public async Task The_probe_is_bounded_by_a_timeout_and_reports_it()
    {
        (ProtectionProbe probe, _, _) = Create(new HangingProvider());

        var stopwatch = System.Diagnostics.Stopwatch.StartNew();
        ProtectionReport report = await probe.CollectAsync(new ProbeOptions { Timeout = TimeSpan.FromMilliseconds(300) });
        stopwatch.Stop();

        Assert.True(stopwatch.Elapsed < TimeSpan.FromSeconds(5));
        Assert.Equal(EffectiveState.Unknown, report.EffectiveState);
        Assert.Contains(report.Errors, e => e.Code == ErrorCodes.Timeout);
        Assert.Equal(ReportSource.AgentProbe, report.Source);
    }

    [Fact]
    public async Task The_callers_own_cancellation_is_not_swallowed()
    {
        (ProtectionProbe probe, _, _) = Create(new HangingProvider());
        using var cts = new CancellationTokenSource(TimeSpan.FromMilliseconds(100));

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => probe.CollectAsync(new ProbeOptions { Timeout = TimeSpan.FromMinutes(5) }, cts.Token));
    }

    [Fact]
    public async Task BitLocker_is_only_queried_when_elevated_and_requested()
    {
        (ProtectionProbe probe, FakeSystemInfo info, _) = Create(new FakeProvider("uwf"));
        info.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };

        Assert.Equal("on", (await probe.CollectAsync()).Compatibility.Bitlocker!["C:"]);
        Assert.Null((await probe.CollectAsync(new ProbeOptions { IncludeBitLocker = false })).Compatibility.Bitlocker);

        info.Elevated = false;
        Assert.Null((await probe.CollectAsync()).Compatibility.Bitlocker);
    }

    [Fact]
    public async Task The_compatibility_facts_come_from_the_system_info()
    {
        (ProtectionProbe probe, FakeSystemInfo info, _) = Create(new FakeProvider("uwf"));
        info.Facts = new SystemFacts { EditionId = "IoTEnterprise", Build = "26100", Firmware = FirmwareType.Bios, DomainJoined = true };

        CompatibilityReport compat = (await probe.CollectAsync()).Compatibility;

        Assert.Equal("IoTEnterprise", compat.EditionId);
        Assert.Equal("26100", compat.Build);
        Assert.Equal(FirmwareType.Bios, compat.Firmware);
        Assert.True(compat.DomainJoined);
        Assert.Null(compat.SecureBoot);
    }
}
