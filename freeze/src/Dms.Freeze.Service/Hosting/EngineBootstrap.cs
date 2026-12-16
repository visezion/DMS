using System.Diagnostics;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Service.Logging;
using Dms.Freeze.Service.Platform;

namespace Dms.Freeze.Service.Hosting;

/// <summary>What the slow start-up work produced: the native provider and the state space it attached.</summary>
internal sealed record BootstrapResult(NativeProtectionProvider Native, StateSpaceInfo StateSpace);

/// <summary>
/// The slow part of the start-up (attach the state space, switch the vhdx state junctions, prepare the data directories, open the log file).
/// It used to run while the host was being built, before the process connected to the service control manager; on a busy first boot
/// that took longer than the 30/45 seconds the SCM allows (events 7009 and 7000, the service stayed stopped). Now the host builds at once,
/// the service reports started, and the first thing the <see cref="EngineWorker"/> does is run this. It runs once; every caller gets the same result.
/// </summary>
internal sealed class EngineBootstrap
{
    private readonly IPlatform _platform;
    private readonly EngineLayout _layout;
    private readonly IFileSecurity _security;
    private readonly bool _productionRoot;
    private readonly FileLoggerProvider _fileLog;
    private readonly Lazy<BootstrapResult> _result;
    private readonly Func<EventWaitHandle?>? _readySignal;
    private EventWaitHandle? _ready;

    public EngineBootstrap(IPlatform platform, EngineLayout layout, IFileSecurity security, bool productionRoot, FileLoggerProvider fileLog, Func<EventWaitHandle?>? readySignal = null)
    {
        _readySignal = readySignal;
        _platform = platform;
        _layout = layout;
        _security = security;
        _productionRoot = productionRoot;
        _fileLog = fileLog;
        _result = new Lazy<BootstrapResult>(Run, LazyThreadSafetyMode.ExecutionAndPublication);
    }

    /// <summary>Whether the work has finished.</summary>
    public bool IsDone => _result.IsValueCreated;

    /// <summary>Runs the work (blocking) the first time, returns the result afterwards.</summary>
    public BootstrapResult Get() => _result.Value;

    private void SignalReady()
    {
        try
        {
            _ready = _readySignal?.Invoke();
            _ready?.Set();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            Trace.TraceWarning("DMS Freeze: the ready signal could not be published: " + ex.Message);
        }
    }

    private BootstrapResult Run()
    {
        try
        {
            return RunCore();
        }
        catch (Exception ex)
        {
            // The worker logs the failure (critical) right after this; that line must reach the file, so the log is opened now. Nothing here switches a junction any more
            // (the attach step has already failed or finished), so creating the log directory cannot be in its way. Never throws.
            Trace.TraceError("DMS Freeze: the start-up bootstrap failed: " + ex.Message);
            _fileLog.OpenFile();
            throw;
        }
    }

    private BootstrapResult RunCore()
    {
        // FIRST THING, before the log directory or any state is touched: attach the state space (PHASE6_DESIGN.md section 5). On a natively
        // protected system volume the engine's and the agent's state directories are junctions into it; without it they lead nowhere.
        NativeProtectionProvider native = ServiceComposition.CreateNativeProvider(_platform, _layout, _security, _productionRoot);
        StateSpaceInfo stateSpace = ServiceComposition.BootstrapStateSpace(native);

        // The vhdx provider's state junctions (engine and agent state on the host volume) are switched here, before anything opens a file, and only in
        // a session whose writes persist (thawed or the baseline). Never throws; the provider reports what is not durable.
        if (_productionRoot)
        {
            ServiceComposition.BootstrapVhdxStateLinks(_platform, _layout);
        }

        // The log directory is one of the engine's protected directories; creating the layout first gives it the right ACL.
        try
        {
            _layout.EnsureCreated(_security);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The engine reports this again, with detail, when it initialises.
            Trace.TraceError("DMS Freeze: the data directory could not be prepared: " + ex.Message);
        }

        // Only now may the log file exist: the lines logged until here were held in memory.
        _fileLog.OpenFile();

        // The agent (which depends on this service) waits for this before it touches its state directory.
        SignalReady();
        return new BootstrapResult(native, stateSpace);
    }
}
