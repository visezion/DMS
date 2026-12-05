using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Console;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Service;
using Xunit;

namespace Dms.Freeze.Tests.Cli;

/// <summary>The console, the real client SDK, a real named pipe, the real dispatcher and a real engine (over fakes of Windows).</summary>
public class ConsoleEndToEndTests
{
    private static Dms.Freeze.Console.ConsoleApp AppFor(PipeFixture fixture, FakeConsoleIo io) =>
        new(io, options => new FreezeEngineClient(new FreezeClientOptions
        {
            PipeName = fixture.PipeName,
            ConnectTimeout = TimeSpan.FromSeconds(5),
            Password = options.Password,
            RecoveryToken = options.RecoveryToken,
        }));

    private static async Task<(int Code, FakeConsoleIo Io)> RunAsync(PipeFixture fixture, Action<FakeConsoleIo>? script, params string[] args)
    {
        var io = new FakeConsoleIo();
        script?.Invoke(io);
        int code = await AppFor(fixture, io).RunAsync(args, CancellationToken.None);
        return (code, io);
    }

    [Fact]
    public async Task Status_json_comes_from_the_engine_through_the_pipe()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        (int code, FakeConsoleIo io) = await RunAsync(f, null, "status", "--json");

        Assert.Equal(0, code);
        using JsonDocument document = JsonDocument.Parse(io.Output);
        Assert.Equal("engine", document.RootElement.GetProperty("source").GetString());
        Assert.True(document.RootElement.GetProperty("engine").GetProperty("reachable").GetBoolean());
        Assert.Equal(JsonValueKind.Null, document.RootElement.GetProperty("recovery_key").ValueKind);
    }

    [Fact]
    public async Task Freeze_next_requests_frozen_without_a_restart_and_status_shows_it()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        (int code, FakeConsoleIo freeze) = await RunAsync(f, null, "freeze-next");
        (_, FakeConsoleIo status) = await RunAsync(f, null, "status");

        Assert.Equal(0, code);
        Assert.Contains("Requested mode: frozen.", freeze.Output, StringComparison.Ordinal);
        Assert.Contains("A restart is needed", freeze.Output, StringComparison.Ordinal);
        Assert.Contains("Requested mode     : frozen", status.Output, StringComparison.Ordinal);
        Assert.Contains("At next restart    : frozen", status.Output, StringComparison.Ordinal);
        Assert.Empty(f.Engine.Host.Restart.Scheduled);
        Assert.Equal(RequestedMode.Frozen, f.Engine.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Freeze_schedules_the_restart_through_the_engine()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        (int code, FakeConsoleIo io) = await RunAsync(f, null, "freeze", "--delay", "15", "--message", "Back soon");

        Assert.Equal(0, code);
        Assert.Contains("scheduled in 15 seconds", io.Output, StringComparison.Ordinal);
        Assert.Equal((15, "Back soon"), f.Engine.Host.Restart.Scheduled.Single());
    }

    [Fact]
    public async Task The_whole_password_conversation_works_over_the_pipe()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("lab-password", 100_000) }, CancellationToken.None);

        // Wrong password: refused, nothing changed.
        (int wrong, FakeConsoleIo wrongIo) = await RunAsync(f, io => io.WithSecrets("not-it"), "thaw-next");
        Assert.Equal(ExitCodes.Unauthorized, wrong);
        Assert.Contains("missing or wrong", wrongIo.Errors, StringComparison.Ordinal);
        Assert.Null(f.Engine.Host.Engine.State.RequestedMode);

        // Right password, prompted: accepted.
        (int right, FakeConsoleIo rightIo) = await RunAsync(f, io => io.WithSecrets("lab-password"), "thaw-next");
        Assert.Equal(0, right);
        Assert.Equal(new[] { "Local console password: " }, rightIo.Prompts);
        Assert.Equal(RequestedMode.Thawed, f.Engine.Host.Engine.State.RequestedMode);

        // Right password, piped.
        (int piped, _) = await RunAsync(f, io => io.WithStdin("lab-password"), "freeze-next", "--password-stdin");
        Assert.Equal(0, piped);
        Assert.Equal(RequestedMode.Frozen, f.Engine.Host.Engine.State.RequestedMode);

        // Reads never need it.
        (int status, FakeConsoleIo statusIo) = await RunAsync(f, null, "status");
        Assert.Equal(0, status);
        Assert.Contains("Local console password is set.", statusIo.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Five_wrong_passwords_lock_the_console_and_the_message_says_so()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("lab-password", 100_000) }, CancellationToken.None);

        for (int i = 0; i < 5; i++)
        {
            await RunAsync(f, io => io.WithSecrets("nope"), "freeze-next");
        }

        (int code, FakeConsoleIo io) = await RunAsync(f, io => io.WithSecrets("lab-password"), "freeze-next");

        Assert.Equal(ExitCodes.Unauthorized, code);
        Assert.Contains("locked after too many wrong passwords", io.Errors, StringComparison.Ordinal);
        Assert.Contains("minute(s)", io.Errors, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_recovery_code_unlocks_the_console_for_a_session_token_that_replaces_the_password()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        TestKey key = await TestKey.ReadAsync(f);
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("forgotten", 100_000) }, CancellationToken.None);

        (int challengeCode, FakeConsoleIo challengeIo) = await RunAsync(f, null, "recovery", "challenge", "unlock_console_60m");
        Assert.Equal(0, challengeCode);
        string challenge = ExtractAfter(challengeIo.Output, "Challenge: ");
        string response = key.ResponseTo(challenge, RecoveryPurposes.UnlockConsole60m);

        (int redeemCode, FakeConsoleIo redeemIo) = await RunAsync(f, null, "recovery", "redeem", challenge, response);
        Assert.Equal(0, redeemCode);
        string token = redeemIo.Output.Split('\n').Select(l => l.Trim()).First(l => l.Length > 20 && !l.Contains(' ', StringComparison.Ordinal));

        (int withToken, _) = await RunAsync(f, null, "thaw-next", "--recovery-token", token);
        Assert.Equal(0, withToken);
        Assert.Equal(RequestedMode.Thawed, f.Engine.Host.Engine.State.RequestedMode);

        (int withWrongToken, _) = await RunAsync(f, null, "freeze-next", "--recovery-token", token + "x");
        Assert.Equal(ExitCodes.Unauthorized, withWrongToken);
    }

    [Fact]
    public async Task A_thaw_for_one_restart_by_recovery_code_needs_no_password_at_all()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        TestKey key = await TestKey.ReadAsync(f);
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("forgotten", 100_000) }, CancellationToken.None);
        (_, FakeConsoleIo challengeIo) = await RunAsync(f, null, "recovery", "challenge", "thaw_next_restart");
        string challenge = ExtractAfter(challengeIo.Output, "Challenge: ");

        (int code, FakeConsoleIo io) = await RunAsync(f, null, "recovery", "redeem", challenge, key.ResponseTo(challenge, RecoveryPurposes.ThawNextRestart));

        Assert.Equal(0, code);
        Assert.Contains("Recovery accepted (thaw_next_restart)", io.Output, StringComparison.Ordinal);
        Assert.Equal(RequestedMode.ThawedRestarts, f.Engine.Host.Engine.State.RequestedMode);
        Assert.Equal(1, f.Engine.Host.Engine.State.ThawRestartsRemaining);
    }

    [Fact]
    public async Task A_wrong_recovery_code_is_refused_and_does_not_burn_the_challenge()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        TestKey key = await TestKey.ReadAsync(f);
        (_, FakeConsoleIo challengeIo) = await RunAsync(f, null, "recovery", "challenge", "thaw_next_restart");
        string challenge = ExtractAfter(challengeIo.Output, "Challenge: ");

        (int wrong, FakeConsoleIo wrongIo) = await RunAsync(f, null, "recovery", "redeem", challenge, "0000000000");
        (int right, _) = await RunAsync(f, null, "recovery", "redeem", challenge, key.ResponseTo(challenge, RecoveryPurposes.ThawNextRestart));

        Assert.Equal(ExitCodes.Refused, wrong);
        Assert.Contains("recovery_code_invalid", wrongIo.Errors, StringComparison.Ordinal);
        Assert.Equal(0, right);
    }

    [Fact]
    public async Task Setting_the_password_through_the_console_makes_later_changes_need_it()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        (int set, _) = await RunAsync(f, io => io.WithSecrets("a long enough password", "a long enough password"), "password", "set");
        Assert.Equal(0, set);
        Assert.True(f.Engine.Host.Engine.IsPasswordConfigured);

        (int denied, _) = await RunAsync(f, io => io.WithSecrets("wrong one entirely"), "thaw-next");
        (int allowed, _) = await RunAsync(f, io => io.WithSecrets("a long enough password"), "thaw-next");

        Assert.Equal(ExitCodes.Unauthorized, denied);
        Assert.Equal(0, allowed);
    }

    [Fact]
    public async Task With_no_engine_listening_the_console_says_the_service_is_not_running()
    {
        var io = new FakeConsoleIo();
        var app = new Dms.Freeze.Console.ConsoleApp(io, options => new FreezeEngineClient(new FreezeClientOptions
        {
            PipeName = "dms-freeze-test-" + Guid.NewGuid().ToString("N"),
            ConnectTimeout = TimeSpan.FromMilliseconds(300),
        }));

        int code = await app.RunAsync(["status"], CancellationToken.None);

        Assert.Equal(ExitCodes.EngineUnavailable, code);
        Assert.Contains("engine is not running", io.Errors, StringComparison.Ordinal);
        Assert.Empty(io.Output);
    }

    [Fact]
    public async Task Diagnostics_and_events_work_over_the_pipe()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await RunAsync(f, null, "freeze-next");

        (int diagnostics, FakeConsoleIo diagnosticsIo) = await RunAsync(f, null, "diagnostics");
        (int events, FakeConsoleIo eventsIo) = await RunAsync(f, null, "events");

        Assert.Equal(0, diagnostics);
        Assert.Contains("Preflight:", diagnosticsIo.Output, StringComparison.Ordinal);
        Assert.Contains("[ok  ] windows:", diagnosticsIo.Output, StringComparison.Ordinal);
        Assert.Equal(0, events);
        Assert.Contains("mode_requested", eventsIo.Output, StringComparison.Ordinal);
        Assert.Contains("actor=", eventsIo.Output, StringComparison.Ordinal); // who asked is part of the audit trail
        Assert.DoesNotContain("No events.", eventsIo.Output, StringComparison.Ordinal);
    }

    private static string ExtractAfter(string text, string marker)
    {
        int start = text.IndexOf(marker, StringComparison.Ordinal) + marker.Length;
        int end = text.IndexOf('\n', start);
        return text[start..end].Trim();
    }

    /// <summary>The recovery secret, read the way the DMS server would receive it (through a SYSTEM status call).</summary>
    private sealed class TestKey
    {
        private TestKey(byte[] secret) => Secret = secret;

        public byte[] Secret { get; }

        public static async Task<TestKey> ReadAsync(PipeFixture fixture)
        {
            ProtectionReport report = await fixture.Engine.Host.StatusAsync(includeKey: true);
            return new TestKey(Convert.FromBase64String(report.RecoveryKey!.SecretB64));
        }

        public string ResponseTo(string challenge, string purpose)
        {
            RecoveryCodes.TryNormalizeDigits(challenge, 9, out string digits);
            return RecoveryCodes.ComputeResponse(Secret, digits, purpose);
        }
    }
}
