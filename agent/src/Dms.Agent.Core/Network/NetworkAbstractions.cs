using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;

namespace Dms.Agent.Core.Network;

/// <summary>One IPv4 address of an interface.</summary>
public sealed record InterfaceAddress(string Ip, int PrefixLength);

/// <summary>What the agent reports about one of its own network interfaces.</summary>
public sealed class InterfaceInfo
{
    public string Name { get; init; } = string.Empty;
    public string Description { get; init; } = string.Empty;
    public string Type { get; init; } = string.Empty;
    public string Status { get; init; } = string.Empty;
    public string? Mac { get; init; }
    public long SpeedBitsPerSecond { get; init; }
    public IReadOnlyList<InterfaceAddress> Addresses { get; init; } = [];
    public IReadOnlyList<string> Gateways { get; init; } = [];
    public IReadOnlyList<string> DnsServers { get; init; } = [];
    public IReadOnlyList<string> DhcpServers { get; init; } = [];
    public bool? DhcpEnabled { get; init; }
    public int? VlanId { get; init; }
}

/// <summary>Reads the machine's own interfaces. Never sends a packet.</summary>
public interface INetworkInterfaceSource
{
    IReadOnlyList<InterfaceInfo> Read();
}

/// <summary>One neighbour (ARP) table entry.</summary>
public sealed record NeighborEntry(string Ip, string Mac, string State, int InterfaceIndex);

/// <summary>Reads the operating system's neighbour table (what it already learned). Never sends a packet.</summary>
public interface IArpTableSource
{
    IReadOnlyList<NeighborEntry> Read();
}

/// <summary>One ICMP echo. The sweep calls it with the limits in <see cref="DiscoverLimits"/>.</summary>
public interface IPingSender
{
    Task<bool> PingAsync(string ip, int timeoutMs, CancellationToken cancellationToken);
}

/// <summary>Reverse DNS for a seen address (optional, bounded).</summary>
public interface INameResolver
{
    Task<string?> ResolveAsync(string ip, int timeoutMs, CancellationToken cancellationToken);
}

/// <summary>The real interface source: <see cref="NetworkInterface"/> for addresses, gateways, DNS, DHCP; WMI (read only) for a NIC-level VLAN id when the driver exposes one.</summary>
public sealed class SystemNetworkInterfaceSource : INetworkInterfaceSource
{
    public IReadOnlyList<InterfaceInfo> Read()
    {
        var list = new List<InterfaceInfo>();
        foreach (NetworkInterface nic in NetworkInterface.GetAllNetworkInterfaces())
        {
            if (nic.NetworkInterfaceType is NetworkInterfaceType.Loopback or NetworkInterfaceType.Tunnel)
            {
                continue;
            }

            IPInterfaceProperties props = nic.GetIPProperties();
            var addresses = props.UnicastAddresses
                .Where(a => a.Address.AddressFamily == AddressFamily.InterNetwork)
                .Select(a => new InterfaceAddress(a.Address.ToString(), a.PrefixLength))
                .ToList();
            bool? dhcp = null;
            try
            {
                dhcp = nic.Supports(NetworkInterfaceComponent.IPv4) ? props.GetIPv4Properties().IsDhcpEnabled : null;
            }
            catch (NetworkInformationException)
            {
            }

            string mac = nic.GetPhysicalAddress().ToString();
            list.Add(new InterfaceInfo
            {
                Name = nic.Name,
                Description = nic.Description,
                Type = nic.NetworkInterfaceType.ToString(),
                Status = nic.OperationalStatus.ToString(),
                Mac = mac.Length == 12 ? string.Join('-', Enumerable.Range(0, 6).Select(i => mac.Substring(i * 2, 2))) : null,
                SpeedBitsPerSecond = SafeSpeed(nic),
                Addresses = addresses,
                Gateways = props.GatewayAddresses.Select(g => g.Address).Where(a => a.AddressFamily == AddressFamily.InterNetwork && !a.Equals(IPAddress.Any)).Select(a => a.ToString()).ToList(),
                DnsServers = props.DnsAddresses.Where(a => a.AddressFamily == AddressFamily.InterNetwork).Select(a => a.ToString()).ToList(),
                DhcpServers = props.DhcpServerAddresses.Where(a => a.AddressFamily == AddressFamily.InterNetwork).Select(a => a.ToString()).ToList(),
                DhcpEnabled = dhcp,
                VlanId = ReadVlanId(nic.Description),
            });
        }

        return list;
    }

    private static long SafeSpeed(NetworkInterface nic)
    {
        try
        {
            return nic.Speed;
        }
        catch (Exception)
        {
            return 0;
        }
    }

    /// <summary>The VLAN id some NIC drivers expose as the advanced property "VlanID" (MSFT_NetAdapterAdvancedProperty). Most PCs have none; failure is simply "not available".</summary>
    private static int? ReadVlanId(string interfaceDescription)
    {
        try
        {
            using var searcher = new System.Management.ManagementObjectSearcher(
                "root\\StandardCimv2",
                "SELECT InterfaceDescription, DisplayValue FROM MSFT_NetAdapterAdvancedProperty WHERE RegistryKeyword='VlanID'");
            foreach (System.Management.ManagementBaseObject row in searcher.Get())
            {
                if (string.Equals(row["InterfaceDescription"]?.ToString(), interfaceDescription, StringComparison.OrdinalIgnoreCase)
                    && int.TryParse(row["DisplayValue"]?.ToString(), out int vlan) && vlan is > 0 and < 4095)
                {
                    return vlan;
                }
            }
        }
        catch (Exception)
        {
            // WMI class missing or access denied: no VLAN information from the NIC
        }

        return null;
    }
}

