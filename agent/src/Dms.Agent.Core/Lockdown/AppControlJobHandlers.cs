using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Lockdown;

/// <summary>The one production <see cref="AppControlRule"/> shared by the policy rule and the app_control jobs (they serialise on its gate).</summary>
public static class AppControlRuleHolder
{
    private static readonly Lazy<AppControlRule> Shared = new(() => AppControlRule.CreateDefault());

    public static AppControlRule Instance => Shared.Value;
}

/// <summary>
/// <c>app_control_revert_to_audit</c>: the kill switch. Like every job it only runs when the command signature, device id, expiry and replay checks of the
/// job processor passed. Needs no approval (it is the safe direction). Payload: <c>{ "reason": "..." }</c>.
/// </summary>
public sealed class AppControlRevertToAuditHandler(AppControlRule rule) : IJobHandler
{
    public string JobType => "app_control_revert_to_audit";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string? reason = envelope.Payload.TryGetValue("reason", out var r) ? r?.ToString() : null;
        AppControlRuleResult result = await rule.RevertToAuditAsync(reason, cancellationToken).ConfigureAwait(false);
        return Wrap(result);
    }

    internal static (string, int, object?) Wrap(AppControlRuleResult result)
        => (result.Compliant ? "success" : "failed", result.Compliant ? 0 : 1, new { message = result.Message, details = result.Extra });
}

/// <summary><c>app_control_remove</c>: removes the DMS App Control policies (rollback). No approval needed. Payload: <c>{ "reason": "..." }</c>.</summary>
public sealed class AppControlRemoveHandler(AppControlRule rule) : IJobHandler
{
    public string JobType => "app_control_remove";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
        => AppControlRevertToAuditHandler.Wrap(await rule.RemoveAsync(cancellationToken).ConfigureAwait(false));
}

/// <summary><c>app_control_report</c>: the lockdown report on demand. Payload: <c>{ "top": 10, "window_hours": 24 }</c> (bounded: top 1..25, window 1..336 h).</summary>
public sealed class AppControlReportHandler(AppControlRule rule) : IJobHandler
{
    public string JobType => "app_control_report";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        int top = Read(envelope, "top", CodeIntegrityEventSummarizer.DefaultTop);
        int window = Read(envelope, "window_hours", 24);
        Dictionary<string, object?> report = await rule.BuildReportAsync(top, window, cancellationToken).ConfigureAwait(false);
        return ("success", 0, report);
    }

    private static int Read(CommandEnvelopeDto envelope, string name, int fallback)
    {
        if (envelope.Payload.TryGetValue(name, out var value) && value is not null)
        {
            if (value is JsonElement je && je.ValueKind == JsonValueKind.Number && je.TryGetInt32(out int n))
            {
                return n;
            }

            if (int.TryParse(value.ToString(), out int parsed))
            {
                return parsed;
            }
        }

        return fallback;
    }
}
