using System.Diagnostics;
using System.Security.Principal;
using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Service.Pipe;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Protocol;
using Xunit;

namespace Dms.Freeze.Tests.Service;

/// <summary>The engine behind a real named pipe, talked to through the real client SDK.</summary>
public class PipeServerRoundTripTests
{
    [Fact]
    public async Task Hello_round_trips_and_the_caller_is_identified_as_an_administrator()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        HelloResult hello = await f.Client().HelloAsync();

        Assert.Equal("dms-freeze-engine", hello.Name);
        Assert.Equal(1, hello.ApiVersion);
        Assert.Equal("0.1.0-test", hello.Version);
        Assert.Equal(1024 * 1024, hello.MaxRequestBytes);
        Assert.Equal(EngineOps.All, hello.Operations);
        RequestLogEntry entry = Assert.Single(f.Engine.RequestLog);
        Assert.Equal(CallerKind.Administrator, entry.CallerKind);
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        Assert.True(entry.Caller == identity.Name || entry.Caller == identity.User!.Value, entry.Caller);
    }

    [Fact]
    public async Task Status_comes_back_as_a_typed_protection_report()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        ProtectionReport report = await f.Client().GetStatusAsync();

        Assert.Equal(ProtectionReport.SchemaId, report.Schema);
        Assert.Equal(ReportSource.Engine, report.Source);
        Assert.True(report.Engine.Installed);
        Assert.True(report.Engine.Reachable);
        Assert.Equal(1, report.Engine.ApiVersion);
        Assert.Equal("uwf", report.ActiveProvider);
        Assert.NotEmpty(report.Providers);
    }

    [Fact]
    public async Task Changes_made_through_the_pipe_reach_the_engine()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();

        SetModeResult result = await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 2, CommandId = "cmd-pipe-1" });

        Assert.True(result.Accepted);
        Assert.Equal(2, result.ThawRestartsRemaining);
        Assert.Equal(RequestedMode.ThawedRestarts, f.Engine.Host.Engine.State.RequestedMode);

        SetModeResult again = await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 2, CommandId = "cmd-pipe-1" });
        Assert.True(again.Replayed);
    }

    [Fact]
    public async Task The_report_after_a_change_shows_it()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();
        await client.ConfigureAsync(new ConfigureRequest
        {
            Provider = "auto",
            Volumes = [new VolumeConfig { Volume = "C:", Protect = true }],
            ExclusionPresets = [],
            InitialMode = RequestedMode.Frozen,
        });

        ProtectionReport report = await client.GetStatusAsync(new StatusRequest { Refresh = true });

        Assert.Equal(RequestedMode.Frozen, report.RequestedMode);
        Assert.True(report.RestartRequired);
        Assert.Equal(RequestedMode.Frozen, report.Pending?.Mode);
    }

    [Fact]
    public async Task Events_can_be_listed_and_acknowledged_through_the_pipe()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();
        await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed });

        GetEventsResult events = await client.GetEventsAsync();
        Assert.NotEmpty(events.Events);
        Assert.Equal(events.Events.Count, events.UnackedCount);

        AckEventsResult acked = await client.AckEventsAsync(events.Events.Select(e => e.Event.Id));

        Assert.Equal(events.Events.Count, acked.Acked);
        Assert.Equal(0, acked.Remaining);
    }

    [Fact]
    public async Task Engine_errors_arrive_as_typed_exceptions_with_their_codes()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();

        FreezeApiException denied = await Assert.ThrowsAsync<FreezeApiException>(() => client.CommitFileAsync(@"C:\Windows\System32\config\SAM"));
        Assert.Equal(ErrorCodes.ExclusionDenied, denied.Code);

        FreezeApiException missing = await Assert.ThrowsAsync<FreezeApiException>(
            () => client.EndMaintenanceAsync(new EndMaintenanceRequest { MaintenanceId = "nope" }));
        Assert.Equal(ErrorCodes.MaintenanceNotFound, missing.Code);

        FreezeApiException invalid = await Assert.ThrowsAsync<FreezeApiException>(
            () => client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts }));
        Assert.Equal(ErrorCodes.InvalidRequest, invalid.Code);
    }

    [Fact]
    public async Task The_local_password_is_required_of_administrators_once_configured_and_the_client_can_supply_it()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("s3cret", 100_000) }, CancellationToken.None);

        FreezeUnauthorizedException none = await Assert.ThrowsAsync<FreezeUnauthorizedException>(
            () => f.Client().SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));
        Assert.True(none.PasswordRequired);
        Assert.False(none.LockedOut);

        FreezeUnauthorizedException wrong = await Assert.ThrowsAsync<FreezeUnauthorizedException>(
            () => f.Client(o => new FreezeClientOptions { PipeName = o.PipeName, Password = "nope" }).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));
        Assert.True(wrong.PasswordRequired);

        SetModeResult ok = await f.Client(o => new FreezeClientOptions { PipeName = o.PipeName, Password = "s3cret" })
            .SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed });
        Assert.True(ok.Accepted);

        // Reads need no password.
        await f.Client().GetStatusAsync();
    }

    [Fact]
    public async Task Lockout_details_are_available_to_the_caller()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Engine.Host.Engine.SetLocalPasswordAsync(
            new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("s3cret", 100_000) }, CancellationToken.None);
        FreezeEngineClient wrong = f.Client(o => new FreezeClientOptions { PipeName = o.PipeName, Password = "nope" });

        for (int i = 0; i < 5; i++)
        {
            await Assert.ThrowsAsync<FreezeUnauthorizedException>(() => wrong.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));
        }

        FreezeUnauthorizedException locked = await Assert.ThrowsAsync<FreezeUnauthorizedException>(
            () => wrong.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));
        Assert.True(locked.LockedOut);
        Assert.NotNull(locked.RetryAfter);
        Assert.InRange(locked.RetryAfter!.Value.TotalMinutes, 14, 15);
    }

    [Fact]
    public async Task A_recovery_code_flow_works_end_to_end_through_the_pipe()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();
        ProtectionReport report = await client.GetStatusAsync(new StatusRequest { IncludeRecoveryKey = true });
        byte[] secret = Convert.FromBase64String(report.RecoveryKey!.SecretB64);
        await client.AckRecoveryKeyAsync(report.RecoveryKey.KeyId);

        RecoveryChallengeResult challenge = await client.RecoveryChallengeAsync(RecoveryPurposes.ThawNextRestart);
        RecoveryCodes.TryNormalizeDigits(challenge.Challenge, 9, out string digits);
        string code = RecoveryCodes.ComputeResponse(secret, digits, RecoveryPurposes.ThawNextRestart);
        RecoveryRedeemResult redeemed = await client.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = code });

        Assert.True(redeemed.Accepted);

        // A used code cannot be used twice.
        FreezeApiException again = await Assert.ThrowsAsync<FreezeApiException>(
            () => client.RecoveryRedeemAsync(new RecoveryRedeemRequest { Challenge = challenge.Challenge, Code = code }));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, again.Code);
    }

    [Fact]
    public async Task Concurrent_clients_are_all_served()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            Listeners = 3,
        });
        FreezeEngineClient client = f.Client();

        HelloResult[] results = await Task.WhenAll(Enumerable.Range(0, 30).Select(_ => client.HelloAsync()));

        Assert.All(results, r => Assert.Equal("dms-freeze-engine", r.Name));
        Assert.Equal(30, f.Verifier.Calls);
    }

    [Fact]
    public async Task Concurrent_mutations_are_serialised_by_the_engine()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();

        await Task.WhenAll(Enumerable.Range(0, 8).Select(i => client.SetModeAsync(new SetModeRequest
        {
            Mode = i % 2 == 0 ? RequestedMode.Thawed : RequestedMode.Frozen,
            CommandId = $"cmd-{i}",
        })));

        // Eight commands, eight distinct revisions: none overwrote another.
        Assert.Equal(8, f.Engine.Host.Engine.State.RecentCommands.Count);
        Assert.Equal(8, f.Engine.Host.Engine.State.RecentCommands.Select(c => c.CommandId).Distinct().Count());
    }

    [Fact]
    public async Task Another_server_cannot_claim_a_pipe_name_that_is_in_use()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        var second = new PipeServer(
            new PipeServerOptions { PipeName = f.PipeName, TestAllowedSid = PipeFixture.CurrentUserSid() },
            f.Engine.Dispatcher,
            f.Verifier,
            Microsoft.Extensions.Logging.Abstractions.NullLogger.Instance);

        IOException ex = Assert.Throws<IOException>(second.Start);

        Assert.Contains("already owned", ex.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_server_cannot_be_started_twice()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();

        Assert.Throws<InvalidOperationException>(f.Server.Start);
    }

    [Fact]
    public async Task After_the_server_stops_the_pipe_is_gone_and_the_client_says_so_quickly()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Client().HelloAsync();

        await f.Server.StopAsync();

        var watch = Stopwatch.StartNew();
        FreezeEngineUnavailableException ex = await Assert.ThrowsAsync<FreezeEngineUnavailableException>(
            () => f.Client(o => new FreezeClientOptions { PipeName = o.PipeName, ConnectTimeout = TimeSpan.FromMilliseconds(300) }).HelloAsync());
        Assert.True(ex.ServiceNotRunning);
        Assert.True(ex.IsTransient);
        Assert.Equal(ErrorCodes.EngineUnavailable, ex.Code);
        Assert.Contains("not running", ex.Message, StringComparison.Ordinal);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(10), watch.Elapsed.ToString());
    }

    [Fact]
    public async Task A_pipe_that_never_existed_is_reported_as_the_service_not_running()
    {
        var client = new FreezeEngineClient(new FreezeClientOptions
        {
            PipeName = "dms-freeze-test-" + Guid.NewGuid().ToString("N"),
            ConnectTimeout = TimeSpan.FromMilliseconds(300),
        });

        FreezeEngineUnavailableException ex = await Assert.ThrowsAsync<FreezeEngineUnavailableException>(() => client.HelloAsync());

        Assert.True(ex.ServiceNotRunning);
    }

    [Fact]
    public async Task The_server_can_be_stopped_and_started_again()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        await f.Server.StopAsync();

        f.Server.Start();

        Assert.Equal("dms-freeze-engine", (await f.Client().HelloAsync()).Name);
    }
}

