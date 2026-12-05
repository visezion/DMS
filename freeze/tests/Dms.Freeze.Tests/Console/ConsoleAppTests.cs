using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Console;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Security;
using Xunit;

namespace Dms.Freeze.Tests.Cli;

internal sealed class Cli
{
    public Cli(RecordingClient? client = null, FakeConsoleIo? io = null)
    {
        Client = client ?? new RecordingClient();
        Io = io ?? new FakeConsoleIo();
        App = new Dms.Freeze.Console.ConsoleApp(Io, options =>
        {
            Credentials.Add((options.Password, options.RecoveryToken));
            return Client;
        });
    }

    public RecordingClient Client { get; }

    public FakeConsoleIo Io { get; }

    public Dms.Freeze.Console.ConsoleApp App { get; }

    /// <summary>The (password, recovery token) of every client the console created.</summary>
    public List<(string? Password, string? Token)> Credentials { get; } = new();

    public Task<int> RunAsync(params string[] args) => App.RunAsync(args, CancellationToken.None);
}

public class ConsoleUsageTests
{
    [Fact]
    public async Task Without_arguments_the_usage_goes_to_standard_error_and_the_exit_code_says_wrong_usage()
    {
        var cli = new Cli();

        int code = await cli.RunAsync();

        Assert.Equal(ExitCodes.Usage, code);
        Assert.Contains("Usage: dmsfreeze <command>", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Empty(cli.Io.Output);
        Assert.Empty(cli.Client.Calls);
    }

    [Theory]
    [InlineData("help")]
    [InlineData("--help")]
    [InlineData("-h")]
    [InlineData("/?")]
    public async Task Help_goes_to_standard_output(string argument)
    {
        var cli = new Cli();

        int code = await cli.RunAsync(argument);

        Assert.Equal(ExitCodes.Success, code);
        Assert.Contains("freeze-next", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Exit codes", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Every_documented_command_appears_in_the_general_help()
    {
        var cli = new Cli();
        await cli.RunAsync("help");

        foreach (string command in new[] { "status", "freeze", "thaw", "thaw-restarts", "freeze-next", "thaw-next", "maintenance", "restart", "diagnostics", "events", "recovery challenge", "recovery redeem", "password set", "hello" })
        {
            Assert.Contains(command, cli.Io.Output, StringComparison.Ordinal);
        }
    }

    [Fact]
    public async Task The_general_help_says_that_every_command_that_talks_to_the_engine_needs_an_elevated_prompt()
    {
        var cli = new Cli();
        await cli.RunAsync("help");

        // One line of text, whatever the line breaks of the help are.
        string help = string.Join(' ', cli.Io.Output.Split((char[]?)null, StringSplitOptions.RemoveEmptyEntries));

        // The engine pipe is closed to a prompt that is not elevated, so even the read-only commands stop with exit code 5 ...
        Assert.Contains("Every command that talks to the engine needs an elevated administrator prompt", help, StringComparison.Ordinal);
        Assert.Contains("even status, hello, diagnostics, events and 'recovery challenge' fail with exit code 5", help, StringComparison.Ordinal);
        Assert.Contains("Only help and version work without one", help, StringComparison.Ordinal);
        Assert.DoesNotContain("Everything except status", help, StringComparison.Ordinal);

        // ... and what the password is for: the commands that change the machine, except the one that carries its own proof.
        Assert.Contains("freeze, thaw, thaw-restarts, freeze-next, thaw-next, maintenance, restart and password set change the machine", help, StringComparison.Ordinal);
        Assert.Contains("When a local console password is configured they ask for it", help, StringComparison.Ordinal);
        Assert.Contains("'recovery redeem' changes the machine too, but its response code is its own proof, so it never asks for the password", help, StringComparison.Ordinal);
        Assert.Contains("5 not elevated", help, StringComparison.Ordinal);
    }

    [Theory]
    [InlineData("status")]
    [InlineData("freeze")]
    [InlineData("thaw")]
    [InlineData("thaw-restarts")]
    [InlineData("freeze-next")]
    [InlineData("thaw-next")]
    [InlineData("maintenance")]
    [InlineData("restart")]
    [InlineData("diagnostics")]
    [InlineData("events")]
    [InlineData("recovery")]
    [InlineData("password")]
    [InlineData("hello")]
    public async Task Every_command_has_its_own_help(string command)
    {
        var cli = new Cli();

        int code = await cli.RunAsync("help", command);

        Assert.Equal(ExitCodes.Success, code);
        Assert.StartsWith($"Usage: dmsfreeze {command}", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task The_version_is_printed()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("--version"));
        Assert.Matches(@"^dmsfreeze \d+\.\d+\.\d+", cli.Io.Output);
        Assert.Empty(cli.Client.Calls);
    }

    public static TheoryData<string[]> WrongCommandLines => new()
    {
        new[] { "frobnicate" },
        new[] { "status", "extra" },
        new[] { "status", "--verbose" },
        new[] { "status", "--json=yes" },
        new[] { "freeze", "extra" },
        new[] { "freeze", "--restart" },
        new[] { "freeze", "--restart", "later" },
        new[] { "freeze", "--delay", "abc" },
        new[] { "freeze", "--delay", "99999" },
        new[] { "freeze", "--delay", "-5" },
        new[] { "freeze", "--delay", "10", "--delay", "20" },
        new[] { "freeze-next", "--restart", "now" },
        new[] { "freeze-next", "--delay", "5" },
        new[] { "thaw-next", "--message", "hi" },
        new[] { "thaw-restarts" },
        new[] { "thaw-restarts", "0" },
        new[] { "thaw-restarts", "51" },
        new[] { "thaw-restarts", "abc" },
        new[] { "thaw-restarts", "2", "3" },
        new[] { "maintenance" },
        new[] { "maintenance", "pause" },
        new[] { "maintenance", "begin", "--minutes", "0" },
        new[] { "maintenance", "begin", "--minutes", "1441" },
        new[] { "maintenance", "begin", "now" },
        new[] { "maintenance", "end", "--outcome", "banana" },
        new[] { "restart", "now" },
        new[] { "restart", "cancel", "--force" },
        new[] { "restart", "cancel", "--delay", "5" },
        new[] { "restart", "--delay", "4000" },
        new[] { "diagnostics", "--lines", "0" },
        new[] { "diagnostics", "--lines", "501" },
        new[] { "events", "--limit", "0" },
        new[] { "events", "--limit", "1001" },
        new[] { "recovery" },
        new[] { "recovery", "reset" },
        new[] { "recovery", "challenge" },
        new[] { "recovery", "challenge", "a", "b" },
        new[] { "recovery", "redeem", "123-456-789" },
        new[] { "recovery", "redeem", "1", "2", "3" },
        new[] { "password" },
        new[] { "password", "reset" },
        new[] { "password", "set", "hunter2" },
    };

    [Theory]
    [MemberData(nameof(WrongCommandLines))]
    public async Task A_wrong_command_line_is_a_usage_error_that_sends_nothing(string[] args)
    {
        var cli = new Cli();

        int code = await cli.RunAsync(args);

        Assert.Equal(ExitCodes.Usage, code);
        Assert.StartsWith("Error:", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Contains("Usage:", cli.Io.Errors, StringComparison.Ordinal);
        Assert.DoesNotContain(cli.Client.Calls, c => c.Op is "set_mode" or "begin_maintenance" or "end_maintenance" or "schedule_restart" or "cancel_restart" or "set_local_password" or "recovery_redeem");
    }

    [Fact]
    public void The_exit_codes_are_distinct_and_documented()
    {
        int[] codes = [ExitCodes.Success, ExitCodes.Refused, ExitCodes.Usage, ExitCodes.Unauthorized, ExitCodes.EngineUnavailable, ExitCodes.NotElevated, ExitCodes.Timeout, ExitCodes.Protocol, ExitCodes.Unexpected];
        Assert.Equal(codes.Length, codes.Distinct().Count());

        string general = Usage.For(null);
        foreach (int code in codes)
        {
            Assert.Contains(code.ToString(System.Globalization.CultureInfo.InvariantCulture), general, StringComparison.Ordinal);
        }
    }
}

public class ConsoleReadOnlyCommandTests
{
    [Fact]
    public async Task Status_prints_a_summary_and_never_asks_for_the_recovery_key()
    {
        var cli = new Cli();

        int code = await cli.RunAsync("status");

        Assert.Equal(ExitCodes.Success, code);
        StatusRequest request = cli.Client.Last<StatusRequest>("get_status");
        Assert.False(request.IncludeRecoveryKey);
        Assert.True(request.Refresh);
        Assert.Contains("Requested mode     : frozen", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Protection (now)   : protected", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Provider           : uwf", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Volume C:", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Overlay            : ram, 12.5 MB of 1024 MB used", cli.Io.Output, StringComparison.Ordinal);
        Assert.Empty(cli.Io.Errors);
        Assert.Equal(new (string?, string?)[] { (null, null) }, cli.Credentials); // one client, no credentials for a read
    }

    [Fact]
    public async Task Status_shows_what_needs_attention()
    {
        var cli = new Cli();
        cli.Client.Report.RestartRequired = true;
        cli.Client.Report.Pending = new PendingInfo { Mode = RequestedMode.Thawed, Reason = "thaw requested" };
        cli.Client.Report.ThawRestartsRemaining = 2;
        cli.Client.Report.Errors.Add(new ReportError { Code = "state_not_durable", Message = "engine state could be lost", Severity = EventSeverity.Critical });
        cli.Client.Report.Errors.Add(new ReportError { Code = "timeout", Message = "slow provider", Severity = EventSeverity.Warning });
        cli.Client.HelloResult.PasswordConfigured = true;

        await cli.RunAsync("status");

        Assert.Contains("Restart required   : yes", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("At next restart    : thawed (thaw requested)", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Thawed restarts    : 2 left", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("CRITICAL: [state_not_durable] engine state could be lost", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Warning: [timeout] slow provider", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Local console password is set.", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Status_json_is_only_the_report()
    {
        var cli = new Cli();

        int code = await cli.RunAsync("status", "--json");

        Assert.Equal(ExitCodes.Success, code);
        using JsonDocument document = JsonDocument.Parse(cli.Io.Output);
        Assert.Equal("dms.protection-report.v1", document.RootElement.GetProperty("schema").GetString());
        Assert.Equal("frozen", document.RootElement.GetProperty("requested_mode").GetString());
        Assert.Equal("protected", document.RootElement.GetProperty("effective_state").GetString());
        Assert.Equal(1, cli.Client.Count("get_status"));
        Assert.Equal(0, cli.Client.Count("hello")); // nothing else is printed or asked
    }

    [Fact]
    public async Task A_recovery_key_that_an_engine_returns_unasked_is_never_printed()
    {
        var cli = new Cli();
        cli.Client.Report.RecoveryKey = new RecoveryKeyReport { KeyId = "k-1", SecretB64 = "U1VQRVItU0VDUkVULUtFWS1ETy1OT1QtUFJJTlQ=" };

        await cli.RunAsync("status");
        string human = cli.Io.Output + cli.Io.Errors;
        var jsonCli = new Cli();
        jsonCli.Client.Report.RecoveryKey = cli.Client.Report.RecoveryKey;
        await jsonCli.RunAsync("status", "--json");

        Assert.DoesNotContain("U1VQRVItU0VDUkVULUtFWS1ETy1OT1QtUFJJTlQ=", human, StringComparison.Ordinal);
        Assert.DoesNotContain("U1VQRVItU0VDUkVULUtFWS1ETy1OT1QtUFJJTlQ=", jsonCli.Io.Output, StringComparison.Ordinal);
        using JsonDocument document = JsonDocument.Parse(jsonCli.Io.Output);
        Assert.Equal(JsonValueKind.Null, document.RootElement.GetProperty("recovery_key").ValueKind);
    }

    [Fact]
    public async Task Hello_prints_the_engine_identity_and_json_is_available()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("hello"));
        Assert.Contains("dms-freeze-engine 0.1.0-test, API version 1", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("Local console password: not set", cli.Io.Output, StringComparison.Ordinal);

        var json = new Cli();
        Assert.Equal(ExitCodes.Success, await json.RunAsync("hello", "--json"));
        using JsonDocument document = JsonDocument.Parse(json.Io.Output);
        Assert.Equal("dms-freeze-engine", document.RootElement.GetProperty("name").GetString());
    }

    [Fact]
    public async Task Diagnostics_shows_the_preflight_with_its_verdicts_events_and_the_log_tail()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("diagnostics", "--lines", "10"));

        Assert.Contains("[ok  ] provider: UWF is available", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("[warn] uwf_side_effects: SuperFetch is on", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("[FAIL] state_durability: not durable", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("  line two", cli.Io.Output, StringComparison.Ordinal);
        Assert.Equal(10, cli.Client.Last<DiagnosticsRequest>("diagnostics").LogTailLines);
    }

    [Fact]
    public async Task Diagnostics_json_is_the_full_result()
    {
        var cli = new Cli();

        await cli.RunAsync("diagnostics", "--json");

        using JsonDocument document = JsonDocument.Parse(cli.Io.Output);
        Assert.Equal(3, document.RootElement.GetProperty("preflight").GetArrayLength());
        Assert.Equal("fail", document.RootElement.GetProperty("preflight")[2].GetProperty("status").GetString());
    }

    [Fact]
    public async Task Events_lists_them_and_marks_the_undelivered_ones()
    {
        var cli = new Cli();
        cli.Client.Events.Add(new EventListItem
        {
            Event = new EngineEvent { Id = "e1", Type = "mode_changed", Severity = EventSeverity.Info, OccurredAt = new DateTimeOffset(2026, 11, 27, 9, 0, 0, TimeSpan.Zero), Details = new() { ["mode"] = "frozen" } },
            Acked = false,
        });
        cli.Client.Events.Add(new EventListItem
        {
            Event = new EngineEvent { Id = "e2", Type = "overlay_critical", Severity = EventSeverity.Critical, OccurredAt = new DateTimeOffset(2026, 11, 27, 9, 5, 0, TimeSpan.Zero) },
            Acked = true,
        });

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("events", "--all", "--limit", "5"));

        GetEventsRequest request = cli.Client.Last<GetEventsRequest>("get_events");
        Assert.True(request.IncludeAcked);
        Assert.Equal(5, request.Limit);
        Assert.Contains("2026-11-27 09:00:00 UTC info mode_changed *  mode=frozen", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("2026-11-27 09:05:00 UTC CRIT overlay_critical", cli.Io.Output, StringComparison.Ordinal);
        Assert.DoesNotContain("overlay_critical *", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("(* = not yet delivered", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task No_events_says_so()
    {
        var cli = new Cli();

        await cli.RunAsync("events");

        Assert.Contains("No events.", cli.Io.Output, StringComparison.Ordinal);
        Assert.False(cli.Client.Last<GetEventsRequest>("get_events").IncludeAcked);
    }

    [Fact]
    public async Task Recovery_challenge_prints_the_challenge_and_how_to_use_the_answer_without_any_credentials()
    {
        var cli = new Cli();
        cli.Client.HelloResult.PasswordConfigured = true;

        int code = await cli.RunAsync("recovery", "challenge", "thaw_next_restart");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Equal("thaw_next_restart", cli.Client.Calls.Single(c => c.Op == "recovery_challenge").Request);
        Assert.Contains("Challenge: 123-456-789", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("dmsfreeze recovery redeem 123-456-789 <response>", cli.Io.Output, StringComparison.Ordinal);
        Assert.Empty(cli.Io.Prompts);
        Assert.Equal(0, cli.Client.Count("hello"));
    }
}

public class ConsoleModeCommandTests
{
    [Theory]
    [InlineData("freeze", RequestedMode.Frozen)]
    [InlineData("thaw", RequestedMode.Thawed)]
    public async Task Freeze_and_thaw_request_the_mode_and_restart_after_a_minute_by_default(string command, RequestedMode mode)
    {
        var cli = new Cli();

        int code = await cli.RunAsync(command);

        Assert.Equal(ExitCodes.Success, code);
        SetModeRequest request = cli.Client.Last<SetModeRequest>("set_mode");
        Assert.Equal(mode, request.Mode);
        Assert.Null(request.Restarts);
        Assert.Equal(RestartWhen.Now, request.Restart!.When);
        Assert.Equal(60, request.Restart.DelaySeconds);
        Assert.Equal($"dmsfreeze {command}", request.Reason);
        Assert.Contains("Requested mode:", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("read back and matches", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task The_restart_can_be_tuned_and_the_reason_recorded()
    {
        var cli = new Cli();

        await cli.RunAsync("freeze", "--restart", "if-no-users", "--delay", "300", "--message", "Back in five", "--reason", "end of term");

        SetModeRequest request = cli.Client.Last<SetModeRequest>("set_mode");
        Assert.Equal(RestartWhen.IfNoUsers, request.Restart!.When);
        Assert.Equal(300, request.Restart.DelaySeconds);
        Assert.Equal("Back in five", request.Restart.Message);
        Assert.Equal("end of term", request.Reason);
    }

    [Fact]
    public async Task Options_can_be_written_with_an_equals_sign()
    {
        var cli = new Cli();

        await cli.RunAsync("thaw", "--restart=none", "--delay=15");

        Assert.Equal(RestartWhen.None, cli.Client.Last<SetModeRequest>("set_mode").Restart!.When);
        Assert.Equal(15, cli.Client.Last<SetModeRequest>("set_mode").Restart!.DelaySeconds);
    }

    [Theory]
    [InlineData("freeze-next", RequestedMode.Frozen)]
    [InlineData("thaw-next", RequestedMode.Thawed)]
    public async Task The_next_forms_never_start_a_restart(string command, RequestedMode mode)
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync(command));

        SetModeRequest request = cli.Client.Last<SetModeRequest>("set_mode");
        Assert.Equal(mode, request.Mode);
        Assert.Equal(RestartWhen.None, request.Restart!.When);
    }

    [Theory]
    [InlineData("1", 1)]
    [InlineData("3", 3)]
    [InlineData("50", 50)]
    public async Task Thaw_restarts_sends_the_count(string text, int count)
    {
        var cli = new Cli();
        cli.Client.SetModeResult = new SetModeResult { RequestedMode = RequestedMode.ThawedRestarts, ThawRestartsRemaining = count, NextSessionVerified = true, RestartRequired = true };

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("thaw-restarts", text));

        SetModeRequest request = cli.Client.Last<SetModeRequest>("set_mode");
        Assert.Equal(RequestedMode.ThawedRestarts, request.Mode);
        Assert.Equal(count, request.Restarts);
        Assert.Contains($"thawed_restarts for {count} restart(s)", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task An_unverified_next_session_is_a_loud_warning()
    {
        var cli = new Cli();
        cli.Client.SetModeResult = new SetModeResult { RequestedMode = RequestedMode.Frozen, NextSessionVerified = false };

        await cli.RunAsync("freeze");

        Assert.Contains("could NOT be confirmed", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_replayed_request_is_called_out()
    {
        var cli = new Cli();
        cli.Client.SetModeResult = new SetModeResult { RequestedMode = RequestedMode.Frozen, NextSessionVerified = true, Replayed = true };

        await cli.RunAsync("freeze");

        Assert.Contains("had already been handled", cli.Io.Output, StringComparison.Ordinal);
    }

    [Theory]
    [InlineData(true, false, null, "scheduled in 45 seconds")]
    [InlineData(false, true, "users_signed_in", "last user has signed out")]
    [InlineData(false, true, "restart_loop_guard", "restart loop guard")]
    [InlineData(false, true, "executor_unavailable", "no way to restart")]
    [InlineData(false, true, "failed", "could not be scheduled")]
    [InlineData(false, true, "none_requested", "A restart is needed")]
    public async Task What_became_of_the_restart_is_explained(bool scheduled, bool required, string? deferred, string expected)
    {
        var cli = new Cli();
        cli.Client.SetModeResult = new SetModeResult
        {
            RequestedMode = RequestedMode.Frozen,
            NextSessionVerified = true,
            RestartRequired = required,
            Restart = new RestartOutcome { Scheduled = scheduled, DelaySeconds = 45, DeferredReason = deferred, Via = "shutdown", Error = "boom" },
        };

        await cli.RunAsync("freeze");

        Assert.Contains(expected, cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Maintenance_begin_sends_the_window()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("maintenance", "begin", "--minutes", "45", "--lock-users", "--require-no-users", "--id", "m-7", "--restart", "if-no-users", "--delay", "30"));

        BeginMaintenanceRequest request = cli.Client.Last<BeginMaintenanceRequest>("begin_maintenance");
        Assert.Equal(45, request.DurationMinutes);
        Assert.True(request.LockUsers);
        Assert.True(request.RequireNoUsers);
        Assert.Equal("m-7", request.MaintenanceId);
        Assert.Equal(RestartWhen.IfNoUsers, request.Restart!.When);
        Assert.Equal(30, request.Restart.DelaySeconds);
        Assert.Contains("Maintenance maint-1 started", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("re-freezes by itself at 2026-11-27 12:00:00 UTC", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Maintenance_defaults_to_two_hours_and_an_immediate_restart()
    {
        var cli = new Cli();

        await cli.RunAsync("maintenance", "begin");

        BeginMaintenanceRequest request = cli.Client.Last<BeginMaintenanceRequest>("begin_maintenance");
        Assert.Equal(120, request.DurationMinutes);
        Assert.False(request.LockUsers);
        Assert.Equal(RestartWhen.Now, request.Restart!.When);
    }

    [Fact]
    public async Task Maintenance_end_sends_the_outcome()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("maintenance", "end", "--outcome", "failed", "--error", "patch failed", "--restart", "none"));

        EndMaintenanceRequest request = cli.Client.Last<EndMaintenanceRequest>("end_maintenance");
        Assert.Equal("failed", request.Outcome);
        Assert.Equal("patch failed", request.Error);
        Assert.Equal(RestartWhen.None, request.Restart!.When);
        Assert.Contains("ended (failed)", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Restart_schedules_with_the_given_options()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("restart", "--delay", "10", "--if-no-users", "--force", "--message", "Updating"));

        ScheduleRestartRequest request = cli.Client.Last<ScheduleRestartRequest>("schedule_restart");
        Assert.Equal(RestartWhen.IfNoUsers, request.When);
        Assert.Equal(10, request.DelaySeconds);
        Assert.True(request.Force);
        Assert.Equal("Updating", request.Message);
        Assert.Contains("scheduled in 10 seconds", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Restart_without_options_waits_a_minute_and_does_not_force()
    {
        var cli = new Cli();

        await cli.RunAsync("restart");

        ScheduleRestartRequest request = cli.Client.Last<ScheduleRestartRequest>("schedule_restart");
        Assert.Equal(RestartWhen.Now, request.When);
        Assert.Equal(60, request.DelaySeconds);
        Assert.False(request.Force);
    }

    [Fact]
    public async Task A_restart_the_loop_guard_refused_is_a_failure_exit_code()
    {
        var cli = new Cli();
        cli.Client.FailOn["schedule_restart"] = new FreezeApiException(ErrorCodes.StateConflict, "x");
        var guarded = new Cli(new RecordingClient());

        int code = await cli.RunAsync("restart");

        Assert.Equal(ExitCodes.Refused, code);
        Assert.NotNull(guarded);
    }

    [Fact]
    public async Task Restart_cancel_cancels()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("restart", "cancel"));

        Assert.Equal(1, cli.Client.Count("cancel_restart"));
        Assert.Equal(0, cli.Client.Count("schedule_restart"));
        Assert.Contains("pending restart was cancelled", cli.Io.Output, StringComparison.Ordinal);
    }
}

public class ConsoleCredentialTests
{
    private static Cli WithPassword()
    {
        var cli = new Cli();
        cli.Client.HelloResult.PasswordConfigured = true;
        return cli;
    }

    [Fact]
    public async Task No_password_is_asked_for_when_none_is_configured()
    {
        var cli = new Cli();

        await cli.RunAsync("freeze");

        Assert.Empty(cli.Io.Prompts);
        Assert.Equal(1, cli.Client.Count("hello"));
        Assert.Equal((null, null), cli.Credentials.Last());
    }

    [Fact]
    public async Task A_configured_password_is_prompted_for_without_echo_and_sent()
    {
        Cli cli = WithPassword();
        cli.Io.WithSecrets("s3cret");

        int code = await cli.RunAsync("freeze");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Equal(new[] { "Local console password: " }, cli.Io.Prompts);
        Assert.Equal(("s3cret", null), cli.Credentials.Last());
        Assert.DoesNotContain("s3cret", cli.Io.Output + cli.Io.Errors, StringComparison.Ordinal);
    }

    [Fact]
    public async Task The_password_is_asked_for_only_by_commands_that_change_something()
    {
        foreach (string[] command in new[] { new[] { "status" }, new[] { "hello" }, new[] { "diagnostics" }, new[] { "events" }, new[] { "recovery", "challenge", "thaw_next_restart" } })
        {
            Cli cli = WithPassword();
            await cli.RunAsync(command);
            Assert.Empty(cli.Io.Prompts);
        }

        foreach (string[] command in new[] { new[] { "freeze" }, new[] { "thaw" }, new[] { "freeze-next" }, new[] { "thaw-next" }, new[] { "thaw-restarts", "2" }, new[] { "maintenance", "begin" }, new[] { "maintenance", "end" }, new[] { "restart" }, new[] { "restart", "cancel" } })
        {
            Cli cli = WithPassword();
            cli.Io.WithSecrets("pw");
            await cli.RunAsync(command);
            Assert.Single(cli.Io.Prompts);
        }
    }

    [Fact]
    public async Task Recovery_redeem_needs_no_password_because_the_code_is_the_proof()
    {
        Cli cli = WithPassword();

        int code = await cli.RunAsync("recovery", "redeem", "123-456-789", "0123456789");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Empty(cli.Io.Prompts);
        Assert.Equal(0, cli.Client.Count("hello"));
    }

    [Fact]
    public async Task Without_a_terminal_a_configured_password_needs_the_stdin_option()
    {
        Cli cli = WithPassword();
        cli.Io.IsInputRedirected = true;

        int code = await cli.RunAsync("freeze");

        Assert.Equal(ExitCodes.Usage, code);
        Assert.Contains("--password-stdin", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Equal(0, cli.Client.Count("set_mode"));
        Assert.Empty(cli.Io.Prompts);
    }

    [Fact]
    public async Task The_password_stdin_option_reads_the_first_line_and_never_prompts()
    {
        Cli cli = WithPassword();
        cli.Io.WithStdin("piped-secret", "ignored");

        int code = await cli.RunAsync("freeze", "--password-stdin");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Equal(("piped-secret", null), cli.Credentials.Last());
        Assert.Empty(cli.Io.Prompts);
        Assert.Equal(1, cli.Io.LinesRead);
        Assert.Equal(0, cli.Client.Count("hello")); // no need to ask the engine
    }

    [Fact]
    public async Task An_empty_stdin_with_the_password_stdin_option_is_a_usage_error()
    {
        Cli cli = WithPassword();
        cli.Io.WithStdin();

        Assert.Equal(ExitCodes.Usage, await cli.RunAsync("freeze", "--password-stdin"));
        Assert.Equal(0, cli.Client.Count("set_mode"));
    }

    [Fact]
    public async Task A_recovery_token_replaces_the_password_and_skips_the_hello()
    {
        Cli cli = WithPassword();

        int code = await cli.RunAsync("thaw", "--recovery-token", "  tok-123 ");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Equal((null, "tok-123"), cli.Credentials.Last());
        Assert.Empty(cli.Io.Prompts);
        Assert.Equal(0, cli.Client.Count("hello"));
    }

    [Fact]
    public async Task A_cancelled_prompt_is_a_usage_error_and_changes_nothing()
    {
        Cli cli = WithPassword();
        cli.Io.WithSecrets((string?)null);

        Assert.Equal(ExitCodes.Usage, await cli.RunAsync("freeze"));
        Assert.Equal(0, cli.Client.Count("set_mode"));
    }

    [Fact]
    public async Task A_wrong_password_is_exit_code_three_and_says_what_to_do()
    {
        Cli cli = WithPassword();
        cli.Io.WithSecrets("wrong");
        cli.Client.FailOn["set_mode"] = new FreezeUnauthorizedException("Incorrect password.", new Dictionary<string, object?> { ["password_required"] = true });

        int code = await cli.RunAsync("freeze");

        Assert.Equal(ExitCodes.Unauthorized, code);
        Assert.Contains("missing or wrong", cli.Io.Errors, StringComparison.Ordinal);
        Assert.DoesNotContain("wrong\n", cli.Io.Errors.Replace("missing or wrong", string.Empty, StringComparison.Ordinal), StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_locked_console_says_how_long_to_wait()
    {
        Cli cli = WithPassword();
        cli.Io.WithSecrets("whatever");
        cli.Client.FailOn["set_mode"] = new FreezeUnauthorizedException(
            "locked", new Dictionary<string, object?> { ["locked_out"] = true, ["retry_after_seconds"] = 600L });

        int code = await cli.RunAsync("freeze");

        Assert.Equal(ExitCodes.Unauthorized, code);
        Assert.Contains("locked after too many wrong passwords", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Contains("10 minute(s)", cli.Io.Errors, StringComparison.Ordinal);
    }
}

public class ConsoleErrorMappingTests
{
    public static TheoryData<Exception, int, string> Failures => new()
    {
        { new FreezeEngineUnavailableException("pipe missing", serviceNotRunning: true), ExitCodes.EngineUnavailable, "engine is not running" },
        { new FreezeEngineUnavailableException("busy for 5 seconds"), ExitCodes.EngineUnavailable, "cannot be reached: busy for 5 seconds" },
        { new FreezeNotElevatedException("denied"), ExitCodes.NotElevated, "elevated prompt" },
        { new FreezeTimeoutException("'get_status' did not finish within 100 seconds."), ExitCodes.Timeout, "may still have been applied" },
        { new FreezeProtocolException("bad json"), ExitCodes.Protocol, "could not be understood: bad json" },
        { new FreezeApiException(ErrorCodes.StateConflict, "Maintenance is already running."), ExitCodes.Refused, "Refused by the engine (state_conflict): Maintenance is already running." },
        { new FreezeApiException(ErrorCodes.ExclusionDenied, "not allowed"), ExitCodes.Refused, "exclusion_denied" },
        { new FreezeRequestTooLargeException(10, 5), ExitCodes.Refused, "invalid_request" },
        { new InvalidOperationException("surprise"), ExitCodes.Unexpected, "Unexpected error: InvalidOperationException: surprise" },
    };

    [Theory]
    [MemberData(nameof(Failures))]
    public async Task Every_failure_has_its_exit_code_and_a_clear_message(Exception failure, int expectedCode, string expectedText)
    {
        var cli = new Cli();
        cli.Client.FailWith = failure;

        int code = await cli.RunAsync("status");

        Assert.Equal(expectedCode, code);
        Assert.Contains(expectedText, cli.Io.Errors, StringComparison.Ordinal);
        Assert.Empty(cli.Io.Output);
    }

    [Fact]
    public async Task When_the_service_is_not_running_the_message_says_how_to_start_it()
    {
        var cli = new Cli();
        cli.Client.FailWith = new FreezeEngineUnavailableException("x", serviceNotRunning: true);

        await cli.RunAsync("freeze");

        Assert.Contains("Start-Service DmsFreeze", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Equal(0, cli.Client.Count("set_mode"));
    }

    [Fact]
    public async Task Cancelling_is_reported_as_cancelled()
    {
        var cli = new Cli();
        cli.Client.FailWith = new OperationCanceledException();

        int code = await cli.RunAsync("status");

        Assert.Equal(130, code);
        Assert.Contains("Cancelled.", cli.Io.Errors, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_timeout_on_a_change_warns_that_it_may_have_been_applied()
    {
        var cli = new Cli();
        cli.Client.FailOn["set_mode"] = new FreezeTimeoutException("'set_mode' did not finish within 270 seconds.");

        int code = await cli.RunAsync("freeze");

        Assert.Equal(ExitCodes.Timeout, code);
        Assert.Contains("dmsfreeze status", cli.Io.Errors, StringComparison.Ordinal);
    }
}

public class ConsoleRecoveryAndPasswordTests
{
    [Fact]
    public async Task Redeeming_sends_the_code_and_does_not_restart_unless_asked()
    {
        var cli = new Cli();

        Assert.Equal(ExitCodes.Success, await cli.RunAsync("recovery", "redeem", "123-456-789", "0123456789"));

        RecoveryRedeemRequest request = cli.Client.Last<RecoveryRedeemRequest>("recovery_redeem");
        Assert.Equal("123-456-789", request.Challenge);
        Assert.Equal("0123456789", request.Code);
        Assert.Equal(RestartWhen.None, request.Restart!.When);
        Assert.Contains("Recovery accepted (thaw_next_restart): thawed for 1 restart.", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("A restart is needed", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_restart_can_be_requested_with_the_redemption()
    {
        var cli = new Cli();

        await cli.RunAsync("recovery", "redeem", "123456789", "0123456789", "--restart", "now", "--delay", "20");

        RecoveryRedeemRequest request = cli.Client.Last<RecoveryRedeemRequest>("recovery_redeem");
        Assert.Equal(RestartWhen.Now, request.Restart!.When);
        Assert.Equal(20, request.Restart.DelaySeconds);
    }

    [Fact]
    public async Task A_console_unlock_prints_the_session_token_and_how_to_use_it()
    {
        var cli = new Cli();
        cli.Client.RedeemResult = new RecoveryRedeemResult
        {
            Purpose = "unlock_console_60m",
            Effect = "console_unlocked_60_minutes",
            SessionToken = "TOKEN-abc_123",
            SessionExpiresAt = new DateTimeOffset(2026, 11, 27, 11, 0, 0, TimeSpan.Zero),
        };

        await cli.RunAsync("recovery", "redeem", "123-456-789", "0123456789");

        Assert.Contains("TOKEN-abc_123", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("valid until 2026-11-27 11:00:00 UTC", cli.Io.Output, StringComparison.Ordinal);
        Assert.Contains("--recovery-token <token>", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_wrong_recovery_code_is_refused_with_the_engines_reason()
    {
        var cli = new Cli();
        cli.Client.FailOn["recovery_redeem"] = new FreezeApiException(ErrorCodes.RecoveryCodeInvalid, "The recovery code is not correct. 4 attempts left.");

        int code = await cli.RunAsync("recovery", "redeem", "123-456-789", "0000000000");

        Assert.Equal(ExitCodes.Refused, code);
        Assert.Contains("recovery_code_invalid", cli.Io.Errors, StringComparison.Ordinal);
        Assert.Contains("4 attempts left", cli.Io.Errors, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Setting_a_password_prompts_twice_and_sends_a_valid_hash_never_the_password()
    {
        var cli = new Cli();
        cli.Io.WithSecrets("correct horse battery", "correct horse battery");

        int code = await cli.RunAsync("password", "set");

        Assert.Equal(ExitCodes.Success, code);
        string hash = (string)cli.Client.Calls.Single(c => c.Op == "set_local_password").Request!;
        Assert.True(LocalPasswordHasher.IsValidHash(hash, out _));
        Assert.True(LocalPasswordHasher.Verify("correct horse battery", hash));
        Assert.StartsWith("pbkdf2-sha256$600000$", hash, StringComparison.Ordinal);
        Assert.DoesNotContain("correct horse battery", cli.Io.Output + cli.Io.Errors + hash, StringComparison.Ordinal);
        Assert.Equal(new[] { "New local console password: ", "Repeat the new password: " }, cli.Io.Prompts);
        Assert.Contains("password was set", cli.Io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Different_passwords_change_nothing()
    {
        var cli = new Cli();
        cli.Io.WithSecrets("first password", "second password");

        Assert.Equal(ExitCodes.Usage, await cli.RunAsync("password", "set"));

        Assert.Equal(0, cli.Client.Count("set_local_password"));
        Assert.Contains("not the same", cli.Io.Errors, StringComparison.Ordinal);
    }

    [Theory]
    [InlineData("short")]
    [InlineData("1234567")]
    [InlineData("")]
    public async Task A_short_or_empty_password_changes_nothing(string password)
    {
        var cli = new Cli();
        cli.Io.WithSecrets(password, password);

        Assert.Equal(ExitCodes.Usage, await cli.RunAsync("password", "set"));

        Assert.Equal(0, cli.Client.Count("set_local_password"));
        Assert.Contains("at least 8 characters", cli.Io.Errors, StringComparison.Ordinal);
    }

    [Fact]
    public async Task The_new_password_can_come_from_standard_input_after_the_current_one()
    {
        var cli = new Cli();
        cli.Client.HelloResult.PasswordConfigured = true;
        cli.Io.WithStdin("current password", "brand new password");

        int code = await cli.RunAsync("password", "set", "--password-stdin", "--new-password-stdin");

        Assert.Equal(ExitCodes.Success, code);
        Assert.Equal(("current password", null), cli.Credentials.Last());
        string hash = (string)cli.Client.Calls.Single(c => c.Op == "set_local_password").Request!;
        Assert.True(LocalPasswordHasher.Verify("brand new password", hash));
        Assert.Empty(cli.Io.Prompts);
    }

    [Fact]
    public async Task Without_a_terminal_the_new_password_needs_its_stdin_option()
    {
        var cli = new Cli();
        cli.Io.IsInputRedirected = true;

        Assert.Equal(ExitCodes.Usage, await cli.RunAsync("password", "set"));
        Assert.Equal(0, cli.Client.Count("set_local_password"));
    }
}
