using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests;

public sealed class InstallerExitCodesTests
{
    [Theory]
    [InlineData(0, true, false)]
    [InlineData(3010, true, true)]   // ERROR_SUCCESS_REBOOT_REQUIRED
    [InlineData(1641, true, true)]   // ERROR_SUCCESS_REBOOT_INITIATED: installed; used to be reported failed and rolled back
    [InlineData(1603, false, false)] // fatal error during installation
    [InlineData(1618, false, false)] // another installation is already in progress
    [InlineData(1, false, false)]
    public void Windows_installer_codes_are_classified(int code, bool success, bool restart)
    {
        Assert.Equal(success, InstallerExitCodes.IsSuccess(code));
        Assert.Equal(success, InstallerExitCodes.IsWingetSuccess(code));
        Assert.Equal(restart, InstallerExitCodes.RequiresRestart(code));
    }

    [Fact]
    public void Wingets_own_restart_code_counts_as_installed_only_for_winget()
    {
        int code = unchecked((int)0x8A150109); // APPINSTALLER_CLI_ERROR_INSTALL_REBOOT_REQUIRED_TO_FINISH

        Assert.True(InstallerExitCodes.IsWingetSuccess(code));
        Assert.True(InstallerExitCodes.RequiresRestart(code));
        Assert.False(InstallerExitCodes.IsSuccess(code));
        Assert.False(InstallerExitCodes.IsWingetSuccess(unchecked((int)0x8A150011))); // any other winget error stays a failure
    }
}