public class PipeServerProtocolTests
{
    private static readonly TimeSpan Wait = TimeSpan.FromSeconds(10);

    [Fact]
    public async Task The_caller_is_verified_for_every_request_not_once_per_connection()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        for (int i = 0; i < 4; i++)
        {
            await client.SendHelloAsync($"raw-{i}");
            JsonElement? response = await client.ReadJsonAsync();
            Assert.True(response!.Value.GetProperty("ok").GetBoolean());
            Assert.Equal($"raw-{i}", response.Value.GetProperty("id").GetString());
        }

        Assert.Equal(4, f.Verifier.Calls);
    }

    [Theory]
    [InlineData(CallerKind.Other, ErrorCodes.Unauthorized)]
    [InlineData(CallerKind.Network, ErrorCodes.Unauthorized)]
    [InlineData(CallerKind.NotElevated, ErrorCodes.NotElevated)]
    public async Task A_caller_that_is_not_authorised_is_refused_end_to_end(CallerKind kind, string code)
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        f.Verifier.Override = new CallerInfo(kind, "S-1-5-21-1-2-3-1001", "PC\\bob");

        FreezeClientException ex = await Assert.ThrowsAnyAsync<FreezeClientException>(() => f.Client().GetStatusAsync());

        Assert.Equal(code, ex.Code);
        Assert.Empty(f.Engine.Host.Uwf.MutatingCalls);
    }

    [Fact]
    public async Task A_caller_that_cannot_be_identified_is_refused()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        f.Verifier.Override = new CallerInfo(CallerKind.Other, "unknown", "unknown");

        FreezeUnauthorizedException ex = await Assert.ThrowsAsync<FreezeUnauthorizedException>(
            () => f.Client().SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));

        Assert.Equal(ErrorCodes.Unauthorized, ex.Code);
        Assert.False(ex.PasswordRequired); // this is a refusal of the caller, not a request for a password
        Assert.Null(f.Engine.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_frame_over_the_limit_is_answered_with_an_error_and_the_connection_is_closed()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        // Only the header is sent: the server must refuse on the declared length alone, without waiting for 5 MiB of body.
        await client.SendRawAsync(BitConverter.GetBytes(5 * 1024 * 1024));

        JsonElement? response = await client.ReadJsonAsync();
        Assert.NotNull(response);
        Assert.False(response!.Value.GetProperty("ok").GetBoolean());
        Assert.Equal(ErrorCodes.InvalidRequest, response.Value.GetProperty("error").GetProperty("code").GetString());
        Assert.Contains("limit", response.Value.GetProperty("error").GetProperty("message").GetString());
        Assert.Equal(JsonValueKind.Null, response.Value.GetProperty("id").ValueKind);

        Assert.Equal(FrameStatus.Closed, (await client.ReadFrameAsync(Wait)).Status);
    }

    [Fact]
    public async Task A_configured_smaller_limit_is_enforced()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            MaxRequestBytes = 200,
        });
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        await client.SendAsync(RawPipeClient.Utf8("{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"args\":{\"pad\":\"" + new string('x', 300) + "\"}}"));

        JsonElement? response = await client.ReadJsonAsync();
        Assert.Equal(ErrorCodes.InvalidRequest, response!.Value.GetProperty("error").GetProperty("code").GetString());
    }

    [Fact]
    public async Task The_real_client_refuses_to_send_what_the_engine_would_refuse()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        FreezeEngineClient client = f.Client();

        FreezeRequestTooLargeException ex = await Assert.ThrowsAsync<FreezeRequestTooLargeException>(
            () => client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed, Reason = new string('x', 2 * 1024 * 1024) }));

        Assert.True(ex.Size > ex.Limit);
        Assert.Equal(0, f.Verifier.Calls); // nothing reached the server
    }

    [Fact]
    public async Task An_empty_frame_is_answered_with_an_error_and_the_connection_is_closed()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        await client.SendRawAsync(0, 0, 0, 0);

        JsonElement? response = await client.ReadJsonAsync();
        Assert.Equal(ErrorCodes.InvalidRequest, response!.Value.GetProperty("error").GetProperty("code").GetString());
        Assert.Equal(FrameStatus.Closed, (await client.ReadFrameAsync(Wait)).Status);
    }

    [Fact]
    public async Task Garbage_gets_an_invalid_request_and_the_connection_stays_usable()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        await client.SendAsync(RawPipeClient.Utf8("this is not json"));
        JsonElement? bad = await client.ReadJsonAsync();
        Assert.Equal(ErrorCodes.InvalidRequest, bad!.Value.GetProperty("error").GetProperty("code").GetString());

        await client.SendHelloAsync();
        JsonElement? good = await client.ReadJsonAsync();
        Assert.True(good!.Value.GetProperty("ok").GetBoolean());
    }

    [Fact]
    public async Task A_client_that_stalls_in_the_middle_of_a_frame_is_dropped()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            ReadTimeout = TimeSpan.FromMilliseconds(300),
            IdleTimeout = TimeSpan.FromSeconds(60),
        });
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);
        var watch = Stopwatch.StartNew();

        await client.SendRawAsync(50, 0); // two of the four header bytes, then silence

        Assert.Equal(FrameStatus.Closed, (await client.ReadFrameAsync(Wait)).Status);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(8), watch.Elapsed.ToString());
        Assert.Equal(0, f.Verifier.Calls);
    }

    [Fact]
    public async Task A_client_that_goes_quiet_between_requests_is_dropped_after_the_idle_timeout()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            IdleTimeout = TimeSpan.FromMilliseconds(300),
        });
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);
        await client.SendHelloAsync();
        Assert.NotNull(await client.ReadJsonAsync());

        Assert.Equal(FrameStatus.Closed, (await client.ReadFrameAsync(Wait)).Status);
    }

    [Fact]
    public async Task A_dropped_slow_client_does_not_block_others()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            Listeners = 2,
            ReadTimeout = TimeSpan.FromMilliseconds(500),
        });
        using RawPipeClient stalled = await RawPipeClient.ConnectAsync(f.PipeName);
        await stalled.SendRawAsync(50);

        // The second listener still serves while the first one waits on the stalled client.
        HelloResult hello = await f.Client().HelloAsync();

        Assert.Equal("dms-freeze-engine", hello.Name);
    }

    [Fact]
    public async Task Many_requests_can_share_one_connection()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        for (int i = 0; i < 100; i++)
        {
            await client.SendHelloAsync($"id-{i}");
            JsonElement? response = await client.ReadJsonAsync();
            Assert.Equal($"id-{i}", response!.Value.GetProperty("id").GetString());
        }
    }

    [Fact]
    public async Task A_connection_is_closed_after_the_configured_number_of_requests()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync(name => new PipeServerOptions
        {
            PipeName = name,
            TestAllowedSid = PipeFixture.CurrentUserSid(),
            MaxRequestsPerConnection = 3,
        });
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        for (int i = 0; i < 3; i++)
        {
            await client.SendHelloAsync($"id-{i}");
            Assert.NotNull(await client.ReadJsonAsync());
        }

        Assert.Equal(FrameStatus.Closed, (await client.ReadFrameAsync(Wait)).Status);
    }

    [Fact]
    public async Task Pipelined_requests_are_answered_in_order()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        for (int i = 0; i < 5; i++)
        {
            await client.SendHelloAsync($"p-{i}");
        }

        for (int i = 0; i < 5; i++)
        {
            JsonElement? response = await client.ReadJsonAsync();
            Assert.Equal($"p-{i}", response!.Value.GetProperty("id").GetString());
        }
    }

    [Fact]
    public async Task Requests_after_a_garbage_frame_are_not_confused_with_it()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        using RawPipeClient client = await RawPipeClient.ConnectAsync(f.PipeName);

        await client.SendAsync(RawPipeClient.Utf8("{\"id\":\"a\",\"api_version\":9,\"op\":\"hello\"}"));
        await client.SendAsync(RawPipeClient.Utf8("{\"id\":\"b\",\"api_version\":1,\"op\":\"nope\"}"));
        await client.SendHelloAsync("c");

        JsonElement? a = await client.ReadJsonAsync();
        JsonElement? b = await client.ReadJsonAsync();
        JsonElement? c = await client.ReadJsonAsync();

        Assert.Equal(ErrorCodes.UnsupportedApiVersion, a!.Value.GetProperty("error").GetProperty("code").GetString());
        Assert.Equal(ErrorCodes.InvalidRequest, b!.Value.GetProperty("error").GetProperty("code").GetString());
        Assert.True(c!.Value.GetProperty("ok").GetBoolean());
    }
}

