using Dms.Freeze.Core.Engine;
using Dms.Freeze.Service.Pipe;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace Dms.Freeze.Service.Hosting;

/// <summary>
/// The service body: initialise the engine, reconcile the boot (record the boot, verify the provider against the requested mode,
/// finish a thaw-N countdown, enforce an overdue maintenance deadline), open the local API pipe and run the background jobs until
/// the service stops. The pipe opens only after the engine is ready, so a request never meets a half initialised engine, and a
/// pipe that cannot be opened (another server owns the name) never stops the background jobs.
/// </summary>
internal sealed class EngineWorker : BackgroundService
{
    private static readonly TimeSpan PipeRetryDelay = TimeSpan.FromSeconds(10);

    private readonly FreezeEngine _engine;
    private readonly PipeServer _pipe;
    private readonly ServiceLoops _loops;
    private readonly IHostApplicationLifetime _lifetime;
    private readonly ILogger<EngineWorker> _logger;

    public EngineWorker(FreezeEngine engine, PipeServer pipe, ServiceLoops loops, IHostApplicationLifetime lifetime, ILogger<EngineWorker> logger)
    {
        _engine = engine;
        _pipe = pipe;
        _loops = loops;
        _lifetime = lifetime;
        _logger = logger;
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        try
        {
            await _engine.InitializeAsync(stoppingToken).ConfigureAwait(false);
            _logger.LogInformation("DMS Freeze engine {Version} initialised (install id {InstallId}, operating mode {Mode}).",
                _engine.Version, _engine.State.InstallId, _engine.State.OperatingMode);
        }
        catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
        {
            return;
        }
        catch (Exception ex)
        {
            // Without state the engine cannot do anything safe. Exit non-zero so the service manager applies its recovery actions.
            _logger.LogCritical(ex, "The engine could not initialise; the service is stopping.");
            Environment.ExitCode = 1;
            _lifetime.StopApplication();
            return;
        }

        try
        {
            ReconcileResult reconcile = await _engine.ReconcileBootAsync(stoppingToken).ConfigureAwait(false);
            _logger.LogInformation(
                "Boot reconciliation finished: new boot {NewBoot} (boot count {BootCount}), thaw restarts decremented {Decremented}, "
                + "re-frozen {Refrozen}, maintenance deadline enforced {Deadline}, drift corrected {Drift}, skipped {Skipped}.",
                reconcile.NewBoot, reconcile.BootCount, reconcile.ThawRestartsDecremented, reconcile.RefrozenAfterThawRestarts,
                reconcile.MaintenanceDeadlineEnforced, reconcile.DriftCorrected, reconcile.Skipped);
        }
        catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
        {
            return;
        }
        catch (Exception ex)
        {
            // The status operation reports whatever the provider could not confirm; the service keeps running.
            _logger.LogError(ex, "Boot reconciliation failed; the engine continues with the state it has.");
        }

        Task pipeTask = KeepPipeOpenAsync(stoppingToken);
        try
        {
            await _loops.RunAsync(stoppingToken).ConfigureAwait(false);
        }
        finally
        {
            await pipeTask.ConfigureAwait(false);
        }
    }

    private async Task KeepPipeOpenAsync(CancellationToken stoppingToken)
    {
        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                _pipe.Start();
                break;
            }
            catch (IOException ex)
            {
                _logger.LogError(ex, "The local API pipe could not be opened; trying again in {Seconds} seconds.", (int)PipeRetryDelay.TotalSeconds);
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                _logger.LogError(ex, "The local API pipe failed to start; trying again in {Seconds} seconds.", (int)PipeRetryDelay.TotalSeconds);
            }

            try
            {
                await Task.Delay(PipeRetryDelay, stoppingToken).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                return;
            }
        }

        try
        {
            await Task.Delay(Timeout.Infinite, stoppingToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            // Stopping.
        }

        await _pipe.StopAsync().ConfigureAwait(false);
    }

    public override async Task StopAsync(CancellationToken cancellationToken)
    {
        await base.StopAsync(cancellationToken).ConfigureAwait(false);
        _logger.LogInformation("DMS Freeze engine stopped.");
    }
}
