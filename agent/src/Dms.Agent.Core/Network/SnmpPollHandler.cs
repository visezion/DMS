using System.Net;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;
using Lextm.SharpSnmpLib;
using Lextm.SharpSnmpLib.Messaging;
using Lextm.SharpSnmpLib.Security;

namespace Dms.Agent.Core.Network;

/// <summary>Everything needed to talk to one SNMP agent. The secrets live only in memory for the length of the job; they are never logged or returned.</summary>
public sealed record SnmpTarget(
    IPAddress Address,
    int Port,
    string Version,
    string? Community,
    string? User,
    string? AuthProtocol,
    string? AuthSecret,
    string? PrivProtocol,
    string? PrivSecret,
    string? Context,
    int TimeoutMs)
{
    public IPEndPoint Endpoint => new(Address, Port);

    /// <summary>Removes every credential from a message (library errors can echo what was sent).</summary>
    public string Scrub(string message)
    {
        foreach (string? secret in new[] { Community, AuthSecret, PrivSecret })
        {
            if (!string.IsNullOrEmpty(secret) && secret.Length >= 3)
            {
                message = message.Replace(secret, "[hidden]", StringComparison.Ordinal);
            }
        }

        return message;
    }
}

public interface ISnmpClientFactory
{
    ISnmpClient Create(SnmpTarget target);
}

/// <summary>
/// <c>network_snmp_poll</c>: the agent acts as the SNMP probe for a switch (so segmented sites work without a central poller). It reads the system
/// group, ifTable/ifXTable, the LLDP-MIB remote table and the BRIDGE/Q-BRIDGE forwarding table (MAC to port and VLAN) with SNMPv2c (read-only community)
/// or SNMPv3 authPriv. It only reads: no SET, no traps, no discovery of other devices. The credentials arrive in the signed job; the server removes them
/// from the stored job after the result is in. A bounded poll: at most one target per job, a row limit per table, a pause between walks and a deadline.
/// </summary>
public sealed class SnmpPollHandler(ISnmpClientFactory factory) : IJobHandler
{
    public const string Type = "network_snmp_poll";

    public static readonly string[] AuthProtocols = ["sha1", "sha256", "sha384", "sha512"];
    public static readonly string[] PrivProtocols = ["aes128", "aes192", "aes256"];
    public static readonly TimeSpan Deadline = TimeSpan.FromSeconds(120);

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        SnmpTarget target;
        PollOptions options;
        try
        {
            PayloadReader payload = PayloadReader.From(envelope);
            target = ParseTarget(payload);
            options = ParseOptions(payload);
        }
        catch (PayloadException ex)
        {
            return NetworkDiscoverHandler.Fail("invalid_request", ex.Message);
        }

        try
        {
            Dictionary<string, object?> report = await new SnmpPoller(factory.Create(target)).PollAsync(options, cancellationToken).ConfigureAwait(false);
            report["target"] = target.Address.ToString();
            report["version"] = target.Version;
            report["message"] = $"Polled {target.Address} with SNMP {target.Version}.";
            return ("success", 0, report);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (SnmpPollException ex)
        {
            return NetworkDiscoverHandler.Fail(ex.Code, target.Scrub(ex.Message));
        }
        catch (Exception ex)
        {
            string reason = ex is OperationCanceledException or System.TimeoutException or Lextm.SharpSnmpLib.Messaging.TimeoutException ? "The device did not answer in time." : target.Scrub(ex.Message);
            return NetworkDiscoverHandler.Fail("snmp_failed", "SNMP failed: " + reason + " Check the address, the credentials and that the agent can reach the device.");
        }
    }

