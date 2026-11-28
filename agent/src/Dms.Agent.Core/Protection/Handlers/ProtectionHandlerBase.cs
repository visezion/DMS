using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Core.Engine;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection.Handlers;

/// <summary>
/// Common behaviour of the protection job handlers (contract section 4): payload parsing errors become <c>invalid_request</c>, engine
/// failures keep their shared error code, every result carries the post-operation <c>protection</c> report, and failures carry
/// <c>error_code</c> and <c>message</c> (never the payload, never a secret).
/// </summary>
public abstract class ProtectionHandlerBase(ProtectionRuntime runtime) : IJobHandler
{
    protected ProtectionRuntime Runtime { get; } = runtime;

    public abstract string JobType { get; }

    /// <summary>
    /// True for handlers whose effect lives in the agent (not in the engine, which remembers <c>command_id</c> itself): a repeated
    /// <c>command_id</c> then returns the original outcome from the durable journal instead of doing the work again (contract section 4, X-03).
    /// </summary>
    protected virtual bool IdempotentByCommandId => false;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string? journaled = null;
        try
        {
            PayloadReader payload = PayloadReader.From(envelope);
            if (IdempotentByCommandId && CommandId(payload) is { } commandId)
            {
                if (Runtime.Journal.Find(JobType, commandId) is { } known)
                {
                    return await ReplayAsync(known, cancellationToken).ConfigureAwait(false);
                }

                journaled = BeginJournal(commandId);
            }

            (string Status, int ExitCode, object? Result) outcome = await HandleAsync(envelope, payload, cancellationToken).ConfigureAwait(false);

            // The outcome is journalled BEFORE the post-operation report is collected (an engine call, or a slow probe): a command that restarts
            // the machine must have its record on disk before the machine goes down.
            FinishJournal(journaled, outcome);
            journaled = null;
            await AttachReportAsync(outcome, cancellationToken).ConfigureAwait(false);
            return outcome;
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw; // the service is stopping: the record stays "running", because the outcome of an interrupted command is unknown
        }
        catch (Exception ex)
        {
            Runtime.Log.Warning($"{JobType} failed: {ex.GetType().Name}");
            ForgetJournal(journaled);
            (string Status, int ExitCode, object? Result) failure = await FailAsync(ex, cancellationToken).ConfigureAwait(false);
            await AttachReportAsync(failure, cancellationToken).ConfigureAwait(false);
            return failure;
        }
    }

    /// <summary>Adds the post-operation <c>protection</c> report to a result (contract section 4), unless the handler supplied its own.</summary>
    private async Task AttachReportAsync((string Status, int ExitCode, object? Result) outcome, CancellationToken cancellationToken)
    {
        if (outcome.Result is Dictionary<string, object?> dictionary)
        {
            await AttachProtectionAsync(dictionary, cancellationToken).ConfigureAwait(false);
        }
    }

    private string? BeginJournal(string commandId)
    {
        try
        {
            Runtime.Journal.Begin(JobType, commandId);
            return commandId;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Without the journal a repeat of this command could run again; the command itself is still valid, so it goes ahead.
            Runtime.Log.Warning($"The command journal could not be written; {JobType} runs without idempotency protection.", ex);
            return null;
        }
    }

    private void FinishJournal(string? commandId, (string Status, int ExitCode, object? Result) outcome)
    {
        if (commandId is null)
        {
            return;
        }

        try
        {
            if (string.Equals(outcome.Status, "success", StringComparison.Ordinal))
            {
                Runtime.Journal.Complete(JobType, commandId, outcome.Status, outcome.ExitCode, outcome.Result);
            }
            else
            {
                Runtime.Journal.Forget(JobType, commandId); // a failed command may be sent again
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            Runtime.Log.Warning($"The command journal could not be updated for {JobType}.", ex);
        }
    }

    private void ForgetJournal(string? commandId)
    {
        if (commandId is null)
        {
            return;
        }

        try
        {
            Runtime.Journal.Forget(JobType, commandId);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            Runtime.Log.Warning($"The command journal could not be updated for {JobType}.", ex);
        }
    }

    /// <summary>The answer to a command id this agent has already seen: the original outcome, or a refusal when the first run was interrupted.</summary>
    private async Task<(string Status, int ExitCode, object? Result)> ReplayAsync(JournalEntry known, CancellationToken cancellationToken)
    {
        if (!string.Equals(known.State, JournalEntry.Succeeded, StringComparison.Ordinal))
        {
            return await FailAsync(
                FreezeErrors.StateConflict,
                "This command was already started by this agent and was interrupted before it reported an outcome, so whether it took effect is unknown. Check the device and send a new command if it is still needed.",
                cancellationToken,
                extra: new Dictionary<string, object?> { ["replayed"] = true }).ConfigureAwait(false);
        }

        Dictionary<string, object?> result = known.Result is { ValueKind: JsonValueKind.Object } stored
            ? JsonSerializer.Deserialize<Dictionary<string, object?>>(stored.GetRawText()) ?? []
            : [];
        result["replayed"] = true;
        await AttachProtectionAsync(result, cancellationToken).ConfigureAwait(false);
        return (known.Status, known.ExitCode, result);
    }

    protected abstract Task<(string Status, int ExitCode, object? Result)> HandleAsync(
        CommandEnvelopeDto envelope, PayloadReader payload, CancellationToken cancellationToken);

    /// <summary>The server's <c>command_id</c> (idempotency key for the engine), when the payload carries one.</summary>
    protected static string? CommandId(PayloadReader payload) =>
        payload.GetString("command_id") is { Length: > 0 } id ? id : null;

    /// <summary>A successful result. The <c>protection</c> report is added by <see cref="ExecuteAsync"/> after the outcome is journalled.</summary>
    protected Task<(string Status, int ExitCode, object? Result)> SuccessAsync(
        Dictionary<string, object?> result, CancellationToken cancellationToken) =>
        Task.FromResult<(string, int, object?)>(("success", 0, result));

    /// <summary>A failed result with <c>error_code</c> and <c>message</c>. The <c>protection</c> report is added by <see cref="ExecuteAsync"/>.</summary>
    protected Task<(string Status, int ExitCode, object? Result)> FailAsync(
        string errorCode,
        string message,
        CancellationToken cancellationToken,
        IReadOnlyDictionary<string, object?>? details = null,
        Dictionary<string, object?>? extra = null)
    {
        Dictionary<string, object?> result = extra ?? new Dictionary<string, object?>();
        result["error_code"] = errorCode;
        result["message"] = message;
        if (details is { Count: > 0 })
        {
            result["error_details"] = JsonSerializer.SerializeToElement(details);
        }

        return Task.FromResult<(string, int, object?)>(("failed", 1, result));
    }

    protected Task<(string Status, int ExitCode, object? Result)> FailAsync(Exception exception, CancellationToken cancellationToken)
    {
        (string code, string message, IReadOnlyDictionary<string, object?>? details, bool restartRequired) = FreezeErrorMapper.Map(exception);
        Dictionary<string, object?>? extra = restartRequired ? new Dictionary<string, object?> { ["restart_required"] = true } : null;
        return FailAsync(code, message, cancellationToken, details, extra);
    }

    protected async Task AttachProtectionAsync(Dictionary<string, object?> result, CancellationToken cancellationToken)
    {
        if (!result.ContainsKey("protection"))
        {
            await Runtime.Reports.AttachAsync(result, cancellationToken).ConfigureAwait(false);
        }
    }

    /// <summary>Marks a result that the engine answered from its replay cache (a repeated <c>command_id</c>).</summary>
    protected static void MarkReplay(Dictionary<string, object?> result, MutationResult engineResult)
    {
        if (engineResult.Replayed == true)
        {
            result["replayed"] = true;
        }
    }

    protected static string? Truncate(string? text, int maxLength) =>
        text is null || text.Length <= maxLength ? text : text[..maxLength];
}
