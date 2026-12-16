using System.Diagnostics;
using System.Reflection;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Recovery;
using Dms.Freeze.Core.Providers.Stub;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Uwf;
using Dms.Freeze.Service.Logging;
using Dms.Freeze.Service.Pipe;
using Dms.Freeze.Service.Platform;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;
using Microsoft.Extensions.Logging.EventLog;

namespace Dms.Freeze.Service.Hosting;

/// <summary>The one place where the real Windows implementations are wired together.</summary>
internal static class ServiceComposition
{
    public const string ServiceName = "DmsFreeze";
    public const string DisplayName = "DMS Freeze Engine";

    /// <summary>The Windows Event Log source. It is registered by the installer; the service only WRITES to it when it exists.</summary>
    public const string EventSourceName = "DMS Freeze";

    /// <summary>The product version without build metadata, for example <c>0.1.0</c>.</summary>
    public static string Version { get; } = ReadVersion();

    private static string ReadVersion()
    {
        string? informational = typeof(ServiceComposition).Assembly.GetCustomAttribute<AssemblyInformationalVersionAttribute>()?.InformationalVersion;
        if (string.IsNullOrWhiteSpace(informational))
        {
            return "0.0.0";
        }

        int plus = informational.IndexOf('+', StringComparison.Ordinal);
        return plus > 0 ? informational[..plus] : informational;
    }

    /// <summary>Registers the engine, the pipe server, the background jobs and logging (file log, plus the event log when its source exists).</summary>
    /// <param name="services">The service collection of the host.</param>
    /// <param name="logging">The host's logging builder (its default providers are replaced).</param>
    /// <param name="interactive">Also log to the console (a foreground run, not the service).</param>
    /// <param name="dataRoot">TEST ONLY: use this directory instead of <c>C:\ProgramData\DMS\Freeze</c>. The service passes <c>null</c>.</param>
    /// <param name="pipeName">TEST ONLY: use this pipe name instead of <c>dms-freeze-v1</c>. The service passes <c>null</c>.</param>
    internal static void AddFreezeEngine(this IServiceCollection services, ILoggingBuilder logging, bool interactive, string? dataRoot = null, string? pipeName = null)
    {
        var platform = new WindowsPlatform();
        EngineLayout layout = dataRoot is null ? EngineLayout.Production(platform) : new EngineLayout(dataRoot);

        // The real thing restricts the data directory to SYSTEM and Administrators. A test directory must stay usable by the test user.
        IFileSecurity security = dataRoot is null ? new WindowsFileSecurity() : new NullFileSecurity();

        // The slow start-up work (state space, vhdx state junctions, data directories) is NOT done here: this runs while the host is built, before
        // the process connects to the service control manager. It runs as the first step of the EngineWorker (see EngineBootstrap), and the log file
        // stays closed (lines are held in memory) until it has finished.
        // The service manager reports RUNNING before that work is done, so DependOnService no longer orders the agent after it: the agent waits for the
        // ready signal (Global\DmsFreezeReady, set by EngineBootstrap) or the pipe before it opens files under its own state directory.
        var fileLog = new FileLoggerProvider(layout.LogsDirectory, deferFileWrites: true);
        var bootstrap = new EngineBootstrap(platform, layout, security, productionRoot: dataRoot is null, fileLog, readySignal: dataRoot is null ? () => EngineReadySignal.Create() : null);
        logging.ClearProviders();
        logging.SetMinimumLevel(LogLevel.Information);
        logging.AddProvider(fileLog);
        if (interactive)
        {
            logging.AddSimpleConsole(options => options.SingleLine = true);
        }

        if (EventSourceExists())
        {
            logging.AddEventLog(new EventLogSettings { SourceName = EventSourceName, LogName = "Application" });
            logging.AddFilter<EventLogLoggerProvider>(level => level >= LogLevel.Warning);
        }

        services.AddSingleton(fileLog);
        services.AddSingleton<IPlatform>(platform);
        services.AddSingleton(layout);
        services.AddSingleton<ServiceTimings>();
        services.AddSingleton(bootstrap);
        services.AddSingleton(sp =>
        {
            BootstrapResult boot = bootstrap.Get();
            return CreateEngine(platform, layout, fileLog, security, boot.Native, boot.StateSpace);
        });
        services.AddSingleton(sp =>
        {
            ILogger requestLogger = sp.GetRequiredService<ILoggerFactory>().CreateLogger("Requests");
            return new OpDispatcher(
                sp.GetRequiredService<FreezeEngine>(),
                options: null,
                requestLog: entry => LogRequest(requestLogger, entry),
                unexpectedError: (message, error) => requestLogger.LogError(error, "{Message}", message));
        });
        services.AddSingleton<ICallerVerifier>(new WindowsCallerVerifier());
        services.AddSingleton(sp => new PipeServer(
            pipeName is null ? new PipeServerOptions() : new PipeServerOptions { PipeName = pipeName },
            sp.GetRequiredService<OpDispatcher>(),
            sp.GetRequiredService<ICallerVerifier>(),
            sp.GetRequiredService<ILoggerFactory>().CreateLogger("PipeServer")));
        services.AddSingleton(sp => new ServiceLoops(
            sp.GetRequiredService<FreezeEngine>(),
            SystemClock.Instance,
            sp.GetRequiredService<ServiceTimings>(),
            sp.GetRequiredService<ILoggerFactory>().CreateLogger("Jobs")));
        services.AddSingleton<IEngineLifecycle>(sp => new EngineLifecycle(bootstrap, () => sp.GetRequiredService<FreezeEngine>()));
        services.AddSingleton<IPipeHost>(sp => new LazyPipeHost(() => sp.GetRequiredService<PipeServer>()));
        services.AddSingleton<IJobRunner>(sp => new LazyJobRunner(() => sp.GetRequiredService<ServiceLoops>()));
        services.AddHostedService<EngineWorker>();
    }

