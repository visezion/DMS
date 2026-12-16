using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Engine;

/// <summary>
/// Contract amendments C-2/C-5: with the write filter active in THIS session the engine's four directories must be excluded in this
/// session; otherwise the report says so (state_not_durable, critical), recovery codes are refused (state_conflict) and the
/// exclusions are queued for the next boot.
/// </summary>
public class StateDurabilityEvaluationTests
{
    private static readonly string[] Directories = [@"C:\ProgramData\DMS\Freeze\state", @"C:\ProgramData\DMS\Freeze\events", @"C:\ProgramData\DMS\Freeze\logs", @"C:\ProgramData\DMS\Freeze\secrets"];

    private static ProviderState State(bool? filterCurrent, bool? volumeProtected, IReadOnlyList<string>? filesCurrent, ProbeOutcome outcome = ProbeOutcome.Ok) => new()
    {
        ProviderId = "uwf",
        Outcome = outcome,
        FilterCurrent = filterCurrent,
        Volumes = [new VolumeProviderState("C:", volumeProtected, volumeProtected)],
        Exclusions = new ExclusionProviderState { FilesCurrent = filesCurrent },
    };

    [Fact]
    public void An_unreadable_state_is_not_confirmed()
    {
        Assert.Null(StateDurability.Evaluate(null, Directories).Durable);
        Assert.Null(StateDurability.Evaluate(ProviderState.Failure("uwf", "boom"), Directories).Durable);
    }

    [Fact]
    public void With_the_filter_off_in_this_session_nothing_can_revert()
    {
        StateDurabilityResult result = StateDurability.Evaluate(State(false, false, []), Directories);
        Assert.True(result.Durable);
        Assert.Empty(result.NotExcluded);
    }

    [Fact]
    public void An_unknown_filter_state_is_not_confirmed()
    {
        Assert.Null(StateDurability.Evaluate(State(null, true, Directories), Directories).Durable);
    }

    [Fact]
    public void Durable_when_every_directory_is_excluded_in_the_current_session()
    {
        Assert.True(StateDurability.Evaluate(State(true, true, Directories), Directories).Durable);
    }

    [Fact]
    public void An_excluded_parent_covers_the_directories_below_it()
    {
        Assert.True(StateDurability.Evaluate(State(true, true, [@"C:\ProgramData\DMS\Freeze"]), Directories).Durable);
        Assert.True(StateDurability.Evaluate(State(true, true, [@"c:\programdata\dms\FREEZE"]), Directories).Durable);
    }

    [Fact]
    public void One_missing_directory_makes_it_not_durable_and_names_it()
    {
        StateDurabilityResult result = StateDurability.Evaluate(
            State(true, true, [Directories[0], Directories[1], Directories[2]]), Directories);

        Assert.False(result.Durable);
        Assert.Equal(new[] { Directories[3] }, result.NotExcluded);
        Assert.Contains("secrets", result.Detail);
    }

    [Fact]
    public void Excluded_only_for_the_next_session_is_not_good_enough()
    {
        // FilesCurrent empty: the exclusion exists only in the next session's list.
        StateDurabilityResult result = StateDurability.Evaluate(State(true, true, []), Directories);
        Assert.False(result.Durable);
        Assert.Equal(4, result.NotExcluded.Count);
    }

    [Fact]
    public void A_volume_that_is_not_write_protected_does_not_matter()
    {
        Assert.True(StateDurability.Evaluate(State(true, false, []), Directories).Durable);
    }

    [Fact]
    public void An_unreadable_exclusion_list_on_a_protected_volume_is_not_confirmed()
    {
        Assert.Null(StateDurability.Evaluate(State(true, true, null), Directories).Durable);
        Assert.Null(StateDurability.Evaluate(State(true, null, Directories), Directories).Durable);
    }

