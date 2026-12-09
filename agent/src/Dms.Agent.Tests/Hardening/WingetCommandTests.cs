using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>winget as LocalSystem: found outside PATH, and nothing from the job can add an argument to its command line.</summary>
public sealed class WingetCommandTests
{
    private static readonly string ProgramFiles = @"C:\Program Files";
    private static readonly string WindowsApps = @"C:\Program Files\WindowsApps";

    private static Dictionary<string, object?> Payload(params (string Key, object? Value)[] values) =>
        values.ToDictionary(v => v.Key, v => v.Value);

    [Fact]
    public void A_winget_on_PATH_is_used_first()
    {
        var files = new HashSet<string>(StringComparer.OrdinalIgnoreCase) { @"C:\Tools\winget.exe" };

        string? path = WingetCommand.Resolve(files.Contains, _ => [], @"C:\Windows;C:\Tools", ProgramFiles, null);

        Assert.Equal(@"C:\Tools\winget.exe", path);
    }

    [Fact]
    public void As_SYSTEM_the_highest_App_Installer_version_under_WindowsApps_is_used()
    {
        string old = Path.Combine(WindowsApps, "Microsoft.DesktopAppInstaller_1.21.3482.0_x64__8wekyb3d8bbwe");
        string newer = Path.Combine(WindowsApps, "Microsoft.DesktopAppInstaller_1.24.25200.0_x64__8wekyb3d8bbwe");
        string other = Path.Combine(WindowsApps, "Microsoft.WindowsCalculator_11.2405.2.0_x64__8wekyb3d8bbwe");
        var files = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            Path.Combine(old, "winget.exe"), Path.Combine(newer, "winget.exe"), Path.Combine(other, "winget.exe"),
        };

        string? path = WingetCommand.Resolve(files.Contains, dir => dir == WindowsApps ? [old, other, newer] : [], @"C:\Windows", ProgramFiles, null);

