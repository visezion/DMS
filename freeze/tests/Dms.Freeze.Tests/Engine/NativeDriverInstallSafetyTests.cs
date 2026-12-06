using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// The 0.2.0 lab failure: the engine's own settings created the key HKLM\...\Services\DmsFreezeFlt\Parameters, the provider took that key for
/// "driver installed", skipped pnputil and appended DmsFreezeFlt to a volume's UpperFilters with no driver behind it, so the volume could not
/// start. "Installed" now means: known to the SCM, a kernel driver, binary on disk. Fakes only.
/// </summary>
public class NativeDriverInstallSafetyTests
{
    private const string Package = @"C:\Program Files\DMS\Freeze\driver";
    private const string Binary = @"C:\Windows\System32\drivers\DmsFreezeFlt.sys";
    private const string DriverKey = NativeProtectionProvider.DriverServiceKey;

    private sealed class Lab
    {
        public FakeRegistry Registry { get; private set; } = new();
        public FakePlatform Platform { get; private set; } = new();
        public FakeNativeDriverClient Client { get; } = new() { Service = NativeServiceState.NotInstalled };
        public FakeVolumeDeviceAccess Devices { get; } = new();
        public FakeProcessRunner Runner { get; private set; } = new();
        public FakeFileSystem FileSystem { get; private set; } = new();
        public List<string> Order { get; } = new();

        public NativeProtectionProvider Provider => new(Registry, Platform, Client, Devices, Runner, FileSystem, Package);

        /// <summary>Makes the lab one machine with an engine test host (shared registry, file system, process runner and platform).</summary>
        public void Attach(TestEngineHost host)
        {
            Registry = host.Registry;
            Platform = host.Platform;
            Runner = host.Runner;
            FileSystem = host.FileSystem;
        }

        public Lab Bundled()
        {
            FileSystem.WithFile(Package + @"\DmsFreezeFlt.inf").WithFile(Package + @"\DmsFreezeFlt.sys");
            Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control", "SystemStartOptions", " TESTSIGNING");
            return this;
        }

        /// <summary>pnputil "installs" the driver: the SCM knows it and the binary exists.</summary>
        public Lab PnputilInstalls()
        {
            Runner.When(r => r.FileName.EndsWith("pnputil.exe", StringComparison.OrdinalIgnoreCase), _ =>
            {
                Order.Add("pnputil:upperfilters-writes=" + Devices.Writes.Count);
                Client.Service = NativeServiceState.Stopped;
                FileSystem.WithFile(Binary);
                return ProcessResult.Ok("Published Name: oem9.inf");
            });
            return this;
        }

        /// <summary>The state the lab VM was in: only the engine-written Parameters key exists, no service.</summary>
        public Lab OnlyTheParametersKey()
        {
            Registry.Set(NativeProtectionProvider.ParametersKey, "EngineOverlayBudgetMb", 512);
            return this;
        }
    }

    private static NextSessionRequest Protect(string letter = "D:") => new(true, new Dictionary<string, bool> { [letter] = true });

    // ---- what "installed" means ----

