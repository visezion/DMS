using System.Net;
using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Network;
using Dms.Agent.Tests.Protection;
using Xunit;

namespace Dms.Agent.Tests.Network;

internal sealed class FakeInterfaces(params InterfaceInfo[] items) : INetworkInterfaceSource
{
    public IReadOnlyList<InterfaceInfo> Read() => items;
}

internal sealed class FakeArp(params NeighborEntry[] items) : IArpTableSource
{
    public int Reads { get; private set; }

    public IReadOnlyList<NeighborEntry> Read()
    {
        Reads++;
        return items;
    }
}

internal sealed class FakePinger : IPingSender
{
    public List<string> Pinged { get; } = [];

    public int MaxParallel { get; private set; }

    private int _running;

    public async Task<bool> PingAsync(string ip, int timeoutMs, CancellationToken cancellationToken)
    {
        int now = Interlocked.Increment(ref _running);
        lock (Pinged)
        {
            Pinged.Add(ip);
            MaxParallel = Math.Max(MaxParallel, now);
        }

        await Task.Delay(1, cancellationToken);
        Interlocked.Decrement(ref _running);
        return ip.EndsWith(".5", StringComparison.Ordinal);
    }
}

internal sealed class FakeResolver : INameResolver
{
    public Task<string?> ResolveAsync(string ip, int timeoutMs, CancellationToken cancellationToken) => Task.FromResult<string?>(ip == "192.168.10.5" ? "printer.lab.local" : null);
}

public class NetworkDiscoverTests
{
    private static InterfaceInfo Lan(string ip = "192.168.10.20", int prefix = 24, string status = "Up") => new()
    {
        Name = "Ethernet", Description = "Intel(R) Ethernet", Type = "Ethernet", Status = status, Mac = "00-11-22-33-44-55", SpeedBitsPerSecond = 1_000_000_000,
        Addresses = [new InterfaceAddress(ip, prefix)], Gateways = ["192.168.10.1"], DnsServers = ["192.168.10.2"], DhcpServers = ["192.168.10.3"], DhcpEnabled = true, VlanId = 20,
    };

    private static NetworkDiscoverHandler Handler(FakePinger? pinger = null, FakeArp? arp = null, params InterfaceInfo[] nics) =>
        new(new FakeInterfaces(nics.Length == 0 ? [Lan()] : nics), arp ?? new FakeArp(), pinger ?? new FakePinger(), new FakeResolver(), () => "PC-01");

    [Fact]
    public async Task ReportsOwnInterfacesAndTheNeighbourTable_WithoutSendingAnything()
    {
        var pinger = new FakePinger();
        var arp = new FakeArp(
            new NeighborEntry("192.168.10.1", "AA-BB-CC-00-00-01", "reachable", 3),
            new NeighborEntry("192.168.10.7", "aa:bb:cc:00:00:07", "stale", 3),
            new NeighborEntry("192.168.10.9", "AA-BB-CC-00-00-09", "incomplete", 3),
            new NeighborEntry("192.168.10.255", "FF-FF-FF-FF-FF-FF", "permanent", 3),
            new NeighborEntry("224.0.0.22", "01-00-5E-00-00-16", "permanent", 3),
            new NeighborEntry("169.254.1.1", "AA-BB-CC-00-00-0A", "stale", 3),
            new NeighborEntry("192.168.10.7", "AA-BB-CC-00-00-07", "reachable", 3));

        var run = await HandlerRun.RunAsync(Handler(pinger, arp), new { });

        Assert.Equal("success", run.Status);
        JsonElement ifaces = run.Result.GetProperty("interfaces");
        Assert.Equal(1, ifaces.GetArrayLength());
        Assert.Equal("00-11-22-33-44-55", ifaces[0].GetProperty("mac").GetString());
        Assert.Equal(20, ifaces[0].GetProperty("vlan_id").GetInt32());
        Assert.Equal("192.168.10.3", ifaces[0].GetProperty("dhcp_servers")[0].GetString());
        Assert.Equal(1000, ifaces[0].GetProperty("speed_mbps").GetInt32());
        JsonElement neighbors = run.Result.GetProperty("neighbors");
        Assert.Equal(2, neighbors.GetArrayLength()); // gateway and .7 once; incomplete, broadcast, multicast and link-local dropped
        Assert.Equal("AA-BB-CC-00-00-07", neighbors[1].GetProperty("mac").GetString());
        Assert.Empty(pinger.Pinged);
        Assert.False(run.Result.GetProperty("sweep").GetProperty("ran").GetBoolean());
    }

