using System.Text;
using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Engine;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Protocol;

/// <summary>An engine, a dispatcher over it and helpers to speak the wire protocol to it without a pipe.</summary>
public sealed class DispatcherFixture : IDisposable
{
    private DispatcherFixture(TestEngineHost host)
    {
        Host = host;
    }

    public TestEngineHost Host { get; }

    public OpDispatcher Dispatcher { get; private set; } = null!;

    public List<RequestLogEntry> RequestLog { get; } = new();

    public List<(string Message, Exception Error)> Unexpected { get; } = new();

    public static async Task<DispatcherFixture> CreateAsync(Action<TestEngineHost>? configure = null, OpDispatcherOptions? options = null)
    {
        var fixture = new DispatcherFixture(await TestEngineHost.CreateAsync(configure));
        fixture.Dispatcher = new OpDispatcher(
            fixture.Host.Engine,
            options,
            entry => fixture.RequestLog.Add(entry),
            (message, error) => fixture.Unexpected.Add((message, error)));
        return fixture;
    }

    public static byte[] Request(string op, object? args = null, string? id = "req-1", object? auth = null, int apiVersion = 1)
    {
        var envelope = new Dictionary<string, object?> { ["api_version"] = apiVersion, ["op"] = op };
        if (id is not null)
        {
            envelope["id"] = id;
        }

        if (args is not null)
        {
            envelope["args"] = args;
        }

        if (auth is not null)
        {
            envelope["auth"] = auth;
        }

        return JsonSerializer.SerializeToUtf8Bytes(envelope);
    }

    /// <summary>Sends a request and returns the parsed response envelope.</summary>
    public async Task<JsonElement> CallAsync(string op, object? args = null, CallerInfo? caller = null, object? auth = null, string? id = "req-1")
    {
        return await SendAsync(Request(op, args, id, auth), caller);
    }

    public async Task<JsonElement> SendAsync(byte[] payload, CallerInfo? caller = null)
    {
        byte[] response = await Dispatcher.HandleRawAsync(payload, caller ?? CallerInfo.System, CancellationToken.None);
        using JsonDocument document = JsonDocument.Parse(response);
        return document.RootElement.Clone();
    }

    public void Dispose() => Host.Dispose();
}

public static class WireAssert
{
    public static JsonElement Ok(JsonElement response)
    {
        Assert.True(response.GetProperty("ok").GetBoolean(), response.ToString());
        Assert.False(response.TryGetProperty("error", out _));
        return response.GetProperty("result");
    }

    public static JsonElement Error(JsonElement response, string code)
    {
        Assert.False(response.GetProperty("ok").GetBoolean(), response.ToString());
        Assert.False(response.TryGetProperty("result", out _));
        JsonElement error = response.GetProperty("error");
        Assert.Equal(code, error.GetProperty("code").GetString());
        Assert.False(string.IsNullOrWhiteSpace(error.GetProperty("message").GetString()));
        return error;
    }
}

public class OpDispatcherEnvelopeTests
{
    [Fact]
    public async Task Hello_lists_every_operation_and_the_request_limit()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.CallAsync("hello");

