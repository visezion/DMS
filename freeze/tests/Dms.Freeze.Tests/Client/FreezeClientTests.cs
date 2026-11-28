using System.Buffers.Binary;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Tests.Protocol;
using Xunit;

namespace Dms.Freeze.Tests.Client;

/// <summary>
/// A scripted engine for client tests: it collects the request the client wrote and answers with whatever the test returns (or closes
/// without answering, or stalls). No pipe involved.
/// </summary>
internal sealed class ScriptedTransport : IFreezeTransport
{
    /// <summary>Gets the request JSON, returns the raw bytes to send back (a complete frame), <c>null</c> to close without answering.</summary>
    public Func<JsonElement, byte[]?> Respond { get; set; } = _ => null;

    public Exception? ConnectFailure { get; set; }

    public TimeSpan ResponseDelay { get; set; }

    public int Connections { get; private set; }

    public List<JsonElement> Requests { get; } = new();

    public static byte[] Frame(string json) => ScriptedStream.Frame(json);

    public static byte[] Ok(JsonElement request, object? result = null, string? idOverride = null, int apiVersion = 1)
    {
        string id = idOverride ?? request.GetProperty("id").GetString()!;
        return Frame(JsonSerializer.Serialize(new Dictionary<string, object?>
        {
            ["api_version"] = apiVersion,
            ["id"] = id,
            ["ok"] = true,
            ["result"] = result ?? new { },
        }, FreezeJson.Options));
    }

    public static byte[] Error(JsonElement request, string code, string message, object? details = null)
    {
        var error = new Dictionary<string, object?> { ["code"] = code, ["message"] = message };
        if (details is not null)
        {
            error["details"] = details;
        }

        return Frame(JsonSerializer.Serialize(new Dictionary<string, object?>
        {
            ["api_version"] = 1,
            ["id"] = request.GetProperty("id").GetString(),
            ["ok"] = false,
            ["error"] = error,
        }));
    }

    public async Task<Stream> ConnectAsync(TimeSpan timeout, CancellationToken cancellationToken)
    {
        Connections++;
        if (ConnectFailure is not null)
        {
            throw ConnectFailure;
        }

        await Task.CompletedTask;
        return new ScriptedPeer(this);
    }

    private sealed class ScriptedPeer : Stream
    {
        private readonly ScriptedTransport _owner;
        private readonly MemoryStream _written = new();
        private MemoryStream? _answer;

        public ScriptedPeer(ScriptedTransport owner) => _owner = owner;

        public override async ValueTask<int> ReadAsync(Memory<byte> buffer, CancellationToken cancellationToken = default)
        {
            if (_answer is null)
            {
                byte[] all = _written.ToArray();
                uint length = BinaryPrimitives.ReadUInt32LittleEndian(all);
                using JsonDocument document = JsonDocument.Parse(all.AsMemory(4, (int)length));
                JsonElement request = document.RootElement.Clone();
                _owner.Requests.Add(request);

                if (_owner.ResponseDelay > TimeSpan.Zero)
                {
                    await Task.Delay(_owner.ResponseDelay, cancellationToken).ConfigureAwait(false);
                }

                _answer = new MemoryStream(_owner.Respond(request) ?? []);
            }

            return await _answer.ReadAsync(buffer, cancellationToken).ConfigureAwait(false);
        }

        public override ValueTask WriteAsync(ReadOnlyMemory<byte> buffer, CancellationToken cancellationToken = default)
        {
            _written.Write(buffer.Span);
            return ValueTask.CompletedTask;
        }

        public override bool CanRead => true;

        public override bool CanSeek => false;

        public override bool CanWrite => true;

        public override long Length => throw new NotSupportedException();

        public override long Position
        {
            get => throw new NotSupportedException();
            set => throw new NotSupportedException();
        }

        public override void Flush()
        {
        }

        public override Task FlushAsync(CancellationToken cancellationToken) => Task.CompletedTask;

