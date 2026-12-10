# Network visibility (Network module v1)

Decision D9 of the strategic assessment: native discovery (ARP, SNMP, LLDP via SNMP) plus IPAM-lite; NetBox, LibreNMS, Zabbix and FreeRADIUS stay optional.
DMS never bundles nmap or Npcap, and the agent has no PowerShell in its network code.

## Principles

- **Agents are the sensors.** The server never scans. Each agent reports what it already knows about its own network, and a designated agent acts as the SNMP probe for a
  switch, so segmented networks and remote sites work without a central scanner.
- **Passive by default.** `network_discover` reads the agent's interfaces (`NetworkInterface`, plus a read-only WMI query for a NIC-level VLAN id when the driver has one) and the
  operating system's neighbour table (`GetIpNetTable2`). It sends nothing.
- **Active only on opt-in.** A ping sweep (ICMP through `System.Net.NetworkInformation.Ping`) runs only when an administrator with `network.probe` turns it on for one subnet, and the
  agent enforces its own limits on top of the signed job: only the agent's own private subnets, never larger than a /24 (254 hosts), at most 8 parallel pings, a pause between
  batches, a five-minute deadline. No port scanning, no raw sockets, no capture.
- **People only.** Network jobs are refused by the generic job endpoint and by the remediation/autonomous-response guard (`network_probe_person_only`). AI cannot scan, sweep, poll or wake.

## Agent jobs (`agent/src/Dms.Agent.Core/Network/`)

| Job | Payload | Result |
|---|---|---|
| `network_discover` | `{ sweep?: { enabled, cidr, timeout_ms, delay_ms, concurrency }, resolve_names? }` | `interfaces[]` (address and prefix, gateways, DNS, DHCP servers, MAC, speed, VLAN when available), `neighbors[]`, `sweep {ran, cidr, probed, responded, skipped_reason}`, `names{}` |
| `network_snmp_poll` | `{ target {host, port}, version v2c\|v3, community \| v3 {user, auth_protocol, auth_secret, priv_protocol, priv_secret, context}, tables[], max_rows, delay_ms }` | `system`, `interfaces[]`, `neighbors[]` (LLDP-MIB), `fdb[]` (Q-BRIDGE, falling back to BRIDGE-MIB), `warnings[]`, `truncated[]` |
| `wake_on_lan` | existing protection job | unchanged (see Wake-on-LAN) |

SNMP is done with SharpSnmpLib 12.5.8 (MIT, licence checked in research/08). The agent only reads: GET and GETBULK walks, no SET, no traps. v2c uses a read-only community; v3
requires **authPriv** (sha1/sha256/sha384/sha512 with aes128/192/256, passphrases of at least 8 characters). The target must be a unicast IPv4 address. Every table is bounded
(rows per table, 120 s overall) and the walks are spaced by a pause. Credentials never appear in a result or a log line, and error messages are scrubbed of them.

**LLDP.** A passive LLDP listener needs raw frame capture (Npcap), which DMS does not ship, and Windows has no built-in listener. LLDP is therefore read from the switch side:
the LLDP-MIB remote table over SNMP gives each port's neighbour (name, port, chassis). **mDNS** passive listening is not implemented in v1 (documented as future work).

## Server

- Tables: `network_subnets`, `network_addresses`, `network_switches`, `network_ports`, `network_mac_ports`, `network_snmp_credentials` (encrypted), `network_oui`.
- Permissions: `network.view` (look), `network.manage` (subnets, switches, credentials, vendor list, unknown devices, NetBox sync), `network.probe` (start discovery, sweeps and polls).
- **Inventory.** Subnets come from the agents (an own private interface with a /16 to /30 prefix creates an `auto` subnet) or from you. Every seen address keeps last-seen MAC,
  host name, vendor, who saw it and how (`self`, `arp`, `sweep`). An address is matched to an enrolled device by MAC (`DeviceMacIndex`, built from the inventory the agents already report).
- **Unknown devices** are addresses seen with a MAC that no enrolled device owns. Actions: *Enroll* (a link to the enrolment page: installing the agent needs the device itself),
  *Ignore* (stays ignored when seen again), *Create asset* (uses `AssetRegistry` when the assets module and its table exist, otherwise the button is not shown).
