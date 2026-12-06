using System.Net;
using System.Net.Sockets;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Core.Abstractions;
using Xunit;

namespace Dms.Agent.Tests.Protection;

public class PowerActionHandlerTests
{
    [Fact]
    public async Task Restart_RunsShutdownExeWithDelayAndMessage_ButWithoutForce()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(
            new PowerActionHandler(env.Runtime),
            new { action = "restart", delay_seconds = 120, message = "Restarting for maintenance", only_if_no_users = false, force = false });

        Assert.Equal("success", run.Status);
        ProcessRequest request = Assert.Single(env.Processes.Requests);
        Assert.Equal(env.Paths.ShutdownExe, request.FileName);
        Assert.Equal(["/r", "/t", "120", "/c", "Restarting for maintenance"], request.Arguments);
        Assert.DoesNotContain("/f", request.Arguments);
        Assert.True(run.Result.GetProperty("scheduled").GetBoolean());
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Shutdown_UsesSwitchS_AndForceAddsF()
    {
        using var env = new TestEnv();

        await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "shutdown", delay_seconds = 60, message = "Bye", force = true });

        ProcessRequest request = Assert.Single(env.Processes.Requests);
        Assert.Equal(["/s", "/t", "60", "/c", "Bye", "/f"], request.Arguments);
    }

    [Fact]
    public async Task ArbitraryCommandFields_AreIgnored_OnlyTheFixedShutdownExeIsStarted()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(
            new PowerActionHandler(env.Runtime),
            new { action = "restart", delay_seconds = 30, script = "calc.exe", command = "cmd /c del *", arguments = new[] { "/x" }, file_name = "powershell.exe" });

        Assert.Equal("success", run.Status);
        ProcessRequest request = Assert.Single(env.Processes.Requests);
        Assert.Equal(env.Paths.ShutdownExe, request.FileName);
        Assert.DoesNotContain(request.Arguments, a => a.Contains("calc") || a.Contains("del") || a == "/x");
    }

    [Fact]
    public async Task Message_IsSanitizedAndCapped_AndNeverBecomesASwitch()
    {
        using var env = new TestEnv();
        string message = "line one\r\n/f /s \"quoted\"" + new string('x', 700);

        await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", message });

        string sent = env.Processes.Requests[0].Arguments[4];
        Assert.DoesNotContain('\n', sent);
        Assert.DoesNotContain('\r', sent);
        Assert.True(sent.Length <= PowerActionHandler.MaxMessageLength);
        Assert.Equal(5, env.Processes.Requests[0].Arguments.Count);
    }

    [Fact]
    public async Task OnlyIfNoUsers_RefusesWithStateConflict_WhenSomebodyIsSignedIn()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Disconnected)); // the services session
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        env.Wts.Sessions.Add(new WtsSession(3, "bob", "PC", WtsConnectState.Disconnected)); // signed in but disconnected counts too

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", only_if_no_users = true });

        Assert.Equal("failed", run.Status);
        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Equal(2, run.Result.GetProperty("sessions").GetInt32());
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task OnlyIfNoUsers_TreatsUnknownAsSomebodyIsThere()
    {
        using var env = new TestEnv();
        env.Wts.EnumerationFails = true;

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "shutdown", only_if_no_users = true });

        Assert.Equal("state_conflict", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests);
    }

    [Fact]
    public async Task OnlyIfNoUsers_ProceedsWhenNobodyIsSignedIn()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Disconnected));
        env.Wts.Sessions.Add(new WtsSession(65536, null, null, WtsConnectState.Listen));

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", only_if_no_users = true });

        Assert.Equal("success", run.Status);
        Assert.Single(env.Processes.Requests);
    }

    [Fact]
    public async Task Shutdown_AlreadyScheduled_IsASuccessThatSaysSo()
    {
        using var env = new TestEnv();
        env.Processes.Handler = _ => new ProcessResult(PowerActionHandler.AlreadyScheduledExitCode, string.Empty, "already scheduled");

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart" });

        Assert.Equal("success", run.Status);
        Assert.True(run.Result.GetProperty("already_scheduled").GetBoolean());
    }

    [Fact]
    public async Task Shutdown_FailuresAreReported()
    {
        using var env = new TestEnv();
        var handler = new PowerActionHandler(env.Runtime);

        env.Processes.Handler = _ => new ProcessResult(5, string.Empty, "Access is denied.");
        var denied = await HandlerRun.RunAsync(handler, new { action = "restart" });
        Assert.Equal("failed", denied.Status);
        Assert.Equal("internal_error", denied.Result.Str("error_code"));
        Assert.Equal(5, denied.Result.GetProperty("exit_code").GetInt32());

        env.Processes.Handler = _ => new ProcessResult(-1, string.Empty, string.Empty, StartError: "file not found");
        var notStarted = await HandlerRun.RunAsync(handler, new { action = "restart" });
        Assert.Equal("internal_error", notStarted.Result.Str("error_code"));

        env.Processes.Handler = _ => new ProcessResult(-1, string.Empty, string.Empty, TimedOut: true);
        var timedOut = await HandlerRun.RunAsync(handler, new { action = "restart" });
        Assert.Equal("timeout", timedOut.Result.Str("error_code"));
    }

    [Fact]
    public async Task Logoff_LogsOffEveryUserSession_ViaTheWtsApi()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Disconnected));
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2, "alice"));
        env.Wts.Sessions.Add(new WtsSession(3, "bob", "PC", WtsConnectState.Disconnected));

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "logoff" });

        Assert.Equal("success", run.Status);
        Assert.Equal([2, 3], env.Wts.LoggedOff);
        Assert.Equal(2, run.Result.GetProperty("sessions").GetInt32());
        Assert.Empty(env.Processes.Requests); // no shutdown.exe for logoff
    }

    [Fact]
    public async Task Logoff_WithUser_LogsOffOnlyThatPersonsSessions()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2, "alice"));
        env.Wts.Sessions.Add(new WtsSession(3, "Bob", "DMSLAB", WtsConnectState.Disconnected));
        env.Wts.Sessions.Add(new WtsSession(4, "bob", "OTHERPC", WtsConnectState.Active));
        var handler = new PowerActionHandler(env.Runtime);

        var byName = await HandlerRun.RunAsync(handler, new { action = "logoff", user = "bob" });
        Assert.Equal("success", byName.Status);
        Assert.Equal([3, 4], env.Wts.LoggedOff);
        Assert.Equal("bob", byName.Result.Str("user"));

        env.Wts.LoggedOff.Clear();
        var withDomain = await HandlerRun.RunAsync(handler, new { action = "logoff", user = "dmslab\\bob" }, commandId: "logoff-2");
        Assert.Equal("success", withDomain.Status);
        Assert.Equal([3], env.Wts.LoggedOff);

        env.Wts.LoggedOff.Clear();
        var nobody = await HandlerRun.RunAsync(handler, new { action = "logoff", user = "carol" }, commandId: "logoff-3");
        Assert.Equal("success", nobody.Status);
        Assert.Empty(env.Wts.LoggedOff); // alice keeps her session
        Assert.Equal(0, nobody.Result.GetProperty("sessions").GetInt32());

        var notLogoff = await HandlerRun.RunAsync(handler, new { action = "lock", user = "bob" }, commandId: "lock-1");
        Assert.Equal("failed", notLogoff.Status);
    }

    [Fact]
    public async Task Lock_DisconnectsTheSessionsThatAreOnScreen()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        env.Wts.Sessions.Add(new WtsSession(3, "bob", "PC", WtsConnectState.Disconnected)); // already on the sign-in screen

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "lock" });

        Assert.Equal("success", run.Status);
        Assert.Equal([2], env.Wts.Disconnected);
    }

    [Fact]
    public async Task Logoff_WithNobodySignedIn_Succeeds_AndAllFailuresFail()
    {
        using var env = new TestEnv();
        var handler = new PowerActionHandler(env.Runtime);

        var nobody = await HandlerRun.RunAsync(handler, new { action = "logoff" });
        Assert.Equal("success", nobody.Status);
        Assert.Equal(0, nobody.Result.GetProperty("sessions").GetInt32());

        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        env.Wts.FailingSessions.Add(2);
        var failed = await HandlerRun.RunAsync(handler, new { action = "logoff" });
        Assert.Equal("failed", failed.Status);
        Assert.Equal("internal_error", failed.Result.Str("error_code"));
    }

    [Fact]
    public async Task DelayedLock_AnnouncesToUsers_AndRunsInTheBackgroundWithoutBlocking()
    {
        using var env = new TestEnv();
        var gate = new TaskCompletionSource();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        var handler = new PowerActionHandler(env.CreateRuntime(delay: (_, _) => gate.Task));

        var run = await HandlerRun.RunAsync(handler, new { action = "lock", delay_seconds = 300 });

        Assert.Equal("success", run.Status); // the job returned although the delay has not elapsed
        Assert.True(run.Result.GetProperty("scheduled").GetBoolean());
        Assert.Empty(env.Wts.Disconnected);
        Assert.Contains(env.Wts.Messages, m => m.Session == 2 && m.Message.Contains("300"));
        gate.SetResult();
        await handler.WhenIdleAsync();
        Assert.Equal([2], env.Wts.Disconnected);
    }

    [Theory]
    [InlineData("reboot", 0)]
    [InlineData("restart", 4000)]
    [InlineData("restart", -1)]
    public async Task InvalidPayloads_AreRejected(string action, int delay)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action, delay_seconds = delay });

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests);
    }
}

