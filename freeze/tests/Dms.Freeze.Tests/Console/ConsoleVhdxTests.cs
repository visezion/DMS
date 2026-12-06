using Dms.Freeze.Console;
using Dms.Freeze.Tests.Providers;
using Xunit;

namespace Dms.Freeze.Tests.Cli;

public class ConsoleVhdxTests
{
    private static (ConsoleApp App, FakeConsoleIo Io, ProvisionRig Rig) Create()
    {
        var rig = new ProvisionRig();
        var io = new FakeConsoleIo();
        return (new ConsoleApp(io, null, () => rig.Provisioner), io, rig);
    }

    private static Task<int> Run(ConsoleApp app, params string[] args) => app.RunAsync(args, CancellationToken.None);

    [Fact]
    public async Task Provision_with_dry_run_prints_the_plan_and_exits_zero_without_changing_anything()
    {
        (ConsoleApp app, FakeConsoleIo io, ProvisionRig rig) = Create();
        int ops = rig.World.Ops;

        int code = await Run(app, "vhdx", "provision", "--base", ProvisionRig.Source, "--dry-run");

        Assert.Equal(0, code);
        string output = io.OutWriter.ToString();
        Assert.Contains("DRY RUN", output);
        Assert.Contains("[planned  ] move_base", output);
        Assert.Equal(ops, rig.World.Ops);
    }

    [Fact]
    public async Task Provision_runs_and_status_then_describes_the_result()
    {
        (ConsoleApp app, FakeConsoleIo io, ProvisionRig rig) = Create();

        Assert.Equal(0, await Run(app, "vhdx", "provision", "--base", ProvisionRig.Source, "--keep-versions", "3"));
        Assert.Contains("Done.", io.OutWriter.ToString());
        Assert.Equal(3, rig.Control()!.KeepVersions);

        Assert.Equal(0, await Run(app, "vhdx", "status"));
        string text = io.OutWriter.ToString();
        Assert.Contains("Control      : ok, mode frozen", text);
        Assert.Contains("child-a.vhdx", text);

        Assert.Equal(0, await Run(app, "vhdx", "status", "--json"));
        Assert.Contains("\"control_status\": \"ok\"", io.OutWriter.ToString());
    }

    [Fact]
    public async Task Provision_failures_exit_with_the_refused_code_and_say_why()
    {
        (ConsoleApp app, FakeConsoleIo io, ProvisionRig rig) = Create();
        rig.Info.BitLocker = new Dictionary<string, string> { ["E:"] = "on" };

        Assert.Equal(1, await Run(app, "vhdx", "provision", "--base", ProvisionRig.Source));
        Assert.Contains("BitLocker", io.ErrorWriter.ToString());
    }

    [Fact]
    public async Task Undo_through_the_console_restores_the_boot_default()
    {
        (ConsoleApp app, FakeConsoleIo io, ProvisionRig rig) = Create();
        await Run(app, "vhdx", "provision", "--base", ProvisionRig.Source);

        Assert.Equal(0, await Run(app, "vhdx", "provision", "--undo", "--host-volume", "E:"));
        Assert.Equal(rig.ServiceOs, (await rig.World.Bcd.ReadAsync(CancellationToken.None)).Manager.DefaultId);
        Assert.Contains("Undo:", io.OutWriter.ToString());
    }

    [Theory]
    [InlineData("vhdx")]
    [InlineData("vhdx", "bogus")]
    [InlineData("vhdx", "provision")]
    [InlineData("vhdx", "provision", "--undo")]
    [InlineData("vhdx", "provision", "--base", "x.vhdx", "--keep-versions", "9")]
    [InlineData("vhdx", "provision", "--base", "x.vhdx", "--nope")]
    public async Task Wrong_command_lines_are_usage_errors(params string[] args)
    {
        (ConsoleApp app, FakeConsoleIo io, _) = Create();
        Assert.Equal(2, await Run(app, args));
        Assert.Contains("dmsfreeze vhdx provision", io.ErrorWriter.ToString());
    }

    [Fact]
    public async Task Help_lists_the_vhdx_command()
    {
        (ConsoleApp app, FakeConsoleIo io, _) = Create();
        Assert.Equal(0, await Run(app, "help"));
        Assert.Contains("vhdx provision|status", io.OutWriter.ToString());
        Assert.Equal(0, await Run(app, "help", "vhdx"));
        Assert.Contains("--dry-run", io.OutWriter.ToString());
    }
}
