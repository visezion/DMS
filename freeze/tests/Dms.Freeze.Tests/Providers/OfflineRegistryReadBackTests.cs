using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// The real <see cref="WindowsOfflineImage"/> registry writes over a scripted <c>reg.exe</c>. Lab finding E-lab-5: a backspace character had
/// slipped into the read-back pattern, so every offline DWORD write failed its read-back on the lab PC after a 40-minute capture, while
/// every provisioning test (over <see cref="FakeOfflineImage"/>) stayed green.
/// </summary>
public sealed class OfflineRegistryReadBackTests
{
    private static readonly OfflineSession Session = new(@"C:\DMSNative\tmp\mnt", null);

    private static (WindowsOfflineImage Image, FakeProcessRunner Runner) Rig(string queryOutput)
    {
        var runner = new FakeProcessRunner();
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] is "load" or "add" or "unload",
            new ProcessResult(0, "The operation completed successfully.", string.Empty));
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] == "query" && r.Arguments[1].EndsWith(@"\Select"),
            new ProcessResult(0, "\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\Select\r\n    Current    REG_DWORD    0x1\r\n\r\n", string.Empty));
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] == "query",
            new ProcessResult(0, queryOutput, string.Empty));
        return (new WindowsOfflineImage(new StubVirtualDisks(new FakeOfflineImage(new VhdxWorld())), runner, new FakePlatform()), runner);
    }

    [Theory]
    [InlineData(0, "    HibernateEnabled    REG_DWORD    0x0")]
    [InlineData(4, "    HibernateEnabled    REG_DWORD    0x4")]
    [InlineData(31, "    HibernateEnabled    REG_DWORD    0x1f")]
    public async Task A_value_that_reg_prints_back_is_accepted(int value, string line)
    {
        (WindowsOfflineImage image, FakeProcessRunner runner) = Rig($"\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\ControlSet001\\Control\\Power\r\n{line}\r\n\r\n");

        string? error = await image.SetSystemDwordAsync(Session, @"Control\Power", "HibernateEnabled", value, CancellationToken.None);

        Assert.Null(error);
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "add" && r.Arguments[1] == @"HKLM\DMSOFFLINE\ControlSet001\Control\Power");
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "unload");
    }

    [Fact]
    public async Task A_different_value_fails_and_the_message_says_what_reg_printed()
    {
        (WindowsOfflineImage image, _) = Rig("\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\ControlSet001\\Control\\Power\r\n    HibernateEnabled    REG_DWORD    0x1\r\n");

        string? error = await image.SetSystemDwordAsync(Session, @"Control\Power", "HibernateEnabled", 0, CancellationToken.None);

        Assert.NotNull(error);
        Assert.Contains("could not be read back", error);
        Assert.Contains("REG_DWORD    0x1", error);
    }

    [Theory]
    [InlineData("    HiberbootEnabled    REG_DWORD    0x0", 0)]
    [InlineData("HiberbootEnabled REG_DWORD 0x10", 16)]
    [InlineData("    HiberbootEnabledX    REG_DWORD    0x0", null)]
    [InlineData("    HiberbootEnabled    REG_SZ    0x0", null)]
    [InlineData("", null)]
    public void ReadDword_parses_only_the_named_dword(string output, int? expected) =>
        Assert.Equal(expected, WindowsOfflineImage.ReadDword(output, "HiberbootEnabled"));

    // ----- drive letters (MountedDevices): baseline C:, host D: (E-lab-5, third CIU attempt) -----

    private static readonly Guid BaselinePartition = Guid.Parse("11111111-2222-3333-4444-555555555555");
    private static readonly Guid HostPartition = Guid.Parse("aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee");
    private const string HostRoot = @"\\?\Volume{0f0f0f0f-0000-0000-0000-000000000001}\";

    private static (WindowsOfflineImage Image, FakeProcessRunner Runner) LettersRig(object partitions, bool readBackMatches = true)
    {
        var runner = new FakeProcessRunner();
        runner.When(FakeProcessRunner.IsPowerShell, FakeProcessRunner.PowerShellOutput(partitions));
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] is "load" or "add" or "unload" or "delete",
            new ProcessResult(0, "The operation completed successfully.", string.Empty));
        string c = WindowsOfflineImage.MountedDeviceValue(BaselinePartition);
        string d = readBackMatches ? WindowsOfflineImage.MountedDeviceValue(HostPartition) : "00";
        runner.When(r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase) && r.Arguments[0] == "query",
            new ProcessResult(0, $"\r\nHKEY_LOCAL_MACHINE\\DMSOFFLINE\\MountedDevices\r\n    \\DosDevices\\C:    REG_BINARY    {c}\r\n    \\DosDevices\\D:    REG_BINARY    {d}\r\n", string.Empty));
        return (new WindowsOfflineImage(new StubVirtualDisks(new FakeOfflineImage(new VhdxWorld())), runner, new FakePlatform()), runner);
    }

    [Fact]
    public void The_mounted_device_value_is_DMIO_ID_followed_by_the_partition_guid()
    {
        string value = WindowsOfflineImage.MountedDeviceValue(BaselinePartition);

        Assert.StartsWith("444D494F3A49443A", value); // "DMIO:ID:"
        Assert.EndsWith(Convert.ToHexString(BaselinePartition.ToByteArray()), value);
        Assert.Equal(48, value.Length);
    }

    [Fact]
    public async Task The_old_mapping_is_replaced_by_baseline_C_and_host_D()
    {
        (WindowsOfflineImage image, FakeProcessRunner runner) = LettersRig(new { ok = true, vhd = BaselinePartition.ToString("B"), vhd_style = "GPT", host = HostPartition.ToString("B"), host_style = "GPT" });

        string? error = await image.SetMountedDevicesAsync(Session, HostRoot, CancellationToken.None);

        Assert.Null(error);
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "delete" && r.Arguments.Contains("/va"));
        ProcessRequest[] adds = runner.Requests.Where(r => r.Arguments[0] == "add").ToArray();
        Assert.Equal(2, adds.Length);
        Assert.Equal([@"\DosDevices\C:", "REG_BINARY", WindowsOfflineImage.MountedDeviceValue(BaselinePartition)], [adds[0].Arguments[3], adds[0].Arguments[5], adds[0].Arguments[7]]);
        Assert.Equal([@"\DosDevices\D:", "REG_BINARY", WindowsOfflineImage.MountedDeviceValue(HostPartition)], [adds[1].Arguments[3], adds[1].Arguments[5], adds[1].Arguments[7]]);
        Assert.Contains(runner.Requests, r => r.Arguments[0] == "unload");
        Assert.Equal(HostRoot, FakeProcessRunner.InputOf(runner.Requests.First(FakeProcessRunner.IsPowerShell))!.Value.GetProperty("host_root").GetString());
    }

    [Fact]
    public async Task A_read_back_that_does_not_match_fails_with_what_reg_printed()
    {
        (WindowsOfflineImage image, _) = LettersRig(new { ok = true, vhd = BaselinePartition.ToString("B"), vhd_style = "GPT", host = HostPartition.ToString("B"), host_style = "GPT" }, readBackMatches: false);

        string? error = await image.SetMountedDevicesAsync(Session, HostRoot, CancellationToken.None);

        Assert.NotNull(error);
        Assert.Contains(@"\DosDevices\D:", error);
    }

    [Fact]
    public async Task An_MBR_disk_is_refused_before_anything_is_written()
    {
        (WindowsOfflineImage image, FakeProcessRunner runner) = LettersRig(new { ok = true, vhd = BaselinePartition.ToString("B"), vhd_style = "GPT", host = HostPartition.ToString("B"), host_style = "MBR" });

        string? error = await image.SetMountedDevicesAsync(Session, HostRoot, CancellationToken.None);

        Assert.Contains("only GPT", error);
        Assert.DoesNotContain(runner.Requests, r => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase));
    }

    // ----- host drive hidden from users (NoDrives + NoViewOnDrive for D:), owner request after CIU (E29) -----

    [Fact]
    public async Task The_host_drive_bit_is_added_to_both_explorer_policies_in_the_SOFTWARE_hive_keeping_other_bits()
    {
        var values = new Dictionary<string, int> { ["NoDrives"] = 1 << 25 }; // an administrator already hides Z:
        var runner = new FakeProcessRunner();
        bool IsReg(ProcessRequest r) => r.FileName.EndsWith("reg.exe", StringComparison.OrdinalIgnoreCase);
        runner.When(r => IsReg(r) && r.Arguments[0] is "load" or "unload", new ProcessResult(0, "The operation completed successfully.", string.Empty));
        runner.When(r => IsReg(r) && r.Arguments[0] == "add", r =>
        {
            values[r.Arguments[3]] = int.Parse(r.Arguments[7], System.Globalization.CultureInfo.InvariantCulture);
            return new ProcessResult(0, "The operation completed successfully.", string.Empty);
        });
        runner.When(r => IsReg(r) && r.Arguments[0] == "query", r => values.TryGetValue(r.Arguments[3], out int v)
            ? new ProcessResult(0, $"\r\n{r.Arguments[1]}\r\n    {r.Arguments[3]}    REG_DWORD    0x{v:x}\r\n", string.Empty)
            : new ProcessResult(1, string.Empty, "ERROR: The system was unable to find the specified registry key or value."));
        var image = new WindowsOfflineImage(new StubVirtualDisks(new FakeOfflineImage(new VhdxWorld())), runner, new FakePlatform());

        string? error = await image.HideHostDriveAsync(Session, CancellationToken.None);

        Assert.Null(error);
        Assert.Equal((1 << 25) | (1 << 3), values["NoDrives"]);
        Assert.Equal(1 << 3, values["NoViewOnDrive"]);
        ProcessRequest load = runner.Requests.First(r => IsReg(r) && r.Arguments[0] == "load");
        Assert.EndsWith(@"config\SOFTWARE", load.Arguments[2]);
        Assert.All(runner.Requests.Where(r => IsReg(r) && r.Arguments[0] == "add"), r => Assert.EndsWith(@"\Microsoft\Windows\CurrentVersion\Policies\Explorer", r.Arguments[1]));
        Assert.Contains(runner.Requests, r => IsReg(r) && r.Arguments[0] == "unload");
    }
}