    [Fact]
    public async Task ASweepIsNeverRunUnlessTheJobEnablesIt()
    {
        var pinger = new FakePinger();

        await HandlerRun.RunAsync(Handler(pinger), new { sweep = new { enabled = false, cidr = "192.168.10.0/24" } });

        Assert.Empty(pinger.Pinged);
    }

    [Fact]
    public async Task AnEnabledSweepCoversOnlyTheOwnSubnet_AtMostA24_RateLimited_AndReadsTheTableAfterwards()
    {
        var pinger = new FakePinger();
        var arp = new FakeArp(new NeighborEntry("192.168.10.5", "AA-BB-CC-00-00-05", "reachable", 3));

        var run = await HandlerRun.RunAsync(Handler(pinger, arp), new { sweep = new { enabled = true, concurrency = 99, delay_ms = 1, timeout_ms = 10 }, resolve_names = true });

        JsonElement sweep = run.Result.GetProperty("sweep");
        Assert.True(sweep.GetProperty("ran").GetBoolean());
        Assert.Equal("192.168.10.0/24", sweep.GetProperty("cidr").GetString());
        Assert.Equal(253, pinger.Pinged.Count); // 254 hosts minus the agent itself
        Assert.DoesNotContain("192.168.10.20", pinger.Pinged);
        Assert.DoesNotContain("192.168.10.0", pinger.Pinged);
        Assert.DoesNotContain("192.168.10.255", pinger.Pinged);
        Assert.True(pinger.MaxParallel <= DiscoverLimits.MaxConcurrency);
        Assert.Equal(DiscoverLimits.MaxConcurrency, sweep.GetProperty("concurrency").GetInt32());
        Assert.Equal(DiscoverLimits.MinTimeoutMs, sweep.GetProperty("timeout_ms").GetInt32()); // clamped up
        Assert.Equal(1, arp.Reads);
        Assert.Equal("printer.lab.local", run.Result.GetProperty("names").GetProperty("192.168.10.5").GetString());
    }

    [Theory]
    [InlineData("10.0.0.0/16", "never larger")]
    [InlineData("192.168.10.0/23", "never larger")]
    [InlineData("8.8.8.0/24", "private")]
    [InlineData("192.168.99.0/24", "connected to")]
    [InlineData("nonsense", "valid IPv4 CIDR")]
    public async Task ARefusedSweepTargetPingsNothingAndSaysWhy(string cidr, string reasonPart)
    {
        var pinger = new FakePinger();

        var run = await HandlerRun.RunAsync(Handler(pinger), new { sweep = new { enabled = true, cidr } });

        Assert.Equal("success", run.Status);
        Assert.Empty(pinger.Pinged);
        JsonElement sweep = run.Result.GetProperty("sweep");
        Assert.False(sweep.GetProperty("ran").GetBoolean());
        Assert.Contains(reasonPart, sweep.GetProperty("skipped_reason").GetString());
    }

    [Fact]
    public async Task ABiggerOwnNetworkIsSweptAsTheSlash24AroundTheAgent()
    {
        var pinger = new FakePinger();

        var run = await HandlerRun.RunAsync(Handler(pinger, null, Lan("10.1.7.20", 16)), new { sweep = new { enabled = true } });

        Assert.Equal("10.1.7.0/24", run.Result.GetProperty("sweep").GetProperty("cidr").GetString());
        Assert.All(pinger.Pinged, ip => Assert.StartsWith("10.1.7.", ip));
    }

    [Fact]
    public async Task ADownInterfaceOrPublicAddressGivesNothingToSweep()
    {
        var pinger = new FakePinger();

        var run = await HandlerRun.RunAsync(Handler(pinger, null, Lan("203.0.113.5"), Lan("192.168.1.5", 24, "Down")), new { sweep = new { enabled = true } });

        Assert.Empty(pinger.Pinged);
        Assert.Contains("no private", run.Result.GetProperty("sweep").GetProperty("skipped_reason").GetString());
    }

