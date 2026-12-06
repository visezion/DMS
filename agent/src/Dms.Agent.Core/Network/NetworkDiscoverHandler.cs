using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Network;

/// <summary>The hard limits of the discovery job. The server's request can only lower them.</summary>
public static class DiscoverLimits
{
    /// <summary>A sweep never covers more than a /24.</summary>
    public const int MinSweepPrefix = 24;
    public const int MaxSweepHosts = 254;
    public const int MaxNeighbors = 1024;
    public const int MaxNamesResolved = 256;
    public const int MinTimeoutMs = 200;
    public const int MaxTimeoutMs = 2000;
    public const int DefaultTimeoutMs = 500;
    public const int MinDelayMs = 10;
    public const int MaxDelayMs = 2000;
    public const int DefaultDelayMs = 25;
    public const int MaxConcurrency = 8;
    public const int DefaultConcurrency = 4;
    public static readonly TimeSpan SweepDeadline = TimeSpan.FromMinutes(5);
}

/// <summary>
/// <c>network_discover</c>: the agent acts as a sensor and reports what it already knows about its own network: its interfaces (address, prefix,
/// gateway, DNS, DHCP server, NIC VLAN when the driver exposes one) and the operating system's neighbour (ARP) table. Both are reads; nothing is sent.
/// An optional ping sweep is the only active part. It is never on by default: it runs only when the signed job says
/// <c>sweep.enabled=true</c> (the server sends that only for a subnet an administrator opted in), it is refused unless the target is inside one of the
/// agent's own private subnets, it is never larger than a /24 (254 hosts), and it is rate limited (bounded concurrency, a pause between pings, a
/// five-minute deadline). After the sweep the neighbour table is read again, which is how MAC addresses of the replying hosts are found.
/// No port scanning, no raw sockets, no packet capture (nothing needs Npcap or nmap).
/// </summary>
public sealed class NetworkDiscoverHandler(
    INetworkInterfaceSource interfaces,
    IArpTableSource arp,
    IPingSender pinger,
    INameResolver resolver,
    Func<string>? hostName = null) : IJobHandler
{
    public const string Type = "network_discover";

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        PayloadReader payload = PayloadReader.From(envelope);
        PayloadReader? sweepRequest = payload.GetObject("sweep");
        bool resolveNames = payload.GetBool("resolve_names") ?? false;

        IReadOnlyList<InterfaceInfo> own;
        try
        {
            own = interfaces.Read();
        }
        catch (Exception ex)
        {
            return Fail("interfaces_unavailable", "The network interfaces could not be read: " + ex.Message);
        }

        var result = new Dictionary<string, object?>
        {
            ["collected_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["hostname"] = (hostName ?? (() => Environment.MachineName))(),
            ["interfaces"] = own.Select(InterfaceToWire).ToList(),
        };

        var sweep = new Dictionary<string, object?> { ["ran"] = false };
        result["sweep"] = sweep;
        if (sweepRequest?.GetBool("enabled") == true)
        {
            await RunSweepAsync(own, sweepRequest, sweep, cancellationToken).ConfigureAwait(false);
        }

        List<NeighborEntry> neighbors;
        try
        {
            neighbors = Filter(arp.Read());
        }
        catch (Exception ex)
        {
            neighbors = [];
            result["neighbors_error"] = "The neighbour table could not be read: " + ex.Message;
        }

        result["neighbors"] = neighbors.Select(n => new Dictionary<string, object?>
        {
            ["ip"] = n.Ip, ["mac"] = n.Mac, ["state"] = n.State, ["interface_index"] = n.InterfaceIndex,
        }).ToList();

        if (resolveNames)
        {
            result["names"] = await ResolveNamesAsync(neighbors, cancellationToken).ConfigureAwait(false);
        }

        result["message"] = $"Reported {own.Count} interface(s) and {neighbors.Count} neighbour(s)"
            + ((bool)sweep["ran"]! ? $"; the sweep of {sweep["cidr"]} probed {sweep["probed"]} address(es), {sweep["responded"]} answered." : ".");
        return ("success", 0, result);
    }

    private async Task RunSweepAsync(IReadOnlyList<InterfaceInfo> own, PayloadReader request, Dictionary<string, object?> report, CancellationToken cancellationToken)
    {
        (Ipv4Network? target, string? refusal) = ChooseTarget(own, request.GetString("cidr"));
        if (target is null)
        {
            report["skipped_reason"] = refusal;
            return;
        }

        int timeout = Math.Clamp(request.GetInt("timeout_ms") ?? DiscoverLimits.DefaultTimeoutMs, DiscoverLimits.MinTimeoutMs, DiscoverLimits.MaxTimeoutMs);
        int delay = Math.Clamp(request.GetInt("delay_ms") ?? DiscoverLimits.DefaultDelayMs, DiscoverLimits.MinDelayMs, DiscoverLimits.MaxDelayMs);
        int concurrency = Math.Clamp(request.GetInt("concurrency") ?? DiscoverLimits.DefaultConcurrency, 1, DiscoverLimits.MaxConcurrency);

        var ownIps = own.SelectMany(i => i.Addresses).Select(a => a.Ip).ToHashSet();
        List<string> hosts = target.Value.Hosts().Take(DiscoverLimits.MaxSweepHosts).Select(Ipv4Network.Format).Where(ip => !ownIps.Contains(ip)).ToList();

        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        deadline.CancelAfter(DiscoverLimits.SweepDeadline);
        int probed = 0, responded = 0;
        bool truncated = false;
        try
        {
            for (int i = 0; i < hosts.Count; i += concurrency)
            {
                deadline.Token.ThrowIfCancellationRequested();
                IEnumerable<Task<bool>> batch = hosts.Skip(i).Take(concurrency).Select(ip => pinger.PingAsync(ip, timeout, deadline.Token));
                bool[] answers = await Task.WhenAll(batch).ConfigureAwait(false);
                probed += answers.Length;
                responded += answers.Count(a => a);
                await Task.Delay(delay, deadline.Token).ConfigureAwait(false);
            }
        }
        catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
        {
            truncated = true; // the deadline, not the service stopping
        }

        report["ran"] = true;
        report["cidr"] = target.Value.ToString();
        report["probed"] = probed;
        report["responded"] = responded;
        report["truncated"] = truncated;
        report["timeout_ms"] = timeout;
        report["delay_ms"] = delay;
        report["concurrency"] = concurrency;
    }

    /// <summary>The network to sweep, or the reason it is refused. Only the agent's own private subnets, never larger than a /24.</summary>
    internal static (Ipv4Network? Target, string? Refusal) ChooseTarget(IReadOnlyList<InterfaceInfo> own, string? requested)
    {
        var ownNets = new List<Ipv4Network>();
        var ownIps = new List<uint>();
        foreach (InterfaceAddress address in own.Where(i => i.Status == "Up").SelectMany(i => i.Addresses))
        {
            if (Ipv4Network.TryParseAddress(address.Ip, out uint ip) && Ipv4Network.IsPrivate(ip) && !Ipv4Network.IsUnusable(ip))
            {
                ownNets.Add(new Ipv4Network(ip & Ipv4Network.MaskOf(address.PrefixLength), address.PrefixLength));
                ownIps.Add(ip);
            }
        }

        if (ownNets.Count == 0)
        {
            return (null, "This device has no private IPv4 network that is up, so nothing is swept.");
        }

        if (string.IsNullOrWhiteSpace(requested))
        {
            Ipv4Network first = ownNets[0];
            return first.Prefix >= DiscoverLimits.MinSweepPrefix ? (first, null) : (new Ipv4Network(ownIps[0] & Ipv4Network.MaskOf(24), 24), null);
        }

        if (!Ipv4Network.TryParse(requested, out Ipv4Network wanted))
        {
            return (null, "The subnet to sweep is not a valid IPv4 CIDR.");
        }

        if (wanted.Prefix < DiscoverLimits.MinSweepPrefix)
        {
            return (null, $"A sweep is never larger than a /{DiscoverLimits.MinSweepPrefix}; {wanted} was refused.");
        }

        if (!Ipv4Network.IsPrivate(wanted.Network))
        {
            return (null, "A sweep stays inside private address ranges; " + wanted + " was refused.");
        }

        if (!ownNets.Any(n => n.Contains(wanted.Network) && n.Prefix <= wanted.Prefix))
        {
            return (null, "A sweep covers only the subnets this device is itself connected to; " + wanted + " was refused.");
        }

        return (wanted, null);
    }

    internal static List<NeighborEntry> Filter(IReadOnlyList<NeighborEntry> raw)
    {
        var seen = new HashSet<string>();
        var list = new List<NeighborEntry>();
        foreach (NeighborEntry entry in raw)
        {
            if (entry.State is "incomplete" or "unreachable" || !Ipv4Network.TryParseAddress(entry.Ip, out uint ip) || Ipv4Network.IsUnusable(ip))
            {
                continue;
            }

            string mac = NormalizeMac(entry.Mac) ?? string.Empty;
            if (mac.Length == 0 || mac.StartsWith("FF-FF-FF", StringComparison.Ordinal) || mac.StartsWith("01-00-5E", StringComparison.Ordinal) || mac.StartsWith("33-33", StringComparison.Ordinal)
                || (Convert.ToInt32(mac[..2], 16) & 1) == 1)
            {
                continue;
            }

            if (seen.Add(entry.Ip + "|" + mac))
            {
                list.Add(entry with { Mac = mac });
            }

            if (list.Count >= DiscoverLimits.MaxNeighbors)
            {
                break;
            }
        }

        return list;
    }

    internal static string? NormalizeMac(string? text)
    {
        string hex = new((text ?? string.Empty).Where(Uri.IsHexDigit).ToArray());
        return hex.Length == 12 && hex != "000000000000" ? string.Join('-', Enumerable.Range(0, 6).Select(i => hex.Substring(i * 2, 2).ToUpperInvariant())) : null;
    }

    private async Task<Dictionary<string, string>> ResolveNamesAsync(List<NeighborEntry> neighbors, CancellationToken cancellationToken)
    {
        var names = new Dictionary<string, string>();
        foreach (NeighborEntry n in neighbors.Take(DiscoverLimits.MaxNamesResolved))
        {
            cancellationToken.ThrowIfCancellationRequested();
            string? name = await resolver.ResolveAsync(n.Ip, 1000, cancellationToken).ConfigureAwait(false);
            if (name is not null)
            {
                names[n.Ip] = name.Length > 253 ? name[..253] : name;
            }
        }

        return names;
    }

    private static Dictionary<string, object?> InterfaceToWire(InterfaceInfo i) => new()
    {
        ["name"] = i.Name,
        ["description"] = i.Description,
        ["type"] = i.Type,
        ["status"] = i.Status,
        ["mac"] = i.Mac,
        ["speed_mbps"] = i.SpeedBitsPerSecond > 0 ? i.SpeedBitsPerSecond / 1_000_000 : null,
        ["addresses"] = i.Addresses.Select(a => new Dictionary<string, object?> { ["ip"] = a.Ip, ["prefix"] = a.PrefixLength }).ToList(),
        ["gateways"] = i.Gateways,
        ["dns_servers"] = i.DnsServers,
        ["dhcp_servers"] = i.DhcpServers,
        ["dhcp_enabled"] = i.DhcpEnabled,
        ["vlan_id"] = i.VlanId,
    };

    internal static (string, int, object?) Fail(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error_code"] = code, ["message"] = message });
}