public class PipeServerTimeoutTests
{
    [Fact]
    public async Task A_timeout_reported_by_the_engine_reaches_the_caller_as_a_timeout_exception()
    {
        using var release = new ManualResetEventSlim(false);
        await using PipeFixture f = await PipeFixture.CreateAsync(
            dispatcherOptions: new OpDispatcherOptions { MutationTimeout = TimeSpan.FromMilliseconds(300) },
            configureHost: host => host.Uwf.Intercept = call =>
            {
                if (call == "commit_file")
                {
                    release.Wait(TimeSpan.FromSeconds(30));
                }

                return null;
            });
        try
        {
            FreezeTimeoutException ex = await Assert.ThrowsAsync<FreezeTimeoutException>(() => f.Client().CommitFileAsync(@"C:\Data\report.txt"));

            Assert.True(ex.ReportedByEngine);
            Assert.True(ex.IsTransient);
            Assert.Equal(ErrorCodes.Timeout, ex.Code);
        }
        finally
        {
            release.Set();
        }
    }

    [Fact]
    public async Task A_client_side_timeout_is_a_timeout_exception_that_the_engine_did_not_report()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        f.Engine.Host.Uwf.ReadDelay = TimeSpan.FromSeconds(3); // after start-up: reconciliation reads the provider too
        FreezeEngineClient client = f.Client(o => new FreezeClientOptions { PipeName = o.PipeName, ReadTimeout = TimeSpan.FromMilliseconds(300) });
        var watch = Stopwatch.StartNew();

