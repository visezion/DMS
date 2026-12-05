using Dms.Freeze.Console;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;
using Dms.Freeze.Tests.Providers;
using Xunit;

namespace Dms.Freeze.Tests.Cli;

public class ConsoleVhdxInstallTests
{
    private static (ConsoleApp App, FakeConsoleIo Io, InstallRig Rig, List<VhdxOptions> Options) Create()
    {
        var rig = new InstallRig();
        var io = new FakeConsoleIo();
        var options = new List<VhdxOptions>();
        var app = new ConsoleApp(io, null, () => rig.Rig.Provisioner, o =>
        {
            options.Add(o);
            return new NativeInstallation { Installer = rig.Installer, Helper = rig.Helper };
        });
        return (app, io, rig, options);
    }

    private static Task<int> Run(ConsoleApp app, params string[] args) => app.RunAsync(args, CancellationToken.None);

    [Fact]
    public async Task Preflight_prints_the_checks_and_the_estimate_and_exits_zero_when_the_pc_can_be_converted()
    {
        (ConsoleApp app, FakeConsoleIo io, _, _) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "preflight", "--host-volume", "E:"));
        string text = io.OutWriter.ToString();
        Assert.Contains("[pass] bitlocker", text);
        Assert.Contains("Estimate:", text);
        Assert.Contains("This PC can be converted.", text);
    }

    [Fact]
    public async Task Preflight_json_has_the_documented_shape()
    {
        (ConsoleApp app, FakeConsoleIo io, _, _) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "preflight", "--json", "--host-volume", "E:"));
        using var json = System.Text.Json.JsonDocument.Parse(io.OutWriter.ToString());
        System.Text.Json.JsonElement root = json.RootElement;
        Assert.True(root.GetProperty("can_convert").GetBoolean());
        Assert.Equal("bitlocker", root.GetProperty("checks").EnumerateArray().Select(c => c.GetProperty("id").GetString()).First(id => id == "bitlocker"));
        System.Text.Json.JsonElement check = root.GetProperty("checks")[0];
        Assert.True(check.TryGetProperty("status", out _) && check.TryGetProperty("detail", out _));
        Assert.True(root.GetProperty("estimate").TryGetProperty("temp_mb", out _));
        Assert.True(root.GetProperty("estimate").TryGetProperty("minutes", out _));
    }

    [Fact]
    public async Task Preflight_exits_one_and_names_the_blocker()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();
        rig.Rig.Info.BitLocker = new Dictionary<string, string> { ["C:"] = "on", ["E:"] = "off" };

        Assert.Equal(1, await Run(app, "vhdx", "preflight", "--host-volume", "E:"));
        Assert.Contains("[fail] bitlocker", io.OutWriter.ToString());
        Assert.Contains("cannot be converted yet", io.OutWriter.ToString());
    }

    [Fact]
    public async Task Convert_prints_progress_lines_and_asks_for_a_restart()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "convert", "--host-volume", "E:"));
        string text = io.OutWriter.ToString();
        Assert.Contains("phase=capture percent=", text);
        Assert.Contains("phase=done percent=100", text);
        Assert.Contains("Restart this PC", text);
        Assert.True(rig.Exists(rig.Base));
    }

    [Fact]
    public async Task Convert_dry_run_changes_nothing()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();
        int ops = rig.Rig.World.Ops;

        Assert.Equal(0, await Run(app, "vhdx", "convert", "--dry-run", "--host-volume", "E:"));
        Assert.Contains("DRY RUN", io.OutWriter.ToString());
        Assert.Contains("[planned  ] capture", io.OutWriter.ToString());
        Assert.Equal(ops, rig.Rig.World.Ops);
    }

    [Fact]
    public async Task A_failed_convert_exits_one_and_says_the_pc_is_unchanged()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();
        rig.Imaging.CaptureFail = "dism exit 5";

        Assert.Equal(1, await Run(app, "vhdx", "convert", "--host-volume", "E:"));
        Assert.Contains("The PC is as it was", io.ErrorWriter.ToString());
        Assert.False(rig.Exists(rig.Base));
    }

    [Fact]
    public async Task Convert_abort_and_the_fixed_flag_work()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "convert", "--abort", "--host-volume", "E:"));
        Assert.Contains("no unfinished installation", io.OutWriter.ToString());
        Assert.Equal(0, await Run(app, "vhdx", "convert", "--fixed", "--host-volume", "E:"));
        Assert.True(rig.Builder.Created.Single().Fixed);
    }

    [Fact]
    public async Task Build_baseline_needs_wim_and_index_and_applies_the_image()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();
        Assert.Equal(2, await Run(app, "vhdx", "build-baseline", "--index", "1"));
        Assert.Equal(2, await Run(app, "vhdx", "build-baseline", "--wim", @"D:\w.wim"));
        Assert.Contains("--index", io.ErrorWriter.ToString());

        rig.Host.Files.Add(@"D:\w.wim");
        Assert.Equal(0, await Run(app, "vhdx", "build-baseline", "--wim", @"D:\w.wim", "--index", "2", "--host-volume", "E:"));
        Assert.Equal(1, rig.Imaging.Applies);
        Assert.Equal(0, rig.Imaging.Captures);
    }

    [Fact]
    public async Task Uninstall_needs_request_and_service_op_without_a_request_does_nothing()
    {
        (ConsoleApp app, FakeConsoleIo io, InstallRig rig, _) = Create();
        Assert.Equal(2, await Run(app, "vhdx", "uninstall"));

        Assert.Equal(0, await Run(app, "vhdx", "service-op"));
        Assert.Contains("nothing to do", io.OutWriter.ToString());
        Assert.Equal(0, rig.ServiceOs.Restarts);
    }

    [Fact]
    public async Task Uninstall_request_outside_a_protected_session_is_refused()
    {
        (ConsoleApp app, FakeConsoleIo io, _, _) = Create();

        Assert.Equal(1, await Run(app, "vhdx", "uninstall", "--request"));
        Assert.Contains("Failed", io.ErrorWriter.ToString());
    }

    [Fact]
    public async Task The_host_space_thresholds_reach_the_planning_and_are_validated()
    {
        (ConsoleApp app, _, _, List<VhdxOptions> options) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "preflight", "--host-volume", "E:", "--critical-free-mb", "2048", "--warning-free-mb", "4096"));
        Assert.Equal(2048, options.Last().CriticalFreeMb);
        Assert.Equal(4096, options.Last().WarningFreeMb);

        Assert.Equal(2, await Run(app, "vhdx", "preflight", "--critical-free-mb", "100"));
        Assert.Equal(2, await Run(app, "vhdx", "preflight", "--critical-free-mb", "9000", "--warning-free-mb", "5000"));
    }

    [Theory]
    [InlineData("vhdx", "convert", "extra")]
    [InlineData("vhdx", "convert", "--nope")]
    [InlineData("vhdx", "preflight", "--keep-versions", "2")]
    public async Task Bad_install_command_lines_are_usage_errors(params string[] args)
    {
        (ConsoleApp app, FakeConsoleIo io, _, _) = Create();
        Assert.Equal(2, await Run(app, args));
        Assert.Contains("dmsfreeze vhdx", io.ErrorWriter.ToString());
    }

    [Fact]
    public async Task Help_lists_the_install_commands()
    {
        (ConsoleApp app, FakeConsoleIo io, _, _) = Create();
        Assert.Equal(0, await Run(app, "help", "vhdx"));
        string text = io.OutWriter.ToString();
        Assert.Contains("vhdx preflight", text);
        Assert.Contains("vhdx convert", text);
        Assert.Contains("vhdx build-baseline", text);
        Assert.Contains("vhdx uninstall --request", text);
    }
}