- **IPAM-lite.** Per subnet: usable hosts, addresses seen in the last 30 days, enrolled, unknown, utilisation. Utilisation is what agents observed, not a DHCP lease count.
  **Conflicts:** a second MAC answering for an address within 30 minutes of the first is flagged for 24 hours.
- **Topology.** Switch to ports to devices: ports with status, speed, in/out rate (from the counters between polls), LLDP neighbour, and the devices learned on each port through the
  forwarding table (MAC to port and VLAN). A port with an LLDP neighbour, or with more than 40 MACs, is shown as an uplink and its devices are not listed one by one.
- **Scheduling.** `dms:network:tick` (every 5 minutes) queues due switch polls (`poll_interval_minutes`, minimum 5), due opted-in sweeps, and the passive discovery for online devices
  (daily, 25 per run, `NETWORK_AUTO_DISCOVER=false` turns it off).
- **Credentials.** Stored with `encrypted:array` (APP_KEY), hidden from serialisation, never rendered. They travel in the signed job to the probe and are **removed from the stored job
  as soon as the result or a failure arrives** (and by the tick for jobs that expired unanswered); the job pages redact them while the job is open. Residual risk: between creation and
  the result (default TTL 15 minutes) the job row holds them in clear JSON.
- **Vendor names (OUI).** Not bundled: the IEEE registry's redistribution terms were not verified. An administrator downloads the free `oui.csv` (or `oui.txt`) from
  standards-oui.ieee.org and imports it under Network > Settings. Without it the vendor shows as unknown.

## Finding an address

`Find an address` searches the addresses DMS has seen (IP, MAC, name, vendor) and the names of enrolled computers. A computer whose name matches is found
even if no address of it was reported yet; it is then listed under the table with a note. The search never scans the network.

## Wake-on-LAN across subnets

The protection `wake_on_lan` command already sends the magic packet from an online agent in the target's subnet (`WakeOnLanPlanner` chooses the relay, the agent's `wake_on_lan` handler
sends it, directed broadcast supported). The Network module improves the planner instead of adding a second job: when the target sits in a known subnet (/20 to /30) the relay must be
inside that real subnet (so a /23 or a /26 is respected) and the directed broadcast is that subnet's broadcast. Without IPAM data the old /24 or same-gateway inference applies.
"Wake" stays on the device page (offline devices) and in the protection actions; rooms use the same command.

## Integrations (optional, Settings > Integrations)

| Connector | Licence of the other side | Use |
|---|---|---|
| NetBox | Apache-2.0 | Two-way: prefixes from NetBox become subnets, DMS subnets are pushed, and (opt-in) up to 200 recently seen addresses per sync. Matched by CIDR, idempotent, never deletes in NetBox. Button "Sync with NetBox now". |
| LibreNMS | GPL-3.0 | Read only: `GET /api/v0/devices`, shown as device status. API use only. |
| Zabbix | AGPL-3.0 from 7 | Read only: JSON-RPC `host.get` with a bearer token. API use only, never bundled. |
| FreeRADIUS | GPL-2.0 | Not implemented in v1. |

All calls are https only through the SSRF guard (`SafeUrl`, resolved address pinned, no redirects); tokens are secret fields and are scrubbed from error messages.

## Lab plan (not run on the owner's workstation)

1. Two lab PCs on a managed switch with SNMP: enable SNMPv3 authPriv and LLDP on the switch. Save the credentials, add the switch, pick PC 1 as probe, poll. Expect ports, speeds, the LLDP neighbour on the uplink and PC 2's MAC on its access port with the right VLAN.
2. Run discovery on PC 1 and check unknown devices (a printer, a phone) and the vendor names after importing the OUI file.
3. Turn on the sweep for the lab /24 with PC 1 as sensor. Check the traffic (about 254 echo requests spread over a few seconds), that a /16 or a public range is refused, and that nothing is sent while the sweep is off.
4. Give two machines the same IP and check the conflict warning.
5. Put a PC in another subnet (/23 with an IPAM entry), power it off and wake it from the device page; confirm the relay is in the same subnet and the packet is a directed broadcast.
6. Run the NetBox sync against a throw-away NetBox container.
7. Verify SNMP v2c against a switch with the community removed (expect a failed poll with a plain message and no credential in it).

## Not in v1

mDNS and SSDP listening, LLDP frame capture, topology graph drawing, SNMP traps, DHCP lease import, FreeRADIUS, IPv6 addresses, VLAN discovery for PCs (only a NIC-level VLAN id or the switch's view).
