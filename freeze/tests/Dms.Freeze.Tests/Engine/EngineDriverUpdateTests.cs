using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>Installing a NEWER bundled driver (engine 0.3.3): staged with pnputil, never a downgrade, never on a frozen system volume.</summary>
public class EngineDriverUpdateTests
{
    private const string Dir = @"C:\Program Files\DMS\Freeze\driver";
    private const string Settings = NativeProtectionProvider.EngineSettingsKey;

    private static void Bundle(Phase6Rig rig, string version, int protocol = 3, string? installed = "0.3.1-phase6", ProcessResult? pnputil = null)
    {
        rig.Host.FileSystem.WithFile(Dir + @"\DmsFreezeFlt.inf").WithFile(Dir + @"\DmsFreezeFlt.sys");
        rig.Files.WriteAll(Dir + @"\driver.json", Encoding.UTF8.GetBytes(
            $$"""{"version":"{{version}}","protocol_version":{{protocol}},"capabilities":["ram_overlay","disk_overlay","system_volume","pass_through_ranges","control_block","overlay_encryption"]}"""));
        if (installed is not null)
        {
            rig.Registry.Set(Settings, NativeProtectionProvider.DriverVersionInstalledValue, installed);
        }

        rig.Host.Runner.When(r => r.FileName.EndsWith("pnputil.exe"), pnputil ?? ProcessResult.Ok());
    }

    private static int Staged(Phase6Rig rig) => rig.Host.Runner.Requests.Count(r => r.FileName.EndsWith("pnputil.exe") && r.Arguments.Contains("/add-driver"));