public class NotifyUsersHandlerTests
{
    [Fact]
    public async Task Notify_SendsTheMessageToEachActiveSession_AndCountsThem()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Disconnected));
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2, "alice"));
        env.Wts.Sessions.Add(new WtsSession(4, "carol", "PC", WtsConnectState.Connected));
        env.Wts.Sessions.Add(new WtsSession(5, "dave", "PC", WtsConnectState.Disconnected)); // cannot show a window

        var run = await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), new { title = "Maintenance", message = "Please save your work.", timeout_seconds = 300 });

        Assert.Equal("success", run.Status);
        Assert.Equal(2, run.Result.GetProperty("sessions").GetInt32());
        Assert.Equal([2, 4], env.Wts.Messages.Select(m => m.Session));
        Assert.All(env.Wts.Messages, m =>
        {
            Assert.Equal("Maintenance", m.Title);
            Assert.Equal("Please save your work.", m.Message);
            Assert.Equal(300, m.Timeout);
        });
        Assert.True(run.Result.Has("protection"));
    }

    [Fact]
    public async Task Notify_WithNobodyPresent_IsASuccessWithZeroSessions()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), new { title = "t", message = "m", timeout_seconds = 0 });

        Assert.Equal("success", run.Status);
        Assert.Equal(0, run.Result.GetProperty("sessions").GetInt32());
        Assert.Empty(env.Wts.Messages);
    }

    [Fact]
    public async Task Notify_WhenEveryDeliveryFails_Fails_ButOnePartialDeliveryIsEnough()
    {
        using var env = new TestEnv();
        var handler = new NotifyUsersHandler(env.Runtime);
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        env.Wts.Sessions.Add(FakeWts.ActiveUser(3, "bob"));
        env.Wts.FailingSessions.Add(2);

        var partial = await HandlerRun.RunAsync(handler, new { title = "t", message = "m" });
        Assert.Equal("success", partial.Status);
        Assert.Equal(1, partial.Result.GetProperty("sessions").GetInt32());

        env.Wts.FailingSessions.Add(3);
        var none = await HandlerRun.RunAsync(handler, new { title = "t", message = "m" });
        Assert.Equal("failed", none.Status);
        Assert.Equal("internal_error", none.Result.Str("error_code"));
        Assert.Equal(0, none.Result.GetProperty("sessions").GetInt32());
    }

    [Fact]
    public async Task Notify_WhenSessionsCannotBeListed_Fails()
    {
        using var env = new TestEnv();
        env.Wts.EnumerationFails = true;

        var run = await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), new { title = "t", message = "m" });

        Assert.Equal("failed", run.Status);
        Assert.Contains("enumerated", run.Result.Str("message"));
    }

    [Theory]
    [InlineData(-1)]
    [InlineData(3601)]
    public async Task Notify_RejectsAnOutOfRangeTimeout(int timeout)
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), new { title = "t", message = "m", timeout_seconds = timeout });

        Assert.Equal("invalid_request", run.Result.Str("error_code"));
    }
}