        public override int Read(byte[] buffer, int offset, int count) => throw new NotSupportedException();

        public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();

        public override void SetLength(long value) => throw new NotSupportedException();

        public override void Write(byte[] buffer, int offset, int count) => _written.Write(buffer, offset, count);
    }
}

public class FreezeClientRequestTests
{
    private static FreezeEngineClient ClientFor(ScriptedTransport transport, FreezeClientOptions? options = null) =>
        new(options ?? new FreezeClientOptions(), transport);

    [Fact]
    public async Task A_request_is_the_documented_envelope()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult { Version = "1.2.3" }) };

        HelloResult hello = await ClientFor(transport).HelloAsync();

        Assert.Equal("1.2.3", hello.Version);
        JsonElement request = Assert.Single(transport.Requests);
        Assert.Equal(1, request.GetProperty("api_version").GetInt32());
        Assert.Equal("hello", request.GetProperty("op").GetString());
        Assert.True(Guid.TryParse(request.GetProperty("id").GetString(), out _));
        Assert.False(request.TryGetProperty("auth", out _));
    }

    [Fact]
    public async Task Every_call_has_a_fresh_request_id()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult()) };
        FreezeEngineClient client = ClientFor(transport);

        await client.HelloAsync();
        await client.HelloAsync();

        Assert.NotEqual(transport.Requests[0].GetProperty("id").GetString(), transport.Requests[1].GetProperty("id").GetString());
        Assert.Equal(2, transport.Connections); // one connection per call
    }

    [Fact]
    public async Task Arguments_use_the_wire_names_and_enum_values_of_the_contract()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new SetModeResult()) };

        await ClientFor(transport).SetModeAsync(new SetModeRequest
        {
            Mode = RequestedMode.ThawedRestarts,
            Restarts = 3,
            Reason = "lab",
            CommandId = "cmd-1",
            Restart = new RestartRequest { When = RestartWhen.IfNoUsers, DelaySeconds = 90, Message = "back soon" },
        });

        JsonElement args = transport.Requests[0].GetProperty("args");
        Assert.Equal("thawed_restarts", args.GetProperty("mode").GetString());
        Assert.Equal(3, args.GetProperty("restarts").GetInt32());
        Assert.Equal("lab", args.GetProperty("reason").GetString());
        Assert.Equal("cmd-1", args.GetProperty("command_id").GetString());
        Assert.Equal("if_no_users", args.GetProperty("restart").GetProperty("when").GetString());
        Assert.Equal(90, args.GetProperty("restart").GetProperty("delay_seconds").GetInt32());
    }

    [Theory]
    [InlineData("get_status")]
    [InlineData("get_events")]
    [InlineData("diagnostics")]
    public async Task Calls_without_arguments_still_send_their_defaults(string op)
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r) };
        FreezeEngineClient client = ClientFor(transport);

        try
        {
            switch (op)
            {
                case "get_status":
                    await client.GetStatusAsync();
                    break;
                case "get_events":
                    await client.GetEventsAsync();
                    break;
                default:
                    await client.DiagnosticsAsync();
                    break;
            }
        }
        catch (FreezeProtocolException)
        {
            // An empty result object may not be a valid report; only the request matters here.
        }

        JsonElement request = transport.Requests[0];
        Assert.Equal(op, request.GetProperty("op").GetString());
        Assert.Equal(JsonValueKind.Object, request.GetProperty("args").ValueKind);
    }

    [Fact]
    public async Task The_status_request_asks_for_the_recovery_key_only_when_told_to()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new ProtectionReport()) };
        FreezeEngineClient client = ClientFor(transport);

        await client.GetStatusAsync();
        await client.GetStatusAsync(new StatusRequest { IncludeRecoveryKey = true, MaxEvents = 10 });

        Assert.False(transport.Requests[0].GetProperty("args").GetProperty("include_recovery_key").GetBoolean());
        JsonElement second = transport.Requests[1].GetProperty("args");
        Assert.True(second.GetProperty("include_recovery_key").GetBoolean());
        Assert.Equal(10, second.GetProperty("max_events").GetInt32());
    }

    [Fact]
    public async Task Credentials_are_sent_in_auth_and_only_when_configured()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new SetModeResult()) };

        await ClientFor(transport, new FreezeClientOptions { Password = "s3cret" }).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed });
        await ClientFor(transport, new FreezeClientOptions { RecoveryToken = "tok" }).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed });
        await ClientFor(transport, new FreezeClientOptions { Password = "", RecoveryToken = "" }).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed });

        Assert.Equal("s3cret", transport.Requests[0].GetProperty("auth").GetProperty("password").GetString());
        Assert.Equal(JsonValueKind.Null, transport.Requests[0].GetProperty("auth").GetProperty("recovery_token").ValueKind);
        Assert.Equal("tok", transport.Requests[1].GetProperty("auth").GetProperty("recovery_token").GetString());
        Assert.False(transport.Requests[2].TryGetProperty("auth", out _));
    }

    [Fact]
    public async Task A_password_never_appears_in_an_exception_message()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, ErrorCodes.Unauthorized, "Incorrect password.", new { password_required = true }) };

        FreezeUnauthorizedException ex = await Assert.ThrowsAsync<FreezeUnauthorizedException>(
            () => ClientFor(transport, new FreezeClientOptions { Password = "hunter2-very-secret" }).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed }));

        Assert.DoesNotContain("hunter2-very-secret", ex.ToString(), StringComparison.Ordinal);
    }

    [Fact]
    public async Task A_request_over_the_limit_is_refused_before_connecting()
    {
        var transport = new ScriptedTransport();

        FreezeRequestTooLargeException ex = await Assert.ThrowsAsync<FreezeRequestTooLargeException>(
            () => ClientFor(transport).SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed, Reason = new string('x', 1024 * 1024 + 10) }));

        Assert.Equal(0, transport.Connections);
        Assert.Equal(1024 * 1024, ex.Limit);
        Assert.Equal(ErrorCodes.InvalidRequest, ex.Code);
    }

    [Fact]
    public async Task Bad_arguments_are_rejected_locally()
    {
        FreezeEngineClient client = ClientFor(new ScriptedTransport());

        await Assert.ThrowsAsync<ArgumentNullException>(() => client.SetModeAsync(null!));
        await Assert.ThrowsAsync<ArgumentNullException>(() => client.ConfigureAsync(null!));
        await Assert.ThrowsAsync<ArgumentNullException>(() => client.AckEventsAsync(null!));
        await Assert.ThrowsAsync<ArgumentException>(() => client.AckRecoveryKeyAsync(" "));
        await Assert.ThrowsAsync<ArgumentException>(() => client.RecoveryChallengeAsync(string.Empty));
        await Assert.ThrowsAsync<ArgumentException>(() => client.CommitFileAsync(string.Empty));
        await Assert.ThrowsAsync<ArgumentException>(() => client.SetLocalPasswordAsync(" "));
    }

    [Fact]
    public async Task Typed_results_are_deserialised_from_the_wire_shape()
    {
        var transport = new ScriptedTransport
        {
            Respond = r => r.GetProperty("op").GetString() switch
            {
                "ack_events" => ScriptedTransport.Ok(r, new AckEventsResult { Acked = 2, Remaining = 5 }),
                "recovery_challenge" => ScriptedTransport.Ok(r, new RecoveryChallengeResult { Challenge = "123-456-789", Purpose = "unlock_console_60m", ExpiresAt = new DateTimeOffset(2026, 11, 28, 10, 0, 0, TimeSpan.Zero) }),
                "commit_file" => ScriptedTransport.Ok(r, new CommitResult { Target = @"C:\Data\a.txt" }),
                _ => null,
            },
        };
        FreezeEngineClient client = ClientFor(transport);

        AckEventsResult ack = await client.AckEventsAsync(["a", "b"]);
        RecoveryChallengeResult challenge = await client.RecoveryChallengeAsync("unlock_console_60m");
        CommitResult commit = await client.CommitFileAsync(@"C:\Data\a.txt");

        Assert.Equal(2, ack.Acked);
        Assert.Equal(5, ack.Remaining);
        Assert.Equal("123-456-789", challenge.Challenge);
        Assert.Equal(new DateTimeOffset(2026, 11, 28, 10, 0, 0, TimeSpan.Zero), challenge.ExpiresAt);
        Assert.Equal(@"C:\Data\a.txt", commit.Target);
        Assert.Equal(new[] { "a", "b" }, transport.Requests[0].GetProperty("args").GetProperty("ids").EnumerateArray().Select(e => e.GetString()));
    }

    [Fact]
    public async Task Unknown_fields_in_a_result_are_ignored_so_a_newer_engine_still_works()
    {
        var transport = new ScriptedTransport
        {
            Respond = r => ScriptedTransport.Frame(
                "{\"api_version\":1,\"id\":\"" + r.GetProperty("id").GetString() + "\",\"ok\":true,\"result\":{\"acked\":1,\"remaining\":0,\"shiny_new_field\":{\"a\":[1,2]}}}"),
        };

        AckEventsResult result = await ClientFor(transport).AckEventsAsync(["x"]);

        Assert.Equal(1, result.Acked);
    }

    [Fact]
    public async Task A_full_protection_report_survives_the_round_trip_unchanged()
    {
        ProtectionReport sent = new()
        {
            CollectedAt = new DateTimeOffset(2026, 11, 27, 10, 0, 0, TimeSpan.Zero),
            Source = ReportSource.Engine,
            ActiveProvider = "uwf",
            RequestedMode = RequestedMode.ThawedRestarts,
            EffectiveState = EffectiveState.Unprotected,
            ThawRestartsRemaining = 2,
            StateRevision = 17,
            Events = [new EngineEvent { Id = "e1", Type = "mode_changed", Severity = EventSeverity.Info, OccurredAt = new DateTimeOffset(2026, 11, 27, 9, 0, 0, TimeSpan.Zero) }],
            Errors = [new ReportError { Code = "state_not_durable", Message = "x", Severity = EventSeverity.Critical }],
            RecoveryKey = new RecoveryKeyReport { KeyId = "k1", SecretB64 = "c2VjcmV0" },
        };
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, sent) };

        ProtectionReport received = await ClientFor(transport).GetStatusAsync();

        Assert.Equal(FreezeJson.Serialize(sent), FreezeJson.Serialize(received));
        Assert.Equal(RequestedMode.ThawedRestarts, received.RequestedMode);
        Assert.Equal("state_not_durable", received.Errors[0].Code);
        Assert.Equal("c2VjcmV0", received.RecoveryKey!.SecretB64);
    }
}