        FreezeTimeoutException ex = await Assert.ThrowsAsync<FreezeTimeoutException>(() => client.GetStatusAsync(new StatusRequest { Refresh = true }));

        Assert.False(ex.ReportedByEngine);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(3), watch.Elapsed.ToString());
    }

    [Fact]
    public async Task Cancelling_a_call_is_an_operation_cancelled_exception_not_a_timeout()
    {
        await using PipeFixture f = await PipeFixture.CreateAsync();
        f.Engine.Host.Uwf.ReadDelay = TimeSpan.FromSeconds(3); // after start-up: reconciliation reads the provider too
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMilliseconds(200));

        await Assert.ThrowsAnyAsync<OperationCanceledException>(
            () => f.Client().GetStatusAsync(new StatusRequest { Refresh = true }, cancellation.Token));
    }

    [Fact]
    public async Task A_client_without_access_is_told_to_elevate()
    {
        // No test principal on the pipe: only SYSTEM and elevated administrators may connect.
        await using PipeFixture f = await PipeFixture.CreateAsync(allowCurrentUser: false);
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        bool elevated = identity.IsSystem || new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator);

        if (elevated)
        {
            Assert.Equal("dms-freeze-engine", (await f.Client().HelloAsync()).Name);
            return;
        }

        FreezeNotElevatedException ex = await Assert.ThrowsAsync<FreezeNotElevatedException>(() => f.Client().HelloAsync());
        Assert.Equal(ErrorCodes.NotElevated, ex.Code);
        Assert.Contains("elevated", ex.Message, StringComparison.Ordinal);
    }
}
