using Dms.Agent.Core.Jobs;

namespace Dms.Agent.Core.Network;

/// <summary>
/// The agent's network jobs (docs/strategy/NETWORK.md): <c>network_discover</c> (own interfaces, neighbour table, optional bounded ping sweep) and
/// <c>network_snmp_poll</c> (the agent as the SNMP probe for a switch). Wake-on-LAN across subnets already exists as <c>wake_on_lan</c> in the
/// protection handlers (an online agent in the target subnet sends the packet), so it is not duplicated here.
/// </summary>
public static class NetworkHandlers
{
    public static IEnumerable<IJobHandler> Create()
    {
        yield return new NetworkDiscoverHandler(new SystemNetworkInterfaceSource(), new IpHelperArpTableSource(), new SystemPingSender(), new DnsNameResolver());
        yield return new SnmpPollHandler(new SharpSnmpClientFactory());
    }
}