    [Fact]
    public void TheArpTableParserDecodesAnIphlpapiBuffer()
    {
        byte[] buffer = new byte[ArpTableParser.HeaderSize + 3 * ArpTableParser.RowSize];
        BitConverter.GetBytes(3u).CopyTo(buffer, 0);
        void Row(int i, ushort family, byte[] ip, byte[] mac, uint macLen, int state)
        {
            int o = ArpTableParser.HeaderSize + i * ArpTableParser.RowSize;
            BitConverter.GetBytes(family).CopyTo(buffer, o);
            ip.CopyTo(buffer, o + 4);
            BitConverter.GetBytes(7).CopyTo(buffer, o + 28);
            mac.CopyTo(buffer, o + 40);
            BitConverter.GetBytes(macLen).CopyTo(buffer, o + 72);
            BitConverter.GetBytes(state).CopyTo(buffer, o + 76);
        }

        Row(0, 2, [192, 168, 1, 10], [0xAA, 0xBB, 0xCC, 0x01, 0x02, 0x03], 6, 5);
        Row(1, 23, [0, 0, 0, 0], [1, 2, 3, 4, 5, 6], 6, 5);   // IPv6 row: ignored
        Row(2, 2, [192, 168, 1, 11], [0, 0, 0, 0, 0, 0], 0, 1); // incomplete: no MAC

        IReadOnlyList<NeighborEntry> rows = ArpTableParser.Parse(buffer);

        NeighborEntry only = Assert.Single(rows);
        Assert.Equal("192.168.1.10", only.Ip);
        Assert.Equal("AA-BB-CC-01-02-03", only.Mac);
        Assert.Equal("reachable", only.State);
        Assert.Equal(7, only.InterfaceIndex);
    }

    [Fact]
    public void CidrHelpersAreStrict()
    {
        Assert.True(Ipv4Network.TryParse("192.168.10.77/24", out Ipv4Network n));
        Assert.Equal("192.168.10.0/24", n.ToString());
        Assert.Equal(254, n.HostCount);
        Assert.Equal("192.168.10.255", Ipv4Network.Format(n.Broadcast));
        Assert.False(Ipv4Network.TryParse("10.0.0.0/33", out _));
        Assert.False(Ipv4Network.TryParse("::1/64", out _));
        Assert.True(Ipv4Network.TryParseAddress("172.20.1.1", out uint a) && Ipv4Network.IsPrivate(a));
        Assert.True(Ipv4Network.TryParseAddress("172.32.1.1", out uint b) && !Ipv4Network.IsPrivate(b));
        Assert.True(Ipv4Network.TryParseAddress("127.0.0.1", out uint l) && Ipv4Network.IsUnusable(l));
    }
}

internal sealed class ScriptedSnmp(Dictionary<string, List<SnmpVar>> walks, params SnmpVar[] system) : ISnmpClient
{
    public List<string> WalkedOids { get; } = [];

    public Task<IReadOnlyList<SnmpVar>> GetAsync(IReadOnlyList<string> oids, CancellationToken cancellationToken) => Task.FromResult<IReadOnlyList<SnmpVar>>(system);

    public Task<IReadOnlyList<SnmpVar>> WalkAsync(string oid, int maxRows, CancellationToken cancellationToken)
    {
        WalkedOids.Add(oid);
        List<SnmpVar> rows = walks.TryGetValue(oid, out List<SnmpVar>? r) ? r : [];
        return Task.FromResult<IReadOnlyList<SnmpVar>>(rows.Take(maxRows).ToList());
    }
}

public class SnmpPollerTests
{
    private static readonly PollOptions All = new(new HashSet<string>(PollOptions.AllTables), 1000, TimeSpan.Zero, TimeSpan.FromSeconds(30));

    private static SnmpVar[] System() =>
    [
        SnmpVar.Str("1.3.6.1.2.1.1.1.0", "Lab switch 24p"),
        SnmpVar.Str("1.3.6.1.2.1.1.5.0", "sw-lab-1"),
        new SnmpVar("1.3.6.1.2.1.1.3.0", "TimeTicks", null, 8_640_000, null),
    ];