    internal static SnmpTarget ParseTarget(PayloadReader payload)
    {
        PayloadReader target = payload.GetObject("target") ?? throw new PayloadException("'target' is required.");
        string host = target.RequireString("host");
        if (!Ipv4Network.TryParseAddress(host, out uint address) || Ipv4Network.IsUnusable(address))
        {
            throw new PayloadException("'target.host' must be a unicast IPv4 address (not loopback, link-local, multicast or broadcast).");
        }

        int port = target.GetInt("port") ?? 161;
        if (port is < 1 or > 65535)
        {
            throw new PayloadException("'target.port' must be between 1 and 65535.");
        }

        int timeout = Math.Clamp(payload.GetInt("timeout_ms") ?? 3000, 500, 10000);
        string version = (payload.GetString("version") ?? "v2c").ToLowerInvariant();
        if (version == "v2c")
        {
            string community = payload.RequireString("community");
            if (community.Length > 128)
            {
                throw new PayloadException("The community string is too long.");
            }

            return new SnmpTarget(IPAddress.Parse(host), port, version, community, null, null, null, null, null, null, timeout);
        }

        if (version != "v3")
        {
            throw new PayloadException("'version' must be v2c or v3.");
        }

        PayloadReader v3 = payload.GetObject("v3") ?? throw new PayloadException("'v3' is required for SNMPv3.");
        string auth = (v3.GetString("auth_protocol") ?? string.Empty).ToLowerInvariant();
        string priv = (v3.GetString("priv_protocol") ?? string.Empty).ToLowerInvariant();
        if (!AuthProtocols.Contains(auth))
        {
            throw new PayloadException("SNMPv3 needs authentication: 'v3.auth_protocol' must be sha1, sha256, sha384 or sha512.");
        }

        if (!PrivProtocols.Contains(priv))
        {
            throw new PayloadException("SNMPv3 needs encryption (authPriv): 'v3.priv_protocol' must be aes128, aes192 or aes256.");
        }

        string authSecret = v3.RequireString("auth_secret");
        string privSecret = v3.RequireString("priv_secret");
        if (authSecret.Length < 8 || privSecret.Length < 8)
        {
            throw new PayloadException("SNMPv3 passphrases must be at least 8 characters.");
        }

        return new SnmpTarget(IPAddress.Parse(host), port, version, null, v3.RequireString("user"), auth, authSecret, priv, privSecret, v3.GetString("context") ?? string.Empty, timeout);
    }

    internal static PollOptions ParseOptions(PayloadReader payload)
    {
        var tables = new HashSet<string>(StringComparer.Ordinal);
        if (payload.Raw.ValueKind == System.Text.Json.JsonValueKind.Object && payload.Raw.TryGetProperty("tables", out System.Text.Json.JsonElement list) && list.ValueKind == System.Text.Json.JsonValueKind.Array)
        {
            foreach (System.Text.Json.JsonElement item in list.EnumerateArray())
            {
                string? name = item.GetString();
                if (name is not null && PollOptions.AllTables.Contains(name))
                {
                    tables.Add(name);
                }
            }
        }

        if (tables.Count == 0)
        {
            tables.UnionWith(PollOptions.AllTables);
        }

        int rows = Math.Clamp(payload.GetInt("max_rows") ?? PollOptions.DefaultMaxRows, 10, PollOptions.HardMaxRows);
        int delay = Math.Clamp(payload.GetInt("delay_ms") ?? 200, 0, 5000);
        return new PollOptions(tables, rows, TimeSpan.FromMilliseconds(delay), Deadline);
    }
}

/// <summary>The real client: SharpSnmpLib (MIT) over UDP. GET, GETBULK walks. v3 with SHA authentication and AES privacy.</summary>
public sealed class SharpSnmpClientFactory : ISnmpClientFactory
{
    public ISnmpClient Create(SnmpTarget target) => new SharpSnmpClient(target);

    private sealed class SharpSnmpClient(SnmpTarget target) : ISnmpClient
    {
        private (IPrivacyProvider Privacy, ISnmpMessage Report)? _v3;

        public async Task<IReadOnlyList<SnmpVar>> GetAsync(IReadOnlyList<string> oids, CancellationToken cancellationToken)
        {
            var variables = oids.Select(o => new Variable(new ObjectIdentifier(o))).ToList();
            using CancellationTokenSource timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            timeout.CancelAfter(target.TimeoutMs);
            if (target.Version == "v2c")
            {
                IList<Variable> answer = await Messenger.GetAsync(VersionCode.V2, target.Endpoint, new OctetString(target.Community!), variables, timeout.Token).ConfigureAwait(false);
                return answer.Select(Convert).ToList();
            }

            (IPrivacyProvider privacy, ISnmpMessage report) = await V3Async(timeout.Token).ConfigureAwait(false);
            var request = new GetRequestMessage(VersionCode.V3, Messenger.NextMessageId, Messenger.NextRequestId, new OctetString(target.User!), new OctetString(target.Context ?? string.Empty), variables, privacy, Messenger.MaxMessageSize, report);
            ISnmpMessage response = await request.GetResponseAsync(target.Endpoint, timeout.Token).ConfigureAwait(false);
            if (response.Pdu().ErrorStatus.ToInt32() != 0)
            {
                throw new SnmpPollException("snmp_error", "The device refused the request (error status " + response.Pdu().ErrorStatus + ").");
            }

            return response.Pdu().Variables.Select(Convert).ToList();
        }

