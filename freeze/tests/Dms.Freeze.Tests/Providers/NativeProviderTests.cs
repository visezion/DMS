using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>Everything here runs against fakes: no driver, no pnputil, no CfgMgr write, no registry write.</summary>
public class NativeProviderTests
{
    private const string PackageDirectory = @"C:\Program Files\DMS\Freeze\driver";
    private const string Controlkey = @"HKLM\SYSTEM\CurrentControlSet\Control";

    private sealed class Rig
    {
        public Rig(bool serviceInstalled = true, bool bundled = false)
        {
            Registry = new FakeRegistry();
            if (serviceInstalled)
            {
                MarkInstalled();
            }
            else
            {
                Client.Service = NativeServiceState.NotInstalled;
            }

            if (bundled)
            {
                FileSystem.WithFile(PackageDirectory + @"\DmsFreezeFlt.inf").WithFile(PackageDirectory + @"\DmsFreezeFlt.sys");
            }

            Provider = new NativeProtectionProvider(Registry, Platform, Client, Devices, Runner, FileSystem, PackageDirectory);
        }

        public FakeRegistry Registry { get; }
        public FakePlatform Platform { get; } = new();
        public FakeNativeDriverClient Client { get; } = new();
        public FakeVolumeDeviceAccess Devices { get; } = new();
        public FakeProcessRunner Runner { get; } = new();
        public FakeFileSystem FileSystem { get; } = new();
        public NativeProtectionProvider Provider { get; }

        /// <summary>The driver is installed: the SCM knows the service (a kernel driver) and its binary is on disk.</summary>
        public void MarkInstalled()
        {
            if (Client.Service == NativeServiceState.NotInstalled)
            {
                Client.Service = NativeServiceState.Stopped;
            }

            FileSystem.WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys");
        }

        public int? Value(string instanceId) => Registry.GetDword(NativeProtectionProvider.VolumesKey, instanceId);

        /// <summary>Configures D: as protected for the next session, directly through the provider.</summary>
        public async Task ProtectAsync(params string[] letters)
        {
            ProviderOpResult result = await Provider.ConfigureNextSessionAsync(
                new NextSessionRequest(true, letters.ToDictionary(l => l, _ => true)), CancellationToken.None);
            Assert.True(result.Success, result.Message);
        }
    }

    private static IReadOnlyList<string> UpperFiltersOf(Rig rig, string id) => rig.Devices.GetUpperFilters(id)!;

