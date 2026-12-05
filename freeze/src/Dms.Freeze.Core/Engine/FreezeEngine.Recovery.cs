using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Security;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Offline recovery codes (contract section 7)
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Shows a challenge for a purpose. The 10 digit response is computed by the server from its copy of the secret.</summary>
    public RecoveryChallengeResult RecoveryChallenge(RecoveryChallengeRequest request)
    {
        EnsureInitialised();
        RequireOperational();
        IssuedChallenge issued = _recovery.IssueChallenge(request.Purpose);
        return new RecoveryChallengeResult { Challenge = issued.Challenge, Purpose = issued.Purpose, ExpiresAt = issued.ExpiresAt };
    }

    /// <summary>
    /// Verifies a response and applies the purpose: <c>thaw_next_restart</c> (thawed for exactly one restart, then frozen again),
    /// <c>unlock_console_60m</c> (a 60 minute console session replacing the local password) or <c>emergency_recovery</c>
    /// (protection disabled for the next boot, mode <c>emergency_recovery</c>). The code is single use. Everything that can be checked
    /// is checked BEFORE the code is spent, so a refused effect does not burn it.
    /// </summary>
    public Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        if (string.IsNullOrWhiteSpace(request.Challenge) || string.IsNullOrWhiteSpace(request.Code))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "challenge and code are required.");
        }

        RestartRequest restart = ValidateRestart(request.Restart);

        return ExecuteAsync("recovery_redeem", request.CommandId, false, async context =>
        {
            EngineState working = context.State;
            string? purpose = _recovery.PeekPurpose(request.Challenge);

            IProtectionProvider? provider = null;
            ProtectionConfiguration? configuration = null;
            if (purpose is RecoveryPurposes.ThawNextRestart or RecoveryPurposes.EmergencyRecovery)
            {
                if (purpose == RecoveryPurposes.ThawNextRestart && working.RequestedMode == RequestedMode.Maintenance)
                {
                    throw new FreezeException(ErrorCodes.MaintenanceActive, "A maintenance session is active; the device is already thawed for it.");
                }

                configuration = working.Configuration ?? await DefaultConfigurationAsync(cancellationToken).ConfigureAwait(false);
                ProviderSelection selection = await _selector.SelectAsync(configuration.Provider, cancellationToken).ConfigureAwait(false);
                provider = selection.RequireProvider();
            }

            // The record that this code was used (and the lockout counter) must survive a restart, or the code could be replayed.
            await RequireDurableStateAsync(working, cancellationToken).ConfigureAwait(false);

            RedeemedCode redeemed = _recovery.Redeem(request.Challenge, request.Code);

            var outcome = new RestartOutcome { Requested = restart.When };
            var result = new RecoveryRedeemResult { Purpose = redeemed.Purpose, Restart = outcome };

            switch (redeemed.Purpose)
            {
                case RecoveryPurposes.ThawNextRestart:
                    {
                        ProviderState verified = await ApplyModeAsync(provider!, RequestedMode.ThawedRestarts, configuration!, working, ensureExclusions: false, cancellationToken, thawRestarts: 1)
                            .ConfigureAwait(false);
                        working.RequestedMode = RequestedMode.ThawedRestarts;
                        working.ThawRestartsRemaining = 1;
                        working.EmergencyRecovery = false;
                        working.Configuration ??= configuration;
                        result.Effect = "thawed_for_1_restart";
                        result.RequestedMode = RequestedMode.ThawedRestarts;
                        result.NextSessionVerified = true;
                        result.RestartRequired = ProviderStateAnalysis.RestartRequired(verified) == true;
                        Emit("mode_requested", EventSeverity.Warning, new Dictionary<string, object?>
                        {
                            ["to"] = "thawed_restarts",
                            ["restarts"] = 1,
                            ["reason"] = "recovery code: thaw_next_restart",
                        });
                        QueueRestart(context, restart, "recovery", "recovery: thaw for the next restart", outcome);
                        break;
                    }

                case RecoveryPurposes.UnlockConsole60m:
                    {
                        (string token, DateTimeOffset expires) = _auth.CreateConsoleSession();
                        result.Effect = "console_unlocked_60_minutes";
                        result.SessionToken = token;
                        result.SessionExpiresAt = expires;
                        break;
                    }

                case RecoveryPurposes.EmergencyRecovery:
                    {
                        ProviderState verified = await ApplyModeAsync(provider!, RequestedMode.EmergencyRecovery, configuration!, working, ensureExclusions: false, cancellationToken)
                            .ConfigureAwait(false);
                        if (working.Maintenance is { } session)
                        {
                            Emit("maintenance_ended", EventSeverity.Warning, new Dictionary<string, object?>
                            {
                                ["maintenance_id"] = session.Id,
                                ["outcome"] = "cancelled",
                                ["reason"] = "emergency recovery",
                            });
                            working.Maintenance = null;
                        }

                        working.RequestedMode = RequestedMode.EmergencyRecovery;
                        working.EmergencyRecovery = true;
                        working.ThawRestartsRemaining = null;
                        working.Configuration ??= configuration;
                        result.Effect = "emergency_recovery_protection_disabled_for_next_boot";
                        result.RequestedMode = RequestedMode.EmergencyRecovery;
                        result.NextSessionVerified = true;
                        result.RestartRequired = ProviderStateAnalysis.RestartRequired(verified) == true;
                        Emit("emergency_recovery_entered", EventSeverity.Critical, new Dictionary<string, object?>
                        {
                            ["note"] = "protection is disabled for the next boot; leave this mode with set_mode",
                        });
                        QueueRestart(context, restart, "recovery", "emergency recovery", outcome);
                        break;
                    }

                default:
                    throw new FreezeException(ErrorCodes.InternalError, $"Unhandled recovery purpose '{redeemed.Purpose}'.");
            }

            return result;
        }, cancellationToken);
    }
}