        Assert.Equal(Path.Combine(newer, "winget.exe"), path);
    }

    [Fact]
    public void An_arm64_App_Installer_is_found_too()
    {
        string arm = Path.Combine(WindowsApps, "Microsoft.DesktopAppInstaller_1.24.25200.0_arm64__8wekyb3d8bbwe");
        var files = new HashSet<string>(StringComparer.OrdinalIgnoreCase) { Path.Combine(arm, "winget.exe") };

        Assert.Equal(Path.Combine(arm, "winget.exe"), WingetCommand.Resolve(files.Contains, _ => [arm], null, ProgramFiles, null));
    }

    [Fact]
    public void A_folder_that_cannot_be_listed_or_no_winget_at_all_means_not_found()
    {
        Assert.Null(WingetCommand.Resolve(_ => false, _ => throw new UnauthorizedAccessException(), @"C:\Windows", ProgramFiles, null));
        Assert.Null(WingetCommand.Resolve(_ => false, _ => [], null, ProgramFiles, @"C:\Users\x\AppData\Local"));
    }

    [Fact]
    public void The_user_alias_is_the_last_resort()
    {
        string alias = @"C:\Users\x\AppData\Local\Microsoft\WindowsApps\winget.exe";

        Assert.Equal(alias, WingetCommand.Resolve(p => p == alias, _ => [], null, ProgramFiles, @"C:\Users\x\AppData\Local"));
    }

    [Fact]
    public void App_Installer_winget_starts_in_its_folder_with_the_newest_VCLibs_of_its_architecture_on_PATH()
    {
        string winget = Path.Combine(WindowsApps, "Microsoft.DesktopAppInstaller_1.29.379.0_x64__8wekyb3d8bbwe", "winget.exe");
        string desktopOld = Path.Combine(WindowsApps, "Microsoft.VCLibs.140.00.UWPDesktop_14.0.30704.0_x64__8wekyb3d8bbwe");
        string desktopNew = Path.Combine(WindowsApps, "Microsoft.VCLibs.140.00.UWPDesktop_14.0.33519.0_x64__8wekyb3d8bbwe");
        string desktopX86 = Path.Combine(WindowsApps, "Microsoft.VCLibs.140.00.UWPDesktop_14.0.33519.0_x86__8wekyb3d8bbwe");
        string plain = Path.Combine(WindowsApps, "Microsoft.VCLibs.140.00_14.0.33519.0_x64__8wekyb3d8bbwe");

        WingetCommand.RunEnvironment env = WingetCommand.StartEnvironment(winget, _ => [desktopOld, desktopX86, plain, desktopNew]);

        Assert.Equal(Path.GetDirectoryName(winget), env.WorkingDirectory);
        Assert.Equal(string.Join(';', Path.GetDirectoryName(winget), desktopNew, plain), env.PathPrefix);
    }

    private static readonly Dictionary<string, object?> WithDetection = new() { ["detection"] = new Dictionary<string, object?> { ["type"] = "file", ["path"] = @"C:\Program Files\App\app.exe" } };

    [Fact]
    public async Task An_uninstall_counts_once_the_app_is_really_gone_also_when_the_uninstaller_finishes_in_the_background()
    {
        var answers = new Queue<bool>([true, true, false]);

        Assert.True(await UninstallVerification.WaitUntilRemovedAsync(WithDetection, TimeSpan.FromSeconds(5), CancellationToken.None, _ => answers.Dequeue(), TimeSpan.FromMilliseconds(1)));
        Assert.Empty(answers);
    }

    [Fact]
    public async Task An_app_that_stays_installed_makes_the_uninstall_fail()
    {
        Assert.False(await UninstallVerification.WaitUntilRemovedAsync(WithDetection, TimeSpan.FromMilliseconds(30), CancellationToken.None, _ => true, TimeSpan.FromMilliseconds(5)));
    }

    [Fact]
    public async Task Without_a_detection_rule_there_is_nothing_to_check()
    {
        Assert.True(await UninstallVerification.WaitUntilRemovedAsync(new Dictionary<string, object?>(), TimeSpan.Zero, CancellationToken.None, _ => throw new InvalidOperationException("not called")));
    }

    [Fact]
    public void A_winget_found_on_PATH_needs_no_extra_folders()
    {
        WingetCommand.RunEnvironment env = WingetCommand.StartEnvironment(@"C:\Tools\winget.exe", _ => throw new InvalidOperationException("not listed"));

        Assert.Equal(@"C:\Tools", env.WorkingDirectory);
        Assert.Null(env.PathPrefix);
    }

    [Theory]
    [InlineData("Google.Chrome & calc")]
    [InlineData("Google.Chrome --override x")]
    [InlineData("\"Google.Chrome\"")]
    [InlineData("")]
    public void An_id_that_could_add_arguments_is_refused(string id)
    {
        Assert.Null(WingetCommand.Parse(Payload(("winget_id", id)), out string problem));
        Assert.NotEqual(string.Empty, problem);
    }

    [Fact]
    public void An_installer_type_picks_for_example_the_MSI_of_a_package_that_also_has_an_MSIX()
    {
        WingetCommand.Options o = WingetCommand.Parse(Payload(("winget_id", "Microsoft.PowerShell"), ("scope", "machine"), ("installer_type", "MSI")), out _)!;

        Assert.Equal("install --id Microsoft.PowerShell --exact --source winget --scope machine --installer-type msi --silent --accept-package-agreements --accept-source-agreements --disable-interactivity", WingetCommand.InstallArguments(o));
        Assert.DoesNotContain("--installer-type", WingetCommand.UninstallArguments(o));
    }

    [Theory]
    [InlineData("installer_type", "msi --force")]
    [InlineData("scope", "everyone")]
    [InlineData("version", "1.0 --force")]
    [InlineData("source", "msstore;calc")]
    public void Bad_options_are_refused(string key, string value)
    {
        Assert.Null(WingetCommand.Parse(Payload(("winget_id", "Google.Chrome"), (key, value)), out _));
    }

    [Fact]
    public void Install_arguments_carry_scope_version_and_the_winget_source()
    {
        WingetCommand.Options o = WingetCommand.Parse(Payload(("winget_id", "Mozilla.Firefox"), ("scope", "Machine"), ("version", "128.0.3")), out _)!;

        string args = WingetCommand.InstallArguments(o);

        Assert.Equal("install --id Mozilla.Firefox --exact --source winget --version 128.0.3 --scope machine --silent --accept-package-agreements --accept-source-agreements --disable-interactivity", args);
    }

    [Fact]
    public void Without_options_install_adds_the_winget_source_and_uninstall_matches_on_the_id_alone()
    {
        WingetCommand.Options o = WingetCommand.Parse(Payload(("winget_id", "7zip.7zip")), out _)!;

        Assert.Equal("install --id 7zip.7zip --exact --source winget --silent --accept-package-agreements --accept-source-agreements --disable-interactivity", WingetCommand.InstallArguments(o));
        Assert.Equal("uninstall --id 7zip.7zip --exact --silent --accept-source-agreements --disable-interactivity", WingetCommand.UninstallArguments(o));
    }

    [Fact]
    public void Already_installed_and_nothing_newer_count_as_installed_but_not_found_does_not()
    {
        Assert.True(InstallerExitCodes.IsWingetInstallSuccess(InstallerExitCodes.WingetAlreadyInstalled));
        Assert.True(InstallerExitCodes.IsWingetInstallSuccess(InstallerExitCodes.WingetUpdateNotApplicable));
        Assert.False(InstallerExitCodes.IsWingetInstallSuccess(InstallerExitCodes.WingetNoPackageFound));
        Assert.False(InstallerExitCodes.IsWingetSuccess(InstallerExitCodes.WingetAlreadyInstalled));
    }
}
