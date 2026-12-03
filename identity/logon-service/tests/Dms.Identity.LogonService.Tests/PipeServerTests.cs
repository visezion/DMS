using Microsoft.Extensions.Logging;
using System.Buffers.Binary;
using System.IO.Pipes;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Pipe;
using Dms.Identity.LogonService.Protocol;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

public class PipeServerTests
{
    [Fact]
    public void Production_pipe_descriptor_allows_only_SYSTEM()
    {
        PipeSecurity security = PipeSecurityFactory.CreateSystemOnly();
        Assert.True(security.AreAccessRulesProtected);

        var rules = security.GetAccessRules(true, false, typeof(SecurityIdentifier)).Cast<PipeAccessRule>().ToList();
        PipeAccessRule rule = Assert.Single(rules);
        Assert.Equal(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), rule.IdentityReference);
        Assert.Equal(AccessControlType.Allow, rule.AccessControlType);
        Assert.Equal(PipeAccessRights.FullControl, rule.PipeAccessRights);

        // Explicitly: nothing for Everyone, Authenticated Users, Users, Administrators, Network, Anonymous.
        string sddl = security.GetSecurityDescriptorSddlForm(AccessControlSections.Access);
        Assert.Contains("D:P", sddl);
        foreach (string other in new[] { ";;;WD)", ";;;AU)", ";;;BU)", ";;;BA)", ";;;NU)", ";;;AN)", ";;;IU)" })
        {
            Assert.DoesNotContain(other, sddl);
        }

        Assert.Equal("D:P(A;;0x1f019f;;;SY)", sddl);
    }

    [Fact]
    public void Pipe_name_is_the_contract_name()
    {
        Assert.Equal("DmsLogon.v1", PipeSecurityFactory.PipeName);
    }

    private sealed class Rig : IAsyncDisposable
    {
        public string Name { get; } = "DmsLogonTest-" + Guid.NewGuid().ToString("N");

        public CapturingLoggerProvider Log { get; } = new();

        public FakeBridge Bridge { get; } = new();

        public CancellationTokenSource Stop { get; } = new();

        public Task Server { get; private set; } = Task.CompletedTask;

        public static Rig Start(Func<TimeSpan, CancellationToken, Task<BridgeReply>>? behaviour = null)
        {
            var rig = new Rig();
            rig.Bridge.Behaviour["bridge1.example"] = behaviour ?? FakeBridge.Reply("in_sync", "jdoe");
            var factory = T.Factory(rig.Log);
            var coordinator = new LogonCoordinator(new StaticConfig(T.Config()), rig.Bridge, new FakeDevice(), factory.CreateLogger<LogonCoordinator>(), computerName: "PC");
            var server = new LogonPipeServer(rig.Name, PipeSecurityFactory.CreateCurrentUserOnly, coordinator, factory.CreateLogger<LogonPipeServer>());
            rig.Server = Task.Run(() => server.RunAsync(rig.Stop.Token));
            return rig;
        }

        public async Task<JsonDocument> SendRawAsync(byte[] frame, bool read = true)
        {
            await using var client = new NamedPipeClientStream(".", Name, PipeDirection.InOut, PipeOptions.Asynchronous);
            await client.ConnectAsync(5000);
            await client.WriteAsync(frame);
            await client.FlushAsync();
            byte[] body = await PipeFraming.ReadFrameAsync(client, PipeFraming.MaxMessageBytes, new CancellationTokenSource(10000).Token);
            return JsonDocument.Parse(body);
        }

        public static byte[] Frame(string json)
        {
            byte[] body = Encoding.UTF8.GetBytes(json);
            byte[] frame = new byte[4 + body.Length];
            BinaryPrimitives.WriteUInt32LittleEndian(frame, (uint)body.Length);
            body.CopyTo(frame, 4);
            return frame;
        }

        public static string Json(string user, string password) =>
            "{\"v\":1,\"op\":\"logon\",\"username\":\"" + user + "\",\"password\":\"" + password + "\",\"request_id\":\"rid-" + user + "\",\"client\":{\"session_id\":1,\"usage\":\"CPUS_LOGON\"}}";

        public async ValueTask DisposeAsync()
        {
            Stop.Cancel();
            try
            {
                await Server.WaitAsync(TimeSpan.FromSeconds(15));
            }
            catch (OperationCanceledException)
            {
            }
        }
    }

    [Fact]
    public async Task Request_over_the_pipe_returns_the_contract_response()
    {
        await using Rig rig = Rig.Start();
        using JsonDocument response = await rig.SendRawAsync(Rig.Frame(Rig.Json("jdoe", T.Secret)));
        Assert.Equal("ok", response.RootElement.GetProperty("result").GetString());
        Assert.Equal("rid-jdoe", response.RootElement.GetProperty("request_id").GetString());
        Assert.Equal("DMSLAB", response.RootElement.GetProperty("logon").GetProperty("domain").GetString());
        Assert.DoesNotContain(T.Secret, rig.Log.All);
    }

    [Fact]
    public async Task Oversized_message_gets_an_error_and_the_server_keeps_running()
    {
        await using Rig rig = Rig.Start();
        byte[] header = new byte[4];
        BinaryPrimitives.WriteUInt32LittleEndian(header, 17 * 1024);
        using JsonDocument rejected = await rig.SendRawAsync(header);
        Assert.Equal("error", rejected.RootElement.GetProperty("result").GetString());

        using JsonDocument fine = await rig.SendRawAsync(Rig.Frame(Rig.Json("jdoe", T.Secret)));
        Assert.Equal("ok", fine.RootElement.GetProperty("result").GetString());
    }

    [Fact]
    public async Task Bad_json_gets_an_error_response_without_echoing_content()
    {
        await using Rig rig = Rig.Start();
        using JsonDocument response = await rig.SendRawAsync(Rig.Frame("{\"v\":1,\"password\":\"" + T.Secret + "\" garbage"));
        Assert.Equal("error", response.RootElement.GetProperty("result").GetString());
        Assert.DoesNotContain(T.Secret, response.RootElement.GetRawText());
        Assert.DoesNotContain(T.Secret, rig.Log.All);
    }

    [Fact]
    public async Task Many_concurrent_requests_are_served_independently()
    {
        await using Rig rig = Rig.Start(async (_, _) =>
        {
            await Task.Delay(100);
            return new BridgeReply("in_sync", null, null, null, 100);
        });

        Task<string>[] calls = Enumerable.Range(0, 12).Select(async i =>
        {
            using JsonDocument doc = await rig.SendRawAsync(Rig.Frame(Rig.Json("user" + i, T.Secret)));
            Assert.Equal("user" + i, doc.RootElement.GetProperty("logon").GetProperty("username").GetString());
            return doc.RootElement.GetProperty("request_id").GetString()!;
        }).ToArray();

        string[] ids = await Task.WhenAll(calls);
        Assert.Equal(12, ids.Distinct().Count());
        Assert.DoesNotContain(T.Secret, rig.Log.All);
    }

    [Fact]
    public async Task A_client_that_connects_and_sends_nothing_does_not_block_others()
    {
        await using Rig rig = Rig.Start();
        await using var idle = new NamedPipeClientStream(".", rig.Name, PipeDirection.InOut, PipeOptions.Asynchronous);
        await idle.ConnectAsync(5000);

        using JsonDocument response = await rig.SendRawAsync(Rig.Frame(Rig.Json("jdoe", T.Secret)));
        Assert.Equal("ok", response.RootElement.GetProperty("result").GetString());
    }
}