    /// <summary>The native provider. Production gets the persistent area services; a test data root gets the plain Phase 5 provider (no file or virtual disk work).</summary>
    internal static NativeProtectionProvider CreateNativeProvider(IPlatform platform, EngineLayout layout, IFileSecurity security, bool productionRoot)
    {
        var runner = new SystemProcessRunner();
        var registry = new WindowsRegistryAccess();
        var fileSystem = new WindowsFileSystem();
        string driverDirectory = Path.Combine(AppContext.BaseDirectory, "driver");
        return productionRoot
            ? NativeProtectionProvider.CreateDefault(registry, platform, runner, fileSystem, driverDirectory, security, layout.Root)
            : new NativeProtectionProvider(registry, platform, new WindowsNativeDriverClient(), new WindowsVolumeDeviceAccess(), runner, fileSystem, driverDirectory);
    }

    /// <summary>Switches the vhdx provider's state junctions before anything opens a file.</summary>
    internal static void BootstrapVhdxStateLinks(IPlatform platform, EngineLayout layout)
    {
        try
        {
            var runner = new SystemProcessRunner();
            var registry = new WindowsRegistryAccess();
            var systemInfo = new WindowsSystemInfo(registry, runner, platform);
            VhdxProtectionProvider.CreateDefault(runner, registry, platform, systemInfo, null, layout.Root)
                .Manager.BootstrapStateLinksAsync(CancellationToken.None).GetAwaiter().GetResult();
        }
        catch (Exception ex)
        {
            Trace.TraceWarning("DMS Freeze: the vhdx state links could not be bootstrapped: " + ex.Message);
        }
    }

