using System.Diagnostics;
using System.Reflection;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;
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

        // The log directory is one of the engine's protected directories; creating the layout first gives it the right ACL.
        try
        {
            layout.EnsureCreated(security);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The engine reports this again, with detail, when it initialises.
            Trace.TraceError("DMS Freeze: the data directory could not be prepared: " + ex.Message);
        }

        var fileLog = new FileLoggerProvider(layout.LogsDirectory);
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
        services.AddSingleton(sp => CreateEngine(platform, layout, fileLog, security));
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
        services.AddHostedService<EngineWorker>();
    }

    internal static FreezeEngine CreateEngine(IPlatform platform, EngineLayout layout, FileLoggerProvider log, IFileSecurity security)
    {
        var runner = new SystemProcessRunner();
        var registry = new WindowsRegistryAccess();
        var fileSystem = new WindowsFileSystem();
        var systemInfo = new WindowsSystemInfo(registry, runner, platform);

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
                NativeProtectionProvider.CreateDefault(registry, platform, runner, fileSystem, Path.Combine(AppContext.BaseDirectory, "driver")),
            ],
            Layout = layout,
            SecretProtector = new DpapiSecretProtector(),
            FileSecurity = security,
            RestartExecutor = new ShutdownRestartExecutor(runner, platform),
            Sessions = new WtsSessionEnumerator(),
            Version = Version,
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
