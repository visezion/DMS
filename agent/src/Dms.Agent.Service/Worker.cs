using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Telemetry;
using Dms.Agent.Core.Transport;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;
using System.Text;

namespace Dms.Agent.Service;

public sealed class Worker(
    ILogger<Worker> logger,
    ApiClient apiClient,
    JobProcessor jobProcessor,
    AutonomousRemediationLoop remediationLoop,
    Dms.Agent.Core.Policies.PolicyDriftMonitor policyDriftMonitor,
    Dms.Agent.Core.Policies.SignedInUsersReporter signedInUsersReporter,
    StartupRestoreApplier startupRestoreApplier,
    AgentTamperProtection tamperProtection,
    BehaviorTelemetryCollector behaviorTelemetryCollector,
    Dms.Agent.Core.Usage.UsageRuntime usageRuntime) : BackgroundService
{
    private static readonly string ProgramDataDir = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
    private static readonly string DiagnosticsDir = Path.Combine(ProgramDataDir, "DMS", "Diagnostics");
    private static readonly string LastSuccessPath = Path.Combine(DiagnosticsDir, "last-success.txt");
    private static readonly string LastErrorPath = Path.Combine(DiagnosticsDir, "last-error.txt");
    private static readonly string LastSealErrorPath = Path.Combine(DiagnosticsDir, "last-seal-error.txt");
    private static readonly string LastHeartbeatPath = Path.Combine(DiagnosticsDir, "last-heartbeat.txt");
    private static readonly string CommunicationStatePath = Path.Combine(DiagnosticsDir, "communication-state.json");
    private readonly BehaviorEventSpool _behaviorEventSpool = new();
    private readonly AgentSeal _seal = AgentSeal.ForMachine(AgentBootstrapConfiguration.Load());
    private bool _sealLogged;

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        Directory.CreateDirectory(DiagnosticsDir);
        if (!CommandEnvelopeVerifier.PayloadHashEnforced)
        {
            logger.LogCritical("{Variable}=true: command payload-hash enforcement is DISABLED. This is a lab-only setting; remove it on production devices.", CommandEnvelopeVerifier.UnhashedPayloadOptOutVariable);
        }

        try
        {
            ReportUnexplainedGap();
            var tamperResult = await tamperProtection.ApplyStartupHardeningAsync(stoppingToken);
            if ((bool?) tamperResult.GetValueOrDefault("enabled") == true)
            {
                logger.LogInformation("Tamper protection startup hardening applied.");
                ReportIntegrityFindings(tamperResult);
            }

            var restoreResult = await startupRestoreApplier.ApplyPendingAsync(stoppingToken);
            if ((bool?) restoreResult.GetValueOrDefault("applied") == true)
            {
                logger.LogInformation("Startup restore manifest applied before check-in.");
            }
            else if ((string?) restoreResult.GetValueOrDefault("error") is { Length: > 0 } restoreError)
            {
                logger.LogWarning("Startup restore manifest apply result: {Error}", restoreError);
            }

            if (restoreResult.GetValueOrDefault("refused") is int refusedManifests and > 0)
            {
                logger.LogError("Refused {Count} startup restore manifest(s): unsigned, tampered, expired or not bound to this device. Nothing was executed.", refusedManifests);
            }
        }
        catch (Exception ex)
        {
            logger.LogError(ex, "Startup restore manifest apply failed");
        }

        // The first check-in collects inventory and telemetry for minutes; the dashboard must not show the session from before the restart meanwhile.
        try
        {
            using var startupBudget = CancellationTokenSource.CreateLinkedTokenSource(stoppingToken);
            startupBudget.CancelAfter(TimeSpan.FromSeconds(90));
            if (!IsSealedAndWaiting(out _) && await apiClient.SendStartupProtectionReportAsync(startupBudget.Token))
            {
                logger.LogInformation("Startup protection report sent.");
            }
        }
        catch (Exception ex) when (ex is not OperationCanceledException || !stoppingToken.IsCancellationRequested)
        {
            logger.LogWarning(ex, "The startup protection report was not sent; the first check-in carries it.");
        }

        int consecutiveFailureCount = 0;
        while (!stoppingToken.IsCancellationRequested)
        {
            // A sealed agent in a golden image does nothing until sysprep has given the PC a new identity: no check-in, no remediation, no telemetry.
            if (IsSealedAndWaiting(out string sealDetail))
            {
                if (!_sealLogged)
                {
                    logger.LogInformation("The agent is sealed for a golden image: {Detail}", sealDetail);
                    _sealLogged = true;
                }

                Directory.CreateDirectory(DiagnosticsDir);
                WriteCommunicationState("sealed", 0, 0, sealDetail);
                WriteDiagnosticsFile(LastHeartbeatPath, $"utc={DateTimeOffset.UtcNow:O}");
                await Task.Delay(TimeSpan.FromSeconds(60), stoppingToken);
                continue;
            }

            // Program usage (minutes and launches per program, reported hourly): started once the agent is not sealed. It never stops the service.
            try
            {
                usageRuntime.Start(stoppingToken);
            }
            catch (Exception usageEx)
            {
                logger.LogWarning(usageEx, "The program usage meter could not be started.");
            }

            bool cycleSucceeded = false;
            try
            {
                // A maintenance run that was interrupted by a restart continues in the background, with or without the server.
                try
                {
                    jobProcessor.ResumePendingMaintenance(stoppingToken);
                }
                catch (Exception ex)
                {
                    // A state file that cannot be read right now must not cost this cycle its check-in.
                    logger.LogWarning(ex, "A pending maintenance run could not be resumed; it is looked at again at the next cycle.");
                }

                bool completed = false;
                Exception? lastException = null;

                for (int attempt = 1; attempt <= 3 && !stoppingToken.IsCancellationRequested; attempt++)
                {
                    try
                    {
                        var remediation = await remediationLoop.RunOnceAsync(stoppingToken);
                        if ((string?) remediation.GetValueOrDefault("skipped") == "refused_unsigned_or_invalid")
                        {
                            logger.LogError("Autonomous remediation rules refused: {Error}", remediation.GetValueOrDefault("error"));
                        }
                        if ((bool?) remediation.GetValueOrDefault("enabled") == true && (int?) remediation.GetValueOrDefault("executed") > 0)
                        {
                            logger.LogInformation("Autonomous remediation executed {Count} action(s).", remediation["executed"]);
                        }

                        var checkin = await apiClient.CheckinAsync(stoppingToken);
                        DateTimeOffset? verificationNowUtc = checkin.ServerTime == default
                            ? null
                            : checkin.ServerTime.ToUniversalTime();
                        await jobProcessor.ProcessAsync(checkin.Commands, stoppingToken, verificationNowUtc);
                        int replayed = await jobProcessor.FlushOutboxAsync(stoppingToken);
                        await RunPolicyDriftCheckAsync(stoppingToken);
                        await ReportSignedInUsersAsync(stoppingToken);
                        if (replayed > 0)
                        {
                            logger.LogInformation("Replayed {Count} queued job result(s) from the offline outbox.", replayed);
                        }
                        if (_seal.PendingExists)
                        {
                            // agent_seal: its result was sent with the identity it removes now.
                            SealOutcome sealOutcome;
                            try
                            {
                                sealOutcome = _seal.ApplyPending();
                            }
                            catch (Exception sealEx) when (sealEx is not OperationCanceledException)
                            {
                                sealOutcome = new SealOutcome(false, "The seal failed: " + sealEx.Message, 0, [sealEx.GetType().Name]);
                            }

                            logger.Log(sealOutcome.Ok ? LogLevel.Information : LogLevel.Error, "Seal for a golden image: {Detail}", sealOutcome.Detail);
                            if (!sealOutcome.Ok)
                            {
                                // The result already said "sealed": the operator finds the real outcome here (no token is written, the detail has none).
                                WriteDiagnosticsFile(LastSealErrorPath, $"utc={DateTimeOffset.UtcNow:O}{Environment.NewLine}detail={sealOutcome.Detail}{Environment.NewLine}not_removed={string.Join("; ", sealOutcome.Failed)}");
                            }
                            else
                            {
                                try
                                {
                                    File.Delete(LastSealErrorPath);
                                }
                                catch (Exception)
                                {
                                    // A stale file only.
                                }
                            }

                            break;
                        }

                        try
                        {
                            var behaviorEvents = await behaviorTelemetryCollector.CollectAsync(stoppingToken);
                            if (behaviorEvents.Count > 0)
                            {
                                _behaviorEventSpool.Enqueue(behaviorEvents);
                                logger.LogInformation("Queued {Count} behavior telemetry event(s) for upload.", behaviorEvents.Count);
                            }

                            int flushed = await _behaviorEventSpool.FlushAsync(apiClient, stoppingToken);
                            if (flushed > 0)
                            {
                                logger.LogInformation("Uploaded {Count} spooled behavior telemetry event(s).", flushed);
                            }
                        }
                        catch (Exception telemetryEx)
                        {
                            logger.LogWarning(telemetryEx, "Behavior telemetry upload failed");
                        }

                        ReportUpdateHealth();
                        completed = true;
                        cycleSucceeded = true;
                        consecutiveFailureCount = 0;
                        WriteDiagnosticsFile(LastSuccessPath, $"utc={DateTimeOffset.UtcNow:O}{Environment.NewLine}attempt={attempt}");
                        WriteCommunicationState("online", attempt, consecutiveFailureCount, null);
                        break;
                    }
                    catch (Exception ex)
                    {
                        lastException = ex;
                        logger.LogWarning(ex, "Agent check-in attempt {Attempt} failed", attempt);
                        WriteCommunicationState("degraded", attempt, consecutiveFailureCount + 1, ex.Message);
                        if (attempt < 3) {
                            await Task.Delay(ResolveAttemptRetryDelay(attempt), stoppingToken);
                        }
                    }
                }

                if (!completed && lastException is not null)
                {
                    throw lastException;
                }
            }
            catch (Exception ex)
            {
                consecutiveFailureCount++;
                logger.LogError(ex, "Agent loop failed");
                var message = new StringBuilder()
                    .AppendLine($"utc={DateTimeOffset.UtcNow:O}")
                    .AppendLine($"type={ex.GetType().FullName}")
                    .AppendLine($"message={ex.Message}")
                    .AppendLine($"stack={ex.StackTrace}")
                    .ToString();
                WriteDiagnosticsFile(LastErrorPath, message);
                WriteCommunicationState("offline", 3, consecutiveFailureCount, ex.Message);
            }
            finally
            {
                WriteDiagnosticsFile(LastHeartbeatPath, $"utc={DateTimeOffset.UtcNow:O}");
            }

            int delaySeconds = cycleSucceeded
                ? ResolveCheckinIntervalSeconds()
                : ResolveRecoveryDelaySeconds(consecutiveFailureCount);
            await Task.Delay(TimeSpan.FromSeconds(delaySeconds), stoppingToken);
        }
    }

    /// <summary>
    /// A local administrator can stop the service; the realistic control is to notice. When the agent starts and the last heartbeat is much older
    /// than a check-in interval, a <c>agent_gap</c> security event goes to the server with the next check-in (the server also alerts on missed check-ins).
    /// </summary>
    /// <summary>Checks the applied DMS policies again (its own interval). A failure never costs the cycle its check-in.</summary>
    private async Task RunPolicyDriftCheckAsync(CancellationToken stoppingToken)
    {
        try
        {
            var drift = await policyDriftMonitor.RunOnceAsync(stoppingToken);
            if (drift.GetValueOrDefault("repaired_rules") is int repaired and > 0)
            {
                logger.LogWarning("Policy drift: {Repaired} setting(s) were changed on this device and set back to the DMS policy.", repaired);
            }
            if (drift.GetValueOrDefault("refused") is int refused and > 0)
            {
                logger.LogError("Policy drift check refused {Count} stored policy file(s): unsigned, tampered, expired or not for this device. They are not enforced.", refused);
            }
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            logger.LogWarning(ex, "The policy drift check failed; it runs again at its next interval.");
        }
    }

    /// <summary>Sends the signed-in domain accounts when they changed (per-person policies). A failure never costs the cycle its check-in.</summary>
    private async Task ReportSignedInUsersAsync(CancellationToken stoppingToken)
    {
        try
        {
            await signedInUsersReporter.RunOnceAsync(stoppingToken);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            logger.LogDebug(ex, "Reporting the signed-in accounts failed; it is retried at the next cycle.");
        }
    }

    private void ReportUnexplainedGap()
    {
        try
        {
            DateTimeOffset? last = File.Exists(LastHeartbeatPath) ? new DateTimeOffset(File.GetLastWriteTimeUtc(LastHeartbeatPath), TimeSpan.Zero) : null;
            TimeSpan? gap = HeartbeatGapDetector.Evaluate(last, DateTimeOffset.UtcNow, ResolveCheckinIntervalSeconds());
            if (gap is { } value)
            {
                AgentSecurityContext.Current.Events.Record("agent_gap", $"The agent was not running for about {(int)value.TotalMinutes} minute(s) (stopped, killed or the computer was off).");
                logger.LogWarning("The agent was not running for about {Minutes} minute(s).", (int)value.TotalMinutes);
            }
        }
        catch (Exception ex)
        {
            logger.LogDebug(ex, "The heartbeat gap could not be evaluated.");
        }
    }

    private void ReportIntegrityFindings(Dictionary<string, object?> tamperResult)
    {
        try
        {
            if (tamperResult.GetValueOrDefault("integrity") is Dictionary<string, object?> integrity
                && string.Equals(integrity.GetValueOrDefault("status") as string, "tamper_detected", StringComparison.Ordinal))
            {
                AgentSecurityContext.Current.Events.Record("integrity_tamper_detected", $"{integrity.GetValueOrDefault("mismatch_count")} program file(s) differ from the integrity manifest and could not be repaired.");
            }
            else if (tamperResult.GetValueOrDefault("integrity") is Dictionary<string, object?> repaired
                && string.Equals(repaired.GetValueOrDefault("status") as string, "repaired", StringComparison.Ordinal))
            {
                AgentSecurityContext.Current.Events.Record("integrity_repaired", $"{repaired.GetValueOrDefault("mismatch_count")} program file(s) differed from the integrity manifest and were restored.");
            }
        }
        catch (Exception ex)
        {
            logger.LogDebug(ex, "The integrity findings could not be recorded.");
        }
    }

    /// <summary>After a successful check-in the (new) version tells a pending updater that it is alive; the outcome of a finished update becomes a security event.</summary>
    private void ReportUpdateHealth()
    {
        try
        {
            var state = new AgentUpdateState(Path.Combine(ProgramDataDir, "DMS", "Updates"));
            state.MarkHealthyIfPending(typeof(Worker).Assembly.GetName().Version?.ToString() ?? "unknown");
            if (state.CollectOutcome() is { } outcome)
            {
                AgentSecurityContext.Current.Events.Record($"agent_update_{outcome.Status}", outcome.Detail);
                logger.LogInformation("Agent update finished: {Status} {Detail}", outcome.Status, outcome.Detail);
            }
        }
        catch (Exception ex)
        {
            logger.LogDebug(ex, "The update state could not be evaluated.");
        }
    }

    private static int ResolveCheckinIntervalSeconds()
    {
        return AgentBootstrapConfiguration.Load().CheckinIntervalSeconds;
    }

    private static TimeSpan ResolveAttemptRetryDelay(int attempt)
    {
        int seconds = Math.Min(15, 3 * Math.Max(1, attempt));
        return TimeSpan.FromSeconds(seconds);
    }

    private static int ResolveRecoveryDelaySeconds(int consecutiveFailureCount)
    {
        int normalized = Math.Max(1, consecutiveFailureCount);
        return Math.Min(60, 5 * normalized);
    }

    private bool IsSealedAndWaiting(out string detail)
    {
        try
        {
            SealStatus status = _seal.Status();
            detail = status.Detail;
            return status.Sealed && !status.GateOpen;
        }
        catch (Exception ex)
        {
            detail = ex.Message;
            return false;
        }
    }

    private static void WriteCommunicationState(string state, int attempt, int consecutiveFailures, string? lastError)
    {
        string payload = $$"""
        {
          "utc": "{{DateTimeOffset.UtcNow:O}}",
          "state": "{{state}}",
          "attempt": {{attempt}},
          "consecutive_failures": {{consecutiveFailures}},
          "checkin_interval_seconds": {{ResolveCheckinIntervalSeconds()}},
          "last_error": {{System.Text.Json.JsonSerializer.Serialize(lastError)}}
        }
        """;
        WriteDiagnosticsFile(CommunicationStatePath, payload);
    }

    private static void WriteDiagnosticsFile(string path, string content)
    {
        try
        {
            // Diagnostics files are readable by operators: whatever ends up in them passes the secret redactor first (the engine's
            // recovery key must never be written to disk).
            File.WriteAllText(path, ProtectionLogRedactor.Sanitize(content));
        }
        catch
        {
            // Ignore diagnostics write failures.
        }
    }
}
