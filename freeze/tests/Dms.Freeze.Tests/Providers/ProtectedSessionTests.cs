using System.Reflection;
using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>Lab E-lab-5: the VHDX booted as D:, and a convert inside the protected session rolled back. MountedDevices, the system drive gate, the protected-session refusals, the capture exclusions.</summary>
public sealed class ProtectedSessionTests
{
    private const string ProfileList = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList";
    private const string User = "S-1-5-21-1111-2222-3333-1001";
    private static string PendingOp(VhdxRig rig) => Path.Combine(rig.Paths.Root, "pending-service-op.json");

    private static async Task<List<ProviderEventNote>> EventsAsync(VhdxRig rig) => [.. await rig.Provider.TakeEventsAsync(CancellationToken.None)];

    private static void Profile(VhdxRig rig, string sid, string path) => rig.Registry.Set(ProfileList + "\\" + sid, "ProfileImagePath", path);

    // ------------------------------------------------------------------ MountedDevices

    [Fact]
    public async Task Provisioning_empties_MountedDevices_of_the_baseline_once_and_never_reopens_it()
    {
        var rig = new ProvisionRig();
        Assert.True((await rig.ProvisionAsync()).Ok);
        Assert.Equal(1, rig.Offline.MountedDevicesCleared);

        ProvisionResult again = await rig.ProvisionAsync();
        Assert.True(again.Ok);
        Assert.Equal(1, rig.Offline.MountedDevicesCleared);
        Assert.Equal(1, rig.Offline.Opens);
    }

    [Fact]
    public async Task A_failed_MountedDevices_clean_stops_the_provisioning_and_detaches_the_baseline()
    {
        var rig = new ProvisionRig();
        rig.Offline.MountedDevicesError = "reg delete failed";
        ProvisionResult result = await rig.ProvisionAsync();

        Assert.False(result.Ok);
        Assert.Contains("MountedDevices", result.Error);
        Assert.False(rig.Offline.Attached);
    }

