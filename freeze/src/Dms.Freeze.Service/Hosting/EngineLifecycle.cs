using Dms.Freeze.Core.Engine;
using Dms.Freeze.Service.Pipe;

namespace Dms.Freeze.Service.Hosting;

/// <summary>The engine start-up steps the <see cref="EngineWorker"/> runs, in order. An interface so tests can use slow or failing fakes.</summary>
internal interface IEngineLifecycle
{
    /// <summary>The slow preparation (state space, junctions, data directories). Runs before <see cref="InitializeAsync"/>.</summary>
    Task PrepareAsync(CancellationToken cancellationToken);

    /// <summary>Loads the state and makes the engine ready. A failure stops the service with a non-zero exit code.</summary>
    Task InitializeAsync(CancellationToken cancellationToken);

    /// <summary>Records the boot, verifies the provider, prepares the next clean child and so on.</summary>
    Task<ReconcileResult> ReconcileBootAsync(CancellationToken cancellationToken);

    /// <summary>One log line that describes the initialised engine.</summary>
    string Describe();
}

/// <summary>The local API pipe, as the worker sees it.</summary>
internal interface IPipeHost
{
    void Start();

    Task StopAsync();
}

/// <summary>The background jobs, as the worker sees them.</summary>
internal interface IJobRunner
{
    Task RunAsync(CancellationToken cancellationToken);
}

/// <summary>The real engine. Nothing is built until <see cref="PrepareAsync"/> runs, so the host starts without waiting for it.</summary>
internal sealed class EngineLifecycle : IEngineLifecycle
{
    private readonly EngineBootstrap _bootstrap;
    private readonly Func<FreezeEngine> _engine;

    public EngineLifecycle(EngineBootstrap bootstrap, Func<FreezeEngine> engine)
    {
        _bootstrap = bootstrap;
        _engine = engine;
    }

    public Task PrepareAsync(CancellationToken cancellationToken) => Task.Run(
        () =>
        {
            _bootstrap.Get();
            _ = _engine();
        },
        cancellationToken);

    public Task InitializeAsync(CancellationToken cancellationToken) => _engine().InitializeAsync(cancellationToken);

    public Task<ReconcileResult> ReconcileBootAsync(CancellationToken cancellationToken) => _engine().ReconcileBootAsync(cancellationToken);

    public string Describe()
    {
        FreezeEngine engine = _engine();
        return $"DMS Freeze engine {engine.Version} initialised (install id {engine.State.InstallId}, operating mode {engine.State.OperatingMode}).";
    }
}

internal sealed class LazyPipeHost : IPipeHost
{
    private readonly Func<PipeServer> _pipe;

    public LazyPipeHost(Func<PipeServer> pipe) => _pipe = pipe;

    public void Start() => _pipe().Start();

    public Task StopAsync() => _pipe().StopAsync();
}

internal sealed class LazyJobRunner : IJobRunner
{
    private readonly Func<ServiceLoops> _loops;

    public LazyJobRunner(Func<ServiceLoops> loops) => _loops = loops;

    public Task RunAsync(CancellationToken cancellationToken) => _loops().RunAsync(cancellationToken);
}