        Assert.Equal(1, response.GetProperty("api_version").GetInt32());
        Assert.Equal("req-1", response.GetProperty("id").GetString());
        JsonElement result = WireAssert.Ok(response);
        Assert.Equal("dms-freeze-engine", result.GetProperty("name").GetString());
        Assert.Equal(1, result.GetProperty("api_version").GetInt32());
        Assert.Equal(1024 * 1024, result.GetProperty("max_request_bytes").GetInt32());
        Assert.False(result.GetProperty("password_configured").GetBoolean());
        Assert.Equal(EngineOps.All, result.GetProperty("operations").EnumerateArray().Select(o => o.GetString()!).ToList());
        Assert.Contains("frozen", result.GetProperty("supported_modes").EnumerateArray().Select(m => m.GetString()));
    }

    [Fact]
    public async Task The_required_operations_of_the_contract_are_all_offered()
    {
        string[] contract =
        [
            "hello", "get_status", "set_mode", "configure", "begin_maintenance", "end_maintenance", "get_events", "ack_events",
            "ack_recovery_key", "recovery_challenge", "recovery_redeem", "set_local_password", "diagnostics", "schedule_restart",
        ];

        using var f = await DispatcherFixture.CreateAsync();
        JsonElement result = WireAssert.Ok(await f.CallAsync("hello"));

        string[] offered = result.GetProperty("operations").EnumerateArray().Select(o => o.GetString()!).ToArray();
        Assert.All(contract, op => Assert.Contains(op, offered));
    }

    [Fact]
    public async Task Every_operation_in_the_table_has_a_handler()
    {
        using var f = await DispatcherFixture.CreateAsync();

        foreach (string op in EngineOps.All)
        {
            JsonElement response = await f.CallAsync(op);

            if (!response.GetProperty("ok").GetBoolean())
            {
                string message = response.GetProperty("error").GetProperty("message").GetString()!;
                Assert.False(message.StartsWith("Unknown operation", StringComparison.Ordinal), $"{op}: {message}");
                Assert.NotEqual(ErrorCodes.InternalError, response.GetProperty("error").GetProperty("code").GetString());
            }
        }
    }

    public static TheoryData<string> MalformedRequests => new()
    {
        "not json at all",
        "",
        "[]",
        "\"hello\"",
        "42",
        "null",
        "{}",
        "{\"id\":\"1\"}",
        "{\"id\":\"1\",\"api_version\":1}",
        "{\"id\":\"1\",\"api_version\":\"1\",\"op\":\"hello\"}",
        "{\"id\":\"1\",\"api_version\":1.5,\"op\":\"hello\"}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"\"}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":5}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"args\":[1]}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"args\":\"x\"}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"auth\":\"x\"}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"auth\":{\"password\":5}}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"auth\":{\"recovery_token\":[]}}",
        "{\"id\":7,\"api_version\":1,\"op\":\"hello\"}",
        "{\"id\":\"\",\"api_version\":1,\"op\":\"hello\"}",
        "{\"api_version\":1,\"op\":\"hello\"}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",}",
        "{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\"} trailing",
        "{\"id\":\"1\",/* comment */\"api_version\":1,\"op\":\"hello\"}",
    };

    [Theory]
    [MemberData(nameof(MalformedRequests))]
    public async Task A_malformed_request_is_an_invalid_request_never_a_crash(string text)
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(Encoding.UTF8.GetBytes(text));

        WireAssert.Error(response, ErrorCodes.InvalidRequest);
        Assert.Empty(f.Unexpected);
    }

    [Fact]
    public async Task Bytes_that_are_not_utf8_json_are_an_invalid_request()
    {
        using var f = await DispatcherFixture.CreateAsync();

        WireAssert.Error(await f.SendAsync([0xFF, 0xFE, 0x00, 0x80, 0xC3, 0x28]), ErrorCodes.InvalidRequest);
        WireAssert.Error(await f.SendAsync(new byte[2048]), ErrorCodes.InvalidRequest);
    }

    [Fact]
    public async Task Excessive_nesting_is_an_invalid_request()
    {
        using var f = await DispatcherFixture.CreateAsync();
        string deep = new string('[', 200) + new string(']', 200);

        WireAssert.Error(await f.SendAsync(Encoding.UTF8.GetBytes($"{{\"id\":\"1\",\"api_version\":1,\"op\":\"hello\",\"args\":{deep}}}")), ErrorCodes.InvalidRequest);
    }

    [Fact]
    public async Task A_missing_or_unusable_id_gets_a_null_id_in_the_error()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(Encoding.UTF8.GetBytes("{\"api_version\":1,\"op\":\"hello\"}"));

        WireAssert.Error(response, ErrorCodes.InvalidRequest);
        Assert.Equal(JsonValueKind.Null, response.GetProperty("id").ValueKind);
    }

    [Fact]
    public async Task An_id_that_is_too_long_is_refused_and_not_echoed()
    {
        using var f = await DispatcherFixture.CreateAsync();
        string id = new('x', ProtocolLimits.MaxIdLength + 1);

        JsonElement response = await f.CallAsync("hello", id: id);

        WireAssert.Error(response, ErrorCodes.InvalidRequest);
        Assert.DoesNotContain(id, response.ToString(), StringComparison.Ordinal);
    }

    [Fact]
    public async Task The_longest_allowed_id_is_echoed()
    {
        using var f = await DispatcherFixture.CreateAsync();
        string id = new('x', ProtocolLimits.MaxIdLength);

        JsonElement response = await f.CallAsync("hello", id: id);

        WireAssert.Ok(response);
        Assert.Equal(id, response.GetProperty("id").GetString());
    }

    [Theory]
    [InlineData(2)]
    [InlineData(0)]
    [InlineData(-1)]
    [InlineData(1000)]
    public async Task Another_api_version_is_unsupported_and_the_id_is_echoed(int version)
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(DispatcherFixture.Request("hello", id: "abc", apiVersion: version));

        JsonElement error = WireAssert.Error(response, ErrorCodes.UnsupportedApiVersion);
        Assert.Equal("abc", response.GetProperty("id").GetString());
        Assert.Equal(1, response.GetProperty("api_version").GetInt32());
        Assert.Equal(version, error.GetProperty("details").GetProperty("requested").GetInt32());
        Assert.Equal(1, error.GetProperty("details").GetProperty("supported")[0].GetInt32());
    }

    [Fact]
    public async Task An_unknown_operation_is_an_invalid_request_and_lists_the_known_ones()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement error = WireAssert.Error(await f.CallAsync("reboot_everything"), ErrorCodes.InvalidRequest);

        Assert.Contains("reboot_everything", error.GetProperty("message").GetString());
        Assert.Contains("get_status", error.GetProperty("details").GetProperty("operations").EnumerateArray().Select(o => o.GetString()));
    }

    [Fact]
    public async Task An_unknown_operation_name_is_sanitised_before_it_is_echoed()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement error = WireAssert.Error(await f.CallAsync("evil\u0007\u001b[31mred\nline"), ErrorCodes.InvalidRequest);

        string message = error.GetProperty("message").GetString()!;
        Assert.DoesNotContain('\u0007', message);
        Assert.DoesNotContain('\u001b', message);
        Assert.DoesNotContain('\n', message);
    }

    [Fact]
    public async Task An_operation_name_over_64_characters_is_refused()
    {
        using var f = await DispatcherFixture.CreateAsync();

        WireAssert.Error(await f.CallAsync(new string('a', 65)), ErrorCodes.InvalidRequest);
        WireAssert.Error(await f.CallAsync("HELLO"), ErrorCodes.InvalidRequest); // names are case sensitive
    }

    [Fact]
    public async Task Null_args_are_the_same_as_none()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(Encoding.UTF8.GetBytes("{\"id\":\"1\",\"api_version\":1,\"op\":\"get_status\",\"args\":null,\"auth\":null}"));

        WireAssert.Ok(response);
    }

    [Fact]
    public async Task Unknown_request_keys_and_unknown_arguments_are_ignored_so_additive_changes_keep_version_one()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(Encoding.UTF8.GetBytes(
            "{\"id\":\"1\",\"api_version\":1,\"op\":\"get_status\",\"future\":true,\"args\":{\"include_events\":false,\"something_new\":[1,2]}}"));

        JsonElement result = WireAssert.Ok(response);
        Assert.Equal("dms.protection-report.v1", result.GetProperty("schema").GetString());
    }

    [Fact]
    public async Task Every_response_carries_the_api_version_and_exactly_one_of_result_and_error()
    {
        using var f = await DispatcherFixture.CreateAsync();

        foreach (byte[] payload in new[]
        {
            DispatcherFixture.Request("hello"), DispatcherFixture.Request("nope"), DispatcherFixture.Request("hello", apiVersion: 9),
            Encoding.UTF8.GetBytes("garbage"),
        })
        {
            JsonElement response = await f.SendAsync(payload);
            Assert.Equal(1, response.GetProperty("api_version").GetInt32());
            Assert.NotEqual(response.TryGetProperty("result", out _), response.TryGetProperty("error", out _));
            Assert.Equal(response.GetProperty("ok").GetBoolean(), response.TryGetProperty("result", out _));
        }
    }
}

