using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Printing;

/// <summary>
/// <c>print_sync</c>: the desired printers and PaperCut client settings of this PC (see docs/strategy/PRINTING.md). The payload is validated
/// as a whole first (one bad entry changes nothing); the valid signed command is stored so the state is re-applied at service start.
/// </summary>
public sealed class PrintSyncHandler(PrintReconciler reconciler, PrintLedger ledger) : ISignedCommandJobHandler
{
    public const string Type = "print_sync";

    public string JobType => Type;

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken) =>
        Task.FromResult<(string, int, object?)>(("failed", 1, new Dictionary<string, object?>
        {
            ["error_code"] = "unsigned",
            ["message"] = "print_sync can only run from a signed command.",
        }));

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteSignedAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        PrintPayload payload;
        try
        {
            payload = PrintPayload.Parse(PayloadReader.From(command.Envelope));
        }
        catch (PayloadException ex)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["error_code"] = "invalid_payload", ["message"] = ex.Message });
        }

        try
        {
            PrintSyncOutcome outcome = (await reconciler.ReconcileExclusiveAsync(() =>
            {
                try
                {
                    ledger.WriteDesired(command);
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    // Not fatal: the printers are still applied now; only the boot-time re-apply is lost until the next sync.
                }

                return payload;
            }, cancellationToken).ConfigureAwait(false))!;
            return ("success", 0, outcome.ToResult());
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["error_code"] = "platform_failed", ["message"] = ex.Message.Length <= 500 ? ex.Message : ex.Message[..500] });
        }
    }
}
