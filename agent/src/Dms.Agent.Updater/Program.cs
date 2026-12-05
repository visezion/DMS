using System.Security.Cryptography;
using Dms.Agent.Updater;

// Dms.Agent.Updater.exe --watchdog <service name> [<service name> ...]   (scheduled task every 2 minutes: start the first existing service if stopped)
// Dms.Agent.Updater.exe --plan <file> --plan-sha256 <hex>
// The plan file lives in the SYSTEM-only update folder; its hash comes on the command line from the agent that wrote it.
if (args.Length > 1 && args[0] == "--watchdog")
{
    return Watchdog.Run(new WindowsServiceControl(), args.Skip(1).ToList());
}

string? planPath = null;
string? expected = null;
for (int i = 0; i < args.Length - 1; i++)
{
    if (args[i] == "--plan")
    {
        planPath = args[i + 1];
    }
    else if (args[i] == "--plan-sha256")
    {
        expected = args[i + 1];
    }
}

if (planPath is null || !File.Exists(planPath))
{
    return 2;
}

byte[] bytes = File.ReadAllBytes(planPath);
if (!string.IsNullOrEmpty(expected)
    && !string.Equals(Convert.ToHexString(SHA256.HashData(bytes)), expected, StringComparison.OrdinalIgnoreCase))
{
    return 3; // the plan changed after the agent wrote it
}

UpdatePlan? plan = UpdatePlan.Parse(System.Text.Encoding.UTF8.GetString(bytes));
if (plan is null)
{
    return 4;
}

string status = new UpdaterEngine(new WindowsServiceControl()).Run(plan);
UpdaterEngine.CleanupOldFiles(plan.InstallDirectory);
return status == "committed" ? 0 : 1;