    private static ConfigureRequest DataConfig() => new()
    {
        Provider = "native",
        Volumes = [new VolumeConfig { Volume = Phase6Rig.SecondVolume, Protect = true }],
        ExclusionPresets = [],
        Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 256 },
        InitialMode = RequestedMode.Frozen,
    };

    private static ProviderReport Native(ProtectionReport r) => Assert.Single(r.Providers, p => p.Id == "native");

    [Fact]
    public async Task A_newer_bundled_driver_is_staged_before_a_configuration_and_a_restart_is_required()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6");

        Assert.Null(await rig.TryConfigureAsync(DataConfig()));

        Assert.Equal(1, Staged(rig));
        ProcessRequest pnputil = rig.Host.Runner.Requests.Single(r => r.FileName.EndsWith("pnputil.exe"));
        Assert.Equal(["/add-driver", Dir + @"\DmsFreezeFlt.inf", "/install"], pnputil.Arguments);
        Assert.Equal("0.3.2-phase6", rig.Registry.GetString(Settings, NativeProtectionProvider.DriverVersionStagedValue));

        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.True(report.RestartRequired);
        var details = Native(report).Details;
        Assert.Equal("0.3.1-phase6", details["driver_version_installed"]);
        Assert.Equal("0.3.2-phase6", details["driver_version_bundled"]);
        Assert.Equal(false, details["driver_update_pending"]);
        var update = (IReadOnlyDictionary<string, object?>)details["driver_update"]!;
        Assert.Equal("0.3.1-phase6", update["installed"]);
        Assert.Equal("0.3.2-phase6", update["bundled"]);
        Assert.Equal(true, update["staged"]);
    }

    [Fact]
    public async Task A_staged_driver_is_not_staged_again_and_the_record_goes_when_it_runs()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6");
        Assert.Null(await rig.TryConfigureAsync(DataConfig()));
        Assert.Null(await rig.TryConfigureAsync(DataConfig()));
        await rig.Host.RestartServiceAsync();
        Assert.Equal(1, Staged(rig));

        rig.Client.DriverVersion = "0.3.2-phase6"; // the restart loaded it
        await rig.RebootAsync();

        Assert.Null(rig.Registry.GetValue(Settings, NativeProtectionProvider.DriverVersionStagedValue));
        Assert.Equal("0.3.2-phase6", rig.Registry.GetString(Settings, NativeProtectionProvider.DriverVersionInstalledValue));
        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.False(Native(report).Details.ContainsKey("driver_update"));
        Assert.Equal(1, Staged(rig));
    }

    [Fact]
    public async Task The_engine_stages_a_newer_driver_at_start()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6");

        await rig.Host.RestartServiceAsync();

        Assert.Equal(1, Staged(rig));
    }

    [Theory]
    [InlineData("0.3.1-phase6")]
    [InlineData("0.3.0-phase6")]
    [InlineData("0.2.9-phase5")]
    public async Task An_equal_or_older_bundled_driver_is_never_installed(string bundled)
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, bundled);

        Assert.Null(await rig.TryConfigureAsync(DataConfig()));
        await rig.Host.RestartServiceAsync();

        Assert.Equal(0, Staged(rig));
        Assert.Equal(false, Native(await rig.Host.StatusAsync()).Details["driver_update_pending"]);
    }

    [Fact]
    public async Task When_the_installed_version_is_unknown_nothing_is_guessed()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6", installed: null);

        await rig.Host.RestartServiceAsync();

        Assert.Equal(0, Staged(rig));
        Assert.Null(Native(await rig.Host.StatusAsync()).Details["driver_version_installed"]);
    }

    [Fact]
    public async Task The_running_driver_version_wins_over_the_recorded_one()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6", installed: "0.1.0-old");
        Assert.Null(await rig.TryConfigureAsync(DataConfig())); // staged (recorded says old)
        rig.Registry.DeleteValue(Settings, NativeProtectionProvider.DriverVersionStagedValue);
        rig.Host.Runner.Requests.Clear();
        rig.Client.DriverVersion = "0.3.2-phase6";
        await rig.RebootAsync(); // the running driver already is the bundled one

        Assert.Equal(0, Staged(rig));
        Assert.Equal("0.3.2-phase6", Native(await rig.Host.StatusAsync()).Details["driver_version_installed"]);
    }

    [Fact]
    public async Task A_frozen_system_volume_is_not_updated_and_reports_driver_update_pending()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Bundle(rig, "0.3.2-phase6", installed: null);
        rig.Client.DriverVersion = "0.3.1-phase6";
        await rig.RebootAsync(); // frozen, running 0.3.1

        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig())); // a configuration while frozen
        await rig.Host.RestartServiceAsync();

        Assert.Equal(0, Staged(rig));
        ProtectionReport report = await rig.Host.StatusAsync();
        ReportError warning = Assert.Single(report.Errors, e => e.Code == ErrorCodes.DriverUpdatePending);
        Assert.Equal(EventSeverity.Warning, warning.Severity);
        Assert.Contains("thaw the system volume to update the driver", warning.Message);
        Assert.Equal(true, Native(report).Details["driver_update_pending"]);
        Assert.False(Native(report).Details.ContainsKey("driver_update"));
    }

    [Fact]
    public async Task A_thawed_session_stages_the_update_that_a_frozen_one_had_to_defer()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Assert.Null(await rig.TryConfigureAsync(rig.SystemConfig()));
        await rig.RebootAsync();
        Bundle(rig, "0.3.2-phase6", installed: null);
        rig.Client.DriverVersion = "0.3.1-phase6";
        await rig.RebootAsync();
        await rig.Host.Engine.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }, CancellationToken.None);
        await rig.RebootAsync(); // thawed, still running 0.3.1

        Assert.Equal(1, Staged(rig));
        Assert.Equal("0.3.2-phase6", rig.Registry.GetString(Settings, NativeProtectionProvider.DriverVersionStagedValue));
    }

    [Fact]
    public async Task A_bundled_driver_with_a_lower_protocol_than_the_layouts_in_use_is_refused()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Assert.NotNull(await rig.TryConfigureAsync(rig.SystemConfig())); // layout published
        Bundle(rig, "0.4.0-old", protocol: 2);

        await rig.Host.RestartServiceAsync();
        Assert.Null(await rig.TryConfigureAsync(new ConfigureRequest { Provider = "native", Volumes = [new VolumeConfig { Volume = rig.System, Protect = false }], ExclusionPresets = [] }));

        Assert.Equal(0, Staged(rig));
    }

    [Fact]
    public async Task A_failing_pnputil_is_not_recorded_as_staged_and_never_blocks_the_configuration()
    {
        using Phase6Rig rig = await Phase6Rig.CreateAsync();
        Bundle(rig, "0.3.2-phase6", pnputil: new ProcessResult(1, string.Empty, "driver package rejected"));

        Assert.Null(await rig.TryConfigureAsync(DataConfig()));

        Assert.Null(rig.Registry.GetValue(Settings, NativeProtectionProvider.DriverVersionStagedValue));
        Assert.Equal(true, Native(await rig.Host.StatusAsync()).Details["driver_update_pending"]);
    }

    [Fact]
    public void Driver_versions_compare_by_number_and_ignore_the_suffix()
    {
        Assert.True(NativeProtectionProvider.ParseDriverVersion("0.3.2-phase6") > NativeProtectionProvider.ParseDriverVersion("0.3.1-phase6"));
        Assert.True(NativeProtectionProvider.ParseDriverVersion("0.10.0") > NativeProtectionProvider.ParseDriverVersion("0.9.9"));
        Assert.Equal(NativeProtectionProvider.ParseDriverVersion("1.2.3-a"), NativeProtectionProvider.ParseDriverVersion("1.2.3-b"));
        Assert.Null(NativeProtectionProvider.ParseDriverVersion("phase6"));
        Assert.Null(NativeProtectionProvider.ParseDriverVersion(null));
    }
}