    /// <summary>
    /// Attaches the state space and finishes a pending state migration. A pending migration is finished only while the system volume is NOT frozen
    /// in this session: a junction made in a frozen session would be reverted at the restart and leave the old directories next to newer data.
    /// </summary>
    internal static StateSpaceInfo BootstrapStateSpace(NativeProtectionProvider native)
    {
        StateSpaceManager? manager = native.StateSpace;
        if (manager is null)
        {
            return StateSpaceInfo.None;
        }

        try
        {
            StateSpaceInfo info = Task.Run(async () =>
            {
                bool frozen = await native.IsSystemVolumeProtectedNowAsync(CancellationToken.None).ConfigureAwait(false);
                return await manager.BootstrapAsync(CancellationToken.None, allowMigration: !frozen).ConfigureAwait(false);
            }).GetAwaiter().GetResult();
            native.SetStateSpaceInfo(info);
            if (info.IsUnavailable)
            {
                Trace.TraceError("DMS Freeze: the state space is unavailable: " + info.Detail);
            }

            return info;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            var failed = new StateSpaceInfo(StateSpaceInfo.Unavailable, manager.ConfiguredPath, manager.MountPath, null, ex.Message, manager.MigrationPending);
            native.SetStateSpaceInfo(failed);
            Trace.TraceError("DMS Freeze: the state space could not be attached: " + ex.Message);
            return failed;
        }
    }

    internal static FreezeEngine CreateEngine(
        IPlatform platform, EngineLayout layout, FileLoggerProvider log, IFileSecurity security, NativeProtectionProvider native, StateSpaceInfo stateSpace)
    {
        var runner = new SystemProcessRunner();
        var registry = new WindowsRegistryAccess();
        var fileSystem = new WindowsFileSystem();
        var systemInfo = new WindowsSystemInfo(registry, runner, platform);
        var restartExecutor = new ShutdownRestartExecutor(runner, platform);
        // The vhdx provider (explicit only, never in auto). A test data root gets the inert stub: no PowerShell, bcdedit or VirtDisk work.
        IProtectionProvider vhdx = string.Equals(layout.Root, Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze"), StringComparison.OrdinalIgnoreCase)
            ? VhdxProtectionProvider.CreateDefault(runner, registry, platform, systemInfo, restartExecutor, layout.Root, log: message => log.CreateLogger("Vhdx").LogInformation("{Message}", message))
            : new StubProtectionProvider(ProviderCatalog.Vhdx);
        // The recovery provider (re-image from a customer-built WinPE, experimental, never in auto). Same rule: a test data root gets the inert stub.
        IProtectionProvider recovery = string.Equals(layout.Root, Path.Combine(platform.ProgramDataDirectory, "DMS", "Freeze"), StringComparison.OrdinalIgnoreCase)
            ? RecoveryProtectionProvider.CreateDefault(runner, registry, platform, systemInfo, Version)
            : new StubProtectionProvider(ProviderCatalog.Recovery);

        return new FreezeEngine(new EngineDependencies
        {
            Clock = SystemClock.Instance,
            ProcessRunner = runner,
            Registry = registry,
            FileSystem = fileSystem,
            Platform = platform,
            SystemInfo = systemInfo,
            Providers =
            [
                new UwfProtectionProvider(runner, registry, platform, fileSystem),
                native,
                vhdx,
                recovery,
            ],
            Layout = layout,
            SecretProtector = new DpapiSecretProtector(),
            FileSecurity = security,
            RestartExecutor = restartExecutor,
            Sessions = new WtsSessionEnumerator(),
            Version = Version,
            StateSpace = stateSpace,
            LogTail = log.Tail,
        });
    }

    /// <summary>Routine read-only calls are not worth a log line; changes and refusals are.</summary>
    internal static void LogRequest(ILogger logger, RequestLogEntry entry)
    {
        bool routine = entry.Ok && entry.Op is EngineOps.Hello or EngineOps.GetStatus or EngineOps.GetEvents or EngineOps.Diagnostics or EngineOps.RecoveryChallenge;
        if (routine)
        {
            return;
        }

        LogLevel level = entry.Ok ? LogLevel.Information : LogLevel.Warning;
        logger.Log(
            level,
            "{Op} by {Caller} ({Kind}) -> {Result} in {Milliseconds} ms (request {Id})",
            entry.Op ?? "(unknown)",
            entry.Caller,
            entry.CallerKind,
            entry.Ok ? "ok" : entry.ErrorCode,
            (int)entry.Duration.TotalMilliseconds,
            entry.Id ?? "(none)");
    }

    private static bool EventSourceExists()
    {
        try
        {
            return EventLog.SourceExists(EventSourceName);
        }
        catch (Exception)
        {
            // No permission to look, or no event log service: the file log is enough.
            return false;
        }
    }
}
