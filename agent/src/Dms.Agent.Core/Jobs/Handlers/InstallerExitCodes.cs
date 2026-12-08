namespace Dms.Agent.Core.Jobs.Handlers;

/// <summary>
/// Which installer exit codes mean "installed". 0 is plain success; 3010 (ERROR_SUCCESS_REBOOT_REQUIRED) and 1641 (ERROR_SUCCESS_REBOOT_INITIATED)
/// are Windows Installer's "installed, a restart finishes it" codes, also returned by most EXE bundles. winget never passes those through: it reports
/// its own APPINSTALLER_CLI_ERROR_INSTALL_REBOOT_REQUIRED_TO_FINISH (0x8A150109). Treating any of them as a failure also ran the rollback, which
/// uninstalled software that had in fact installed.
/// </summary>
public static class InstallerExitCodes
{
    public const int RebootRequired = 3010;
    public const int RebootInitiated = 1641;
    public const int WingetRebootRequiredToFinish = unchecked((int)0x8A150109);

    public static bool IsSuccess(int exitCode) => exitCode is 0 or RebootRequired or RebootInitiated;

    /// <summary>APPINSTALLER_CLI_ERROR_PACKAGE_ALREADY_INSTALLED: the package is already there (install asked for an exact id).</summary>
    public const int WingetAlreadyInstalled = unchecked((int)0x8A150061);

    /// <summary>APPINSTALLER_CLI_ERROR_UPDATE_NOT_APPLICABLE: nothing newer to install.</summary>
    public const int WingetUpdateNotApplicable = unchecked((int)0x8A15002B);

    /// <summary>APPINSTALLER_CLI_ERROR_NO_APPLICATIONS_FOUND: no package matched (for an uninstall: the app is not installed).</summary>
    public const int WingetNoPackageFound = unchecked((int)0x8A150014);

    public static bool IsWingetSuccess(int exitCode) => IsSuccess(exitCode) || exitCode == WingetRebootRequiredToFinish;

    /// <summary>An install that left the package in place: success, a restart to finish it, already installed, or nothing newer to install.</summary>
    public static bool IsWingetInstallSuccess(int exitCode) => IsWingetSuccess(exitCode) || exitCode is WingetAlreadyInstalled or WingetUpdateNotApplicable;

    /// <summary>True when the code says the software is installed but a restart is still needed (or was started by the installer).</summary>
    public static bool RequiresRestart(int exitCode) => exitCode is RebootRequired or RebootInitiated or WingetRebootRequiredToFinish;
}