    private static Dictionary<string, List<SnmpVar>> Tables()
    {
        var w = new Dictionary<string, List<SnmpVar>>
        {
            ["1.3.6.1.2.1.2.2.1.2"] = [SnmpVar.Str("1.3.6.1.2.1.2.2.1.2.1", "Gi1/0/1"), SnmpVar.Str("1.3.6.1.2.1.2.2.1.2.2", "Gi1/0/2")],
            ["1.3.6.1.2.1.31.1.1.1.1"] = [SnmpVar.Str("1.3.6.1.2.1.31.1.1.1.1.1", "Gi1/0/1")],
            ["1.3.6.1.2.1.31.1.1.1.18"] = [SnmpVar.Str("1.3.6.1.2.1.31.1.1.1.18.1", "Room 12 wall socket 3")],
            ["1.3.6.1.2.1.2.2.1.7"] = [SnmpVar.Int("1.3.6.1.2.1.2.2.1.7.1", 1), SnmpVar.Int("1.3.6.1.2.1.2.2.1.7.2", 1)],
            ["1.3.6.1.2.1.2.2.1.8"] = [SnmpVar.Int("1.3.6.1.2.1.2.2.1.8.1", 1), SnmpVar.Int("1.3.6.1.2.1.2.2.1.8.2", 2)],
            ["1.3.6.1.2.1.2.2.1.5"] = [SnmpVar.Int("1.3.6.1.2.1.2.2.1.5.1", 4_294_967_295), SnmpVar.Int("1.3.6.1.2.1.2.2.1.5.2", 100_000_000)],
            ["1.3.6.1.2.1.31.1.1.1.15"] = [SnmpVar.Int("1.3.6.1.2.1.31.1.1.1.15.1", 1000)],
            ["1.3.6.1.2.1.2.2.1.10"] = [SnmpVar.Int("1.3.6.1.2.1.2.2.1.10.1", 5)],
            ["1.3.6.1.2.1.31.1.1.1.6"] = [SnmpVar.Int("1.3.6.1.2.1.31.1.1.1.6.1", 9_000_000_000)],
            ["1.0.8802.1.1.2.1.4.1.1.4"] = [SnmpVar.Int("1.0.8802.1.1.2.1.4.1.1.4.0.1.1", 4)],
            ["1.0.8802.1.1.2.1.4.1.1.5"] = [SnmpVar.Bytes("1.0.8802.1.1.2.1.4.1.1.5.0.1.1", 0xAA, 0xBB, 0xCC, 0x00, 0x00, 0x99)],
            ["1.0.8802.1.1.2.1.4.1.1.6"] = [SnmpVar.Int("1.0.8802.1.1.2.1.4.1.1.6.0.1.1", 5)],
            ["1.0.8802.1.1.2.1.4.1.1.7"] = [SnmpVar.Str("1.0.8802.1.1.2.1.4.1.1.7.0.1.1", "Gi0/24")],
            ["1.0.8802.1.1.2.1.4.1.1.9"] = [SnmpVar.Str("1.0.8802.1.1.2.1.4.1.1.9.0.1.1", "core-1")],
            ["1.3.6.1.2.1.17.1.4.1.2"] = [SnmpVar.Int("1.3.6.1.2.1.17.1.4.1.2.1", 10001), SnmpVar.Int("1.3.6.1.2.1.17.1.4.1.2.2", 10002)],
        };
        return w;
    }