    // ---------------------------------------------------------------------------------------------------------
    // Detection
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Without_the_driver_service_the_provider_reports_driver_not_installed()
    {
        var rig = new Rig(serviceInstalled: false);

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.DriverNotInstalled, capability.Reason);
        Assert.Equal(false, capability.Details["driver_service_present"]);
        Assert.Equal(false, capability.Details["driver_package_bundled"]);
        Assert.Equal(true, capability.Details["implemented"]);
        Assert.Equal(false, capability.Details["system_volume_supported"]);
        Assert.Equal(new[] { "ram_overlay" }.Length, ((string[])capability.Details["overlay_types"]!).Length);
    }

    [Fact]
    public async Task A_bundled_but_not_installed_package_is_reported_so_configure_can_install_it()
    {
        var rig = new Rig(serviceInstalled: false, bundled: true);

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.Equal(ProviderReason.DriverNotInstalled, capability.Reason);
        Assert.Equal(true, capability.Details["driver_package_bundled"]);
        Assert.Contains("bundled", (string)capability.Details["note"]!);
    }

    [Fact]
    public async Task The_package_directory_is_derived_from_the_engine_service_image_path_when_not_given()
    {
        var registry = new FakeRegistry().Set(@"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreeze", "ImagePath",
            "\"C:\\Program Files\\DMS\\Freeze\\Dms.Freeze.Service.exe\" --service");
        var fs = new FakeFileSystem().WithFile(PackageDirectory + @"\DmsFreezeFlt.inf").WithFile(PackageDirectory + @"\DmsFreezeFlt.sys");
        var provider = new NativeProtectionProvider(registry, new FakePlatform(), fileSystem: fs);

        ProviderCapability capability = await provider.DetectAsync(CancellationToken.None);

        Assert.Equal(true, capability.Details["driver_package_bundled"]);
    }

    [Fact]
    public async Task A_control_device_that_answers_with_protocol_2_and_the_ram_overlay_is_available()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Status = FakeNativeDriverClient.StatusOf(2, 2, attached: 3, failures: 1);

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal(ProviderReason.Ok, capability.Reason);
        Assert.Equal(ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay, capability.Features);
        Assert.Equal("open", capability.Details["control_device"]);
        Assert.Equal("0.2.0-phase5", capability.Details["driver_version"]);
        Assert.Equal(2, capability.Details["protocol_version"]);
        Assert.Equal(new[] { "ram_overlay" }, (string[])capability.Details["capabilities"]!);
        Assert.Equal(3, capability.Details["attached_volumes"]);
        Assert.Equal(1, capability.Details["attach_failures"]);
        Assert.Equal(true, capability.Details["driver_service_present"]);
    }

    [Theory]
    [InlineData(1u, 1u)]
    [InlineData(3u, 2u)]
    [InlineData(2u, 0u)]
    public async Task A_driver_with_another_protocol_or_without_the_ram_overlay_is_a_version_mismatch(uint protocol, uint capabilities)
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Status = FakeNativeDriverClient.StatusOf(protocol, capabilities, 0);

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.DriverVersionMismatch, capability.Reason);
        Assert.Equal((int)protocol, capability.Details["protocol_version"]);
        Assert.Equal(2, capability.Details["expected_protocol_version"]);
        Assert.Equal(ProviderFeatures.None, capability.Features);
    }

    [Fact]
    public async Task An_absent_control_device_with_the_service_installed_is_available_for_the_next_session()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Absent;
        rig.Client.Service = NativeServiceState.Stopped;

        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal("absent", capability.Details["control_device"]);
        Assert.Equal("stopped", capability.Details["service_state"]);
        Assert.Null(capability.Details["driver_version"]);
    }

    [Fact]
    public async Task Access_denied_and_other_errors_are_not_availability_and_are_told_apart_from_absence()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.AccessDenied;
        ProviderCapability denied = await rig.Provider.DetectAsync(CancellationToken.None);
        Assert.False(denied.Available);
        Assert.Equal(ProviderReason.NotElevated, denied.Reason);
        Assert.Equal("access_denied", denied.Details["control_device"]);

        rig.Client.Device = NativeControlDevice.Error;
        ProviderCapability error = await rig.Provider.DetectAsync(CancellationToken.None);
        Assert.False(error.Available);
        Assert.Equal(ProviderReason.ProbeFailed, error.Reason);
        Assert.Equal("error", error.Details["control_device"]);
    }

    [Fact]
    public async Task Test_signing_is_read_from_the_boot_options_and_unknown_when_unreadable()
    {
        var rig = new Rig();
        Assert.Null((await rig.Provider.DetectAsync(CancellationToken.None)).Details["test_signing"]);

        rig.Registry.Set(Controlkey, "SystemStartOptions", " NOEXECUTE=OPTIN  TESTSIGNING");
        Assert.Equal(true, (await rig.Provider.DetectAsync(CancellationToken.None)).Details["test_signing"]);

        rig.Registry.Set(Controlkey, "SystemStartOptions", " NOEXECUTE=OPTIN");
        Assert.Equal(false, (await rig.Provider.DetectAsync(CancellationToken.None)).Details["test_signing"]);
    }

    [Fact]
    public async Task Not_windows_is_reported_as_such()
    {
        var rig = new Rig();
        rig.Platform.IsWindows = false;
        Assert.Equal(ProviderReason.NotWindows, (await rig.Provider.DetectAsync(CancellationToken.None)).Reason);
    }

    // ---------------------------------------------------------------------------------------------------------
    // State
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task With_the_driver_stopped_and_nothing_configured_everything_is_confirmed_unprotected()
    {
        var rig = new Rig();

        ProviderState state = await rig.Provider.ReadStateAsync(["C:", "D:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Ok, state.Outcome);
        Assert.False(state.FilterCurrent);
        Assert.False(state.FilterNext);
        Assert.All(state.Volumes, v => { Assert.False(v.ProtectedCurrent); Assert.False(v.ProtectedNext); });
        Assert.Empty(state.Exclusions.FilesCurrent!);
        Assert.Empty(state.Exclusions.FilesNext!);
        Assert.Empty(state.Exclusions.RegistryNext!);
        Assert.Equal(OverlayType.Ram, state.Overlay!.CurrentType);
        Assert.Equal(false, ProviderStateAnalysis.RestartRequired(state));
    }

    [Fact]
    public async Task A_running_service_without_a_control_device_leaves_the_current_session_unknown()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Absent;
        rig.Client.Service = NativeServiceState.Running;

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Partial, state.Outcome);
        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FindVolume("D:")!.ProtectedCurrent);
        Assert.False(state.FindVolume("D:")!.ProtectedNext); // nothing configured is a confirmed "no"
        Assert.NotEmpty(state.Issues);
    }

    [Theory]
    [InlineData(NativeControlDevice.AccessDenied)]
    [InlineData(NativeControlDevice.Error)]
    public async Task An_unreadable_control_device_never_becomes_unprotected(NativeControlDevice device)
    {
        var rig = new Rig();
        rig.Client.Device = device;

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FindVolume("D:")!.ProtectedCurrent);
    }

    [Fact]
    public async Task A_configured_volume_with_the_filter_attached_is_protected_next_and_needs_a_restart()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:");

        ProviderState state = await rig.Provider.ReadStateAsync(["C:", "D:", "E:"], CancellationToken.None);

        Assert.True(state.FilterNext);
        Assert.False(state.FilterCurrent);
        Assert.True(state.FindVolume("D:")!.ProtectedNext);
        Assert.False(state.FindVolume("E:")!.ProtectedNext);
        Assert.False(state.FindVolume("C:")!.ProtectedNext);
        Assert.False(state.FindVolume("D:")!.ProtectedCurrent);
        Assert.Equal(1024, state.Overlay!.NextMaxSizeMb); // the default budget
        Assert.Equal(true, ProviderStateAnalysis.RestartRequired(state));
        Assert.Equal("D:", Assert.Single(state.Volumes, v => v.ProtectedNext == true).Volume);
    }

    [Fact]
    public async Task A_value_without_the_filter_in_UpperFilters_is_not_protection()
    {
        var rig = new Rig();
        rig.Registry.Set(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId, 512);

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.False(state.FilterNext);
        Assert.False(state.FindVolume("D:")!.ProtectedNext);
    }

    [Fact]
    public async Task Unreadable_UpperFilters_make_the_next_session_unknown()
    {
        var rig = new Rig();
        rig.Registry.Set(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId, 512);
        rig.Devices.ReadFails = true;

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Null(state.FilterNext);
        Assert.Null(state.FindVolume("D:")!.ProtectedNext);
        Assert.Equal(ProbeOutcome.Partial, state.Outcome);
    }

    [Fact]
    public async Task An_unresolvable_volume_is_unknown_not_unprotected_when_something_is_configured()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:");
        rig.Devices.Letters.Remove("D:");

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Null(state.FindVolume("D:")!.ProtectedNext);
        Assert.Contains(state.Issues, i => i.Contains("D:", StringComparison.Ordinal));
    }

    [Fact]
    public async Task The_current_session_comes_from_the_driver_volume_list_matched_by_instance_id()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:");
        rig.Client.Reboot(rig.Registry, rig.Devices);
        rig.Client.Volumes[0] = FakeNativeDriverClient.Volume(FakeVolumeDeviceAccess.DataId, NativeVolumeState.Protected, maxMb: 1024, usedMb: 100, NativeOverlayLevel.Warning);
        rig.Registry.Set(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.WarningValue, 512);
        rig.Registry.Set(NativeProtectionProvider.ParametersKey, NativeProtectionProvider.CriticalValue, 900); // the 0.2.0 location is still read

        ProviderState state = await rig.Provider.ReadStateAsync(["C:", "D:", "E:"], CancellationToken.None);

        Assert.Equal(ProbeOutcome.Ok, state.Outcome);
        Assert.True(state.FilterCurrent);
        Assert.True(state.FindVolume("D:")!.ProtectedCurrent);
        Assert.False(state.FindVolume("C:")!.ProtectedCurrent);
        Assert.False(state.FindVolume("E:")!.ProtectedCurrent);
        DriverVolumeDetail detail = state.FindVolume("D:")!.Driver!;
        Assert.Equal(FakeVolumeDeviceAccess.DataId, detail.InstanceId);
        Assert.Equal("protected", detail.DriverState);
        Assert.Equal(1024, detail.OverlayMaxMb);
        Assert.Equal(100, detail.OverlayUsedMb);
        Assert.Equal("warning", detail.OverlayStatus);
        Assert.Equal(10, detail.WritesRedirected);
        Assert.Equal(1, detail.WritesFailed);
        Assert.Equal(20, detail.ReadsServed);
        Assert.Null(detail.LastError);
        Assert.Equal("not_attached", state.FindVolume("C:")!.Driver!.DriverState);

        OverlayProviderState overlay = state.Overlay!;
        Assert.Equal(OverlayType.Ram, overlay.CurrentType);
        Assert.Equal(1024, overlay.CurrentMaxSizeMb);
        Assert.Equal(100, overlay.ConsumptionMb);
        Assert.Equal(924, overlay.AvailableMb);
        Assert.Equal(OverlayStatus.Warning, OverlayAnalysis.Status(overlay));
        Assert.Equal(512, overlay.WarningThresholdMb);
        Assert.Equal(900, overlay.CriticalThresholdMb);
        Assert.Equal(false, ProviderStateAnalysis.RestartRequired(state));
    }

    [Fact]
    public async Task The_overlay_status_is_the_worst_volume_level()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Volumes =
        [
            FakeNativeDriverClient.Volume(FakeVolumeDeviceAccess.DataId, NativeVolumeState.Protected, 500, 10, NativeOverlayLevel.Normal),
            FakeNativeDriverClient.Volume(FakeVolumeDeviceAccess.SecondId, NativeVolumeState.Protected, 500, 499, NativeOverlayLevel.Exhausted),
        ];

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Equal(OverlayStatus.Exhausted, OverlayAnalysis.Status(state.Overlay));
        Assert.Equal(1000, state.Overlay!.CurrentMaxSizeMb);
        Assert.Equal(509, state.Overlay.ConsumptionMb);
    }

    [Fact]
    public async Task A_volume_whose_protection_failed_is_unprotected_with_the_driver_error()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Volumes = [FakeNativeDriverClient.Volume(FakeVolumeDeviceAccess.DataId, NativeVolumeState.ProtectionFailed, lastError: unchecked((int)0xC000009A))];

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.False(state.FindVolume("D:")!.ProtectedCurrent);
        Assert.Equal("protection_failed", state.FindVolume("D:")!.Driver!.DriverState);
        Assert.Equal("0xC000009A", state.FindVolume("D:")!.Driver!.LastError);
        Assert.False(state.FilterCurrent);
    }

    [Fact]
    public async Task A_full_driver_list_cannot_prove_that_a_missing_volume_is_unprotected()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Volumes = Enumerable.Range(0, 16)
            .Select(i => FakeNativeDriverClient.Volume($@"STORAGE\VOLUME\{{X{i}}}#0", NativeVolumeState.Protected, 100))
            .ToList();

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Null(state.FindVolume("D:")!.ProtectedCurrent);
    }

    [Fact]
    public async Task A_failing_volume_list_leaves_the_current_session_unknown()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.VolumesFail = true;

        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Null(state.FilterCurrent);
        Assert.Null(state.FindVolume("D:")!.ProtectedCurrent);
    }

    [Fact]
    public async Task The_native_report_carries_the_additive_volume_and_overlay_fields()
    {
        var rig = new Rig();
        rig.Client.Device = NativeControlDevice.Open;
        rig.Client.Volumes = [FakeNativeDriverClient.Volume(FakeVolumeDeviceAccess.DataId, NativeVolumeState.Protected, 1024, 100, NativeOverlayLevel.Critical)];
        await rig.ProtectAsync("D:");
        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);
        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);

        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = DateTimeOffset.UnixEpoch,
            Source = ReportSource.Engine,
            Engine = new EngineInfo(),
            Capabilities = [capability],
            ActiveCapability = capability,
            ProviderState = state,
        });

        VolumeReport volume = Assert.Single(report.Volumes, v => v.Volume == "D:");
        Assert.Equal(FakeVolumeDeviceAccess.DataId, volume.InstanceId);
        Assert.Equal("protected", volume.DriverState);
        Assert.Equal(1024, volume.OverlayMaxMb);
        Assert.Equal(100, volume.OverlayUsedMb);
        Assert.Equal("critical", volume.OverlayStatus);
        Assert.Equal(10, volume.WritesRedirected);
        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
        Assert.Equal("ram", report.Overlay!.Type);
        Assert.Equal(1024, report.Overlay.MaxSizeMb);
        Assert.Equal(100, report.Overlay.UsedMb);
        Assert.Equal(OverlayStatus.Critical, report.Overlay.Status);

        string json = FreezeJson.Serialize(report.Volumes[0]);
        Assert.Contains("\"instance_id\"", json);
        Assert.Contains("\"driver_state\":\"protected\"", json.Replace(" ", string.Empty));
    }

    [Fact]
    public void Fields_of_a_non_native_volume_are_omitted_from_the_json()
    {
        string json = FreezeJson.Serialize(new VolumeReport { Volume = "C:" });
        Assert.DoesNotContain("instance_id", json);
        Assert.DoesNotContain("driver_state", json);
        Assert.DoesNotContain("overlay_max_mb", json);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Configuration
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Protecting_a_volume_appends_the_filter_preserves_other_filters_and_writes_the_overlay_value()
    {
        var rig = new Rig();
        rig.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["PartMgrFilter", "OtherFilter"];

        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Equal(["PartMgrFilter", "OtherFilter", "DmsFreezeFlt"], UpperFiltersOf(rig, FakeVolumeDeviceAccess.DataId));
        Assert.Equal(1024, rig.Value(FakeVolumeDeviceAccess.DataId));
        Assert.Single(rig.Devices.Writes); // the one device only
        Assert.DoesNotContain(rig.Devices.UpperFilters.Keys, k => k == FakeVolumeDeviceAccess.SystemId);
    }

    [Fact]
    public async Task Protecting_twice_does_not_duplicate_the_filter()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:");
        await rig.ProtectAsync("D:");

        Assert.Equal(["DmsFreezeFlt"], UpperFiltersOf(rig, FakeVolumeDeviceAccess.DataId));
        Assert.Single(rig.Devices.Writes);
    }

    [Fact]
    public async Task The_system_volume_is_refused_before_anything_changes()
    {
        var rig = new Rig();

        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true, ["C:"] = true }), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Equal("system_volume_not_supported", result.Details!["reason"]);
        Assert.Empty(rig.Devices.Writes);
        Assert.Empty(rig.Registry.Writes);
    }

    [Fact]
    public async Task The_preflight_gives_the_same_refusal()
    {
        var rig = new Rig();
        ProviderOpResult result = await rig.Provider.PreflightProtectionAsync(["C:"], CancellationToken.None);
        Assert.Equal("system_volume_not_supported", result.Details!["reason"]);
        Assert.True((await rig.Provider.PreflightProtectionAsync(["D:"], CancellationToken.None)).Success);
        Assert.Empty(rig.Registry.Writes);
    }

    [Theory]
    [InlineData("pagingfile")]
    [InlineData("dedicated_dump")]
    [InlineData("dump_file")]
    [InlineData("pagefile_exists")]
    [InlineData("hiberfil_exists")]
    public async Task A_volume_with_a_paging_file_or_dump_target_is_refused(string evidence)
    {
        var rig = new Rig();
        const string Memory = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management";
        const string Crash = @"HKLM\SYSTEM\CurrentControlSet\Control\CrashControl";
        switch (evidence)
        {
            case "pagingfile":
                rig.Registry.Set(Memory, "PagingFiles", new[] { @"C:\pagefile.sys 0 0", @"D:\pagefile.sys 1024 2048" });
                break;
            case "dedicated_dump":
                rig.Registry.Set(Crash, "CrashDumpEnabled", 1).Set(Crash, "DedicatedDumpFile", @"D:\dedicated.sys");
                break;
            case "dump_file":
                rig.Registry.Set(Crash, "CrashDumpEnabled", 2).Set(Crash, "DumpFile", @"D:\MEMORY.DMP");
                break;
            case "pagefile_exists":
                rig.FileSystem.WithFile(@"D:\pagefile.sys");
                break;
            default:
                rig.FileSystem.WithFile(@"D:\hiberfil.sys");
                break;
        }

        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Equal("paging_or_dump_on_volume", result.Details!["reason"]);
        Assert.Equal("D:", result.Details["volume"]);
        Assert.Empty(rig.Devices.Writes);
        Assert.Null(rig.Value(FakeVolumeDeviceAccess.DataId));
    }

    [Fact]
    public async Task A_paging_file_on_the_system_volume_or_a_disabled_dump_does_not_block_another_volume()
    {
        var rig = new Rig();
        rig.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management", "PagingFiles", new[] { @"?:\pagefile.sys" });
        rig.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\CrashControl", "CrashDumpEnabled", 0)
            .Set(@"HKLM\SYSTEM\CurrentControlSet\Control\CrashControl", "DumpFile", @"D:\MEMORY.DMP");

        await rig.ProtectAsync("D:");

        Assert.NotNull(rig.Value(FakeVolumeDeviceAccess.DataId));
    }

    [Fact]
    public async Task An_unresolvable_volume_is_refused_clearly()
    {
        var rig = new Rig();
        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["Z:"] = true }), CancellationToken.None);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Equal("volume_not_found", result.Details!["reason"]);
    }

    [Fact]
    public async Task Without_the_driver_service_protection_cannot_be_configured()
    {
        var rig = new Rig(serviceInstalled: false);
        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);
        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Empty(rig.Devices.Writes);
    }

    [Fact]
    public async Task A_filter_that_cannot_be_attached_or_does_not_stick_fails_before_any_value_is_written()
    {
        var rig = new Rig();
        rig.Devices.SetError = "CONFIGRET 22";
        ProviderOpResult failed = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);
        Assert.False(failed.Success);
        Assert.Null(rig.Value(FakeVolumeDeviceAccess.DataId));

        rig.Devices.SetError = null;
        rig.Devices.SetsButDoesNotStick = FakeVolumeDeviceAccess.DataId;
        ProviderOpResult unverified = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);
        Assert.Equal(ErrorCodes.VerificationFailed, unverified.ErrorCode);
        Assert.Null(rig.Value(FakeVolumeDeviceAccess.DataId));
    }

    [Fact]
    public async Task Unprotecting_a_volume_deletes_only_its_value_and_leaves_the_filter_in_place()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:", "E:");

        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = false }), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Null(rig.Value(FakeVolumeDeviceAccess.DataId));
        Assert.Equal(1024, rig.Value(FakeVolumeDeviceAccess.SecondId)); // the remaining volume now has the whole budget
        Assert.Contains("DmsFreezeFlt", UpperFiltersOf(rig, FakeVolumeDeviceAccess.DataId));
    }

    [Fact]
    public async Task Disabling_the_filter_removes_every_value_and_no_filter_attachment()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:", "E:");
        int deviceWrites = rig.Devices.Writes.Count;

        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(false, new Dictionary<string, bool> { ["D:"] = false, ["E:"] = false }), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Empty(rig.Registry.GetValueNames(NativeProtectionProvider.VolumesKey));
        Assert.Equal(deviceWrites, rig.Devices.Writes.Count);
        ProviderState state = await rig.Provider.ReadStateAsync(["D:", "E:"], CancellationToken.None);
        Assert.False(state.FilterNext);
    }

    [Fact]
    public async Task The_system_volume_can_be_listed_as_unprotected_without_resolving_it()
    {
        var rig = new Rig();
        rig.Devices.Letters.Remove("C:");
        ProviderOpResult result = await rig.Provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = false }), CancellationToken.None);
        Assert.True(result.Success);
    }

    [Fact]
    public async Task A_registry_that_refuses_the_write_is_reported_as_not_elevated()
    {
        var registry = new ThrowingRegistry();
        var provider = new NativeProtectionProvider(
            registry, new FakePlatform(), new FakeNativeDriverClient(), new FakeVolumeDeviceAccess(),
            fileSystem: new FakeFileSystem().WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys"));

        ProviderOpResult result = await provider.ConfigureNextSessionAsync(
            new NextSessionRequest(true, new Dictionary<string, bool> { ["D:"] = true }), CancellationToken.None);

        Assert.Equal(ErrorCodes.NotElevated, result.ErrorCode);
    }

    private sealed class ThrowingRegistry : IRegistryAccess
    {
        private readonly FakeRegistry _inner = new();

        public bool KeyExists(string keyPath) => _inner.KeyExists(keyPath);

        public object? GetValue(string keyPath, string valueName) => _inner.GetValue(keyPath, valueName);

        public IReadOnlyList<string> GetSubKeyNames(string keyPath) => _inner.GetSubKeyNames(keyPath);

        public IReadOnlyList<string> GetValueNames(string keyPath) => _inner.GetValueNames(keyPath);

        public void SetValue(string keyPath, string valueName, object value, RegistryValueType type) => throw new UnauthorizedAccessException("denied");

        public bool DeleteValue(string keyPath, string valueName) => throw new UnauthorizedAccessException("denied");
    }

    // ---------------------------------------------------------------------------------------------------------
    // Overlay
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task A_disk_overlay_is_refused()
    {
        var rig = new Rig();
        ProviderOpResult result = await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Disk, 512, null, null), CancellationToken.None);
        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Equal("overlay_type_not_supported", result.Details!["reason"]);
        Assert.Empty(rig.Registry.Writes);
    }

    [Fact]
    public async Task The_budget_is_stored_and_split_evenly_over_the_protected_volumes()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:", "E:");

        ProviderOpResult result = await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Ram, 1001, 500, 900), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        int first = rig.Value(FakeVolumeDeviceAccess.DataId)!.Value;
        int second = rig.Value(FakeVolumeDeviceAccess.SecondId)!.Value;
        Assert.Equal(1001, first + second);
        Assert.InRange(Math.Abs(first - second), 0, 1);
        ProviderState state = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);
        Assert.Equal(1001, state.Overlay!.NextMaxSizeMb);
        Assert.Equal(500, state.Overlay.WarningThresholdMb);
        Assert.Equal(900, state.Overlay.CriticalThresholdMb);
        Assert.Equal(OverlayType.Ram, state.Overlay.NextType);
    }

    [Fact]
    public async Task A_budget_set_before_any_volume_is_protected_reads_back_and_is_used_when_one_is()
    {
        var rig = new Rig();

        Assert.True((await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Ram, 600, null, null), CancellationToken.None)).Success);
        ProviderState before = await rig.Provider.ReadStateAsync(["D:"], CancellationToken.None);
        Assert.Equal(600, before.Overlay!.NextMaxSizeMb);
        Assert.Equal(false, ProviderStateAnalysis.RestartRequired(before)); // a budget nothing uses is not a pending change

        await rig.ProtectAsync("D:");
        Assert.Equal(600, rig.Value(FakeVolumeDeviceAccess.DataId));
    }

    [Theory]
    [InlineData(16385, 1)]
    [InlineData(40000, 2)]
    public async Task A_budget_above_the_per_volume_maximum_is_refused(int budget, int volumes)
    {
        var rig = new Rig();
        await rig.ProtectAsync(new[] { "D:", "E:" }.Take(volumes).ToArray());

        ProviderOpResult result = await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(null, budget, null, null), CancellationToken.None);

        Assert.Equal(ErrorCodes.InvalidRequest, result.ErrorCode);
        Assert.Equal("overlay_size_out_of_range", result.Details!["reason"]);
    }

    [Fact]
    public async Task A_budget_below_the_per_volume_minimum_is_refused()
    {
        var rig = new Rig();
        await rig.ProtectAsync("D:", "E:");
        ProviderOpResult result = await rig.Provider.ConfigureOverlayAsync(new OverlayRequest(null, 31, null, null), CancellationToken.None);
        Assert.Equal("overlay_size_out_of_range", result.Details!["reason"]);
    }

    [Theory]
    [InlineData(1024, 1, 1024)]
    [InlineData(1000, 3, 333)]
    [InlineData(30000, 2, 15000)]
    public void The_split_is_even_and_adds_up(int budget, int volumes, int expectedFirstOrBase)
    {
        string[] ids = Enumerable.Range(0, volumes).Select(i => "ID" + i).ToArray();
        IReadOnlyDictionary<string, int> split = NativeProtectionProvider.SplitBudget(budget, ids);

        Assert.Equal(budget, split.Values.Sum());
        Assert.InRange(split["ID0"], expectedFirstOrBase, expectedFirstOrBase + 1);
        Assert.All(split.Values, v => Assert.InRange(v, 16, 16384));
    }

    [Fact]
    public void The_split_clamps_each_volume_to_the_drivers_range()
    {
        var split = NativeProtectionProvider.SplitBudget(20, ["A", "B"]);
        Assert.Equal(new[] { 16, 16 }, split.Values.ToArray());
        Assert.Equal(16384, NativeProtectionProvider.SplitBudget(40000, ["A"])["A"]);
        Assert.Empty(NativeProtectionProvider.SplitBudget(100, []));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Unsupported operations
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Exclusions_commit_servicing_and_provider_restart_are_not_supported()
    {
        var rig = new Rig();
        ExclusionEntry[] entries = [new(ExclusionKind.File, @"D:\x")];

        ProviderOpResult[] results =
        [
            await rig.Provider.AddExclusionsAsync(entries, CancellationToken.None),
            await rig.Provider.RemoveExclusionsAsync(entries, CancellationToken.None),
            await rig.Provider.CommitFileAsync(@"D:\x", CancellationToken.None),
            await rig.Provider.CommitRegistryAsync(@"HKLM\SOFTWARE\x", null, CancellationToken.None),
            await rig.Provider.SetServicingModeAsync(true, CancellationToken.None),
            await rig.Provider.SafeRestartAsync(CancellationToken.None),
        ];

        Assert.All(results, r =>
        {
            Assert.False(r.Success);
            Assert.Equal(ErrorCodes.ProviderUnavailable, r.ErrorCode);
        });
        Assert.False(rig.Provider.SupportsExclusions);
        Assert.False(rig.Provider.OverlayChangeNeedsFilterOff);
        Assert.Empty(rig.Registry.Writes);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Driver installation
    // ---------------------------------------------------------------------------------------------------------

    [Fact]
    public async Task Installing_runs_pnputil_add_driver_with_the_bundled_inf_and_confirms_the_service()
    {
        var rig = new Rig(serviceInstalled: false, bundled: true);
        rig.Registry.Set(Controlkey, "SystemStartOptions", " TESTSIGNING");
        rig.Runner.When(r => r.FileName.EndsWith("pnputil.exe", StringComparison.OrdinalIgnoreCase), _ =>
        {
            rig.MarkInstalled();
            return ProcessResult.Ok("Published Name:     oem42.inf");
        });

        ProviderOpResult result = await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.True(result.Success, result.Message);
        ProcessRequest request = Assert.Single(rig.Runner.Requests);
        Assert.Equal(@"C:\Windows\System32\pnputil.exe", request.FileName);
        Assert.Equal(["/add-driver", PackageDirectory + @"\DmsFreezeFlt.inf", "/install"], request.Arguments);
        Assert.Empty(rig.Devices.Writes); // installing never attaches the filter
    }

    [Fact]
    public async Task Installing_is_a_noop_when_the_service_exists()
    {
        var rig = new Rig();
        Assert.True((await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None)).Success);
        Assert.Empty(rig.Runner.Requests);
    }

    [Fact]
    public async Task Installing_without_a_bundled_package_is_unavailable()
    {
        var rig = new Rig(serviceInstalled: false);
        ProviderOpResult result = await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);
        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Empty(rig.Runner.Requests);
    }

    [Fact]
    public async Task Installing_refuses_when_test_signing_is_known_to_be_off()
    {
        var rig = new Rig(serviceInstalled: false, bundled: true);
        rig.Registry.Set(Controlkey, "SystemStartOptions", " NOEXECUTE=OPTIN");

        ProviderOpResult result = await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);

        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Contains("test signing", result.Message!, StringComparison.OrdinalIgnoreCase);
        Assert.Empty(rig.Runner.Requests);
    }

    [Fact]
    public async Task A_failing_pnputil_is_an_install_failure_and_a_missing_service_afterwards_is_not_success()
    {
        var rig = new Rig(serviceInstalled: false, bundled: true);
        rig.Runner.When(_ => true, new ProcessResult(5, "Failed to add driver package: Access is denied.", string.Empty));
        ProviderOpResult failed = await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);
        Assert.Equal(ErrorCodes.InstallFailed, failed.ErrorCode);
        Assert.Contains("Access is denied", failed.Message!);

        var rig2 = new Rig(serviceInstalled: false, bundled: true);
        rig2.Runner.When(_ => true, ProcessResult.Ok("ok but nothing happened"));
        ProviderOpResult phantom = await rig2.Provider.EnsureFeatureInstalledAsync(CancellationToken.None);
        Assert.Equal(ErrorCodes.VerificationFailed, phantom.ErrorCode);
    }

    [Fact]
    public async Task Reboot_required_from_pnputil_still_counts_as_installed()
    {
        var rig = new Rig(serviceInstalled: false, bundled: true);
        rig.Runner.When(_ => true, _ =>
        {
            rig.MarkInstalled();
            return new ProcessResult(3010, "reboot required", string.Empty);
        });
        Assert.True((await rig.Provider.EnsureFeatureInstalledAsync(CancellationToken.None)).Success);
    }
}