    [Fact]
    public async Task A_bare_parameters_key_is_not_an_installed_driver()
    {
        Lab lab = new Lab().Bundled().OnlyTheParametersKey();

        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);

        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.DriverNotInstalled, capability.Reason);
        Assert.Equal(false, capability.Details["driver_installed"]);
        Assert.Equal(false, capability.Details["driver_service_present"]);
        Assert.Equal(true, capability.Details["driver_package_bundled"]);
    }

    [Theory]
    [InlineData("not_a_driver")]
    [InlineData("binary_missing")]
    [InlineData("scm_unreadable")]
    [InlineData("no_image_path")]
    public async Task A_service_that_is_not_a_driver_with_a_binary_is_not_installed(string defect)
    {
        var lab = new Lab();
        lab.Client.Service = NativeServiceState.Stopped;
        lab.FileSystem.WithFile(Binary);
        switch (defect)
        {
            case "not_a_driver": lab.Client.ServiceType = 16; break;
            case "binary_missing": lab = new Lab(); lab.Client.Service = NativeServiceState.Stopped; break;
            case "scm_unreadable": lab.Client.Service = NativeServiceState.Unknown; break;
            default: lab.Client.ImagePath = null; break;
        }

        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);

        Assert.Equal(ProviderReason.DriverNotInstalled, capability.Reason);
        Assert.Equal(false, capability.Details["driver_installed"]);
    }

    [Theory]
    [InlineData(@"\SystemRoot\System32\drivers\DmsFreezeFlt.sys")]
    [InlineData(@"System32\drivers\DmsFreezeFlt.sys")]
    [InlineData(@"\??\C:\Windows\System32\drivers\DmsFreezeFlt.sys")]
    [InlineData(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys")]
    [InlineData(@"%SystemRoot%\System32\drivers\DmsFreezeFlt.sys")]
    public async Task Every_form_of_the_image_path_resolves_to_the_binary(string imagePath)
    {
        var lab = new Lab();
        lab.Client.Service = NativeServiceState.Stopped;
        lab.Client.ImagePath = imagePath;
        lab.FileSystem.WithFile(Binary);

        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);

        Assert.True(capability.Available);
        Assert.Equal(true, capability.Details["driver_installed"]);
    }

    // ---- nothing is attached or written without a verified driver ----

    [Fact]
    public async Task Protecting_without_an_installed_driver_and_without_a_package_changes_nothing()
    {
        Lab lab = new Lab().OnlyTheParametersKey();
        int writesBefore = lab.Registry.Writes.Count;

        ProviderOpResult result = await lab.Provider.ConfigureNextSessionAsync(Protect(), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Equal("driver_not_installed", result.Details!["reason"]);
        Assert.Empty(lab.Devices.Writes);
        Assert.Equal(writesBefore, lab.Registry.Writes.Count);
        Assert.False(lab.Registry.KeyExists(NativeProtectionProvider.VolumesKey));
    }

    [Fact]
    public async Task Protecting_installs_the_driver_first_and_only_then_attaches_the_filter()
    {
        Lab lab = new Lab().Bundled().OnlyTheParametersKey().PnputilInstalls();

        ProviderOpResult result = await lab.Provider.ConfigureNextSessionAsync(Protect(), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Equal(["pnputil:upperfilters-writes=0"], lab.Order); // nothing had been attached when pnputil ran
        Assert.Contains("DmsFreezeFlt", lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.DataId)!);
        Assert.NotNull(lab.Registry.GetDword(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId));
    }

    [Fact]
    public async Task A_failing_install_leaves_the_volume_untouched()
    {
        Lab lab = new Lab().Bundled();
        lab.Runner.When(_ => true, new ProcessResult(5, "Access is denied.", string.Empty));

        ProviderOpResult result = await lab.Provider.ConfigureNextSessionAsync(Protect(), CancellationToken.None);

        Assert.Equal(ErrorCodes.ProviderUnavailable, result.ErrorCode);
        Assert.Equal("driver_not_installed", result.Details!["reason"]);
        Assert.Empty(lab.Devices.Writes);
        Assert.False(lab.Registry.KeyExists(NativeProtectionProvider.VolumesKey));
    }

    [Fact]
    public async Task A_pnputil_that_claims_success_without_a_verifiable_driver_is_not_trusted()
    {
        Lab lab = new Lab().Bundled();
        lab.Runner.When(_ => true, ProcessResult.Ok("ok"));

        ProviderOpResult result = await lab.Provider.ConfigureNextSessionAsync(Protect(), CancellationToken.None);

        Assert.False(result.Success);
        Assert.Empty(lab.Devices.Writes);
        Assert.False(lab.Registry.KeyExists(NativeProtectionProvider.VolumesKey));
    }

    [Fact]
    public async Task Overlay_settings_go_to_the_engines_own_key_and_never_under_the_driver_service()
    {
        Lab lab = new Lab().OnlyTheParametersKey();
        lab.Registry.Writes.Clear();

        ProviderOpResult result = await lab.Provider.ConfigureOverlayAsync(new OverlayRequest(OverlayType.Ram, 600, 300, 500), CancellationToken.None);

        Assert.True(result.Success, result.Message);
        Assert.Equal(600, lab.Registry.GetDword(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.BudgetValue));
        Assert.Equal(300, lab.Registry.GetDword(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.WarningValue));
        Assert.Equal(500, lab.Registry.GetDword(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.CriticalValue));
        Assert.All(lab.Registry.Writes, w => Assert.DoesNotContain(@"Services\DmsFreezeFlt", w, StringComparison.OrdinalIgnoreCase));
        Assert.Equal(512, lab.Registry.GetDword(NativeProtectionProvider.ParametersKey, "EngineOverlayBudgetMb")); // the old value is untouched
    }

    [Fact]
    public async Task The_old_settings_location_is_still_read_as_a_fallback()
    {
        Lab lab = new Lab().OnlyTheParametersKey();

        ProviderState state = await lab.Provider.ReadStateAsync(["D:"], CancellationToken.None);

        Assert.Equal(512, state.Overlay!.NextMaxSizeMb);
    }

    // ---- the dangling filter ----

    [Fact]
    public async Task A_filter_entry_without_a_driver_is_detected_and_reported_as_a_critical_error()
    {
        Lab lab = new();
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];

        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);
        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = DateTimeOffset.UnixEpoch, Source = ReportSource.AgentProbe, Engine = new EngineInfo(), Capabilities = [capability],
        });

        Assert.Equal(new[] { FakeVolumeDeviceAccess.DataId }, (string[])capability.Details["dangling_filter_volumes"]!);
        ReportError error = Assert.Single(report.Errors, e => e.Code == ErrorCodes.DriverFilterWithoutDriver);
        Assert.Equal(EventSeverity.Critical, error.Severity);
        Assert.Empty(lab.Devices.Writes); // detecting never changes anything
    }

    [Fact]
    public async Task A_volume_that_lists_the_filter_while_the_driver_is_installed_is_attached_not_dangling()
    {
        // Seen on the lab VM (0.2.2): the frozen E: was reported as driver_filter_without_driver although the driver was running.
        Lab lab = new();
        lab.Client.Service = NativeServiceState.Running;
        lab.FileSystem.WithFile(Binary);
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];

        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);
        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = DateTimeOffset.UnixEpoch, Source = ReportSource.AgentProbe, Engine = new EngineInfo(), Capabilities = [capability],
        });

        Assert.Empty((string[])capability.Details["dangling_filter_volumes"]!);
        Assert.DoesNotContain(report.Errors, e => e.Code == ErrorCodes.DriverFilterWithoutDriver);
    }

    [Fact]
    public async Task No_dangling_filter_means_no_error()
    {
        Lab lab = new();
        ProviderCapability capability = await lab.Provider.DetectAsync(CancellationToken.None);
        ProtectionReport report = ReportBuilder.Build(new ReportInputs
        {
            Now = DateTimeOffset.UnixEpoch, Source = ReportSource.AgentProbe, Engine = new EngineInfo(), Capabilities = [capability],
        });
        Assert.DoesNotContain(report.Errors, e => e.Code == ErrorCodes.DriverFilterWithoutDriver);
    }

    [Fact]
    public async Task Repair_removes_only_our_entry_and_keeps_the_other_filters()
    {
        Lab lab = new();
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["PartMgrFilter", "DmsFreezeFlt", "OtherFilter"];
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.SecondId] = ["PartMgrFilter"];

        ProviderRepairResult result = await lab.Provider.RepairAsync(CancellationToken.None);

        Assert.Equal([FakeVolumeDeviceAccess.DataId], result.Removed);
        Assert.Empty(result.Failed);
        Assert.Equal(["PartMgrFilter", "OtherFilter"], lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.DataId)!);
        Assert.Equal(["PartMgrFilter"], lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.SecondId)!);
        Assert.Single(lab.Devices.Writes);
    }

    [Fact]
    public async Task Repair_does_nothing_while_the_driver_is_installed_or_the_scm_cannot_say()
    {
        var installed = new Lab();
        installed.Client.Service = NativeServiceState.Stopped;
        installed.FileSystem.WithFile(Binary);
        installed.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];
        Assert.Empty((await installed.Provider.RepairAsync(CancellationToken.None)).Removed);

        var unknown = new Lab();
        unknown.Client.Service = NativeServiceState.Unknown;
        unknown.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];
        Assert.Empty((await unknown.Provider.RepairAsync(CancellationToken.None)).Removed);
        Assert.Empty(unknown.Devices.Writes);
    }

    [Fact]
    public async Task A_failed_removal_is_reported_not_hidden()
    {
        Lab lab = new();
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];
        lab.Devices.SetError = "CONFIGRET 5";

        ProviderRepairResult result = await lab.Provider.RepairAsync(CancellationToken.None);

        Assert.Empty(result.Removed);
        Assert.Equal([FakeVolumeDeviceAccess.DataId], result.Failed);
    }

    // ---- through the engine ----

    private static async Task<(TestEngineHost Host, Lab Lab)> EngineAsync(Action<Lab>? prepare = null)
    {
        var lab = new Lab();
        TestEngineHost host = await TestEngineHost.CreateAsync(h =>
        {
            h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
            lab.Attach(h); // one machine: the lab's helpers and the engine share the registry, file system and process runner
            prepare?.Invoke(lab);
            h.NativeOverride = lab.Provider;
        });
        return (host, lab);
    }

    private static ConfigureRequest Config(RequestedMode mode, bool protect = true) => new()
    {
        Provider = "native",
        Volumes = [new VolumeConfig { Volume = "D:", Protect = protect }],
        ExclusionPresets = [],
        InitialMode = mode,
    };

    [Fact]
    public async Task Thawing_always_works_when_the_driver_is_not_installed_and_heals_a_dangling_filter()
    {
        (TestEngineHost host, Lab lab) = await EngineAsync();
        using TestEngineHost _ = host;
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.DataId] = ["DmsFreezeFlt"];
        host.Registry.Set(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId, 512); // a leftover value

        ConfigureResult configured = await host.Engine.ConfigureAsync(Config(RequestedMode.Thawed), CancellationToken.None);
        SetModeResult thawed = await host.SetModeAsync(RequestedMode.Thawed);

        Assert.Equal("native", configured.Provider);
        Assert.True(thawed.NextSessionVerified);
        Assert.Empty(host.Registry.GetValueNames(NativeProtectionProvider.VolumesKey));
        Assert.Empty(lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.DataId)!);
        Assert.True(host.HasEvent("driver_filter_removed"));
        Assert.Empty(host.Runner.Requests); // thawing never installs anything
    }

    [Fact]
    public async Task A_configuration_where_every_volume_is_unprotected_is_accepted_without_the_driver()
    {
        (TestEngineHost host, Lab lab) = await EngineAsync();
        using TestEngineHost _ = host;

        ConfigureResult result = await host.Engine.ConfigureAsync(Config(RequestedMode.Thawed, protect: false), CancellationToken.None);

        Assert.Equal("native", result.Provider);
        Assert.Empty(lab.Devices.Writes);
    }

    [Fact]
    public async Task Set_mode_frozen_with_only_a_parameters_key_installs_the_driver_before_touching_any_volume()
    {
        (TestEngineHost host, Lab lab) = await EngineAsync(l => l.Bundled().OnlyTheParametersKey().PnputilInstalls());
        using TestEngineHost _ = host;

        await host.Engine.ConfigureAsync(Config(RequestedMode.Thawed), CancellationToken.None);
        Assert.Empty(host.Runner.Requests);

        await host.SetModeAsync(RequestedMode.Frozen);

        Assert.Equal(["pnputil:upperfilters-writes=0"], lab.Order);
        Assert.Contains("DmsFreezeFlt", lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.DataId)!);
    }

    [Fact]
    public async Task Set_mode_frozen_without_an_installable_driver_fails_and_touches_no_volume()
    {
        (TestEngineHost host, Lab lab) = await EngineAsync(l => l.OnlyTheParametersKey());
        using TestEngineHost _ = host;
        await host.Engine.ConfigureAsync(Config(RequestedMode.Thawed), CancellationToken.None);

        await EngineTestExtensions.ThrowsAsync(() => host.SetModeAsync(RequestedMode.Frozen), ErrorCodes.ProviderUnavailable);

        Assert.Empty(lab.Devices.Writes);
        Assert.False(host.Registry.KeyExists(NativeProtectionProvider.VolumesKey));
    }

    [Fact]
    public async Task The_engine_heals_a_dangling_filter_at_start()
    {
        (TestEngineHost host, Lab lab) = await EngineAsync();
        using TestEngineHost _ = host;
        lab.Devices.UpperFilters[FakeVolumeDeviceAccess.SecondId] = ["PartMgrFilter", "DmsFreezeFlt"];

        await host.RestartServiceAsync();

        Assert.Equal(["PartMgrFilter"], lab.Devices.GetUpperFilters(FakeVolumeDeviceAccess.SecondId)!);
        Assert.True(host.HasEvent("driver_filter_removed"));
    }

    // ---- uninstall ordering (static check of the script text; the script itself is never run) ----

    private static string FindFreezeFile(params string[] relative)
    {
        string? directory = AppContext.BaseDirectory;
        while (directory is not null)
        {
            string candidate = Path.Combine(new[] { directory }.Concat(relative).ToArray());
            if (File.Exists(candidate))
            {
                return candidate;
            }

            directory = Path.GetDirectoryName(directory);
        }

        throw new FileNotFoundException(Path.Combine(relative));
    }

    [Fact]
    public void The_uninstall_script_removes_the_filter_entries_before_deleting_the_package_and_refuses_when_it_cannot()
    {
        string script = File.ReadAllText(FindFreezeFile("installer", "uninstall-engine.ps1"));
        string body = script[script.IndexOf("function Remove-NativeDriver", StringComparison.Ordinal)..];

        int removeEntry = body.IndexOf("Remove-DriverFilterFromDevice $device.InstanceId", StringComparison.Ordinal);
        int deletePackage = body.IndexOf("/delete-driver", StringComparison.Ordinal);
        int serviceKeyReturn = body.IndexOf("if (-not (Test-Path -LiteralPath $DriverServiceKey)) { return }", StringComparison.Ordinal);

        Assert.True(removeEntry > 0 && deletePackage > removeEntry, "the UpperFilters entries must be removed before the package is deleted");
        Assert.True(serviceKeyReturn > removeEntry, "a missing service must not skip the removal of dangling entries");
        Assert.Contains("Stop-Uninstall $ExitRefused", body[removeEntry..deletePackage], StringComparison.Ordinal);
    }

    [Fact]
    public void The_engine_installer_never_touches_the_driver_on_an_upgrade()
    {
        string script = File.ReadAllText(FindFreezeFile("installer", "install-engine.ps1"));

        // pnputil only behind the opt-in switch; nothing deletes a driver or a service named DmsFreezeFlt.
        Assert.DoesNotContain("/delete-driver", script, StringComparison.Ordinal);
        Assert.DoesNotContain("DmsFreezeFlt\"", script.Replace("DmsFreezeFlt.inf", string.Empty), StringComparison.Ordinal);
        int pnputil = script.IndexOf("pnputil.exe", StringComparison.Ordinal);
        Assert.True(pnputil > script.IndexOf("if ($InstallDriver)", StringComparison.Ordinal));
    }
}