        public async Task<IReadOnlyList<SnmpVar>> WalkAsync(string oid, int maxRows, CancellationToken cancellationToken)
        {
            var list = new List<Variable>();
            using CancellationTokenSource timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            timeout.CancelAfter(TimeSpan.FromSeconds(30));
            if (target.Version == "v2c")
            {
                await Messenger.BulkWalkAsync(VersionCode.V2, target.Endpoint, new OctetString(target.Community!), OctetString.Empty, new ObjectIdentifier(oid), list, 10, WalkMode.WithinSubtree, null!, null!, timeout.Token).ConfigureAwait(false);
            }
            else
            {
                (IPrivacyProvider privacy, ISnmpMessage report) = await V3Async(timeout.Token).ConfigureAwait(false);
                await Messenger.BulkWalkAsync(VersionCode.V3, target.Endpoint, new OctetString(target.User!), new OctetString(target.Context ?? string.Empty), new ObjectIdentifier(oid), list, 10, WalkMode.WithinSubtree, privacy, report, timeout.Token).ConfigureAwait(false);
            }

            return list.Take(maxRows).Select(Convert).ToList();
        }

        private async Task<(IPrivacyProvider, ISnmpMessage)> V3Async(CancellationToken token)
        {
            if (_v3 is { } cached)
            {
                return cached;
            }

            var discovery = new Discovery(Messenger.NextMessageId, Messenger.NextRequestId, Messenger.MaxMessageSize);
            ReportMessage report = await discovery.GetResponseAsync(target.Endpoint, token).ConfigureAwait(false);
            IAuthenticationProvider auth = target.AuthProtocol switch
            {
                "sha1" => new SHA1AuthenticationProvider(new OctetString(target.AuthSecret!)),
                "sha256" => new SHA256AuthenticationProvider(new OctetString(target.AuthSecret!)),
                "sha384" => new SHA384AuthenticationProvider(new OctetString(target.AuthSecret!)),
                "sha512" => new SHA512AuthenticationProvider(new OctetString(target.AuthSecret!)),
                _ => throw new SnmpPollException("invalid_request", "Unsupported authentication protocol."),
            };
            IPrivacyProvider privacy = target.PrivProtocol switch
            {
                "aes128" => new AESPrivacyProvider(new OctetString(target.PrivSecret!), auth),
                "aes192" => new AES192PrivacyProvider(new OctetString(target.PrivSecret!), auth),
                "aes256" => new AES256PrivacyProvider(new OctetString(target.PrivSecret!), auth),
                _ => throw new SnmpPollException("invalid_request", "Unsupported privacy protocol."),
            };
            _v3 = (privacy, report);
            return _v3.Value;
        }

        private static SnmpVar Convert(Variable v)
        {
            string oid = v.Id.ToString();
            return v.Data switch
            {
                OctetString s => new SnmpVar(oid, "OctetString", IsPrintable(s.GetRaw()) ? System.Text.Encoding.UTF8.GetString(s.GetRaw()) : null, null, s.GetRaw()),
                Integer32 i => new SnmpVar(oid, "Integer", null, i.ToInt32(), null),
                Counter32 c => new SnmpVar(oid, "Counter32", null, c.ToUInt32(), null),
                Counter64 c => new SnmpVar(oid, "Counter64", null, unchecked((long)c.ToUInt64()), null),
                Gauge32 g => new SnmpVar(oid, "Gauge32", null, g.ToUInt32(), null),
                TimeTicks t => new SnmpVar(oid, "TimeTicks", null, t.ToUInt32(), null),
                _ => new SnmpVar(oid, v.Data.TypeCode.ToString(), null, null, null),
            };
        }

        private static bool IsPrintable(byte[] raw) => raw.Length > 0 && raw.All(b => b is >= 32 and < 127 || b is 9 or 10 or 13 || b >= 0xC2);
    }
}