public class WakeOnLanHandlerTests
{
    private static readonly byte[] Mac = [0xAA, 0xBB, 0xCC, 0xDD, 0xEE, 0xFF];

    [Fact]
    public void MagicPacket_IsSixFFThenTheMacSixteenTimes()
    {
        byte[] packet = WakeOnLanHandler.BuildMagicPacket(Mac);

        Assert.Equal(102, packet.Length);
        Assert.All(packet.Take(6), b => Assert.Equal(0xFF, b));
        for (int i = 0; i < 16; i++)
        {
            Assert.Equal(Mac, packet.Skip(6 + i * 6).Take(6).ToArray());
        }
    }

    [Theory]
    [InlineData("AA-BB-CC-DD-EE-FF", true)]
    [InlineData("aa:bb:cc:dd:ee:ff", true)]
    [InlineData("AABB.CCDD.EEFF", true)]
    [InlineData("AABBCCDDEEFF", true)]
    [InlineData("AA-BB-CC-DD-EE", false)]
    [InlineData("AA-BB-CC-DD-EE-FF-00", false)]
    [InlineData("AA-BB-CC-DD-EE-GG", false)]
    [InlineData("AA:BB-CC:DD-EE:FF", false)]
    [InlineData("00-00-00-00-00-00", false)]
    [InlineData("FF-FF-FF-FF-FF-FF", false)]
    [InlineData("", false)]
    [InlineData(null, false)]
    public void MacParsing_AcceptsTheCommonFormats_AndRejectsTheRest(string? text, bool valid)
    {
        Assert.Equal(valid, WakeOnLanHandler.TryParseMac(text, out byte[] mac));
        if (valid)
        {
            Assert.Equal(Mac, mac);
        }
    }