public class FreezeClientErrorTests
{
    private static FreezeEngineClient ClientFor(ScriptedTransport transport, FreezeClientOptions? options = null) =>
        new(options ?? new FreezeClientOptions(), transport);

    private static Task<HelloResult> Hello(ScriptedTransport transport, FreezeClientOptions? options = null) => ClientFor(transport, options).HelloAsync();

    [Fact]
    public async Task Unauthorized_carries_the_password_and_lockout_details()
    {
        var transport = new ScriptedTransport
        {
            Respond = r => ScriptedTransport.Error(r, ErrorCodes.Unauthorized, "Too many failed password attempts.",
                new { password_required = true, locked_out = true, retry_after_seconds = 840 }),
        };

        FreezeUnauthorizedException ex = await Assert.ThrowsAsync<FreezeUnauthorizedException>(() => Hello(transport));

        Assert.True(ex.PasswordRequired);
        Assert.True(ex.LockedOut);
        Assert.Equal(TimeSpan.FromSeconds(840), ex.RetryAfter);
        Assert.Equal(ErrorCodes.Unauthorized, ex.Code);
        Assert.False(ex.IsTransient);
    }

    [Fact]
    public async Task Unauthorized_without_details_has_safe_defaults()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, ErrorCodes.Unauthorized, "No.") };

        FreezeUnauthorizedException ex = await Assert.ThrowsAsync<FreezeUnauthorizedException>(() => Hello(transport));

        Assert.False(ex.PasswordRequired);
        Assert.False(ex.LockedOut);
        Assert.Null(ex.RetryAfter);
        Assert.Empty(ex.Details);
    }

    [Fact]
    public async Task A_timeout_reported_by_the_engine_is_a_timeout_exception()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, ErrorCodes.Timeout, "'configure' did not finish within 240 seconds.") };

        FreezeTimeoutException ex = await Assert.ThrowsAsync<FreezeTimeoutException>(() => Hello(transport));

        Assert.True(ex.ReportedByEngine);
        Assert.True(ex.IsTransient);
    }

    [Fact]
    public async Task Not_elevated_from_the_engine_is_a_not_elevated_exception()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, ErrorCodes.NotElevated, "Run as administrator.") };

        FreezeNotElevatedException ex = await Assert.ThrowsAsync<FreezeNotElevatedException>(() => Hello(transport));

        Assert.Equal(ErrorCodes.NotElevated, ex.Code);
    }

    [Fact]
    public async Task An_unsupported_api_version_error_is_typed()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, ErrorCodes.UnsupportedApiVersion, "no", new { requested = 2 }) };

        FreezeUnsupportedApiVersionException ex = await Assert.ThrowsAsync<FreezeUnsupportedApiVersionException>(() => Hello(transport));

        Assert.Equal(2L, ex.Details["requested"]);
    }

    [Theory]
    [InlineData(ErrorCodes.StateConflict)]
    [InlineData(ErrorCodes.ExclusionDenied)]
    [InlineData(ErrorCodes.InvalidRequest)]
    [InlineData(ErrorCodes.MaintenanceActive)]
    [InlineData(ErrorCodes.MaintenanceNotFound)]
    [InlineData(ErrorCodes.RecoveryCodeInvalid)]
    [InlineData(ErrorCodes.RecoveryLockedOut)]
    [InlineData(ErrorCodes.ProviderUnavailable)]
    [InlineData(ErrorCodes.EditionUnsupported)]
    [InlineData(ErrorCodes.RestartRequired)]
    [InlineData(ErrorCodes.OverlayCritical)]
    [InlineData(ErrorCodes.VerificationFailed)]
    [InlineData(ErrorCodes.InternalError)]
    public async Task Every_other_engine_error_keeps_its_code(string code)
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Error(r, code, "because") };

        FreezeApiException ex = await Assert.ThrowsAsync<FreezeApiException>(() => Hello(transport));

        Assert.Equal(code, ex.Code);
        Assert.Equal("because", ex.Message);
        Assert.Equal(code == ErrorCodes.RestartRequired, ex.IsRestartRequired);
    }

    [Fact]
    public async Task Error_details_are_converted_to_plain_values()
    {
        var transport = new ScriptedTransport
        {
            Respond = r => ScriptedTransport.Error(r, ErrorCodes.StateConflict, "conflict",
                new { flag = true, count = 3, ratio = 0.5, name = "x", nothing = (string?)null, list = new[] { 1, 2 }, nested = new { a = "b" } }),
        };

        FreezeApiException ex = await Assert.ThrowsAsync<FreezeApiException>(() => Hello(transport));

        Assert.Equal(true, ex.Details["flag"]);
        Assert.Equal(3L, ex.Details["count"]);
        Assert.Equal(0.5, ex.Details["ratio"]);
        Assert.Equal("x", ex.Details["name"]);
        Assert.Null(ex.Details["nothing"]);
        Assert.Equal(new object?[] { 1L, 2L }, ((List<object?>)ex.Details["list"]!).ToArray());
        Assert.Equal("b", ((Dictionary<string, object?>)ex.Details["nested"]!)["a"]);
    }

    [Fact]
    public async Task An_error_without_an_id_is_accepted_because_the_engine_could_not_parse_the_request()
    {
        var transport = new ScriptedTransport
        {
            Respond = _ => ScriptedTransport.Frame("{\"api_version\":1,\"id\":null,\"ok\":false,\"error\":{\"code\":\"invalid_request\",\"message\":\"The request is not valid JSON.\"}}"),
        };

        FreezeApiException ex = await Assert.ThrowsAsync<FreezeApiException>(() => Hello(transport));

        Assert.Equal(ErrorCodes.InvalidRequest, ex.Code);
    }

    public static TheoryData<string> BrokenAnswers => new()
    {
        "not json",
        "[]",
        "42",
        "{}",
        "{\"api_version\":1,\"id\":\"ID\"}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":\"yes\",\"result\":{}}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":true}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":true,\"result\":null}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":true,\"result\":\"text\"}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":true,\"result\":{\"max_request_bytes\":\"many\"}}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":false}",
        "{\"api_version\":1,\"id\":\"ID\",\"ok\":false,\"error\":\"nope\"}",
    };

    [Theory]
    [MemberData(nameof(BrokenAnswers))]
    public async Task An_answer_that_is_not_a_valid_response_is_a_protocol_error(string answer)
    {
        var transport = new ScriptedTransport
        {
            Respond = r => ScriptedTransport.Frame(answer.Replace("ID", r.GetProperty("id").GetString(), StringComparison.Ordinal)),
        };

        FreezeClientException ex = await Assert.ThrowsAnyAsync<FreezeClientException>(() => Hello(transport));

        Assert.True(ex is FreezeProtocolException, ex.GetType().Name + ": " + ex.Message);
        Assert.Equal(ErrorCodes.InternalError, ex.Code);
    }

    [Fact]
    public async Task An_answer_for_another_request_is_refused()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult(), idOverride: "someone-elses-request") };

        FreezeProtocolException ex = await Assert.ThrowsAsync<FreezeProtocolException>(() => Hello(transport));

        Assert.Contains("different request", ex.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task An_answer_with_a_different_api_version_is_refused()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult(), apiVersion: 2) };

        await Assert.ThrowsAsync<FreezeUnsupportedApiVersionException>(() => Hello(transport));
    }

    [Fact]
    public async Task An_engine_that_closes_without_answering_is_unavailable()
    {
        var transport = new ScriptedTransport { Respond = _ => null };

        FreezeEngineUnavailableException ex = await Assert.ThrowsAsync<FreezeEngineUnavailableException>(() => Hello(transport));

        Assert.False(ex.ServiceNotRunning);
        Assert.True(ex.IsTransient);
    }

    [Fact]
    public async Task A_half_delivered_answer_is_unavailable()
    {
        var transport = new ScriptedTransport { Respond = _ => ScriptedTransport.Frame("{\"api_version\":1,\"ok\":true}")[..10] };

        await Assert.ThrowsAsync<FreezeEngineUnavailableException>(() => Hello(transport));
    }

    [Fact]
    public async Task An_answer_over_the_response_limit_is_a_protocol_error()
    {
        var transport = new ScriptedTransport { Respond = _ => ScriptedTransport.Frame(new string(' ', 100)) };

        FreezeProtocolException ex = await Assert.ThrowsAsync<FreezeProtocolException>(
            () => Hello(transport, new FreezeClientOptions { MaxResponseBytes = 50 }));

        Assert.Contains("limit", ex.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task An_empty_answer_frame_is_a_protocol_error()
    {
        var transport = new ScriptedTransport { Respond = _ => [0, 0, 0, 0] };

        await Assert.ThrowsAsync<FreezeProtocolException>(() => Hello(transport));
    }

    [Fact]
    public async Task Connection_failures_surface_as_their_typed_exceptions()
    {
        var unavailable = new ScriptedTransport { ConnectFailure = new FreezeEngineUnavailableException("not running", serviceNotRunning: true) };
        var denied = new ScriptedTransport { ConnectFailure = new FreezeNotElevatedException("denied") };

        Assert.True((await Assert.ThrowsAsync<FreezeEngineUnavailableException>(() => Hello(unavailable))).ServiceNotRunning);
        await Assert.ThrowsAsync<FreezeNotElevatedException>(() => Hello(denied));
    }

    [Fact]
    public async Task A_lost_connection_is_unavailable_not_a_raw_io_exception()
    {
        var transport = new ScriptedTransport { ConnectFailure = null, Respond = _ => throw new IOException("The pipe has been ended.") };

        FreezeEngineUnavailableException ex = await Assert.ThrowsAsync<FreezeEngineUnavailableException>(() => Hello(transport));

        Assert.IsType<IOException>(ex.InnerException);
    }

    [Fact]
    public async Task A_slow_engine_is_a_client_side_timeout()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult()), ResponseDelay = TimeSpan.FromSeconds(5) };

        FreezeTimeoutException ex = await Assert.ThrowsAsync<FreezeTimeoutException>(
            () => Hello(transport, new FreezeClientOptions { ReadTimeout = TimeSpan.FromMilliseconds(200) }));

        Assert.False(ex.ReportedByEngine);
        Assert.Contains("'hello'", ex.Message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Changes_get_the_longer_mutation_timeout_and_reads_the_shorter_one()
    {
        // Wide margins: under a loaded parallel test run the 150 ms timer can fire late, so the response is held
        // back far longer than any plausible scheduling delay (a 600 ms delay was observed to flake).
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new SetModeResult()), ResponseDelay = TimeSpan.FromSeconds(3) };
        var options = new FreezeClientOptions { ReadTimeout = TimeSpan.FromMilliseconds(150), MutationTimeout = TimeSpan.FromSeconds(30) };
        FreezeEngineClient client = ClientFor(transport, options);

        // The mutation waits out the delay; the read gives up.
        Assert.True((await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Thawed })).Accepted);
        await Assert.ThrowsAsync<FreezeTimeoutException>(() => client.GetStatusAsync());
    }

    [Fact]
    public async Task Cancelling_a_call_is_not_a_typed_timeout()
    {
        var transport = new ScriptedTransport { Respond = r => ScriptedTransport.Ok(r, new HelloResult()), ResponseDelay = TimeSpan.FromSeconds(5) };
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMilliseconds(150));

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => ClientFor(transport).HelloAsync(cancellation.Token));
    }

    [Fact]
    public void Only_the_conditions_worth_retrying_are_transient()
    {
        Assert.True(new FreezeEngineUnavailableException("x").IsTransient);
        Assert.True(new FreezeTimeoutException("x").IsTransient);
        Assert.False(new FreezeNotElevatedException("x").IsTransient);
        Assert.False(new FreezeProtocolException("x").IsTransient);
        Assert.False(new FreezeApiException(ErrorCodes.StateConflict, "x").IsTransient);
        Assert.False(new FreezeUnauthorizedException("x").IsTransient);
        Assert.False(new FreezeRequestTooLargeException(10, 5).IsTransient);
    }

    [Fact]
    public void Every_exception_carries_a_contract_error_code()
    {
        FreezeClientException[] all =
        [
            new FreezeEngineUnavailableException("x"), new FreezeNotElevatedException("x"), new FreezeTimeoutException("x"),
            new FreezeProtocolException("x"), new FreezeRequestTooLargeException(2, 1), new FreezeApiException(ErrorCodes.StateConflict, "x"),
            new FreezeUnauthorizedException("x"), new FreezeUnsupportedApiVersionException("x"),
        ];

        Assert.All(all, e => Assert.True(ErrorCodes.IsKnown(e.Code), e.Code));
    }
}
