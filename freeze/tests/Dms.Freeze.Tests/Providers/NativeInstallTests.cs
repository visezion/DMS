using System.Text;
using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;
using Dms.Freeze.Tests.Support;
using Dms.Freeze.Tests.Engine;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

public sealed class FakeInstallHost : IInstallHost
{
    private readonly VhdxWorld _world;

    public FakeInstallHost(VhdxWorld world) => _world = world;

    public InstallFacts Facts { get; set; } = new() { PendingReboot = false, DynamicDisk = false, DiskHealth = "Healthy", TpmPresent = true, PageFileMb = 2048 };

    public HashSet<string> Dirs { get; } = new(StringComparer.OrdinalIgnoreCase);

    public HashSet<string> Files { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<(string Source, string Target)> Copies { get; } = new();

    public Task<InstallFacts> ReadFactsAsync(string systemVolume, CancellationToken cancellationToken) => Task.FromResult(Facts);

    public bool DirectoryExists(string path) => Dirs.Contains(path);

    public string? CreateDirectory(string path)
    {
        Dirs.Add(path);
        return null;
    }

    public string? DeleteDirectoryIfEmpty(string path)
    {
        Dirs.Remove(path);
        return null;
    }

    public bool FileExists(string path) => Files.Contains(path) || _world.FileExists(path);

    public string? CopyFile(string source, string target)
    {
        Copies.Add((source, target));
        return null;
    }
}

public sealed class FakeShadow : IShadowCopyService
{
    public HashSet<string> Active { get; } = new();

    private readonly Dictionary<string, string> _links = new();

    public int Created { get; private set; }

    public string? FailCreate { get; set; }