    [Fact]
    public async Task Targets_AreSentToTheBroadcastAddressOrTheLimitedBroadcast_OnTheGivenPortOrNine()
    {
        using var env = new TestEnv();
        string id1 = Envelopes.NewId(), id2 = Envelopes.NewId();

        var run = await HandlerRun.RunAsync(
            new WakeOnLanHandler(env.Runtime),
            new
            {
                targets = new object[]
                {
                    new { device_id = id1, mac = "AA-BB-CC-DD-EE-FF", broadcast = "192.168.1.255", port = 7 },
                    new { device_id = id2, mac = "11:22:33:44:55:66", broadcast = (string?)null, port = 9 },
                },
            });

        Assert.Equal("success", run.Status);
        Assert.Equal(2, env.Udp.Sent.Count);
        Assert.Equal(new IPEndPoint(IPAddress.Parse("192.168.1.255"), 7), env.Udp.Sent[0].Destination);
        Assert.Equal(new IPEndPoint(IPAddress.Broadcast, 9), env.Udp.Sent[1].Destination);
        Assert.Equal(102, env.Udp.Sent[0].Payload.Length);
        Assert.Equal(Mac, env.Udp.Sent[0].Payload.Skip(6).Take(6).ToArray());

        JsonElementList targets = new(run.Result.GetProperty("targets"));
        Assert.Equal(id1, targets[0].Str("device_id"));
        Assert.Equal("sent", targets[0].Str("status"));
        Assert.Equal("AA-BB-CC-DD-EE-FF", targets[0].Str("mac"));
        Assert.Equal("sent", targets[1].Str("status"));
        Assert.Equal(2, run.Result.GetProperty("sent").GetInt32());
    }

