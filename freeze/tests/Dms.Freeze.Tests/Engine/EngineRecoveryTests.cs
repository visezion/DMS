using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

public class EngineRecoveryTests
{
    private static async Task<(RecoveryChallengeResult Challenge, string Response)> IssueAsync(TestEngineHost host, string purpose)
    {
        byte[] secret = Convert.FromBase64String((await host.StatusAsync(includeKey: true)).RecoveryKey!.SecretB64);
        RecoveryChallengeResult challenge = host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = purpose });
        RecoveryCodes.TryNormalizeDigits(challenge.Challenge, 9, out string digits);
        return (challenge, RecoveryCodes.ComputeResponse(secret, digits, purpose));
    }

    private static Task<RecoveryRedeemResult> RedeemAsync(TestEngineHost host, RecoveryChallengeResult challenge, string code, RestartRequest? restart = null, string? commandId = null) =>
        host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = code, Restart = restart, CommandId = commandId }, CancellationToken.None);

    [Fact]
    public async Task The_challenge_is_nine_digits_bound_to_a_purpose_and_expires_in_24_hours()
    {
        using var host = await TestEngineHost.CreateAsync();

        RecoveryChallengeResult challenge = host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = RecoveryPurposes.EmergencyRecovery });

        Assert.Matches(@"^\d{3}-\d{3}-\d{3}$", challenge.Challenge);
        Assert.Equal("emergency_recovery", challenge.Purpose);
        Assert.Equal(host.Clock.UtcNow.AddHours(24), challenge.ExpiresAt);
        Assert.True(host.HasEvent("recovery_challenge_issued"));
    }

    [Fact]
    public async Task Thaw_next_restart_thaws_exactly_one_boot_and_then_freezes_again()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.ThawNextRestart);

        RecoveryRedeemResult result = await RedeemAsync(host, challenge, response, new RestartRequest { When = RestartWhen.Now, DelaySeconds = 5 });

        Assert.Equal("thawed_for_1_restart", result.Effect);
        Assert.Equal(RequestedMode.ThawedRestarts, result.RequestedMode);
        Assert.True(result.NextSessionVerified);
        Assert.True(result.Restart.Scheduled);
        Assert.False(host.Uwf.FilterNext);
        Assert.Equal(1, host.Engine.State.ThawRestartsRemaining);

        await host.RebootAsync(); // the thawed boot; the engine re-requests frozen
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);

        await host.RebootAsync();
        Assert.Equal(EffectiveState.Protected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task Unlock_console_returns_a_sixty_minute_session_that_replaces_the_password()
    {
        using var host = await TestEngineHost.CreateAsync();
        string hash = LocalPasswordHasher.CreateHash("s3cret", 100_000);
        await host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = hash }, CancellationToken.None);
        Assert.Throws<FreezeException>(() => host.Engine.AuthorizeInteractive(null, null));

        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);
        RecoveryRedeemResult result = await RedeemAsync(host, challenge, response);

        Assert.Equal("console_unlocked_60_minutes", result.Effect);
        Assert.False(string.IsNullOrEmpty(result.SessionToken));
        Assert.Equal(host.Clock.UtcNow.AddMinutes(60), result.SessionExpiresAt);
        Assert.Null(result.RequestedMode);
        Assert.DoesNotContain(host.Uwf.MutatingCalls, c => c.StartsWith("configure_next", StringComparison.Ordinal));

        host.Engine.AuthorizeInteractive(null, result.SessionToken);
        host.Clock.Advance(TimeSpan.FromMinutes(61));
        Assert.Throws<FreezeException>(() => host.Engine.AuthorizeInteractive(null, result.SessionToken));
    }

    [Fact]
    public async Task A_remembered_redemption_does_not_store_or_replay_the_session_token()
    {
        using var host = await TestEngineHost.CreateAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);

        RecoveryRedeemResult first = await RedeemAsync(host, challenge, response, commandId: "unlock-1");
        Assert.NotNull(first.SessionToken);

        RecoveryRedeemResult replay = await RedeemAsync(host, challenge, response, commandId: "unlock-1");
        Assert.True(replay.Replayed);
        Assert.Null(replay.SessionToken);

        string stateText = string.Join("\n", Directory.GetFiles(host.Layout.StateDirectory).Select(File.ReadAllText));
        Assert.DoesNotContain(first.SessionToken!, stateText);
    }

    [Fact]
    public async Task Emergency_recovery_disables_protection_for_the_next_boot_and_cancels_maintenance()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.EmergencyRecovery);

        RecoveryRedeemResult result = await RedeemAsync(host, challenge, response);

        Assert.Equal(RequestedMode.EmergencyRecovery, result.RequestedMode);
        Assert.Equal("emergency_recovery_protection_disabled_for_next_boot", result.Effect);
        Assert.True(result.NextSessionVerified);
        Assert.False(host.Uwf.FilterNext);
        Assert.Null(host.Engine.State.Maintenance);
        Assert.True(host.Engine.State.EmergencyRecovery);
        Assert.Equal(EventSeverity.Critical, host.AllEvents().Single(e => e.Type == "emergency_recovery_entered").Severity);

        ProtectionReport report = await host.StatusAsync();
        Assert.Equal(RequestedMode.EmergencyRecovery, report.RequestedMode);
        Assert.Equal(RequestedMode.EmergencyRecovery, report.Pending!.Mode);

        await host.RebootAsync();
        Assert.Equal(EffectiveState.Unprotected, (await host.StatusAsync()).EffectiveState);
    }

    [Fact]
    public async Task Emergency_recovery_blocks_maintenance_until_the_device_leaves_it_with_set_mode()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.EmergencyRecovery);
        await RedeemAsync(host, challenge, response);

        await EngineTestExtensions.ThrowsAsync(() => host.BeginMaintenanceAsync(), ErrorCodes.StateConflict);

        await host.SetModeAsync(RequestedMode.Frozen); // the way out
        Assert.False(host.Engine.State.EmergencyRecovery);
        Assert.Equal(RequestedMode.Frozen, host.Engine.State.RequestedMode);
        Assert.True(host.Uwf.FilterNext);
    }

    [Fact]
    public async Task A_refused_effect_does_not_burn_the_single_use_code()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        await host.BeginMaintenanceAsync(60);
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.ThawNextRestart);

        // The device is already thawed for the maintenance session: the effect is refused ...
        await EngineTestExtensions.ThrowsAsync(() => RedeemAsync(host, challenge, response), ErrorCodes.MaintenanceActive);

        // ... and the code still works once the maintenance session is over.
        await host.EndMaintenanceAsync();
        RecoveryRedeemResult result = await RedeemAsync(host, challenge, response);
        Assert.Equal("thawed_for_1_restart", result.Effect);
    }

    [Fact]
    public async Task Without_a_usable_provider_the_code_is_not_spent()
    {
        using var host = await TestEngineHost.CreateAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.EmergencyRecovery);
        host.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.ProbeFailed);

        await Assert.ThrowsAsync<FreezeException>(() => RedeemAsync(host, challenge, response));

        host.Uwf.Capability = new ProviderCapability("uwf", true, ProviderReason.Ok, null, FakeProvider.AllFeatures);
        Assert.Equal(RequestedMode.EmergencyRecovery, (await RedeemAsync(host, challenge, response)).RequestedMode);
    }

    [Fact]
    public async Task A_wrong_code_is_invalid_and_five_wrong_codes_lock_recovery()
    {
        using var host = await TestEngineHost.CreateAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.EmergencyRecovery);

        for (int i = 0; i < 5; i++)
        {
            await EngineTestExtensions.ThrowsAsync(() => RedeemAsync(host, challenge, "0000000000"), ErrorCodes.RecoveryCodeInvalid);
        }

        FreezeException locked = await EngineTestExtensions.ThrowsAsync(() => RedeemAsync(host, challenge, response), ErrorCodes.RecoveryLockedOut);
        Assert.True((int)locked.Details!["retry_after_seconds"]! > 0);
        Assert.True(host.HasEvent("recovery_locked_out"));
        Assert.Equal(5, host.CountEvents("recovery_failed"));
        Assert.Empty(host.Uwf.MutatingCalls);

        host.Clock.Advance(TimeSpan.FromMinutes(16));
        Assert.Equal(RequestedMode.EmergencyRecovery, (await RedeemAsync(host, challenge, response)).RequestedMode);
    }

    [Fact]
    public async Task The_challenge_state_survives_a_service_restart_and_a_used_code_stays_used()
    {
        using var host = await TestEngineHost.CreateAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);
        await RedeemAsync(host, challenge, response);

        await host.RestartServiceAsync();

        await EngineTestExtensions.ThrowsAsync(() => RedeemAsync(host, challenge, response), ErrorCodes.RecoveryCodeInvalid);
    }

    [Fact]
    public async Task Invalid_arguments_are_rejected()
    {
        using var host = await TestEngineHost.CreateAsync();

        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = "wipe" })).Code);
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = "", Code = "" }, CancellationToken.None), ErrorCodes.InvalidRequest);
    }

    [Fact]
    public async Task Setting_the_local_password_validates_the_hash_and_is_idempotent_by_command_id()
    {
        using var host = await TestEngineHost.CreateAsync();
        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = "plaintext" }, CancellationToken.None), ErrorCodes.InvalidRequest);
        Assert.False(host.Engine.IsPasswordConfigured);

        string hash = LocalPasswordHasher.CreateHash("pw", 100_000);
        SetLocalPasswordResult first = await host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = hash, CommandId = "pw-1" }, CancellationToken.None);
        SetLocalPasswordResult second = await host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = hash, CommandId = "pw-1" }, CancellationToken.None);

        Assert.True(first.Configured);
        Assert.True(second.Replayed);
        Assert.True(host.Engine.IsPasswordConfigured);
        host.Engine.AuthorizeInteractive("pw", null);
        Assert.Throws<FreezeException>(() => host.Engine.AuthorizeInteractive("other", null));
        Assert.True(host.HasEvent("local_password_set"));
    }
}