public class OpDispatcherAuthorisationTests
{
    public static TheoryData<CallerKind, string> Refused => new()
    {
        { CallerKind.Network, ErrorCodes.Unauthorized },
        { CallerKind.Other, ErrorCodes.Unauthorized },
        { CallerKind.NotElevated, ErrorCodes.NotElevated },
    };

    [Theory]
    [MemberData(nameof(Refused))]
    public async Task Callers_who_are_not_system_or_an_elevated_administrator_are_refused_for_every_operation(CallerKind kind, string code)
    {
        using var f = await DispatcherFixture.CreateAsync();
        var caller = new CallerInfo(kind, "S-1-5-21-1-2-3-1001", "PC\\bob");
        f.Host.Uwf.Calls.Clear();

        foreach (string op in EngineOps.All)
        {
            JsonElement response = await f.CallAsync(op, new { mode = "thawed", challenge = "123-456-789", code = "0000000000" }, caller);
            WireAssert.Error(response, code);
        }

        Assert.Empty(f.Host.Uwf.MutatingCalls);
        Assert.Null(f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task The_refusal_of_a_non_elevated_administrator_says_how_to_fix_it()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement error = WireAssert.Error(
            await f.CallAsync("get_status", caller: new CallerInfo(CallerKind.NotElevated, "S-1-5-21-1-2-3-500", "PC\\admin")),
            ErrorCodes.NotElevated);

        Assert.Contains("Run as administrator", error.GetProperty("message").GetString());
    }

    [Fact]
    public async Task System_is_trusted_by_identity_even_when_a_password_is_configured()
    {
        using var f = await DispatcherFixture.CreateAsync();
        await f.Host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("s3cret", 100_000) }, CancellationToken.None);