    [Fact]
    public async Task EachTargetIsReported_InvalidOnesFailWithoutStoppingTheRest()
    {
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(
            new WakeOnLanHandler(env.Runtime),
            new
            {
                targets = new object[]
                {
                    new { device_id = "d1", mac = "not-a-mac", broadcast = "192.168.1.255", port = 9 },
                    new { device_id = "d2", mac = "AA-BB-CC-DD-EE-FF", broadcast = "not-an-ip", port = 9 },
                    new { device_id = "d3", mac = "AA-BB-CC-DD-EE-FF", broadcast = "192.168.1.255", port = 70000 },
                    new { device_id = "d4", mac = "AA-BB-CC-DD-EE-FF", broadcast = "224.0.0.1", port = 9 },
                    new { device_id = "d5", mac = "AA-BB-CC-DD-EE-FF", broadcast = "fe80::1", port = 9 },
                    new { device_id = "d6", mac = "AA-BB-CC-DD-EE-FF", broadcast = "192.168.1.255", port = 9 },
                },
            });

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.Str("error_code"));
        JsonElementList targets = new(run.Result.GetProperty("targets"));
        for (int i = 0; i < 5; i++)
        {
            Assert.Equal("failed", targets[i].Str("status"));
            Assert.Equal("invalid_request", targets[i].Str("error_code"));
        }

        Assert.Equal("sent", targets[5].Str("status"));
        Assert.Single(env.Udp.Sent); // only the valid one went out
        Assert.Equal(1, run.Result.GetProperty("sent").GetInt32());
        Assert.Equal(5, run.Result.GetProperty("failed").GetInt32());
    }

    [Fact]
    public async Task ASocketError_IsReportedPerTarget()
    {
        using var env = new TestEnv();
        env.Udp.Failure = destination => destination.Port == 9 ? new SocketException((int)SocketError.NetworkUnreachable) : null;

        var run = await HandlerRun.RunAsync(
            new WakeOnLanHandler(env.Runtime),
            new { targets = new object[] { new { device_id = "d1", mac = "AA-BB-CC-DD-EE-FF", port = 9 }, new { device_id = "d2", mac = "AA-BB-CC-DD-EE-FF", port = 7 } } });

        Assert.Equal("failed", run.Status);
        JsonElementList targets = new(run.Result.GetProperty("targets"));
        Assert.Equal("failed", targets[0].Str("status"));
        Assert.Equal("internal_error", targets[0].Str("error_code"));
        Assert.Equal("sent", targets[1].Str("status"));
    }

    [Fact]
    public async Task NoTargets_OrTooManyTargets_IsInvalid()
    {
        using var env = new TestEnv();
        var handler = new WakeOnLanHandler(env.Runtime);

        Assert.Equal("invalid_request", (await HandlerRun.RunAsync(handler, new { targets = Array.Empty<object>() })).Result.Str("error_code"));
        object[] many = Enumerable.Range(0, WakeOnLanHandler.MaxTargets + 1).Select(i => (object)new { device_id = i.ToString(), mac = "AA-BB-CC-DD-EE-FF" }).ToArray();
        Assert.Equal("invalid_request", (await HandlerRun.RunAsync(handler, new { targets = many })).Result.Str("error_code"));
        Assert.Empty(env.Udp.Sent);
    }

    [Fact]
    public async Task TheRealUdpSender_PutsTheMagicPacketOnTheLoopbackInterface()
    {
        using var listener = new UdpClient(new IPEndPoint(IPAddress.Loopback, 0));
        int port = ((IPEndPoint)listener.Client.LocalEndPoint!).Port;
        using var env = new TestEnv();

        var run = await HandlerRun.RunAsync(
            new WakeOnLanHandler(env.CreateRuntime(udp: new UdpSender())),
            new { targets = new object[] { new { device_id = "d1", mac = "AA-BB-CC-DD-EE-FF", broadcast = "127.0.0.1", port } } });

        Assert.Equal("success", run.Status);
        UdpReceiveResult received = await listener.ReceiveAsync().WaitAsync(TimeSpan.FromSeconds(5));
        Assert.Equal(WakeOnLanHandler.BuildMagicPacket(Mac), received.Buffer);
    }
}

/// <summary>Indexable view of a JSON array of objects.</summary>
internal readonly struct JsonElementList(System.Text.Json.JsonElement array)
{
    public System.Text.Json.JsonElement this[int index] => array[index];
}