/// <summary>The real neighbour table through <c>GetIpNetTable2</c> (iphlpapi). Read only: it returns what Windows already learned.</summary>
public sealed class IpHelperArpTableSource : IArpTableSource
{
    [DllImport("iphlpapi.dll")]
    private static extern int GetIpNetTable2(ushort family, out IntPtr table);

    [DllImport("iphlpapi.dll")]
    private static extern void FreeMibTable(IntPtr table);

    public IReadOnlyList<NeighborEntry> Read()
    {
        int rc = GetIpNetTable2(2 /* AF_INET */, out IntPtr table);
        if (rc != 0)
        {
            throw new InvalidOperationException($"GetIpNetTable2 failed with {rc}.");
        }

        try
        {
            uint count = (uint)Marshal.ReadInt32(table);
            int total = ArpTableParser.HeaderSize + (int)Math.Min(count, ArpTableParser.MaxRows) * ArpTableParser.RowSize;
            byte[] copy = new byte[total];
            Marshal.Copy(table, copy, 0, total);
            return ArpTableParser.Parse(copy);
        }
        finally
        {
            FreeMibTable(table);
        }
    }
}

/// <summary>Decodes the <c>MIB_IPNET_TABLE2</c> buffer. Separate from the P/Invoke so it can be tested with a synthetic buffer.</summary>
public static class ArpTableParser
{
    public const int HeaderSize = 8;     // NumEntries (4) + padding to the 8-byte alignment of the rows
    public const int RowSize = 88;       // MIB_IPNET_ROW2
    public const int MaxRows = 4096;

    private const int OffsetAddressFamily = 0;
    private const int OffsetIpv4 = 4;
    private const int OffsetInterfaceIndex = 28;
    private const int OffsetPhysical = 40;
    private const int OffsetPhysicalLength = 72;
    private const int OffsetState = 76;

    public static IReadOnlyList<NeighborEntry> Parse(byte[] buffer)
    {
        var result = new List<NeighborEntry>();
        if (buffer.Length < HeaderSize)
        {
            return result;
        }

        uint count = BitConverter.ToUInt32(buffer, 0);
        for (int i = 0; i < Math.Min(count, (uint)MaxRows); i++)
        {
            int start = HeaderSize + i * RowSize;
            if (start + RowSize > buffer.Length)
            {
                break;
            }

            if (BitConverter.ToUInt16(buffer, start + OffsetAddressFamily) != 2)
            {
                continue;
            }

            int len = (int)BitConverter.ToUInt32(buffer, start + OffsetPhysicalLength);
            if (len != 6)
            {
                continue; // incomplete or not Ethernet
            }

            string ip = $"{buffer[start + OffsetIpv4]}.{buffer[start + OffsetIpv4 + 1]}.{buffer[start + OffsetIpv4 + 2]}.{buffer[start + OffsetIpv4 + 3]}";
            string mac = string.Join('-', Enumerable.Range(0, 6).Select(k => buffer[start + OffsetPhysical + k].ToString("X2")));
            int state = BitConverter.ToInt32(buffer, start + OffsetState);
            result.Add(new NeighborEntry(ip, mac, StateName(state), BitConverter.ToInt32(buffer, start + OffsetInterfaceIndex)));
        }

        return result;
    }

    public static string StateName(int state) => state switch
    {
        0 => "unreachable",
        1 => "incomplete",
        2 => "probe",
        3 => "delay",
        4 => "stale",
        5 => "reachable",
        6 => "permanent",
        _ => "unknown",
    };
}

/// <summary>ICMP echo through <see cref="Ping"/>.</summary>
public sealed class SystemPingSender : IPingSender
{
    public async Task<bool> PingAsync(string ip, int timeoutMs, CancellationToken cancellationToken)
    {
        using var ping = new Ping();
        try
        {
            PingReply reply = await ping.SendPingAsync(IPAddress.Parse(ip), timeoutMs).WaitAsync(cancellationToken).ConfigureAwait(false);
            return reply.Status == IPStatus.Success;
        }
        catch (PingException)
        {
            return false;
        }
    }
}

/// <summary>Reverse DNS through the system resolver (bounded by a timeout).</summary>
public sealed class DnsNameResolver : INameResolver
{
    public async Task<string?> ResolveAsync(string ip, int timeoutMs, CancellationToken cancellationToken)
    {
        try
        {
            IPHostEntry entry = await Dns.GetHostEntryAsync(ip, cancellationToken).WaitAsync(TimeSpan.FromMilliseconds(timeoutMs), cancellationToken).ConfigureAwait(false);
            string name = entry.HostName;
            return string.IsNullOrWhiteSpace(name) || name == ip ? null : name;
        }
        catch (Exception ex) when (ex is SocketException or TimeoutException)
        {
            return null;
        }
    }
}
