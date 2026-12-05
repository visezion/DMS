using System.Security.Principal;
using Dms.Freeze.Service.Hosting;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;

namespace Dms.Freeze.Service;

/// <summary>
/// Entry point of the <c>DmsFreeze</c> Windows service ("DMS Freeze Engine"). Started by the service control manager it runs as
/// SYSTEM; started from an elevated prompt it runs the same engine in the foreground with console logging (the data directory,
/// the local API pipe and the provider are the real ones, so only do that on purpose).
/// </summary>
internal static class Program
{
    private const int ExitAccessDenied = 5;

    public static int Main(string[] args)
    {
        if (args.Any(a => a is "--version" or "-v"))
        {
            Console.WriteLine(ServiceComposition.Version);
            return 0;
        }

        if (args.Any(a => a is "--help" or "-h" or "/?"))
        {
            Console.WriteLine($"{ServiceComposition.DisplayName} {ServiceComposition.Version}");
            Console.WriteLine("Runs as the Windows service 'DmsFreeze'. Use installer\\install-engine.ps1 to install it and dmsfreeze.exe to administer it.");
            Console.WriteLine("  --version   print the version");
            return 0;
        }

        if (!IsSystemOrElevatedAdministrator())
        {
            Console.Error.WriteLine("The DMS Freeze engine runs as SYSTEM (as the DmsFreeze service). From a prompt it needs to be elevated.");
            return ExitAccessDenied;
        }

        HostApplicationBuilder builder = Host.CreateApplicationBuilder(args);
        builder.Services.AddWindowsService(options => options.ServiceName = ServiceComposition.ServiceName);
        builder.Services.AddFreezeEngine(builder.Logging, interactive: Environment.UserInteractive);

        using IHost host = builder.Build();
        host.Run();
        return Environment.ExitCode;
    }

    private static bool IsSystemOrElevatedAdministrator()
    {
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        return identity.IsSystem || new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator);
    }
}