    [Fact]
    public async Task ReadsSystemInterfacesLldpAndAQBridgeForwardingTable()
    {
        var walks = Tables();
        walks["1.3.6.1.2.1.17.7.1.2.2.1.2"] =
        [
            SnmpVar.Int("1.3.6.1.2.1.17.7.1.2.2.1.2.20.0.17.34.51.68.85", 2),
            SnmpVar.Int("1.3.6.1.2.1.17.7.1.2.2.1.2.1.170.187.204.0.0.153", 0), // port 0 = the switch itself: ignored
        ];
        var client = new ScriptedSnmp(walks, System());

        Dictionary<string, object?> report = await new SnmpPoller(client).PollAsync(All, CancellationToken.None);

        var json = JsonSerializer.SerializeToElement(report);
        Assert.Equal("sw-lab-1", json.GetProperty("system").GetProperty("name").GetString());
        Assert.Equal(86400, json.GetProperty("system").GetProperty("uptime_seconds").GetInt64());
        JsonElement ifs = json.GetProperty("interfaces");
        Assert.Equal(2, ifs.GetArrayLength());
        Assert.Equal("up", ifs[0].GetProperty("oper_status").GetString());
        Assert.Equal("down", ifs[1].GetProperty("oper_status").GetString());
        Assert.Equal(1000, ifs[0].GetProperty("speed_mbps").GetInt64());   // ifHighSpeed wins over the saturated ifSpeed
        Assert.Equal(100, ifs[1].GetProperty("speed_mbps").GetInt64());    // 100 Mbit from ifSpeed
        Assert.Equal(9_000_000_000, ifs[0].GetProperty("in_octets").GetInt64()); // 64-bit counter wins
        Assert.Equal("Room 12 wall socket 3", ifs[0].GetProperty("alias").GetString());
        JsonElement lldp = json.GetProperty("neighbors");
        Assert.Equal("AA-BB-CC-00-00-99", lldp[0].GetProperty("chassis_id").GetString());
        Assert.Equal("Gi0/24", lldp[0].GetProperty("port_id").GetString());
        Assert.Equal("core-1", lldp[0].GetProperty("system_name").GetString());
        Assert.Equal(1, lldp[0].GetProperty("local_port").GetInt32());
        JsonElement fdb = json.GetProperty("fdb");
        Assert.Equal(1, fdb.GetArrayLength());
        Assert.Equal("00-11-22-33-44-55", fdb[0].GetProperty("mac").GetString());
        Assert.Equal(20, fdb[0].GetProperty("vlan").GetInt32());
        Assert.Equal(10002, fdb[0].GetProperty("if_index").GetInt64()); // bridge port 2 mapped through dot1dBasePortIfIndex
    }

    [Fact]
    public async Task FallsBackToTheBridgeMibWhenThereIsNoQBridgeTable()
    {
        var walks = Tables();
        walks["1.3.6.1.2.1.17.4.3.1.2"] = [SnmpVar.Int("1.3.6.1.2.1.17.4.3.1.2.0.17.34.51.68.85", 1)];
        var client = new ScriptedSnmp(walks, System());

        var json = JsonSerializer.SerializeToElement(await new SnmpPoller(client).PollAsync(All, CancellationToken.None));

        JsonElement fdb = json.GetProperty("fdb");
        Assert.Equal("00-11-22-33-44-55", fdb[0].GetProperty("mac").GetString());
        Assert.Equal(JsonValueKind.Null, fdb[0].GetProperty("vlan").ValueKind);
        Assert.Equal(10001, fdb[0].GetProperty("if_index").GetInt64());
    }

    [Fact]
    public async Task OnlyTheRequestedTablesAreWalked_AndRowsAreCapped()
    {
        var walks = Tables();
        for (int i = 0; i < 50; i++)
        {
            walks["1.3.6.1.2.1.2.2.1.2"].Add(SnmpVar.Str($"1.3.6.1.2.1.2.2.1.2.{i + 10}", "p" + i));
        }

        var client = new ScriptedSnmp(walks, System());
        var options = new PollOptions(new HashSet<string> { "interfaces" }, 10, TimeSpan.Zero, TimeSpan.FromSeconds(30));

        var json = JsonSerializer.SerializeToElement(await new SnmpPoller(client).PollAsync(options, CancellationToken.None));

        Assert.DoesNotContain(client.WalkedOids, o => o.StartsWith("1.0.8802", StringComparison.Ordinal) || o.StartsWith("1.3.6.1.2.1.17", StringComparison.Ordinal));
        Assert.True(json.GetProperty("interfaces").GetArrayLength() <= 10);
        Assert.Contains("interfaces", json.GetProperty("truncated").EnumerateArray().Select(e => e.GetString()));
        Assert.False(json.TryGetProperty("fdb", out _));
    }

    [Fact]
    public async Task ADeviceThatAnswersNothingFailsThePoll()
    {
        var client = new ScriptedSnmp(new Dictionary<string, List<SnmpVar>>());

        SnmpPollException ex = await Assert.ThrowsAsync<SnmpPollException>(() => new SnmpPoller(client).PollAsync(All, CancellationToken.None));

        Assert.Equal("no_response", ex.Code);
    }
}

