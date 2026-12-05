using Dms.Identity.LogonService.Pipe;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService.Host;

public sealed class LogonPipeWorker(LogonPipeServer server, ILogger<LogonPipeWorker> logger) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        logger.LogInformation("DmsLogonService starting; pipe {Pipe}", PipeSecurityFactory.PipeName);
        try
        {
            await server.RunAsync(stoppingToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            // normal shutdown
        }
    }
}
