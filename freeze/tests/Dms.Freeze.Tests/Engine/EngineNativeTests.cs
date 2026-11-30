using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// The engine driving the REAL <see cref="NativeProtectionProvider"/> over fakes (driver client, Device Manager, registry, process runner).
/// Nothing here touches the real driver, pnputil, CfgMgr or the registry.
/// </summary>
public class EngineNativeTests
{
    private sealed class Rig : IDisposable
    {
        public required TestEngineHost Host { get; init; }
        public required FakeNativeDriverClient Client { get; init; }
        public required FakeVolumeDeviceAccess Devices { get; init; }

        public void Dispose() => Host.Dispose();

        public async Task RebootAsync()
        {
            Client.Reboot(Host.Registry, Devices);
            await Host.RebootAsync();
        }
    }

    private static async Task<Rig> CreateAsync(bool uwfAvailable = false, bool serviceInstalled = true, bool bundled = false)
    {
        var client = new FakeNativeDriverClient();
        var devices = new FakeVolumeDeviceAccess();
        TestEngineHost host = await TestEngineHost.CreateAsync(h =>
        {
            if (!uwfAvailable)
            {
                h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
            }

            if (serviceInstalled)
            {
                h.FileSystem.WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys");
            }
            else
            {
                client.Service = NativeServiceState.NotInstalled;
            }

            if (bundled)
            {
                const string Dir = @"C:\Program Files\DMS\Freeze\driver";
                h.FileSystem.WithFile(Dir + @"\DmsFreezeFlt.inf").WithFile(Dir + @"\DmsFreezeFlt.sys");
            }

            h.NativeOverride = new NativeProtectionProvider(
                h.Registry, h.Platform, client, devices, h.Runner, h.FileSystem, @"C:\Program Files\DMS\Freeze\driver");
        });

        // The engine's own data directory lives on some real drive in the test; give it a device so it can be shown to be unprotected.
        if (!devices.Letters.ContainsKey(host.LayoutDrive))
        {
            devices.Letters[host.LayoutDrive] = @"STORAGE\VOLUME\{00000000-0000-0000-0000-0000000000FF}#0000000000100000";
        }

        return new Rig { Host = host, Client = client, Devices = devices };
    }

    private static ConfigureRequest NativeConfig(string volume = "D:", Action<ConfigureRequest>? adjust = null)
    {
        var request = new ConfigureRequest
        {
            Provider = "native",
            Volumes = [new VolumeConfig { Volume = volume, Protect = true }],
            ExclusionPresets = [],
            InitialMode = RequestedMode.Frozen,
        };
        adjust?.Invoke(request);
        return request;
    }

