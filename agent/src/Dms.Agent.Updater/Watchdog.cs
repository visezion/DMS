using System.ServiceProcess;

namespace Dms.Agent.Updater;

/// <summary>The service watchdog (replaces the former PowerShell script of the scheduled task): starts the first existing service when it is not running.</summary>
public static class Watchdog
{
    public static int Run(IServiceControl services, IReadOnlyList<string> names)
    {
        string? name = names.FirstOrDefault(services.Exists);
        if (name is null)
        {
            return 0;
        }

        try
        {
            services.Start(name, TimeSpan.FromSeconds(30)); // no-op while running
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception or System.ServiceProcess.TimeoutException)
        {
            return 1;
        }

        return 0;
    }
}