    public Task<(ShadowCopy? Copy, string? Error)> CreateAsync(string volume, string linkPath, CancellationToken cancellationToken)
    {
        if (FailCreate is not null)
        {
            return Task.FromResult<(ShadowCopy?, string?)>((null, FailCreate));
        }

        string id = "{shadow-" + (++Created) + "}";
        Active.Add(id);
        _links[id] = linkPath;
        return Task.FromResult<(ShadowCopy?, string?)>((new ShadowCopy(id, @"\\?\GLOBALROOT\Device\HarddiskVolumeShadowCopy" + Created + @"\", linkPath), null));
    }

    public Task<string?> DeleteAsync(string shadowId, string? linkPath, CancellationToken cancellationToken)
    {
        foreach (string id in Active.Where(a => a == shadowId || (shadowId.Length == 0 && linkPath is not null && _links.GetValueOrDefault(a) == linkPath)).ToList())
        {
            Active.Remove(id);
        }

        return Task.FromResult<string?>(null);
    }
}

public sealed class FakeImaging : IImagingService
{
    private readonly VhdxWorld _world;

    public FakeImaging(VhdxWorld world) => _world = world;

    public string? CaptureFail { get; set; }

    public string? ApplyFail { get; set; }

    public int Captures { get; private set; }

    public int Applies { get; private set; }

    public string? CapturedFrom { get; private set; }

    public List<WimImageInfo> Images { get; } = new() { new(1, "Windows 11 Pro", 20L << 30), new(2, "Windows 11 Education", 20L << 30) };

    public Task<string?> CaptureAsync(string sourceDirectory, string wimPath, string imageName, Action<int> percent, CancellationToken cancellationToken)
    {
        Captures++;
        CapturedFrom = sourceDirectory;
        percent(0);
        percent(50);
        if (CaptureFail is not null)
        {
            _world.WriteAllBytes(wimPath, new byte[4]); // a partial file stays behind
            return Task.FromResult<string?>(CaptureFail);
        }

        _world.WriteAllBytes(wimPath, new byte[8]);
        percent(100);
        return Task.FromResult<string?>(null);
    }

    public Task<string?> ApplyAsync(string wimPath, int index, string targetDirectory, Action<int> percent, CancellationToken cancellationToken)
    {
        Applies++;
        percent(10);
        percent(100);
        return Task.FromResult(ApplyFail);
    }

    public Task<(IReadOnlyList<WimImageInfo>? Images, string? Error)> GetInfoAsync(string wimPath, CancellationToken cancellationToken) =>
        Task.FromResult<(IReadOnlyList<WimImageInfo>?, string?)>((Images, null));
}

public sealed class FakeBuilder : IVhdxBuilder
{
    private readonly VhdxWorld _world;

    public FakeBuilder(VhdxWorld world) => _world = world;

    public string? CreateFail { get; set; }

    public bool Mounted { get; private set; }

    public List<(string Path, long Size, bool Fixed)> Created { get; } = new();

    public Task<BuilderMount> CreateAndMountAsync(string vhdxPath, long sizeBytes, bool fixedSize, string mountFolder, CancellationToken cancellationToken)
    {
        Created.Add((vhdxPath, sizeBytes, fixedSize));
        _world.AddBaseDisk(vhdxPath);
        if (CreateFail is not null)
        {
            return Task.FromResult(new BuilderMount(null, CreateFail)); // the disk file stays behind: the rollback must remove it
        }

        Mounted = true;
        return Task.FromResult(new BuilderMount(mountFolder, null));
    }

    public Task<string?> UnmountAsync(string vhdxPath, string mountFolder, CancellationToken cancellationToken)
    {
        Mounted = false;
        return Task.FromResult<string?>(null);
    }
}

public sealed class FakeServiceOs : IServiceOsHost
{
    public string? Task { get; private set; }

    public Dictionary<string, bool> Services { get; } = new() { ["DMSAgent"] = true, ["DmsFreeze"] = true };

    public string? FailDisable { get; set; }

    public string? FailTask { get; set; }

    public int Restarts { get; private set; }

    public Task<string?> InstallHelperTaskAsync(string consolePath, CancellationToken cancellationToken)
    {
        if (FailTask is not null)
        {
            return System.Threading.Tasks.Task.FromResult<string?>(FailTask);
        }

        Task = consolePath;
        return System.Threading.Tasks.Task.FromResult<string?>(null);
    }

    public Task<string?> RemoveHelperTaskAsync(CancellationToken cancellationToken)
    {
        Task = null;
        return System.Threading.Tasks.Task.FromResult<string?>(null);
    }

    public Task<string?> SetServiceEnabledAsync(string serviceName, bool enabled, CancellationToken cancellationToken)
    {
        if (!enabled && FailDisable is not null)
        {
            return System.Threading.Tasks.Task.FromResult<string?>(FailDisable);
        }

        Services[serviceName] = enabled;
        return System.Threading.Tasks.Task.FromResult<string?>(null);
    }

    public Task<string?> GetServiceStartAsync(string serviceName, CancellationToken cancellationToken) =>
        System.Threading.Tasks.Task.FromResult<string?>(Services.TryGetValue(serviceName, out bool on) ? (on ? "auto" : "disabled") : null);

    public Task<string?> RestartAsync(int delaySeconds, string message, CancellationToken cancellationToken)
    {
        Restarts++;
        return System.Threading.Tasks.Task.FromResult<string?>(null);
    }
}

/// <summary>The provisioning rig plus the fakes of the installation: a PC with C: (100 GB, 60 GB free) and the host volume E: (500 GB, 200 GB free).</summary>
public sealed class InstallRig
{
    public ProvisionRig Rig { get; } = new();

    public FakeInstallHost Host { get; }

    public FakeShadow Shadow { get; } = new();

    public FakeImaging Imaging { get; }

    public FakeBuilder Builder { get; }

    public FakeServiceOs ServiceOs { get; } = new();

    public NativeInstaller Installer { get; private set; } = null!;

    public ServiceOsHelper Helper { get; private set; } = null!;

    public VhdxOptions Options { get; } = new();

    public List<string> Progress { get; } = new();

    public InstallRequest Request { get; set; } = new() { HostVolume = "E:", ConsolePath = @"C:\Program Files\DMS Freeze\dmsfreeze.exe" };

    public InstallRig()
    {
        Rig.Info.Volumes["C:"] = new VolumeFacts("C:", true, "NTFS", 100L << 30, 60L << 30, true);
        Rig.Info.BitLocker = new Dictionary<string, string> { ["C:"] = "off", ["E:"] = "off" };
        Rig.Info.Facts = Rig.Info.Facts with { EditionId = "Professional" };
        Host = new FakeInstallHost(Rig.World);
        Imaging = new FakeImaging(Rig.World);
        Builder = new FakeBuilder(Rig.World);
        Rebuild();
    }

    public void Rebuild()
    {
        Installer = new NativeInstaller(
            new NativePreflight(Rig.Info, new FakePlatform(), Host, Rig.World, Options), Rig.Provisioner, Rig.World, Host, Shadow, Imaging, Builder, Rig.Offline, ServiceOs,
            Rig.Info, new FakePlatform(), Rig.Clock, Rig.Security);
        Helper = new ServiceOsHelper(Rig.World, Rig.Provisioner, ServiceOs, Rig.Info, Rig.Clock, ["C:", "E:"]);
    }

    public Task<InstallResult> RunAsync(InstallRequest? request = null) =>
        Installer.RunAsync(request ?? Request, p => Progress.Add(p.Line()), CancellationToken.None);

    public InstallState? State() => new InstallStateStore(Rig.World, Rig.Paths).Load().State;

    public bool Exists(string path) => Rig.World.Exists(path);

    public string Wim => @"E:\DMSNative\tmp\capture.wim";

    public string Base => @"E:\DMSNative\base\base-v1.vhdx";
}

public sealed class NativeInstallTests
{
    // ------------------------------------------------------------------------------------------------------------------------ preflight

    [Fact]
    public async Task Preflight_passes_on_a_healthy_pc_and_estimates_the_space()
    {
        var rig = new InstallRig();
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.True(report.CanConvert, string.Join("; ", report.Checks.Where(c => c.Status == "fail").Select(c => c.Detail)));
        Assert.All(report.Checks, c => Assert.Contains(c.Status, new[] { "pass", "warn" }));
        Assert.Contains(report.Checks, c => c.Id == "bitlocker" && c.Status == "pass");
        // used = 40 GB: wim 28 GB, required = 40 x 1.7 + 10 GB critical + 2 GB page file
        Assert.Equal(40 * 1024, report.Estimate.UsedMb);
        Assert.Equal((long)Math.Ceiling(40 * 1024 * 0.7), report.Estimate.TempMb);
        Assert.Equal((long)Math.Ceiling(40 * 1024 * 1.7) + 10240 + 2048, report.Estimate.RequiredFreeMb);
        Assert.Equal(200 * 1024, report.Estimate.FreeMb);
        string json = NativePreflight.ToJson(report);
        Assert.Contains("\"can_convert\": true", json);
        Assert.Contains("\"temp_mb\"", json);
        Assert.Contains("\"minutes\"", json);
    }

    [Fact]
    public async Task The_space_rule_does_not_count_the_page_hibernation_and_swap_files_that_the_capture_excludes()
    {
        var rig = new InstallRig();
        rig.Host.Facts = rig.Host.Facts with { SystemFilesMb = 6 * 1024 }; // pagefile + hiberfil + swapfile on C:, of the 40 GB used
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.Equal(34 * 1024, report.Estimate.UsedMb);
        // the page file stays a separate term (it is recreated outside the VHDX)
        Assert.Equal((long)Math.Ceiling(34 * 1024 * 1.7) + 10240 + 2048, report.Estimate.RequiredFreeMb);
    }

    [Fact]
    public async Task The_space_failure_text_shows_the_subtraction_of_the_excluded_files()
    {
        var rig = new InstallRig();
        rig.Host.Facts = rig.Host.Facts with { SystemFilesMb = 6 * 1024 };
        rig.Rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 50L << 30, true);
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        InstallCheck check = Assert.Single(report.Checks, c => c.Id == "free_space" && c.Status == "fail");
        Assert.Contains("used 40.0 GB - 6.0 GB page, hibernation and swap files (not captured) = 34.0 GB x 1.7", check.Detail, StringComparison.Ordinal);
        Assert.Contains("2.0 GB page file", check.Detail, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Unreadable_system_file_sizes_leave_the_used_space_as_it_was()
    {
        var rig = new InstallRig(); // SystemFilesMb is null
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.Equal(40 * 1024, report.Estimate.UsedMb);
    }

    [Fact]
    public async Task System_files_larger_than_the_used_space_never_make_it_negative()
    {
        var rig = new InstallRig();
        rig.Host.Facts = rig.Host.Facts with { SystemFilesMb = 500 * 1024 };
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.Equal(0, report.Estimate.UsedMb);
    }

    [Theory]
    [InlineData(50, 90)]   // the measured run: about 50 GB used took about 90 minutes
    [InlineData(100, 170)]
    [InlineData(1, 12)]
    [InlineData(0, 10)]
    public void The_convert_time_estimate_follows_the_measured_run(int usedGb, int minutes)
    {
        var rig = new InstallRig();
        var preflight = new NativePreflight(rig.Rig.Info, new FakePlatform(), rig.Host, rig.Rig.World, rig.Options);

        InstallEstimate estimate = preflight.Estimate(usedGb * 1024L, 500L * 1024, 0, fixedVhdx: false);

        Assert.Equal(minutes, estimate.Minutes);
    }

    [Fact]
    public void The_image_install_time_estimate_is_unchanged()
    {
        var rig = new InstallRig();
        var preflight = new NativePreflight(rig.Rig.Info, new FakePlatform(), rig.Host, rig.Rig.World, rig.Options);

        Assert.Equal(15, preflight.Estimate(0, null, 0, fixedVhdx: false, imageDiskMb: 64 * 1024).Minutes);
    }

    [Theory]
    [InlineData("Core")]
    [InlineData("CoreSingleLanguage")]
    [InlineData("CoreN")]
    public async Task Windows_Home_is_a_warning_not_a_blocker(string editionId)
    {
        var rig = new InstallRig();
        rig.Rig.Info.Facts = rig.Rig.Info.Facts with { EditionId = editionId };
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        InstallCheck check = Assert.Single(report.Checks, c => c.Id == "edition");
        Assert.Equal("warn", check.Status);
        Assert.Contains("not verified on Home", check.Detail, StringComparison.Ordinal);
        Assert.DoesNotContain("cannot boot", check.Detail, StringComparison.Ordinal);
        Assert.True(report.CanConvert, string.Join("; ", report.Checks.Where(c => c.Status == "fail").Select(c => c.Detail)));
    }

    [Fact]
    public async Task Preflight_changes_nothing()
    {
        var rig = new InstallRig();
        int ops = rig.Rig.World.Ops;
        await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.Equal(ops, rig.Rig.World.Ops);
        Assert.Empty(rig.Host.Dirs);
        Assert.Equal(0, rig.Shadow.Created);
        Assert.Null(rig.State());
    }

    private static IEnumerable<object[]> Rows(params (string Id, string Text, Action<InstallRig> Arrange)[] rows) => rows.Select(r => new object[] { r.Id, r.Text, r.Arrange });

    private static IEnumerable<object[]> Rows2(params (string Phase, Action<InstallRig> Arrange)[] rows) => rows.Select(r => new object[] { r.Phase, r.Arrange });

    public static IEnumerable<object[]> Blockers() => Rows(
        ("bitlocker", "BitLocker is on", r => r.Rig.Info.BitLocker = new Dictionary<string, string> { ["C:"] = "on", ["E:"] = "off" }),
        ("bitlocker", "BitLocker is on", r => r.Rig.Info.BitLocker = new Dictionary<string, string> { ["C:"] = "off", ["E:"] = "on" }),
        ("dynamic_disk", "dynamic disk", r => r.Host.Facts = r.Host.Facts with { DynamicDisk = true }),
        ("pending_reboot", "restart is pending", r => r.Host.Facts = r.Host.Facts with { PendingReboot = true }),
        ("disk_health", "Unhealthy", r => r.Host.Facts = r.Host.Facts with { DiskHealth = "Unhealthy" }),
        ("free_space", "needed", r => r.Rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "NTFS", 500L << 30, 50L << 30, true)),
        ("host_volume", "NTFS", r => r.Rig.Info.Volumes["E:"] = new VolumeFacts("E:", true, "exFAT", 500L << 30, 200L << 30, true)),
        ("booted_from_vhd", "VHDX", r => r.Rig.World.Running = @"E:\DMSNative\child-a.vhdx"),
        ("elevated", "elevated", r => r.Rig.Info.Elevated = false)
    );

    [Theory]
    [MemberData(nameof(Blockers))]
    public async Task Preflight_refuses_with_a_plain_reason(string id, string text, Action<InstallRig> arrange)
    {
        var rig = new InstallRig();
        arrange(rig);
        PreflightReport report = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);

        Assert.False(report.CanConvert);
        InstallCheck check = Assert.Single(report.Checks, c => c.Id == id && c.Status == "fail");
        Assert.Contains(text, check.Detail, StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public async Task Preflight_never_disables_bitlocker_and_says_how_the_operator_does()
    {
        var rig = new InstallRig();
        rig.Rig.Info.BitLocker = new Dictionary<string, string> { ["C:"] = "on", ["E:"] = "on" };
        InstallResult result = await rig.RunAsync();

        Assert.False(result.Ok);
        Assert.Contains("manage-bde -off", result.Error);
        Assert.Contains("never", result.Error);
        Assert.Equal(0, rig.Shadow.Created);
        Assert.Null(rig.State());
    }

    [Fact]
    public async Task Preflight_reports_an_existing_layout_and_an_interrupted_install()
    {
        var rig = new InstallRig();
        Assert.True((await rig.RunAsync()).Ok);
        PreflightReport after = await rig.Installer.PreflightAsync(rig.Request, CancellationToken.None);
        Assert.True(after.AlreadyInstalled);
        Assert.False(after.CanConvert);

        var interrupted = new InstallRig();
        interrupted.Rig.World.CrashAt = 12;
        await Assert.ThrowsAsync<PowerLossException>(() => interrupted.RunAsync());
        PreflightReport resumable = await interrupted.Installer.PreflightAsync(interrupted.Request, CancellationToken.None);
        Assert.NotNull(resumable.ResumablePhase);
        Assert.True(resumable.CanConvert);
    }

    [Fact]
    public void The_space_rule_is_used_x_1_7_plus_the_thresholds_and_a_fixed_disk_needs_its_full_size()
    {
        var preflight = new NativePreflight(new FakeSystemInfo(new FakeClock()), new FakePlatform(), new FakeInstallHost(new VhdxWorld()), new VhdxWorld(), new VhdxOptions { CriticalFreeMb = 5000 });
        InstallEstimate dynamic = preflight.Estimate(20_000, 100_000, 1000, false);
        Assert.Equal(34_000 + 5000 + 1000, dynamic.RequiredFreeMb);
        Assert.Equal(100_000, dynamic.VhdxMb);

        InstallEstimate fixedDisk = preflight.Estimate(20_000, 100_000, 1000, true);
        Assert.Equal(35_240, fixedDisk.VhdxMb); // 20000 x 1.25 + 10 GB
        Assert.Equal(Math.Max(34_000, 14_000 + 35_240) + 5000 + 1000, fixedDisk.RequiredFreeMb);
    }

    // ------------------------------------------------------------------------------------------------------------------------ convert

    [Fact]
    public async Task Convert_runs_every_phase_and_leaves_the_protected_layout_and_a_quiet_service_os()
    {
        var rig = new InstallRig();
        InstallResult result = await rig.RunAsync();

        Assert.True(result.Ok, result.Error);
        Assert.True(result.RestartNeeded);
        Assert.Equal(InstallPhases.Done, rig.State()!.Phase);
        // progress lines: monotonic percent, phases in order, ending at 100
        int[] percents = rig.Progress.Select(l => int.Parse(l.Split("percent=")[1])).ToArray();
        Assert.Equal(percents.OrderBy(p => p).ToArray(), percents);
        Assert.Equal(100, percents[^1]);
        string[] phases = rig.Progress.Select(l => l.Split(' ')[0]).Distinct().ToArray();
        Assert.Equal(new[] { "phase=preflight", "phase=snapshot", "phase=capture", "phase=create_vhdx", "phase=apply", "phase=bcd_ready", "phase=provision", "phase=service_os", "phase=cleanup", "phase=done" }, phases);
        Assert.Contains("phase=capture percent=6", rig.Progress);

        // the layout of the provisioning exists
        Assert.True(rig.Exists(rig.Base));
        Assert.True(rig.Exists(@"E:\DMSNative\child-a.vhdx"));
        Assert.Equal("frozen", rig.Rig.Control()!.Mode);
        Assert.NotEqual(rig.Rig.ServiceOs, (await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
        // the offline fixes came before the seal: hibernation and fast startup off, then the provisioning's own value
        Assert.Contains(@"Control\Session Manager\Power\HiberbootEnabled=0", rig.Rig.Offline.Dwords);
        Assert.Contains(@"Control\Power\HibernateEnabled=0", rig.Rig.Offline.Dwords);
        // temporary files and the snapshot are gone, the image was captured from the snapshot
        Assert.False(rig.Exists(rig.Wim));
        Assert.Empty(rig.Shadow.Active);
        Assert.Equal(1, rig.Shadow.Created);
        Assert.EndsWith(@"tmp\shadow\", rig.Imaging.CapturedFrom + "\\", StringComparison.OrdinalIgnoreCase);
        Assert.False(rig.Builder.Mounted);
        // the service OS: helper task installed, identity services disabled
        Assert.Equal(@"C:\Program Files\DMS Freeze\dmsfreeze.exe", rig.ServiceOs.Task);
        Assert.False(rig.ServiceOs.Services["DMSAgent"]);
        Assert.False(rig.ServiceOs.Services["DmsFreeze"]);
        // BitLocker was never touched (the fake has no way to change it: the dictionary is as it was)
        Assert.Equal("off", rig.Rig.Info.BitLocker!["E:"]);
        // the dynamic disk spans the source volume (100 GB)
        Assert.Equal((100L << 30, false), (rig.Builder.Created.Single().Size, rig.Builder.Created.Single().Fixed));
    }

    [Fact]
    public async Task A_fixed_disk_is_sized_from_the_used_space_and_created_fixed()
    {
        var rig = new InstallRig();
        InstallResult result = await rig.RunAsync(rig.Request with { Fixed = true });

        Assert.True(result.Ok, result.Error);
        (string _, long size, bool isFixed) = rig.Builder.Created.Single();
        Assert.True(isFixed);
        Assert.Equal((long)Math.Ceiling(40 * 1024 * 1.25 + 10 * 1024) * 1024 * 1024, size);
    }

    [Fact]
    public async Task Dry_run_prints_the_plan_and_changes_nothing()
    {
        var rig = new InstallRig();
        int ops = rig.Rig.World.Ops;
        InstallResult result = await rig.RunAsync(rig.Request with { DryRun = true });

        Assert.True(result.Ok);
        Assert.True(result.DryRun);
        Assert.All(result.Steps.Where(s => s.Name != "preflight"), s => Assert.Equal("planned", s.Status));
        Assert.Contains(result.Steps, s => s.Name == InstallPhases.Capture);
        Assert.Equal(ops, rig.Rig.World.Ops);
        Assert.Equal(0, rig.Shadow.Created);
        Assert.Empty(rig.Host.Dirs);
        Assert.Null(rig.State());
    }

    [Fact]
    public async Task Convert_needs_elevation()
    {
        var rig = new InstallRig();
        rig.Rig.Info.Elevated = false;
        InstallResult result = await rig.RunAsync();

        Assert.False(result.Ok);
        Assert.Contains("elevated", result.Error);
        Assert.Equal(0, rig.Shadow.Created);
    }

    public static IEnumerable<object[]> PreProvisionFailures() => Rows2(
        ("snapshot", r => r.Shadow.FailCreate = "VSS is disabled"),
        ("capture", r => r.Imaging.CaptureFail = "dism exit 1726"),
        ("create_vhdx", r => r.Builder.CreateFail = "diskpart failed"),
        ("apply", r => r.Imaging.ApplyFail = "dism exit 5"),
        ("bcd_ready", r => r.Rig.Offline.DwordError = "hive busy"),
        ("provision", r => r.Rig.Host.GuidPath = null)
    );

    [Theory]
    [MemberData(nameof(PreProvisionFailures))]
    public async Task A_failure_before_the_provisioning_leaves_the_pc_exactly_as_it_was(string phase, Action<InstallRig> arrange)
    {
        var rig = new InstallRig();
        string defaultBefore = (await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId!;
        int entriesBefore = (await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None)).OsLoaders.Count();
        arrange(rig);

        InstallResult result = await rig.RunAsync();

        Assert.False(result.Ok);
        Assert.True(result.RolledBack, string.Join("; ", result.Steps.Select(s => $"{s.Name}:{s.Status}:{s.Detail}")));
        Assert.NotEqual(InstallPhases.Done, result.Phase);
        Assert.False(string.IsNullOrEmpty(phase));
        Assert.Null(rig.State());
        Assert.False(rig.Exists(rig.Wim));
        Assert.False(rig.Exists(rig.Base));
        Assert.False(rig.Exists(@"E:\DMSNative\child-a.vhdx"));
        Assert.Empty(rig.Shadow.Active);
        Assert.False(rig.Builder.Mounted);
        Assert.False(rig.Rig.Offline.Attached);
        Assert.Null(rig.ServiceOs.Task);
        Assert.True(rig.ServiceOs.Services["DMSAgent"]);
        Assert.True(rig.ServiceOs.Services["DmsFreeze"]);
        BootStoreSnapshot bcd = await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None);
        Assert.Equal(defaultBefore, bcd.Manager.DefaultId);
        Assert.Equal(entriesBefore, bcd.OsLoaders.Count());
        Assert.False(rig.Exists(@"E:\DMSNative\provision.json"));
        // the source disk of the rig (an unrelated file) is untouched
        Assert.True(rig.Exists(ProvisionRig.Source));
    }

    [Fact]
    public async Task A_failure_after_the_provisioning_is_not_rolled_back_and_the_run_can_be_repeated()
    {
        var rig = new InstallRig();
        rig.ServiceOs.FailDisable = "access denied";
        InstallResult failed = await rig.RunAsync();

        Assert.False(failed.Ok);
        Assert.False(failed.RolledBack);
        Assert.Equal(InstallPhases.ServiceOs, failed.Phase);
        Assert.Contains("provision --undo", failed.Error);
        Assert.True(rig.State()!.Provisioned);
        Assert.True(rig.Exists(rig.Base)); // the layout exists and works

        rig.ServiceOs.FailDisable = null;
        InstallResult again = await rig.RunAsync();
        Assert.True(again.Ok, again.Error);
        Assert.Equal(1, rig.Shadow.Created); // nothing was captured twice
        Assert.Equal(1, rig.Imaging.Captures);
        Assert.False(rig.ServiceOs.Services["DMSAgent"]);
        Assert.Equal(InstallPhases.Done, rig.State()!.Phase);
    }

    [Fact]
    public async Task A_second_convert_after_a_finished_one_is_refused()
    {
        var rig = new InstallRig();
        Assert.True((await rig.RunAsync()).Ok);
        InstallResult second = await rig.RunAsync();

        Assert.False(second.Ok);
        Assert.Contains("already", second.Error);
    }

    [Fact]
    public async Task Power_loss_at_any_point_leaves_a_state_that_a_rerun_finishes_or_that_abort_cleans()
    {
        var probe = new InstallRig();
        Assert.True((await probe.RunAsync()).Ok);
        int total = probe.Rig.World.Ops;
        Assert.InRange(total, 10, 400);

        for (int crash = 1; crash <= total; crash++)
        {
            var rig = new InstallRig();
            rig.Rig.World.CrashAt = crash;
            try
            {
                await rig.RunAsync();
            }
            catch (PowerLossException)
            {
                // power came back
            }

            rig.Rig.World.CrashAt = null;
            rig.Rebuild();
            InstallResult finished = await rig.RunAsync();
            Assert.True(finished.Ok, $"crash at op {crash}: {finished.Error}");
            Assert.Equal(InstallPhases.Done, rig.State()!.Phase);
            Assert.Equal("frozen", rig.Rig.Control()!.Mode);
            Assert.Empty(rig.Shadow.Active);
            Assert.False(rig.Exists(rig.Wim));
            Assert.False(rig.ServiceOs.Services["DMSAgent"]);
        }
    }

    [Fact]
    public async Task A_resume_after_the_capture_does_not_capture_again_and_a_half_applied_disk_is_replaced()
    {
        var rig = new InstallRig();
        rig.Rig.World.CrashAt = 0;
        rig.Imaging.ApplyFail = null;
        // crash right after the capture: the first op after the WIM write is the state save that records it complete
        int wimWrites = 0;
        var probe = new InstallRig();
        await probe.RunAsync();
        for (int crash = 1; crash <= probe.Rig.World.Ops; crash++)
        {
            var r = new InstallRig();
            r.Rig.World.CrashAt = crash;
            try
            {
                await r.RunAsync();
            }
            catch (PowerLossException)
            {
            }

            r.Rig.World.CrashAt = null;
            if (r.State() is { WimComplete: true, VhdxApplied: false })
            {
                int captures = r.Imaging.Captures;
                r.Rebuild();
                Assert.True((await r.RunAsync()).Ok);
                Assert.Equal(captures, r.Imaging.Captures);
                wimWrites++;
                break;
            }
        }

        Assert.Equal(1, wimWrites);
    }

    [Fact]
    public async Task Abort_cleans_up_an_interrupted_install_and_refuses_after_the_provisioning()
    {
        var rig = new InstallRig();
        rig.Rig.World.CrashAt = 8;
        await Assert.ThrowsAsync<PowerLossException>(() => rig.RunAsync());
        rig.Rig.World.CrashAt = null;
        Assert.NotNull(rig.State());

        InstallResult abort = await rig.Installer.AbortAsync("E:", CancellationToken.None);

        Assert.True(abort.Ok, abort.Error);
        Assert.Null(rig.State());
        Assert.Empty(rig.Shadow.Active);
        Assert.False(rig.Exists(rig.Wim));

        var done = new InstallRig();
        Assert.True((await done.RunAsync()).Ok);
        InstallResult refused = await done.Installer.AbortAsync("E:", CancellationToken.None);
        Assert.False(refused.Ok); // provisioned: abort refuses, the layout is removed with --undo
        Assert.True(done.Exists(done.Base));
    }

    [Fact]
    public async Task Abort_with_a_torn_install_state_never_deletes_the_baseline_of_a_provisioned_layout()
    {
        var rig = new InstallRig();
        Assert.True((await rig.RunAsync()).Ok);
        rig.Rig.World.WriteAllBytes(rig.Rig.World.P(InstallStateStore.FileName), System.Text.Encoding.UTF8.GetBytes("{\"phase\": \"do")); // torn
        Assert.True(rig.Exists(rig.Base));

        InstallResult abort = await rig.Installer.AbortAsync("E:", CancellationToken.None);

        Assert.False(abort.Ok);
        Assert.Contains(abort.Steps, s => s.Name == "rollback" && s.Status == "refused");
        Assert.True(rig.Exists(rig.Base), "the baseline of a live layout is the undo's to keep, never the abort's to delete");
        Assert.True(rig.Exists(rig.Rig.World.P("child-a.vhdx")));
    }

    [Fact]
    public async Task Too_many_attempts_after_a_provisioning_whose_state_was_not_saved_do_not_delete_the_layout()
    {
        var rig = new InstallRig();
        Assert.True((await rig.RunAsync()).Ok);
        InstallState state = rig.State()!;
        state.Phase = InstallPhases.Provision; // the save after the provisioning was lost
        state.Provisioned = false;
        state.Attempts = NativeInstaller.MaxAttempts;
        new InstallStateStore(rig.Rig.World, rig.Rig.Paths).Save(state, rig.Rig.Clock.UtcNow);

        InstallResult result = await rig.RunAsync();

        Assert.False(result.RolledBack);
        Assert.True(rig.Exists(rig.Base));
        Assert.True(rig.Exists(rig.Rig.World.P("child-a.vhdx")));
    }

    [Fact]
    public async Task Too_many_interrupted_attempts_clean_up_instead_of_trying_again()
    {
        var rig = new InstallRig();
        rig.Rig.World.CrashAt = 6;
        await Assert.ThrowsAsync<PowerLossException>(() => rig.RunAsync());
        rig.Rig.World.CrashAt = null;
        InstallState state = rig.State()!;
        state.Attempts = NativeInstaller.MaxAttempts;
        new InstallStateStore(rig.Rig.World, rig.Rig.Paths).Save(state, rig.Rig.Clock.UtcNow);

        InstallResult result = await rig.RunAsync();

        Assert.False(result.Ok);
        Assert.True(result.RolledBack);
        Assert.Contains("interrupted", result.Error);
        Assert.Null(rig.State());
    }

    // ------------------------------------------------------------------------------------------------------------------------ image path

    [Fact]
    public async Task Build_baseline_applies_the_wim_with_unattend_and_stage_and_keeps_the_wim()
    {
        var rig = new InstallRig();
        string wim = @"D:\images\win11.wim";
        rig.Host.Files.Add(wim);
        rig.Host.Files.Add(@"D:\images\unattend.xml");
        rig.Host.Dirs.Add(@"D:\dms-setup");
        var request = rig.Request with { Mode = InstallState.ModeImage, WimPath = wim, WimIndex = 2, UnattendPath = @"D:\images\unattend.xml", StageDirectory = @"D:\dms-setup", SizeGb = 80 };

        InstallResult result = await rig.RunAsync(request);

        Assert.True(result.Ok, result.Error);
        Assert.Equal(0, rig.Imaging.Captures);
        Assert.Equal(0, rig.Shadow.Created);
        Assert.Equal(1, rig.Imaging.Applies);
        Assert.Equal(80L << 30, rig.Builder.Created.Single().Size);
        Assert.Contains(rig.Host.Copies, c => c.Source == @"D:\images\unattend.xml" && c.Target.EndsWith(@"Windows\Panther\unattend.xml"));
        Assert.Contains(wim, rig.Host.Files); // the operator's image is never removed
        Assert.True(rig.Exists(@"E:\DMSNative\child-a.vhdx"));
        Assert.DoesNotContain(rig.Progress, l => l.StartsWith("phase=snapshot") || l.StartsWith("phase=capture"));
    }

    [Fact]
    public async Task Build_baseline_checks_the_image_index_and_the_input_files()
    {
        var rig = new InstallRig();
        rig.Host.Files.Add(@"D:\w.wim");
        InstallResult badIndex = await rig.RunAsync(rig.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\w.wim", WimIndex = 9 });
        Assert.False(badIndex.Ok);
        Assert.Contains("no image 9", badIndex.Error);

        InstallResult missing = await rig.RunAsync(rig.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\none.wim" });
        Assert.False(missing.Ok);

        InstallResult noUnattend = await rig.RunAsync(rig.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\w.wim", UnattendPath = @"D:\nope.xml" });
        Assert.False(noUnattend.Ok);
        Assert.Null(rig.State());
        Assert.Empty(rig.Builder.Created);
    }

    [Fact]
    public async Task A_failed_image_apply_rolls_back_and_keeps_the_wim()
    {
        var rig = new InstallRig();
        rig.Host.Files.Add(@"D:\w.wim");
        rig.Imaging.ApplyFail = "dism exit 87";
        InstallResult result = await rig.RunAsync(rig.Request with { Mode = InstallState.ModeImage, WimPath = @"D:\w.wim" });

        Assert.False(result.Ok);
        Assert.True(result.RolledBack);
        Assert.False(rig.Exists(rig.Base));
        Assert.Contains(@"D:\w.wim", rig.Host.Files);
    }

    // ------------------------------------------------------------------------------------------------------------------------ uninstall request and the helper

    private static async Task<InstallRig> ConvertedAsync()
    {
        var rig = new InstallRig();
        Assert.True((await rig.RunAsync()).Ok);
        return rig;
    }

    [Fact]
    public async Task Uninstall_request_from_the_service_os_is_refused_with_the_direct_command()
    {
        InstallRig rig = await ConvertedAsync();
        InstallResult result = await rig.Installer.RequestUninstallAsync("test", CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Contains("provision --undo", result.Error);
    }

    [Fact]
    public async Task Uninstall_request_in_the_protected_session_writes_the_request_and_sets_boot_once()
    {
        InstallRig rig = await ConvertedAsync();
        // now inside the protected child; the manager of the rig finds the layout through the world
        rig.Rig.World.Running = @"E:\DMSNative\child-a.vhdx";
        var manager = new VhdxSessionManager(rig.Rig.World.CrashingBcd, rig.Rig.World, rig.Rig.World, rig.Rig.Info, new FakeRegistry(), new FakePlatform(), rig.Rig.Clock, null, rig.Options);
        var provisioner = new VhdxProvisioner(rig.Rig.World.CrashingBcd, rig.Rig.World, rig.Rig.Disks, rig.Rig.World, rig.Rig.Host, rig.Rig.Offline, rig.Rig.Dirs, rig.Rig.Info, rig.Rig.Clock, rig.Options, manager, rig.Rig.Security);
        var installer = new NativeInstaller(new NativePreflight(rig.Rig.Info, new FakePlatform(), rig.Host, rig.Rig.World, rig.Options), provisioner, rig.Rig.World, rig.Host, rig.Shadow, rig.Imaging, rig.Builder, rig.Rig.Offline, rig.ServiceOs, rig.Rig.Info, new FakePlatform(), rig.Rig.Clock, rig.Rig.Security);

        InstallResult result = await installer.RequestUninstallAsync("dashboard", CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.True(result.RestartNeeded);
        byte[] bytes = rig.Rig.World.ReadAllBytes(@"E:\DMSNative\pending-service-op.json")!;
        ServiceOpRequest request = JsonSerializer.Deserialize<ServiceOpRequest>(Encoding.UTF8.GetString(bytes))!;
        Assert.Equal("undo", request.Op);
        Assert.Equal("dashboard", request.RequestedBy);
        Assert.NotEmpty((await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.BootSequence ?? []);
    }

    private static void WriteRequest(InstallRig rig) =>
        rig.Rig.World.WriteAllBytes(@"E:\DMSNative\pending-service-op.json", Encoding.UTF8.GetBytes(JsonSerializer.Serialize(new ServiceOpRequest { Op = "undo", RequestedAt = rig.Rig.Clock.UtcNow, RequestedBy = "test" })));

    [Fact]
    public async Task The_helper_does_nothing_without_a_request()
    {
        InstallRig rig = await ConvertedAsync();
        ServiceOpOutcome outcome = await rig.Helper.RunAsync(CancellationToken.None);

        Assert.False(outcome.Handled);
        Assert.Equal(0, rig.ServiceOs.Restarts);
        Assert.False(rig.ServiceOs.Services["DMSAgent"]); // still quiet
        Assert.True(rig.Exists(@"E:\DMSNative\child-a.vhdx"));
    }

    [Fact]
    public async Task The_helper_undoes_re_enables_the_agent_records_the_result_and_restarts()
    {
        InstallRig rig = await ConvertedAsync();
        WriteRequest(rig);

        ServiceOpOutcome outcome = await rig.Helper.RunAsync(CancellationToken.None);

        Assert.True(outcome.Handled);
        Assert.True(outcome.Ok, outcome.Message);
        Assert.True(outcome.Restarting);
        Assert.Equal(1, rig.ServiceOs.Restarts);
        Assert.True(rig.ServiceOs.Services["DMSAgent"]);
        Assert.True(rig.ServiceOs.Services["DmsFreeze"]);
        Assert.Null(rig.ServiceOs.Task);
        Assert.Equal(rig.Rig.ServiceOs, (await rig.Rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
        Assert.False(rig.Exists(@"E:\DMSNative\child-a.vhdx"));
        Assert.True(rig.Exists(rig.Base)); // undo never deletes the baseline
        Assert.False(rig.Exists(@"E:\DMSNative\pending-service-op.json"));
        ServiceOpResult result = JsonSerializer.Deserialize<ServiceOpResult>(Encoding.UTF8.GetString(rig.Rig.World.ReadAllBytes(@"E:\DMSNative\persist\service-op-result.json")!))!;
        Assert.True(result.Ok);
        Assert.Equal("undo", result.Op);
        Assert.Equal("test", result.RequestedBy);
        Assert.Null(result.ReportedAt);
    }

    [Fact]
    public async Task The_helper_leaves_the_request_alone_inside_a_protected_session()
    {
        InstallRig rig = await ConvertedAsync();
        WriteRequest(rig);
        rig.Rig.World.Running = @"E:\DMSNative\child-a.vhdx";

        ServiceOpOutcome outcome = await rig.Helper.RunAsync(CancellationToken.None);

        Assert.False(outcome.Handled);
        Assert.True(rig.Exists(@"E:\DMSNative\pending-service-op.json"));
        Assert.Equal(0, rig.ServiceOs.Restarts);
    }

    [Fact]
    public async Task A_failed_undo_is_recorded_keeps_the_services_disabled_and_removes_the_request()
    {
        InstallRig rig = await ConvertedAsync();
        WriteRequest(rig);
        rig.Rig.Host.InUse.Add(@"E:\DMSNative\child-a.vhdx"); // the undo refuses while a child is in use

        ServiceOpOutcome outcome = await rig.Helper.RunAsync(CancellationToken.None);

        Assert.True(outcome.Handled);
        Assert.False(outcome.Ok);
        Assert.False(rig.ServiceOs.Services["DMSAgent"]);
        Assert.False(rig.Exists(@"E:\DMSNative\pending-service-op.json")); // no boot loop
        ServiceOpResult result = JsonSerializer.Deserialize<ServiceOpResult>(Encoding.UTF8.GetString(rig.Rig.World.ReadAllBytes(@"E:\DMSNative\persist\service-op-result.json")!))!;
        Assert.False(result.Ok);
        Assert.Contains("in use", result.Message);
    }

    [Fact]
    public async Task An_unknown_operation_is_refused_in_the_result()
    {
        InstallRig rig = await ConvertedAsync();
        rig.Rig.World.WriteAllBytes(@"E:\DMSNative\pending-service-op.json", Encoding.UTF8.GetBytes("""{"op":"rebuild","requested_at":"2026-11-30T10:00:00Z"}"""));

        ServiceOpOutcome outcome = await rig.Helper.RunAsync(CancellationToken.None);

        Assert.True(outcome.Handled);
        Assert.False(outcome.Ok);
        Assert.Equal(0, rig.ServiceOs.Restarts);
        Assert.False(rig.Exists(@"E:\DMSNative\pending-service-op.json"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ the engine reads the result

    [Fact]
    public async Task The_provider_reports_a_service_op_result_once_as_an_event_and_always_in_its_details()
    {
        var rig = new VhdxRig();
        string file = Path.Combine(rig.Paths.PersistDirectory, ServiceOsHelper.ResultFileName);
        var result = new ServiceOpResult { Op = "undo", Ok = true, Message = "removed", StartedAt = rig.Clock.UtcNow, FinishedAt = rig.Clock.UtcNow, RequestedBy = "dashboard" };
        rig.World.WriteAllBytes(file, Encoding.UTF8.GetBytes(JsonSerializer.Serialize(result)));

        ProviderCapability before = await rig.Provider.DetectAsync(CancellationToken.None);
        var details = Assert.IsType<Dictionary<string, object?>>(before.Details["service_op"]);
        Assert.Equal("undo", details["op"]);
        Assert.Equal(false, details["reported"]);

        IReadOnlyList<ProviderEventNote> events = await rig.Provider.TakeEventsAsync(CancellationToken.None);
        ProviderEventNote note = Assert.Single(events);
        Assert.Equal("native_service_op", note.Type);
        Assert.Equal(EventSeverity.Info, note.Severity);

        Assert.Empty(await rig.Provider.TakeEventsAsync(CancellationToken.None)); // once
        ProviderCapability after = await rig.Provider.DetectAsync(CancellationToken.None);
        Assert.Equal(true, ((Dictionary<string, object?>)after.Details["service_op"]!)["reported"]);
    }

    [Fact]
    public async Task A_failed_service_op_is_a_warning_event()
    {
        var rig = new VhdxRig();
        string file = Path.Combine(rig.Paths.PersistDirectory, ServiceOsHelper.ResultFileName);
        rig.World.WriteAllBytes(file, Encoding.UTF8.GetBytes(JsonSerializer.Serialize(new ServiceOpResult { Op = "undo", Ok = false, Message = "boom", FinishedAt = rig.Clock.UtcNow })));

        ProviderEventNote note = Assert.Single(await rig.Provider.TakeEventsAsync(CancellationToken.None));
        Assert.Equal(EventSeverity.Warning, note.Severity);
    }

    [Fact]
    public async Task No_result_file_means_no_event_and_no_detail()
    {
        var rig = new VhdxRig();
        Assert.Empty(await rig.Provider.TakeEventsAsync(CancellationToken.None));
        Assert.False((await rig.Provider.DetectAsync(CancellationToken.None)).Details.ContainsKey("service_op"));
    }

    // ------------------------------------------------------------------------------------------------------------------------ policy tunables

    [Fact]
    public async Task The_policy_thresholds_and_kept_versions_reach_the_provider_at_configure_and_show_in_its_details()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        using TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);

        await host.Engine.ConfigureAsync(new ConfigureRequest { HostSpace = new HostSpaceConfig { WarningFreeMb = 6000, CriticalFreeMb = 2048 }, Baseline = new BaselineConfig { KeepVersions = 4 } }, CancellationToken.None);

        Assert.Equal(6000, rig.Options.WarningFreeMb);
        Assert.Equal(2048, rig.Options.CriticalFreeMb);
        Assert.Equal(4, rig.Options.KeepVersions);
        ProviderCapability capability = await rig.Provider.DetectAsync(CancellationToken.None);
        var space = Assert.IsType<Dictionary<string, object?>>(capability.Details["host_space"]);
        Assert.Equal(2048L, space["critical_free_mb"]);
        Assert.Equal(6000L, space["warning_free_mb"]);
        Assert.Equal(4, ((Dictionary<string, object?>)capability.Details["baseline"]!)["keep_versions"]);

        // a rule without them returns to the defaults
        await host.Engine.ConfigureAsync(new ConfigureRequest(), CancellationToken.None);
        Assert.Equal(10240, rig.Options.CriticalFreeMb);
        Assert.Equal(2, rig.Options.KeepVersions);
    }

    [Fact]
    public async Task The_persisted_thresholds_are_applied_when_the_engine_starts_again()
    {
        var rig = new VhdxRig();
        await rig.BootAsync();
        using TestEngineHost host = await TestEngineHost.CreateAsync(h => h.NativeOverride = rig.Provider);
        await host.Engine.ConfigureAsync(new ConfigureRequest { HostSpace = new HostSpaceConfig { WarningFreeMb = 7000, CriticalFreeMb = 3000 } }, CancellationToken.None);
        rig.Options.CriticalFreeMb = 1;
        rig.Options.WarningFreeMb = 2;

        await host.RestartServiceAsync();

        Assert.Equal(3000, rig.Options.CriticalFreeMb);
        Assert.Equal(7000, rig.Options.WarningFreeMb);
    }

    [Theory]
    [InlineData(20480, 1000)]
    [InlineData(5000, 5000)]
    [InlineData(5000, 6000)]
    [InlineData(1024, 2048)]
    public async Task Invalid_host_space_is_refused_as_invalid_config(long warning, long critical)
    {
        using TestEngineHost host = await TestEngineHost.CreateAsync();
        var request = new ConfigureRequest { HostSpace = new HostSpaceConfig { WarningFreeMb = warning, CriticalFreeMb = critical } };

        await EngineTestExtensions.ThrowsAsync(() => host.Engine.ConfigureAsync(request, CancellationToken.None), ErrorCodes.InvalidConfig);
        Assert.Empty(host.Uwf.MutatingCalls);
    }

    [Theory]
    [InlineData(0)]
    [InlineData(6)]
    public async Task Invalid_keep_versions_is_refused_as_invalid_config(int keep)
    {
        using TestEngineHost host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.ConfigureAsync(new ConfigureRequest { Baseline = new BaselineConfig { KeepVersions = keep } }, CancellationToken.None), ErrorCodes.InvalidConfig);
    }

    [Fact]
    public void The_json_names_are_host_space_and_baseline()
    {
        ConfigureRequest request = FreezeJson.Deserialize<ConfigureRequest>("""{"host_space":{"warning_free_mb":9000,"critical_free_mb":4096},"baseline":{"keep_versions":3}}""")!;
        Assert.Equal(4096, request.HostSpace!.CriticalFreeMb);
        Assert.Equal(3, request.Baseline!.KeepVersions);
    }
}
