using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Telemetry;
using Dms.Agent.Core.Transport;
using Dms.Agent.Service;
using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

// Golden images with a sealed agent: "seal", "unseal", "seal-status" (run as administrator on the reference PC).
int sealExitCode = AgentSealCli.TryRun(args, Console.Out);
if (sealExitCode != int.MinValue)
{
    Environment.ExitCode = sealExitCode;
    return;
}

int diagnosticsExitCode = AgentSelfDiagnostics.TryRunCli(args);
if (diagnosticsExitCode != int.MinValue)
{
    Environment.ExitCode = diagnosticsExitCode;
    return;
}

HostApplicationBuilder builder = Host.CreateApplicationBuilder(args);
builder.Configuration.Sources.Clear();
builder.Configuration
    .AddJsonFile("appsettings.json", optional: true, reloadOnChange: false)
    .AddEnvironmentVariables();

builder.Logging.ClearProviders();
builder.Logging.AddEventLog();

// One canonical service name (DMSAgent, what the installer script registers). Installations that were registered as "DMS Agent" keep working:
// the service control manager does not check this name for an own-process service, and the watchdog and updater handle both names.
builder.Services.AddWindowsService(options => options.ServiceName = AgentServiceNames.Canonical);

// DMS Freeze integration: one runtime (engine client, report service, platform services) shared by the API client and the job processor.
builder.Services.AddSingleton<IProtectionLogger>(sp => new LoggerProtectionLogger(sp.GetRequiredService<ILoggerFactory>().CreateLogger("Dms.Agent.Protection")));
builder.Services.AddSingleton(sp => ProtectionRuntime.CreateDefault(sp.GetRequiredService<IProtectionLogger>()));
builder.Services.AddSingleton<IProtectionReporter>(sp => sp.GetRequiredService<ProtectionRuntime>().Reports);
builder.Services.AddSingleton<ApiClient>(sp => new ApiClient(sp.GetRequiredService<IProtectionReporter>()));
builder.Services.AddSingleton<JobProcessor>(sp => new JobProcessor(sp.GetRequiredService<ApiClient>(), sp.GetRequiredService<ProtectionRuntime>()));
builder.Services.AddSingleton<AutonomousRemediationLoop>();
// Continuous enforcement: applied DMS policies are checked again on an interval and safe settings repaired (DMS_POLICY_DRIFT_*).
builder.Services.AddSingleton(sp => Dms.Agent.Core.Policies.PolicyDriftMonitor.ForAgent(sp.GetRequiredService<ApiClient>()));
builder.Services.AddSingleton(sp => new Dms.Agent.Core.Policies.SignedInUsersReporter(sp.GetRequiredService<ApiClient>()));
builder.Services.AddSingleton(sp =>
{
    ILogger usageLogger = sp.GetRequiredService<ILoggerFactory>().CreateLogger("Dms.Agent.Usage");
    return Dms.Agent.Core.Usage.UsageRuntime.CreateDefault(sp.GetRequiredService<ApiClient>(), (message, ex) => usageLogger.LogWarning(ex, "{Message}", message));
});
builder.Services.AddSingleton<StartupRestoreApplier>();
builder.Services.AddSingleton<AgentTamperProtection>();
builder.Services.AddSingleton<BehaviorTelemetryCollector>();
// The worker (and, through it, every service that touches the agent's state directory) is built only after the DMS Freeze engine is ready; see GatedWorker.
builder.Services.AddSingleton<Worker>();
builder.Services.AddHostedService<GatedWorker>();

IHost host = builder.Build();
host.Run();
