using Dms.Identity.LogonService;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Config;
using Dms.Identity.LogonService.Grace;
using Dms.Identity.LogonService.Host;
using Dms.Identity.LogonService.Pipe;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

// DmsLogonService: the SYSTEM-only local named pipe between the DMS credential provider and the DMS bridge.
// Install/registration is done by the DMS agent (identity_logon_install job) on LAB PCs; nothing here registers itself.
HostApplicationBuilder builder = Host.CreateApplicationBuilder(args);
builder.Services.AddWindowsService(options => options.ServiceName = "DmsLogonService");

builder.Logging.ClearProviders();
builder.Logging.AddEventLog(settings =>
{
    settings.SourceName = "DmsLogonService";
    settings.LogName = "Application";
});
builder.Logging.SetMinimumLevel(LogLevel.Information);
if (Environment.UserInteractive)
{
    builder.Logging.AddConsole();
}

builder.Services.AddSingleton<ILogonConfigProvider>(sp =>
    new FileConfigProvider(LogonServiceConfig.DefaultPath, sp.GetRequiredService<ILogger<FileConfigProvider>>()));
builder.Services.AddSingleton<IDeviceIdentityProvider, MachineStoreDeviceIdentityProvider>();
builder.Services.AddSingleton<IBridgeClient>(sp =>
    new HttpBridgeClient(sp.GetRequiredService<ILogonConfigProvider>(), sp.GetRequiredService<IDeviceIdentityProvider>()));
builder.Services.AddSingleton<IStatusSink>(_ => new FileStatusSink(FileStatusSink.DefaultPath));
builder.Services.AddSingleton<IOfflineGraceStore>(sp => new FileOfflineGraceStore(
    FileOfflineGraceStore.DefaultPath, new DpapiGraceProtector(), sp.GetRequiredService<ILogger<FileOfflineGraceStore>>()));
builder.Services.AddSingleton<LogonCoordinator>();
builder.Services.AddSingleton(sp => new LogonPipeServer(
    PipeSecurityFactory.PipeName,
    PipeSecurityFactory.CreateSystemOnly,
    sp.GetRequiredService<LogonCoordinator>(),
    sp.GetRequiredService<ILogger<LogonPipeServer>>()));
builder.Services.AddHostedService<LogonPipeWorker>();

await builder.Build().RunAsync();