    [Fact]
    public async Task Convert_and_build_baseline_both_clear_MountedDevices()
    {
        var convert = new InstallRig();
        Assert.True((await convert.RunAsync()).Ok);
        Assert.Equal(1, convert.Rig.Offline.MountedDevicesCleared);

        var image = new InstallRig();
        image.Host.Files.Add(@"D:\images\win11.wim");
        InstallResult built = await image.RunAsync(image.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\images\win11.wim", WimIndex = 1 });
        Assert.True(built.Ok, built.Error);
        Assert.Equal(1, image.Rig.Offline.MountedDevicesCleared);
    }

    // ------------------------------------------------------------------ system drive gate

    [Fact]
    public async Task The_gate_fires_when_the_system_drive_is_not_C_and_arms_the_recovery_once()
    {
        var rig = new VhdxRig();
        rig.Platform.SystemDrive = "D:";

        string? reason = await rig.BootAsync();

        Assert.NotNull(reason);
        Assert.Contains("D:", reason);
        List<ProviderEventNote> events = await EventsAsync(rig);
        ProviderEventNote mismatch = Assert.Single(events, e => e.Type == "system_drive_mismatch");
        Assert.Equal(EventSeverity.Critical, mismatch.Severity);
        Assert.Equal("D:", mismatch.Details["system_drive"]);
        Assert.Equal("C:", mismatch.Details["expected"]);
        Assert.Contains(events, e => e.Type == "system_drive_recovery_requested");

        // the request is on the HOST volume (by the control record's root), the one-time boot names the service OS
        Assert.NotNull(rig.World.ReadAllBytes(PendingOp(rig)));
        ServiceOpRequest op = System.Text.Json.JsonSerializer.Deserialize<ServiceOpRequest>(Encoding.UTF8.GetString(rig.World.ReadAllBytes(PendingOp(rig))!))!;
        Assert.Equal("undo", op.Op);
        BootStoreSnapshot bcd = await rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(new[] { rig.OriginalEntry }, bcd.Manager.BootSequence.ToArray());

        // exactly once: the same engine run, and a service restart inside the same boot, do nothing more
        rig.World.DeleteFile(PendingOp(rig));
        Assert.Null(await rig.Provider.MaintainAsync(CancellationToken.None));
        rig.NewService();
        rig.Clock.Advance(TimeSpan.FromMinutes(10));
        Assert.Null(await rig.Provider.MaintainAsync(CancellationToken.None));
        Assert.Null(rig.World.ReadAllBytes(PendingOp(rig)));
    }

    [Fact]
    public async Task The_gate_fires_on_a_user_profile_outside_the_system_drive_and_ignores_service_profiles()
    {
        var rig = new VhdxRig();
        Profile(rig, User, @"D:\Users\lab");
        Profile(rig, "S-1-5-18", @"D:\Windows\system32\config\systemprofile"); // not a real user profile

        string? reason = await rig.BootAsync();

        Assert.NotNull(reason);
        ProviderEventNote mismatch = Assert.Single(await EventsAsync(rig), e => e.Type == "system_drive_mismatch");
        Assert.Equal("C:", mismatch.Details["system_drive"]);
        Assert.Equal(new[] { @"D:\Users\lab" }, ((List<string>)mismatch.Details["offending_profile_paths"]!).ToArray());
        Assert.NotNull(rig.World.ReadAllBytes(PendingOp(rig)));
    }

    [Fact]
    public async Task The_gate_is_silent_on_C_with_profiles_on_C()
    {
        var rig = new VhdxRig();
        Profile(rig, User, @"C:\Users\lab");
        Profile(rig, "S-1-5-18", @"D:\Windows\system32\config\systemprofile");
        Profile(rig, "S-1-5-21-1111-2222-3333-1002", @"%SystemDrive%\Users\other");

        string? reason = await rig.BootAsync();

        Assert.Null(reason);
        Assert.DoesNotContain(await EventsAsync(rig), e => e.Type.StartsWith("system_drive", StringComparison.Ordinal));
        Assert.Null(rig.World.ReadAllBytes(PendingOp(rig)));
        Assert.Empty((await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.BootSequence);
    }

    [Fact]
    public async Task The_gate_does_not_overwrite_a_pending_request_and_is_bounded_across_boots()
    {
        var rig = new VhdxRig();
        rig.Platform.SystemDrive = "D:";
        rig.World.WriteAllBytes(PendingOp(rig), Encoding.UTF8.GetBytes("{\"op\":\"undo\",\"requested_by\":\"someone\"}"));
        Assert.Null(await rig.BootAsync());
        Assert.Contains(await EventsAsync(rig), e => e.Type == "system_drive_recovery_skipped");
        Assert.Contains("someone", Encoding.UTF8.GetString(rig.World.ReadAllBytes(PendingOp(rig))!));

        // two more boots: the recovery is armed once more, then the bound (2 attempts) stops it. The armed boot goes to the service OS first (it removes the request).
        rig.World.DeleteFile(PendingOp(rig));
        rig.Info.NewBoot();
        Assert.NotNull(await rig.BootAsync());
        rig.World.Boot();
        rig.World.DeleteFile(PendingOp(rig));
        rig.Info.NewBoot();
        Assert.Null(await rig.BootAsync());
        Assert.Null(rig.World.ReadAllBytes(PendingOp(rig)));
        List<ProviderEventNote> events = await EventsAsync(rig);
        Assert.Contains(events, e => e.Type == "system_drive_mismatch");
        Assert.Contains(events, e => e.Type == "system_drive_recovery_skipped");
    }

    // ------------------------------------------------------------------ protected session refusals

    [Fact]
    public async Task Convert_refuses_in_a_protected_session_before_it_touches_anything()
    {
        var rig = new InstallRig();
        rig.Rig.World.Running = @"E:\DMSNative\child-a.vhdx";
        int ops = rig.Rig.World.Ops;

        InstallResult result = await rig.RunAsync();

        Assert.False(result.Ok);
        Assert.StartsWith(NativeInstaller.ProtectedSessionCode, result.Error);
        Assert.Equal(ops, rig.Rig.World.Ops);
        Assert.Empty(rig.Host.Dirs);
        Assert.Equal(0, rig.Shadow.Created);
        Assert.Equal(0, rig.Rig.Offline.Opens);
        Assert.Null(rig.State());
        Assert.False(result.RolledBack);

        // also a dry run, and the build-baseline path
        Assert.StartsWith(NativeInstaller.ProtectedSessionCode, (await rig.RunAsync(rig.Request with { DryRun = true })).Error);
        rig.Host.Files.Add(@"D:\w.wim");
        Assert.StartsWith(NativeInstaller.ProtectedSessionCode, (await rig.RunAsync(rig.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\w.wim", WimIndex = 1 })).Error);
    }

    private static async Task<InstallRig> InterruptedAsync()
    {
        var rig = new InstallRig();
        rig.Rig.World.CrashAt = 8;
        await Assert.ThrowsAsync<PowerLossException>(() => rig.RunAsync());
        rig.Rig.World.CrashAt = null;
        Assert.NotNull(rig.State());
        return rig;
    }

    [Fact]
    public async Task Abort_refuses_in_a_protected_session_and_deletes_nothing()
    {
        InstallRig rig = await InterruptedAsync();
        string[] shadows = rig.Shadow.Active.ToArray();
        rig.Rig.World.Running = @"E:\DMSNative\child-a.vhdx";
        int ops = rig.Rig.World.Ops;

        InstallResult abort = await rig.Installer.AbortAsync("E:", CancellationToken.None);

        Assert.False(abort.Ok);
        Assert.StartsWith(NativeInstaller.ProtectedSessionCode, abort.Error);
        Assert.Equal(ops, rig.Rig.World.Ops);
        Assert.NotNull(rig.State());
        Assert.Equal(shadows, rig.Shadow.Active.ToArray());
    }

    [Fact]
    public async Task The_rollback_itself_refuses_in_a_protected_session()
    {
        InstallRig rig = await InterruptedAsync();
        rig.Rig.World.Running = @"E:\DMSNative\child-a.vhdx";
        int ops = rig.Rig.World.Ops;
        InstallState state = rig.State()!;
        var steps = new List<ProvisionStep>();

        MethodInfo rollback = typeof(NativeInstaller).GetMethod("RollbackAsync", BindingFlags.Instance | BindingFlags.NonPublic)!;
        bool clean = await (Task<bool>)rollback.Invoke(rig.Installer, [state, rig.Rig.Paths, steps, CancellationToken.None])!;

        Assert.False(clean);
        Assert.Equal(ops, rig.Rig.World.Ops);
        Assert.NotNull(rig.State());
        ProvisionStep step = Assert.Single(steps);
        Assert.Equal("refused", step.Status);
        Assert.Contains(NativeInstaller.ProtectedSessionCode, step.Detail);
    }

    // ------------------------------------------------------------------ capture exclusions

    [Fact]
    public void The_capture_leaves_the_agents_running_install_job_out()
    {
        Assert.Contains(@"\ProgramData\DMS\Agent\state\native-install", DismImagingService.ExclusionList.Replace(@"\\", @"\"), StringComparison.Ordinal);
        Assert.Contains("\r\n\\ProgramData\\DMS\\Agent\\state\\native-install\r\n", DismImagingService.ExclusionList.Replace("\\\\", "\\"), StringComparison.Ordinal);
        Assert.Contains(@"\DMSNative", DismImagingService.ExclusionList);
    }
}