    [Fact]
    public void A_confirmed_problem_wins_over_an_unknown_one()
    {
        var state = new ProviderState
        {
            ProviderId = "uwf",
            Outcome = ProbeOutcome.Ok,
            FilterCurrent = true,
            Volumes = [new VolumeProviderState("C:", true, true), new VolumeProviderState("D:", null, null)],
            Exclusions = new ExclusionProviderState { FilesCurrent = [] },
        };

        Assert.False(StateDurability.Evaluate(state, [@"C:\a", @"D:\b"]).Durable);
    }
}

public class EngineDurabilityTests
{
    /// <summary>Protected in this session, engine directories NOT excluded in it (the situation right after installing on a protected device).</summary>
    private static async Task<TestEngineHost> NonDurableHostAsync()
    {
        TestEngineHost host = await TestEngineHost.CreateAsync();
        host.Uwf.FilterCurrent = true;
        host.Uwf.FilterNext = true;
        host.Uwf.Protect(host.LayoutDrive, current: true, next: true);
        host.Uwf.FilesCurrent.Clear();
        host.Uwf.FilesNext.Clear();
        return host;
    }

    private static async Task<(RecoveryChallengeResult Challenge, string Response)> IssueAsync(TestEngineHost host, string purpose)
    {
        byte[] secret = Convert.FromBase64String((await host.StatusAsync(includeKey: true)).RecoveryKey!.SecretB64);
        RecoveryChallengeResult challenge = host.Engine.RecoveryChallenge(new RecoveryChallengeRequest { Purpose = purpose });
        RecoveryCodes.TryNormalizeDigits(challenge.Challenge, 9, out string digits);
        return (challenge, RecoveryCodes.ComputeResponse(secret, digits, purpose));
    }

    [Fact]
    public async Task The_report_carries_a_critical_state_not_durable_error()
    {
        using TestEngineHost host = await NonDurableHostAsync();

        ProtectionReport report = await host.StatusAsync();

        ReportError error = report.Errors.Single(e => e.Code == "state_not_durable");
        Assert.Equal(EventSeverity.Critical, error.Severity);
        Assert.Contains("secrets", error.Message);
        Assert.Contains("next boot", error.Message);
    }

    [Fact]
    public async Task No_error_when_the_engine_directories_are_excluded_in_this_session()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync(); // exclusions are now part of the current session

        ProtectionReport report = await host.StatusAsync();