    [Fact]
    public async Task Configure_with_the_native_provider_and_no_exclusions_works_end_to_end()
    {
        using Rig rig = await CreateAsync();

        ConfigureResult result = await rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r =>
        {
            r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 512, WarningThresholdMb = 256, CriticalThresholdMb = 400 };
        }), CancellationToken.None);

        Assert.Equal("native", result.Provider);
        Assert.True(result.NextSessionVerified);
        Assert.True(result.RestartRequired);
        Assert.Equal(512, rig.Host.Registry.GetDword(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId));
        Assert.Contains("DmsFreezeFlt", rig.Devices.GetUpperFilters(FakeVolumeDeviceAccess.DataId)!);

        // Before the restart nothing is protected, and the report says so with confirmation.
        ProtectionReport before = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Unprotected, before.EffectiveState);
        Assert.True(before.RestartRequired);
        Assert.Equal("native", before.ActiveProvider);
        Assert.DoesNotContain(before.Errors, e => e.Code == ErrorCodes.StateNotDurable);

        await rig.RebootAsync();

        ProtectionReport after = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Protected, after.EffectiveState);
        Assert.False(after.RestartRequired);
        Assert.DoesNotContain(after.Errors, e => e.Code == ErrorCodes.StateNotDurable);
        VolumeReport volume = Assert.Single(after.Volumes, v => v.Volume == "D:");
        Assert.True(volume.ProtectedCurrent);
        Assert.True(volume.ProtectedNext);
        Assert.Equal(FakeVolumeDeviceAccess.DataId, volume.InstanceId);
        Assert.Equal("protected", volume.DriverState);
        Assert.Equal(512, volume.OverlayMaxMb);
        Assert.Equal("ram", after.Overlay!.Type);
        Assert.Equal(512, after.Overlay.MaxSizeMb);
        Assert.Equal(OverlayStatus.Normal, after.Overlay.Status);
        Assert.Equal(256, after.Overlay.WarningThresholdMb);
        Assert.Equal(400, after.Overlay.CriticalThresholdMb);
        Assert.Empty(after.Exclusions.Files);
        ProviderReport native = Assert.Single(after.Providers, p => p.Id == "native");
        Assert.True(native.Available);
        Assert.Equal(true, native.Details["implemented"]);
        Assert.Equal("open", native.Details["control_device"]);
    }

    [Fact]
    public async Task The_engines_state_on_the_unprotected_system_volume_is_durable_not_an_error()
    {
        using Rig rig = await CreateAsync();
        await rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None);
        await rig.RebootAsync();

        ProtectionReport report = await rig.Host.StatusAsync();

        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
        Assert.DoesNotContain(report.Errors, e => e.Code == ErrorCodes.StateNotDurable);
        Assert.DoesNotContain(rig.Host.Registry.Writes, w => w.Contains("Exclusion", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public async Task Protecting_the_system_volume_is_refused_before_anything_is_changed()
    {
        using Rig rig = await CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig("C:"), CancellationToken.None), ErrorCodes.InvalidRequest);

        // A driver that has not reported the system_volume capability (here: none known) cannot protect it.
        Assert.Equal("driver_lacks_capability", ex.Details!["reason"]);
        Assert.Empty(rig.Devices.Writes);
        Assert.Empty(rig.Host.Registry.Writes);
    }

    [Fact]
    public async Task A_volume_with_a_paging_file_is_refused_with_the_reason()
    {
        using Rig rig = await CreateAsync();
        rig.Host.FileSystem.WithFile(@"D:\pagefile.sys");

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None), ErrorCodes.InvalidRequest);

        Assert.Equal("paging_or_dump_on_volume", ex.Details!["reason"]);
        Assert.Empty(rig.Host.Registry.Writes);
    }

    [Fact]
    public async Task A_disk_overlay_is_refused_with_the_reason()
    {
        using Rig rig = await CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.Overlay = new OverlayConfig { Type = OverlayType.Disk, MaxSizeMb = 512 }), CancellationToken.None),
            ErrorCodes.InvalidRequest);

        Assert.Equal("driver_lacks_capability", ex.Details!["reason"]);
        Assert.Empty(rig.Devices.Writes);
    }

    [Fact]
    public async Task An_exclusion_on_a_protected_volume_is_refused_clearly()
    {
        using Rig rig = await CreateAsync();

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.FileExclusions = [@"D:\Data\keep"]), CancellationToken.None),
            ErrorCodes.InvalidRequest);

        Assert.Equal("exclusion_on_protected_volume", ex.Details!["reason"]);
        Assert.Contains(@"D:\Data\keep", ex.Message);
        Assert.Empty(rig.Devices.Writes);
    }

    [Fact]
    public async Task An_exclusion_on_an_unprotected_volume_is_accepted_with_a_warning_and_changes_nothing_in_the_driver()
    {
        using Rig rig = await CreateAsync();
        rig.Host.FileSystem.WithDirectory(@"E:\Keep");

        ConfigureResult result = await rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.FileExclusions = [@"E:\Keep"]), CancellationToken.None);

        Assert.Contains(result.Warnings, w => w.Contains("no exclusions", StringComparison.OrdinalIgnoreCase));
        Assert.Null(rig.Host.Registry.GetDword(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.SecondId));
    }

    [Fact]
    public async Task Thawing_removes_the_values_and_reads_back_unprotected_for_the_next_session()
    {
        using Rig rig = await CreateAsync();
        await rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None);
        await rig.RebootAsync();

        await rig.Host.SetModeAsync(RequestedMode.Thawed);

        Assert.Empty(rig.Host.Registry.GetValueNames(NativeProtectionProvider.VolumesKey));
        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.Equal(EffectiveState.Protected, report.EffectiveState); // still frozen in THIS session
        Assert.True(report.RestartRequired);
        Assert.False(Assert.Single(report.Volumes, v => v.Volume == "D:").ProtectedNext);

        await rig.RebootAsync();
        Assert.Equal(EffectiveState.Unprotected, (await rig.Host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task The_overlay_budget_can_change_while_frozen_and_takes_effect_at_the_next_start()
    {
        using Rig rig = await CreateAsync();
        await rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 512 }), CancellationToken.None);
        await rig.RebootAsync();

        await rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.Overlay = new OverlayConfig { Type = OverlayType.Ram, MaxSizeMb = 768 }), CancellationToken.None);

        Assert.Equal(768, rig.Host.Registry.GetDword(NativeProtectionProvider.VolumesKey, FakeVolumeDeviceAccess.DataId));
        ProtectionReport report = await rig.Host.StatusAsync();
        Assert.Equal(512, report.Overlay!.MaxSizeMb);
        Assert.Equal(768, report.Overlay.NextMaxSizeMb);
        Assert.True(report.RestartRequired);
    }

    [Fact]
    public async Task Commit_and_servicing_are_not_offered_by_the_native_provider()
    {
        using Rig rig = await CreateAsync();
        await rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None);
        await rig.RebootAsync();

        await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.CommitFileAsync(new CommitFileRequest { Path = @"D:\Data\file.txt" }, CancellationToken.None),
            ErrorCodes.ProviderUnavailable);
        await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig(adjust: r => r.ServicingMode = true), CancellationToken.None),
            ErrorCodes.ProviderUnavailable);
    }

    [Fact]
    public async Task A_bundled_but_not_installed_driver_is_installed_when_native_is_requested()
    {
        using Rig rig = await CreateAsync(serviceInstalled: false, bundled: true);
        rig.Host.Registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control", "SystemStartOptions", " TESTSIGNING");
        rig.Host.Runner.When(r => r.FileName.EndsWith("pnputil.exe", StringComparison.OrdinalIgnoreCase), _ =>
        {
            rig.Client.Service = NativeServiceState.Stopped;
            rig.Host.FileSystem.WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys");
            return ProcessResult.Ok("Published Name: oem7.inf");
        });

        ConfigureResult result = await rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None);

        Assert.Equal("native", result.Provider);
        Assert.Contains(rig.Host.Runner.Requests, r => r.Arguments.Contains("/add-driver"));
        Assert.True(rig.Host.HasEvent("feature_install_requested"));
    }

    [Fact]
    public async Task Auto_prefers_uwf_and_never_installs_the_driver()
    {
        using Rig rig = await CreateAsync(uwfAvailable: true, serviceInstalled: false, bundled: true);

        ConfigureResult result = await rig.Host.Engine.ConfigureAsync(
            new ConfigureRequest { Provider = "auto", Volumes = [new VolumeConfig { Volume = "C:", Protect = true }], ExclusionPresets = [], InitialMode = RequestedMode.Frozen },
            CancellationToken.None);

        Assert.Equal("uwf", result.Provider);
        Assert.Empty(rig.Host.Runner.Requests);
    }

    [Fact]
    public async Task Native_not_installed_and_not_bundled_is_driver_not_installed()
    {
        using Rig rig = await CreateAsync(serviceInstalled: false);

        await EngineTestExtensions.ThrowsAsync(
            () => rig.Host.Engine.ConfigureAsync(NativeConfig(), CancellationToken.None), ErrorCodes.ProviderUnavailable);
    }
}