internal sealed class FakeSnmpFactory(Func<SnmpTarget, ISnmpClient> make) : ISnmpClientFactory
{
    public SnmpTarget? Last { get; private set; }

    public ISnmpClient Create(SnmpTarget target)
    {
        Last = target;
        return make(target);
    }
}

public class SnmpPollHandlerTests
{
    private static object V2(string host = "10.0.0.2") => new { target = new { host }, version = "v2c", community = "s3cr3t-community" };

    [Fact]
    public async Task AV2cPollSucceedsAndNeverReturnsTheCommunity()
    {
        var factory = new FakeSnmpFactory(_ => new ScriptedSnmp(new Dictionary<string, List<SnmpVar>>(), SnmpVar.Str("1.3.6.1.2.1.1.5.0", "sw")));
        var handler = new SnmpPollHandler(factory);

        var run = await HandlerRun.RunAsync(handler, V2());

        Assert.Equal("success", run.Status);
        Assert.Equal("10.0.0.2", run.Result.GetProperty("target").GetString());
        Assert.DoesNotContain("s3cr3t-community", run.Result.GetRawText());
        Assert.Equal(161, factory.Last!.Port);
    }

    [Theory]
    [InlineData("127.0.0.1")]
    [InlineData("169.254.1.1")]
    [InlineData("224.0.0.1")]
    [InlineData("255.255.255.255")]
    [InlineData("switch.example.org")]
    [InlineData("::1")]
    public async Task ATargetThatIsNotAUnicastIpv4AddressIsRefused(string host)
    {
        var factory = new FakeSnmpFactory(_ => throw new InvalidOperationException("must not connect"));

        var run = await HandlerRun.RunAsync(new SnmpPollHandler(factory), V2(host));

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
        Assert.Null(factory.Last);
    }

    [Theory]
    [InlineData("sha1", "")]
    [InlineData("md5", "aes128")]
    [InlineData("sha256", "des")]
    [InlineData("none", "none")]
    public async Task V3RequiresStrongAuthAndPrivacy(string auth, string priv)
    {
        var factory = new FakeSnmpFactory(_ => throw new InvalidOperationException("must not connect"));
        var payload = new { target = new { host = "10.0.0.2" }, version = "v3", v3 = new { user = "dms", auth_protocol = auth, auth_secret = "authpassphrase", priv_protocol = priv, priv_secret = "privpassphrase" } };

        var run = await HandlerRun.RunAsync(new SnmpPollHandler(factory), payload);

        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task V3AuthPrivIsAcceptedAndPassphrasesMustBeLongEnough()
    {
        var factory = new FakeSnmpFactory(_ => new ScriptedSnmp(new Dictionary<string, List<SnmpVar>>(), SnmpVar.Str("1.3.6.1.2.1.1.5.0", "sw")));
        var handler = new SnmpPollHandler(factory);
        object Good(string authSecret) => new { target = new { host = "10.0.0.2", port = 1161 }, version = "v3", v3 = new { user = "dms", auth_protocol = "sha256", auth_secret = authSecret, priv_protocol = "aes256", priv_secret = "privpassphrase" } };

        Assert.Equal("success", (await HandlerRun.RunAsync(handler, Good("authpassphrase"))).Status);
        Assert.Equal(1161, factory.Last!.Port);
        Assert.Equal("aes256", factory.Last.PrivProtocol);
        Assert.Equal("invalid_request", (await HandlerRun.RunAsync(handler, Good("short"))).Result.GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task AFailureMessageNeverEchoesACredential()
    {
        var factory = new FakeSnmpFactory(t => throw new InvalidOperationException("bad community " + t.Community + " rejected"));

        var run = await HandlerRun.RunAsync(new SnmpPollHandler(factory), V2());

        Assert.Equal("failed", run.Status);
        Assert.Equal("snmp_failed", run.Result.GetProperty("error_code").GetString());
        Assert.DoesNotContain("s3cr3t-community", run.Result.GetRawText());
    }

    [Fact]
    public void TheHandlersAreRegisteredInTheJobProcessor()
    {
        string[] types = NetworkHandlers.Create().Select(h => h.JobType).ToArray();

        Assert.Contains("network_discover", types);
        Assert.Contains("network_snmp_poll", types);
    }
}
