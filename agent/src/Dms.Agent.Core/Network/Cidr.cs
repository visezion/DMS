using System.Net;
using System.Net.Sockets;

namespace Dms.Agent.Core.Network;

/// <summary>An IPv4 network (address and prefix length). Only what the network jobs need: containment, host enumeration and the private-range test.</summary>
public readonly record struct Ipv4Network(uint Network, int Prefix)
{
    public static bool TryParse(string? text, out Ipv4Network network)
    {
        network = default;
        if (string.IsNullOrWhiteSpace(text))
        {
            return false;
        }

        string[] parts = text.Trim().Split('/');
        if (parts.Length != 2 || !int.TryParse(parts[1], out int prefix) || prefix is < 0 or > 32 || !TryParseAddress(parts[0], out uint address))
        {
            return false;
        }

        uint mask = MaskOf(prefix);
        network = new Ipv4Network(address & mask, prefix);
        return true;
    }

    public static bool TryParseAddress(string? text, out uint address)
    {
        address = 0;
        if (!IPAddress.TryParse(text, out IPAddress? ip) || ip.AddressFamily != AddressFamily.InterNetwork)
        {
            return false;
        }

        byte[] b = ip.GetAddressBytes();
        address = ((uint)b[0] << 24) | ((uint)b[1] << 16) | ((uint)b[2] << 8) | b[3];
        return true;
    }

    public static string Format(uint address) => $"{address >> 24}.{(address >> 16) & 0xFF}.{(address >> 8) & 0xFF}.{address & 0xFF}";

    public static uint MaskOf(int prefix) => prefix == 0 ? 0 : uint.MaxValue << (32 - prefix);

    public uint Broadcast => Network | ~MaskOf(Prefix);

    public bool Contains(uint address) => (address & MaskOf(Prefix)) == Network;

    /// <summary>Number of usable host addresses (network and broadcast excluded; a /31 and /32 have none to sweep).</summary>
    public long HostCount => Prefix >= 31 ? 0 : (1L << (32 - Prefix)) - 2;

    public IEnumerable<uint> Hosts()
    {
        for (long i = 1; i <= HostCount; i++)
        {
            yield return Network + (uint)i;
        }
    }

    public override string ToString() => $"{Format(Network)}/{Prefix}";

    /// <summary>RFC 1918 (10/8, 172.16/12, 192.168/16) and carrier-grade NAT (100.64/10). A sweep never leaves these ranges.</summary>
    public static bool IsPrivate(uint a) =>
        (a >> 24) == 10
        || (a >> 20) == ((172u << 4) | 1)
        || (a >> 16) == ((192u << 8) | 168)
        || (a >> 22) == ((100u << 2) | 1);

    /// <summary>An address that must never be a probe or neighbour target: loopback, link-local, multicast, reserved, unspecified.</summary>
    public static bool IsUnusable(uint a) =>
        a == 0 || (a >> 24) == 127 || (a >> 16) == ((169u << 8) | 254) || (a >> 28) >= 14 || a == uint.MaxValue;
}
