using Dms.Agent.Core.Protection;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace Dms.Agent.Service;

/// <summary>
/// Starts the <see cref="Worker"/> only after the DMS Freeze engine is ready. The engine's service reports "started" before it has attached its state
/// space and switched its state junctions, and the agent's state directory can be one of them, so nothing of the agent that opens or creates files
/// (the worker and everything it needs, which the container builds on first use) is constructed before the wait is over. The wait runs after
/// <c>StartAsync</c> has returned, so the agent's own connect to the service control manager is never delayed (no 7009 for the agent).
/// </summary>
public sealed class GatedWorker(IServiceProvider services, ILogger<GatedWorker> logger) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        await Task.Yield();
        Worker? worker = null;
        try
        {
            var gate = new EngineReadyGate(new WindowsEngineServiceControl(), message => logger.LogWarning("{Message}", message));
            EngineReadyOutcome outcome = await gate.WaitAsync(stoppingToken);
            if (outcome.Result == "ready")
            {
                logger.LogInformation("The DMS Freeze engine is ready (waited {Seconds:F0} s).", outcome.Waited.TotalSeconds);
            }

            worker = services.GetRequiredService<Worker>();
            await worker.StartAsync(stoppingToken);
            if (worker.ExecuteTask is { } running)
            {
                await running;
            }
        }
        catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
        {
            // Stopping.
        }
        finally
        {
            if (worker is not null)
            {
                await worker.StopAsync(CancellationToken.None);
            }
        }
    }
}