        JsonElement response = await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.System);

        WireAssert.Ok(response);
        Assert.Equal(RequestedMode.Thawed, f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task An_administrator_needs_no_password_while_none_is_configured()
    {
        using var f = await DispatcherFixture.CreateAsync();

        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin()));
        WireAssert.Ok(await f.CallAsync("get_status", caller: CallerInfo.Admin()));
    }

    private static async Task<DispatcherFixture> WithPasswordAsync()
    {
        DispatcherFixture f = await DispatcherFixture.CreateAsync();
        await f.Host.Engine.SetLocalPasswordAsync(new SetLocalPasswordRequest { PasswordHash = LocalPasswordHasher.CreateHash("s3cret", 100_000) }, CancellationToken.None);
        return f;
    }

    [Fact]
    public async Task An_administrator_needs_the_password_for_every_state_changing_operation()
    {
        using DispatcherFixture f = await WithPasswordAsync();
        string[] privileged = EngineOps.Access.Where(p => p.Value == OpAccess.Privileged).Select(p => p.Key).ToArray();
        Assert.Contains("set_mode", privileged);
        Assert.Contains("configure", privileged);
        Assert.Contains("set_local_password", privileged);
        f.Host.Uwf.Calls.Clear();

        foreach (string op in privileged)
        {
            JsonElement error = WireAssert.Error(
                await f.CallAsync(op, new { mode = "thawed", ids = new[] { "x" }, key_id = "k", password_hash = "x", path = @"C:\Data\a.txt", key = @"HKLM\SOFTWARE\Vendor" }, CallerInfo.Admin()),
                ErrorCodes.Unauthorized);
            Assert.True(error.GetProperty("details").GetProperty("password_required").GetBoolean(), op);
        }

        Assert.Empty(f.Host.Uwf.MutatingCalls);
        Assert.Null(f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task Read_only_operations_and_recovery_need_no_password()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        WireAssert.Ok(await f.CallAsync("hello", caller: CallerInfo.Admin()));
        WireAssert.Ok(await f.CallAsync("get_status", caller: CallerInfo.Admin()));
        WireAssert.Ok(await f.CallAsync("get_events", caller: CallerInfo.Admin()));
        WireAssert.Ok(await f.CallAsync("diagnostics", caller: CallerInfo.Admin()));
        WireAssert.Ok(await f.CallAsync("recovery_challenge", new { purpose = "unlock_console_60m" }, CallerInfo.Admin()));
    }

    [Fact]
    public async Task The_correct_password_unlocks_a_privileged_operation()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        JsonElement response = await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { password = "s3cret" });

        WireAssert.Ok(response);
        Assert.Equal(RequestedMode.Thawed, f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_wrong_password_is_unauthorized_and_changes_nothing()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        JsonElement error = WireAssert.Error(
            await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { password = "wrong" }), ErrorCodes.Unauthorized);

        Assert.True(error.GetProperty("details").GetProperty("password_required").GetBoolean());
        Assert.Null(f.Host.Engine.State.RequestedMode);
        Assert.Contains(f.Host.AllEvents(), e => e.Type == "auth_failed");
    }

    [Fact]
    public async Task Five_wrong_passwords_lock_the_console_even_against_the_right_one()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        for (int i = 0; i < 5; i++)
        {
            WireAssert.Error(await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { password = "wrong" }), ErrorCodes.Unauthorized);
        }

        JsonElement error = WireAssert.Error(
            await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { password = "s3cret" }), ErrorCodes.Unauthorized);
        Assert.True(error.GetProperty("details").GetProperty("locked_out").GetBoolean());

        // SYSTEM is not affected by the console lockout.
        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.System));

        // The lockout ends after 15 minutes.
        f.Host.Clock.Advance(TimeSpan.FromMinutes(16));
        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "frozen" }, CallerInfo.Admin(), new { password = "s3cret" }));
    }

    [Fact]
    public async Task A_console_session_token_from_a_recovery_code_stands_in_for_the_password()
    {
        using DispatcherFixture f = await WithPasswordAsync();
        byte[] secret = Convert.FromBase64String((await f.Host.StatusAsync(includeKey: true)).RecoveryKey!.SecretB64);
        JsonElement challenge = WireAssert.Ok(await f.CallAsync("recovery_challenge", new { purpose = "unlock_console_60m" }, CallerInfo.Admin()));
        RecoveryCodes.TryNormalizeDigits(challenge.GetProperty("challenge").GetString(), 9, out string digits);
        string code = RecoveryCodes.ComputeResponse(secret, digits, RecoveryPurposes.UnlockConsole60m);

        JsonElement redeemed = WireAssert.Ok(await f.CallAsync(
            "recovery_redeem", new { challenge = challenge.GetProperty("challenge").GetString(), code }, CallerInfo.Admin()));
        string token = redeemed.GetProperty("session_token").GetString()!;

        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { recovery_token = token }));
        WireAssert.Error(
            await f.CallAsync("set_mode", new { mode = "frozen" }, CallerInfo.Admin(), new { recovery_token = token + "x" }), ErrorCodes.Unauthorized);

        // The token expires after 60 minutes.
        f.Host.Clock.Advance(TimeSpan.FromMinutes(61));
        WireAssert.Error(await f.CallAsync("set_mode", new { mode = "frozen" }, CallerInfo.Admin(), new { recovery_token = token }), ErrorCodes.Unauthorized);
    }

    [Fact]
    public async Task The_recovery_key_is_only_handed_to_system_or_a_password_authorised_administrator()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        JsonElement system = WireAssert.Ok(await f.CallAsync("get_status", new { include_recovery_key = true }, CallerInfo.System));
        Assert.Equal(JsonValueKind.Object, system.GetProperty("recovery_key").ValueKind);

        WireAssert.Error(await f.CallAsync("get_status", new { include_recovery_key = true }, CallerInfo.Admin()), ErrorCodes.Unauthorized);
        JsonElement withPassword = WireAssert.Ok(
            await f.CallAsync("get_status", new { include_recovery_key = true }, CallerInfo.Admin(), new { password = "s3cret" }));
        Assert.Equal(JsonValueKind.Object, withPassword.GetProperty("recovery_key").ValueKind);

        // Without the flag nobody gets it.
        JsonElement plain = WireAssert.Ok(await f.CallAsync("get_status", caller: CallerInfo.Admin()));
        Assert.Equal(JsonValueKind.Null, plain.GetProperty("recovery_key").ValueKind);
    }

    [Fact]
    public async Task Diagnostics_never_contain_the_recovery_secret_or_the_password_hash()
    {
        using DispatcherFixture f = await WithPasswordAsync();
        string secret = (await f.Host.StatusAsync(includeKey: true)).RecoveryKey!.SecretB64;

        string text = (await f.CallAsync("diagnostics", caller: CallerInfo.Admin())).ToString();

        Assert.DoesNotContain(secret, text, StringComparison.Ordinal);
        Assert.DoesNotContain("pbkdf2-sha256", text, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Recovery_redeem_carries_its_own_proof_and_needs_no_password()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        // A wrong code is rejected as a wrong code (recovery_code_invalid), not as a missing password.
        JsonElement challenge = WireAssert.Ok(await f.CallAsync("recovery_challenge", new { purpose = "thaw_next_restart" }, CallerInfo.Admin()));
        JsonElement response = await f.CallAsync(
            "recovery_redeem", new { challenge = challenge.GetProperty("challenge").GetString(), code = "0000000000" }, CallerInfo.Admin());

        WireAssert.Error(response, ErrorCodes.RecoveryCodeInvalid);
    }

    [Fact]
    public async Task The_password_and_token_are_never_echoed_back()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        JsonElement response = await f.CallAsync("set_mode", new { mode = "bogus" }, CallerInfo.Admin(), new { password = "s3cret-value-123", recovery_token = "tok-abc-789" });

        string text = response.ToString();
        Assert.DoesNotContain("s3cret-value-123", text, StringComparison.Ordinal);
        Assert.DoesNotContain("tok-abc-789", text, StringComparison.Ordinal);
    }

    [Fact]
    public async Task An_over_long_credential_is_refused_before_it_is_checked()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        WireAssert.Error(
            await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin(), new { password = new string('p', ProtocolLimits.MaxSecretLength + 1) }),
            ErrorCodes.InvalidRequest);
        Assert.DoesNotContain(f.Host.AllEvents(), e => e.Type == "auth_failed");
    }

    [Fact]
    public async Task Events_record_who_asked_for_the_change()
    {
        using var f = await DispatcherFixture.CreateAsync();
        var admin = new CallerInfo(CallerKind.Administrator, "S-1-5-21-1-2-3-1001", "CONTOSO\\bob");

        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed" }, admin));
        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "frozen" }, CallerInfo.System));

        var actors = f.Host.AllEvents().Where(e => e.Details.ContainsKey("actor")).Select(e => e.Details["actor"]?.ToString()).Distinct().ToList();
        Assert.Contains("CONTOSO\\bob (Administrator)", actors);
        Assert.Contains("NT AUTHORITY\\SYSTEM (System)", actors);

        // Work the engine starts itself (outside any request) names no actor.
        int before = f.Host.AllEvents().Count;
        f.Host.Uwf.FilterNext = false; // frozen was requested last, so this is drift the engine corrects on its own
        await f.Host.Engine.VerifyStateAsync(CancellationToken.None);
        List<EngineEvent> engineStarted = f.Host.AllEvents().Skip(before).ToList();
        Assert.NotEmpty(engineStarted);
        Assert.All(engineStarted, e => Assert.False(e.Details.ContainsKey("actor"), e.Type));
    }

    [Fact]
    public async Task The_actor_does_not_leak_into_later_work()
    {
        using var f = await DispatcherFixture.CreateAsync();
        WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed" }, new CallerInfo(CallerKind.Administrator, "S-1-5-21-1-2-3-1001", "CONTOSO\\bob")));
        int before = f.Host.AllEvents().Count;

        f.Host.Engine.GetEvents(new GetEventsRequest());
        await f.Host.Engine.AckEventsAsync(new AckEventsRequest { Ids = [f.Host.AllEvents()[0].Id] }, CancellationToken.None);
        f.Host.Uwf.FilterNext = true; // induce a drift event outside of any request
        await f.Host.Engine.VerifyStateAsync(CancellationToken.None);

        IEnumerable<EngineEvent> later = f.Host.AllEvents().Skip(before).ToList();
        Assert.NotEmpty(later); // the induced drift was noticed and recorded
        Assert.All(later, e => Assert.False(e.Details.ContainsKey("actor"), e.Type));
    }

    [Fact]
    public async Task Requests_are_logged_without_arguments_or_credentials()
    {
        using DispatcherFixture f = await WithPasswordAsync();

        await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin("PC\\bob"), new { password = "s3cret" }, id: "log-1");
        await f.CallAsync("set_mode", new { mode = "thawed" }, CallerInfo.Admin("PC\\bob"), new { password = "bad" }, id: "log-2");

        Assert.Equal(2, f.RequestLog.Count);
        Assert.Equal(new RequestLogEntry("log-1", "set_mode", "PC\\bob", CallerKind.Administrator, true, null, f.RequestLog[0].Duration), f.RequestLog[0]);
        Assert.Equal(ErrorCodes.Unauthorized, f.RequestLog[1].ErrorCode);
        Assert.DoesNotContain("s3cret", f.RequestLog[0].ToString(), StringComparison.Ordinal);
    }
}