        Assert.DoesNotContain(report.Errors, e => e.Code == "state_not_durable");
        Assert.Equal(EffectiveState.Protected, report.EffectiveState);
    }

    [Fact]
    public async Task No_error_when_the_filter_is_off_in_this_session()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.ConfigureAsync(RequestedMode.Frozen); // only the next session is protected

        Assert.DoesNotContain((await host.StatusAsync()).Errors, e => e.Code == "state_not_durable");
    }

    [Fact]
    public async Task A_current_exclusion_list_that_cannot_be_read_is_a_warning()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        host.Uwf.ExclusionsUnknown = true;

        ReportError error = (await host.StatusAsync()).Errors.Single(e => e.Code == "state_not_durable");

        Assert.Equal(EventSeverity.Warning, error.Severity);
        Assert.Contains("cannot be confirmed", error.Message);
    }

    [Fact]
    public async Task Recovery_codes_are_refused_with_state_conflict_while_the_state_is_not_durable()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None),
            ErrorCodes.StateConflict);

        Assert.Contains("replayed", ex.Message);
        Assert.Contains("restart", ex.Message);
        Assert.Equal(false, ex.Details!["durable"]);
        Assert.False(host.HasEvent("recovery_redeemed")); // the code was not spent
    }

    [Theory]
    [InlineData(RecoveryPurposes.ThawNextRestart)]
    [InlineData(RecoveryPurposes.UnlockConsole60m)]
    [InlineData(RecoveryPurposes.EmergencyRecovery)]
    public async Task Every_recovery_purpose_is_refused_while_not_durable(string purpose)
    {
        using TestEngineHost host = await NonDurableHostAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, purpose);

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None),
            ErrorCodes.StateConflict);
    }

    [Fact]
    public async Task The_refused_code_is_not_burnt_and_works_after_the_restart_that_activates_the_exclusions()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);

        await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None),
            ErrorCodes.StateConflict);

        // The refusal queued the exclusions for the next boot ...
        foreach (string directory in host.Layout.PersistentDirectories)
        {
            Assert.Contains(host.Uwf.FilesNext, p => string.Equals(p, directory, StringComparison.OrdinalIgnoreCase));
        }

        // ... which the restart activates. The same code now works.
        await host.RebootAsync();
        RecoveryRedeemResult result = await host.Engine.RecoveryRedeemAsync(
            new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None);
        Assert.Equal("console_unlocked_60_minutes", result.Effect);
    }

    [Fact]
    public async Task A_wrong_code_while_not_durable_does_not_count_against_the_lockout()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        (RecoveryChallengeResult challenge, _) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);

        for (int i = 0; i < 6; i++)
        {
            await EngineTestExtensions.ThrowsAsync(
                () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = "0000000000" }, CancellationToken.None),
                ErrorCodes.StateConflict);
        }

        Assert.Equal(0, host.CountEvents("recovery_failed"));
    }

    [Fact]
    public async Task An_unconfirmable_state_also_refuses_recovery()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);
        host.Uwf.ExclusionsUnknown = true;

        FreezeException ex = await EngineTestExtensions.ThrowsAsync(
            () => host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None),
            ErrorCodes.StateConflict);

        Assert.Null(ex.Details!["durable"]);
    }

    [Fact]
    public async Task A_device_without_any_write_filter_provider_can_still_redeem_a_console_unlock()
    {
        using var host = await TestEngineHost.CreateAsync(h =>
        {
            h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
        });
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);

        RecoveryRedeemResult result = await host.Engine.RecoveryRedeemAsync(
            new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None);

        Assert.Equal("console_unlocked_60_minutes", result.Effect);
    }

    [Fact]
    public async Task Verification_queues_the_missing_exclusions_for_the_next_boot_and_says_so()
    {
        using TestEngineHost host = await NonDurableHostAsync();

        bool changed = await host.Engine.VerifyStateAsync(CancellationToken.None);

        Assert.True(changed);
        foreach (string directory in host.Layout.PersistentDirectories)
        {
            Assert.Contains(host.Uwf.FilesNext, p => string.Equals(p, directory, StringComparison.OrdinalIgnoreCase));
        }

        Assert.Empty(host.Uwf.FilesCurrent); // exclusions only take effect at the next boot
        Assert.Equal(EventSeverity.Critical, host.AllEvents().Single(e => e.Type == "state_not_durable").Severity);
        Assert.True(host.HasEvent("engine_exclusions_queued"));
        Assert.Contains(host.Engine.State.ManagedFileExclusions, p => p.EndsWith("secrets", StringComparison.OrdinalIgnoreCase));

        // Still reported until the restart, then resolved.
        Assert.Contains((await host.StatusAsync()).Errors, e => e.Code == "state_not_durable");
        await host.RebootAsync();
        Assert.DoesNotContain((await host.StatusAsync()).Errors, e => e.Code == "state_not_durable");
    }

    [Fact]
    public async Task A_missing_engine_directory_is_created_before_it_is_excluded()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        string secrets = host.Layout.SecretsDirectory;
        Directory.Delete(secrets, recursive: true);

        await host.Engine.VerifyStateAsync(CancellationToken.None);

        Assert.True(Directory.Exists(secrets));
        Assert.Contains(host.FileSystem.CreatedDirectories, d => string.Equals(d, secrets, StringComparison.OrdinalIgnoreCase));
        int created = host.Uwf.Calls.FindIndex(c => c.StartsWith("add_exclusions", StringComparison.Ordinal));
        Assert.True(created >= 0);
    }

    [Fact]
    public async Task Nothing_is_queued_when_the_exclusions_are_already_in_the_next_session_list()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        await host.Engine.VerifyStateAsync(CancellationToken.None);
        int adds = host.Uwf.Calls.Count(c => c.StartsWith("add_exclusions", StringComparison.Ordinal));

        await host.Engine.VerifyStateAsync(CancellationToken.None);

        Assert.Equal(adds, host.Uwf.Calls.Count(c => c.StartsWith("add_exclusions", StringComparison.Ordinal)));
    }

    [Fact]
    public async Task Boot_reconciliation_does_the_same_check_even_for_an_engine_that_never_had_a_mode()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        Assert.Null(host.Engine.State.RequestedMode);

        await host.Engine.ReconcileBootAsync(CancellationToken.None);

        Assert.Contains(host.Uwf.FilesNext, p => p.EndsWith("state", StringComparison.OrdinalIgnoreCase));
        Assert.True(host.HasEvent("state_not_durable"));
    }

    [Fact]
    public async Task State_writes_are_committed_while_not_durable_and_only_when_a_file_changed()
    {
        using TestEngineHost host = await NonDurableHostAsync();

        await host.SetModeAsync(RequestedMode.Thawed);
        int firstRound = host.Uwf.Calls.Count(c => c.StartsWith("commit_file", StringComparison.Ordinal));
        Assert.True(firstRound > 0);
        Assert.Contains(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal) && c.Contains("state."));

        // Nothing changed: nothing is committed again.
        host.Uwf.Calls.Clear();
        await host.Engine.AckEventsAsync(new AckEventsRequest { Ids = [Guid.NewGuid().ToString()] }, CancellationToken.None);
        Assert.DoesNotContain(host.Uwf.Calls, c => c.Contains("state."));
    }

    [Fact]
    public async Task Files_the_provider_keeps_durable_without_a_commit_are_never_committed()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        host.Uwf.PersistsEngineData = _ => true; // the vhdx provider: the state directories are junctions into the host volume

        await host.SetModeAsync(RequestedMode.Thawed);

        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal));
        Assert.False(host.HasEvent("state_commit_failed"));
    }

    [Fact]
    public async Task Only_the_paths_the_provider_does_not_keep_durable_are_committed()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        host.Uwf.PersistsEngineData = path => path.Contains("state.", StringComparison.OrdinalIgnoreCase);

        await host.SetModeAsync(RequestedMode.Thawed);

        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal) && c.Contains("state."));
    }

    [Fact]
    public async Task Failing_commits_of_several_files_make_one_warning_not_one_per_file()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        host.Uwf.Intercept = call => call == "commit_file" ? ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, "committing a file out of a differencing child is not supported") : null;

        await host.SetModeAsync(RequestedMode.Thawed);
        await host.SetModeAsync(RequestedMode.Frozen);

        Assert.Equal(1, host.CountEvents("state_commit_failed"));
    }

    [Fact]
    public async Task A_failed_password_attempt_is_committed_while_not_durable_so_the_lockout_cannot_be_rebooted_away()
    {
        using TestEngineHost host = await NonDurableHostAsync();
        await host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("s3cret", 100_000) }, CancellationToken.None);
        host.Uwf.Calls.Clear();

        await Assert.ThrowsAsync<FreezeException>(() => host.Engine.AuthorizeInteractiveAsync("wrong", null, CancellationToken.None));

        Assert.Contains(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal) && c.Contains("local-auth"));
    }

    [Fact]
    public async Task Redeeming_is_possible_and_commits_nothing_when_the_directories_are_durable()
    {
        using var host = await TestEngineHost.CreateAsync();
        await host.FreezeAndRebootAsync();
        (RecoveryChallengeResult challenge, string response) = await IssueAsync(host, RecoveryPurposes.UnlockConsole60m);
        host.Uwf.Calls.Clear();

        await host.Engine.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = response }, CancellationToken.None);

        Assert.DoesNotContain(host.Uwf.Calls, c => c.StartsWith("commit_file", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Diagnostics_flag_the_problem_as_a_failing_check()
    {
        using TestEngineHost host = await NonDurableHostAsync();

        DiagnosticsResult diagnostics = await host.Engine.DiagnosticsAsync(new DiagnosticsRequest(), CancellationToken.None);

        PreflightCheck check = diagnostics.Preflight.Single(c => c.Check == "state_durability");
        Assert.Equal("fail", check.Status);
        Assert.Contains("recovery codes are refused", check.Detail);
    }
}