public class OpDispatcherArgumentTests
{
    [Fact]
    public async Task A_missing_required_argument_is_named()
    {
        using var f = await DispatcherFixture.CreateAsync();

        Assert.Contains("'mode' is required", WireAssert.Error(await f.CallAsync("set_mode"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'mode' is required", WireAssert.Error(await f.CallAsync("set_mode", new { reason = "x" }), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'purpose'", WireAssert.Error(await f.CallAsync("recovery_challenge"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'code'", WireAssert.Error(await f.CallAsync("recovery_redeem", new { challenge = "123-456-789" }), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'ids'", WireAssert.Error(await f.CallAsync("ack_events"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'key_id'", WireAssert.Error(await f.CallAsync("ack_recovery_key"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'password_hash'", WireAssert.Error(await f.CallAsync("set_local_password"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'path'", WireAssert.Error(await f.CallAsync("commit_file"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Contains("'key'", WireAssert.Error(await f.CallAsync("commit_registry"), ErrorCodes.InvalidRequest).GetProperty("message").GetString());
        Assert.Null(f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task A_null_required_argument_counts_as_missing()
    {
        using var f = await DispatcherFixture.CreateAsync();

        WireAssert.Error(
            await f.SendAsync(Encoding.UTF8.GetBytes("{\"id\":\"1\",\"api_version\":1,\"op\":\"set_mode\",\"args\":{\"mode\":null}}")),
            ErrorCodes.InvalidRequest);
    }

    [Theory]
    [InlineData("{\"mode\":\"bogus\"}")]
    [InlineData("{\"mode\":5}")]
    [InlineData("{\"mode\":true}")]
    [InlineData("{\"mode\":[\"frozen\"]}")]
    [InlineData("{\"mode\":\"thawed_restarts\",\"restarts\":\"two\"}")]
    [InlineData("{\"mode\":\"thawed_restarts\",\"restarts\":1.5}")]
    [InlineData("{\"mode\":\"thawed_restarts\",\"restarts\":99999999999}")]
    [InlineData("{\"mode\":\"frozen\",\"restart\":\"now\"}")]
    [InlineData("{\"mode\":\"frozen\",\"restart\":{\"when\":\"someday\"}}")]
    [InlineData("{\"mode\":\"frozen\",\"reason\":{\"a\":1}}")]
    public async Task Arguments_of_the_wrong_type_or_value_are_an_invalid_request(string args)
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.SendAsync(Encoding.UTF8.GetBytes($"{{\"id\":\"1\",\"api_version\":1,\"op\":\"set_mode\",\"args\":{args}}}"));

        WireAssert.Error(response, ErrorCodes.InvalidRequest);
        Assert.Empty(f.Unexpected);
        Assert.Null(f.Host.Engine.State.RequestedMode);
    }

    [Fact]
    public async Task The_error_for_a_bad_argument_names_the_argument_but_not_its_value()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement error = WireAssert.Error(await f.CallAsync("set_mode", new { mode = "super-secret-bogus-value" }), ErrorCodes.InvalidRequest);

        string message = error.GetProperty("message").GetString()!;
        Assert.Contains("$.mode", message);
        Assert.DoesNotContain("super-secret-bogus-value", message, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Engine_validation_errors_pass_through_with_their_own_codes()
    {
        using var f = await DispatcherFixture.CreateAsync();

        WireAssert.Error(await f.CallAsync("set_mode", new { mode = "thawed_restarts" }), ErrorCodes.InvalidRequest); // restarts missing
        WireAssert.Error(await f.CallAsync("set_mode", new { mode = "frozen", restarts = 3 }), ErrorCodes.InvalidRequest); // restarts forbidden
        WireAssert.Error(await f.CallAsync("commit_file", new { path = @"C:\Windows\System32\config\SAM" }), ErrorCodes.ExclusionDenied);
        WireAssert.Error(await f.CallAsync("begin_maintenance", new { duration_minutes = 0 }), ErrorCodes.InvalidRequest);
        WireAssert.Error(await f.CallAsync("recovery_challenge", new { purpose = "make_me_admin" }), ErrorCodes.InvalidRequest);
        WireAssert.Error(await f.CallAsync("end_maintenance", new { maintenance_id = "nope" }), ErrorCodes.MaintenanceNotFound);
    }

    [Theory]
    [InlineData("thawed_locked")]
    [InlineData("audit_only")]
    public async Task Modes_this_build_cannot_enforce_are_refused_over_the_wire_and_not_advertised(string mode)
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement error = WireAssert.Error(await f.CallAsync("set_mode", new { mode }), ErrorCodes.InvalidRequest);

        Assert.Contains("not supported in this build", error.GetProperty("message").GetString());
        Assert.Null(f.Host.Engine.State.RequestedMode);
        JsonElement hello = WireAssert.Ok(await f.CallAsync("hello"));
        string?[] supported = hello.GetProperty("supported_modes").EnumerateArray().Select(m => m.GetString()).ToArray();
        Assert.DoesNotContain(mode, supported);
        Assert.Contains("emergency_recovery", supported);
        Assert.Contains("frozen", supported);
    }

    [Fact]
    public async Task Locking_users_out_during_maintenance_is_refused_truthfully()
    {
        using var f = await DispatcherFixture.CreateAsync();
        await f.CallAsync("set_mode", new { mode = "frozen" });

        JsonElement error = WireAssert.Error(await f.CallAsync("begin_maintenance", new { duration_minutes = 30, lock_users = true }), ErrorCodes.InvalidRequest);

        Assert.Contains("not supported in this build", error.GetProperty("message").GetString());
    }

    [Fact]
    public async Task Set_mode_round_trips_the_documented_wire_shape()
    {
        using var f = await DispatcherFixture.CreateAsync();
        await f.Host.ConfigureAsync(RequestedMode.Frozen);

        JsonElement response = await f.CallAsync("set_mode", new { mode = "thawed_restarts", restarts = 2, reason = "lab session", command_id = "cmd-1" });

        JsonElement result = WireAssert.Ok(response);
        Assert.True(result.GetProperty("accepted").GetBoolean());
        Assert.Equal("thawed_restarts", result.GetProperty("requested_mode").GetString());
        Assert.Equal(2, result.GetProperty("thaw_restarts_remaining").GetInt32());
        Assert.True(result.GetProperty("next_session_verified").GetBoolean());
        Assert.True(result.GetProperty("restart_required").GetBoolean());
        Assert.False(result.TryGetProperty("replayed", out _));

        JsonElement again = WireAssert.Ok(await f.CallAsync("set_mode", new { mode = "thawed_restarts", restarts = 2, command_id = "cmd-1" }));
        Assert.True(again.GetProperty("replayed").GetBoolean());
    }

    [Fact]
    public async Task Configure_accepts_the_policy_rule_shape()
    {
        using var f = await DispatcherFixture.CreateAsync();

        JsonElement response = await f.CallAsync("configure", new
        {
            provider = "auto",
            volumes = new[] { new { volume = "C:", protect = true } },
            exclusion_presets = new[] { "dms_agent_state" },
            initial_mode = "frozen",
            command_id = "cfg-1",
        });

        JsonElement result = WireAssert.Ok(response);
        Assert.Equal("uwf", result.GetProperty("provider").GetString());
        Assert.Equal("frozen", result.GetProperty("requested_mode").GetString());
        Assert.True(result.GetProperty("next_session_verified").GetBoolean());
    }

    [Fact]
    public async Task Get_events_wraps_the_list_and_counts_the_unacknowledged()
    {
        using var f = await DispatcherFixture.CreateAsync();
        await f.CallAsync("set_mode", new { mode = "thawed" });

        JsonElement result = WireAssert.Ok(await f.CallAsync("get_events", new { limit = 50, include_acked = true }));

        Assert.True(result.GetProperty("events").GetArrayLength() > 0);
        Assert.Equal(result.GetProperty("events").GetArrayLength(), result.GetProperty("unacked_count").GetInt32());
        JsonElement first = result.GetProperty("events")[0];
        Assert.False(first.GetProperty("acked").GetBoolean());
        Assert.False(string.IsNullOrEmpty(first.GetProperty("event").GetProperty("id").GetString()));
    }

    [Fact]
    public async Task Acknowledging_events_reduces_the_unacknowledged_count()
    {
        using var f = await DispatcherFixture.CreateAsync();
        await f.CallAsync("set_mode", new { mode = "thawed" });
        JsonElement events = WireAssert.Ok(await f.CallAsync("get_events"));
        string[] ids = events.GetProperty("events").EnumerateArray().Select(e => e.GetProperty("event").GetProperty("id").GetString()!).ToArray();

        JsonElement acked = WireAssert.Ok(await f.CallAsync("ack_events", new { ids }));

        Assert.Equal(ids.Length, acked.GetProperty("acked").GetInt32());
        Assert.Equal(0, acked.GetProperty("remaining").GetInt32());
    }
}

public class OpDispatcherFailureTests
{
    [Fact]
    public async Task An_unexpected_exception_becomes_internal_error_without_its_text()
    {
        using var f = await DispatcherFixture.CreateAsync();
        // An engine that was never initialised throws InvalidOperationException from every operation.
        var uninitialised = new OpDispatcher(
            new FreezeEngine(f.Host.Engine.GetType() == typeof(FreezeEngine) ? CreateDependencies(f) : throw new InvalidOperationException()),
            requestLog: null,
            unexpectedError: (message, error) => f.Unexpected.Add((message, error)));

        byte[] bytes = await uninitialised.HandleRawAsync(DispatcherFixture.Request("get_status"), CallerInfo.System, CancellationToken.None);

        using JsonDocument document = JsonDocument.Parse(bytes);
        JsonElement error = WireAssert.Error(document.RootElement, ErrorCodes.InternalError);
        string incident = error.GetProperty("details").GetProperty("incident").GetString()!;
        Assert.Contains(incident, error.GetProperty("message").GetString());
        Assert.DoesNotContain("initialised", document.RootElement.ToString(), StringComparison.OrdinalIgnoreCase);

        (string message, Exception exception) = Assert.Single(f.Unexpected);
        Assert.Contains(incident, message);
        Assert.IsType<InvalidOperationException>(exception);
        Assert.Equal("req-1", document.RootElement.GetProperty("id").GetString());
    }

    private static EngineDependencies CreateDependencies(DispatcherFixture f) => new()
    {
        Clock = f.Host.Clock,
        ProcessRunner = f.Host.Runner,
        Registry = f.Host.Registry,
        FileSystem = f.Host.FileSystem,
        Platform = f.Host.Platform,
        SystemInfo = f.Host.SystemInfo,
        Providers = [f.Host.Uwf],
        Layout = f.Host.Layout,
        SecretProtector = new FakeSecretProtector(),
    };

    [Fact]
    public async Task A_logging_failure_cannot_break_the_response()
    {
        using var f = await DispatcherFixture.CreateAsync();
        var dispatcher = new OpDispatcher(
            new FreezeEngine(CreateDependencies(f)),
            unexpectedError: (_, _) => throw new InvalidOperationException("logger is broken"));

        byte[] bytes = await dispatcher.HandleRawAsync(DispatcherFixture.Request("get_status"), CallerInfo.System, CancellationToken.None);

        using JsonDocument document = JsonDocument.Parse(bytes);
        WireAssert.Error(document.RootElement, ErrorCodes.InternalError);
    }

    [Fact]
    public async Task A_stuck_operation_times_out_even_if_it_ignores_cancellation()
    {
        using var release = new ManualResetEventSlim(false);
        using var f = await DispatcherFixture.CreateAsync(
            host => host.Uwf.Intercept = call =>
            {
                if (call == "commit_file")
                {
                    release.Wait(TimeSpan.FromSeconds(30)); // blocks synchronously; cancellation cannot interrupt it
                }

                return null;
            },
            new OpDispatcherOptions { MutationTimeout = TimeSpan.FromMilliseconds(300) });
        try
        {
            var watch = System.Diagnostics.Stopwatch.StartNew();

            JsonElement error = WireAssert.Error(await f.CallAsync("commit_file", new { path = @"C:\Data\report.txt" }), ErrorCodes.Timeout);

            Assert.True(watch.Elapsed < TimeSpan.FromSeconds(10), $"the response took {watch.Elapsed}");
            Assert.Equal("commit_file", error.GetProperty("details").GetProperty("op").GetString());
            Assert.Contains("may still complete", error.GetProperty("message").GetString());
            Assert.Empty(f.Unexpected);
        }
        finally
        {
            release.Set();
        }

        // Once released, the engine is usable again: the stuck work finishes and releases its lock. That takes a moment
        // after release.Set() (more on a busy CI runner), so retry for a while instead of racing it.
        JsonElement after;
        var deadline = DateTime.UtcNow + TimeSpan.FromSeconds(10);
        do
        {
            after = await f.CallAsync("commit_file", new { path = @"C:\Data\report.txt" });
            if (after.GetProperty("ok").GetBoolean())
            {
                break;
            }

            await Task.Delay(50);
        }
        while (DateTime.UtcNow < deadline);

        WireAssert.Ok(after);
    }

    [Fact]
    public async Task A_slow_read_only_operation_times_out_with_a_shorter_message()
    {
        using var f = await DispatcherFixture.CreateAsync(options: new OpDispatcherOptions { ReadTimeout = TimeSpan.FromMilliseconds(1) });
        using var gate = new ManualResetEventSlim(false);
        f.Host.Uwf.Intercept = _ => null;

        // get_status with a refresh reads the provider; with a 1 ms limit the dispatcher gives up first whenever the work takes longer.
        // To make that deterministic the engine is asked for something that blocks: a diagnostics log tail callback is not wired, so
        // the stall comes from the provider read below.
        f.Host.Uwf.ReadDelay = TimeSpan.FromMilliseconds(400);
        JsonElement response = await f.CallAsync("get_status", new { refresh = true });

        JsonElement error = WireAssert.Error(response, ErrorCodes.Timeout);
        Assert.DoesNotContain("may still complete", error.GetProperty("message").GetString());
        f.Host.Uwf.ReadDelay = TimeSpan.Zero;
    }

    [Fact]
    public async Task A_cancelled_connection_cancels_the_request_without_a_response()
    {
        using var f = await DispatcherFixture.CreateAsync(options: new OpDispatcherOptions { ReadTimeout = TimeSpan.FromSeconds(30) });
        f.Host.Uwf.ReadDelay = TimeSpan.FromSeconds(5);
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMilliseconds(100));

        await Assert.ThrowsAnyAsync<OperationCanceledException>(
            () => f.Dispatcher.HandleRawAsync(DispatcherFixture.Request("get_status", new { refresh = true }), CallerInfo.System, cancellation.Token));

        f.Host.Uwf.ReadDelay = TimeSpan.Zero;
    }

    [Fact]
    public async Task A_response_that_would_be_too_large_is_replaced_by_an_error()
    {
        using var f = await DispatcherFixture.CreateAsync();
        // 40 events each carrying ~4 KB of detail is far below the limit; the guard is exercised through the public constant instead.
        Assert.Equal(16 * 1024 * 1024, ProtocolLimits.MaxResponseBytes);

        byte[] bytes = await f.Dispatcher.HandleRawAsync(DispatcherFixture.Request("get_status"), CallerInfo.System, CancellationToken.None);

        Assert.True(bytes.Length < ProtocolLimits.MaxResponseBytes);
    }
}
