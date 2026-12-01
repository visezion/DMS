using System.Globalization;
using System.Text;

namespace Dms.Agent.Core.Network;

/// <summary>One SNMP variable binding, reduced to what the poller needs.</summary>
public sealed record SnmpVar(string Oid, string Type, string? Text, long? Number, byte[]? Raw)
{
    public static SnmpVar Str(string oid, string text) => new(oid, "OctetString", text, null, Encoding.UTF8.GetBytes(text));
    public static SnmpVar Bytes(string oid, params byte[] raw) => new(oid, "OctetString", null, null, raw);
    public static SnmpVar Int(string oid, long value) => new(oid, "Integer", null, value, null);
}

/// <summary>Reads from one SNMP agent. Read operations only: GET and bounded GETBULK/GETNEXT walks. There is no SET.</summary>
public interface ISnmpClient
{
    Task<IReadOnlyList<SnmpVar>> GetAsync(IReadOnlyList<string> oids, CancellationToken cancellationToken);

    /// <summary>Walks the subtree below <paramref name="oid"/> and returns at most <paramref name="maxRows"/> bindings.</summary>
    Task<IReadOnlyList<SnmpVar>> WalkAsync(string oid, int maxRows, CancellationToken cancellationToken);
}

/// <summary>Limits of one poll.</summary>
public sealed record PollOptions(IReadOnlySet<string> Tables, int MaxRows, TimeSpan Delay, TimeSpan Deadline)
{
    public const int DefaultMaxRows = 4000;
    public const int HardMaxRows = 20000;
    public static readonly string[] AllTables = ["system", "interfaces", "lldp", "fdb"];
}

/// <summary>
/// Turns the SNMP answers of a switch into the report the server stores: <c>system</c> (sysDescr, sysName, sysUpTime), <c>interfaces</c> (ifTable and
/// ifXTable: status, speed, octet counters), <c>neighbors</c> (LLDP-MIB lldpRemTable) and <c>fdb</c> (Q-BRIDGE dot1qTpFdbTable, or BRIDGE-MIB
/// dot1dTpFdbTable when the switch has no Q-BRIDGE: which MAC was learned on which port and VLAN). Every table is bounded (rows and time), the
/// walks are spaced by a pause, and a table that fails does not fail the poll: it is listed under <c>warnings</c>.
/// </summary>
public sealed class SnmpPoller(ISnmpClient client)
{
    private const string SysDescr = "1.3.6.1.2.1.1.1.0";
    private const string SysUpTime = "1.3.6.1.2.1.1.3.0";
    private const string SysName = "1.3.6.1.2.1.1.5.0";
    private const string IfTable = "1.3.6.1.2.1.2.2.1";
    private const string IfXTable = "1.3.6.1.2.1.31.1.1.1";
    private const string LldpRem = "1.0.8802.1.1.2.1.4.1.1";
    private const string QFdb = "1.3.6.1.2.1.17.7.1.2.2.1";
    private const string DFdb = "1.3.6.1.2.1.17.4.3.1";
    private const string BasePortIfIndex = "1.3.6.1.2.1.17.1.4.1.2";

    public async Task<Dictionary<string, object?>> PollAsync(PollOptions options, CancellationToken cancellationToken)
    {
        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        deadline.CancelAfter(options.Deadline);
        CancellationToken ct = deadline.Token;

        var report = new Dictionary<string, object?> { ["polled_at"] = DateTimeOffset.UtcNow.ToString("O") };
        var warnings = new List<string>();
        var truncated = new List<string>();
        report["warnings"] = warnings;
        report["truncated"] = truncated;

        // The system group is the proof that the credentials work: if this fails nothing else is attempted.
        IReadOnlyList<SnmpVar> system = await client.GetAsync([SysDescr, SysName, SysUpTime], ct).ConfigureAwait(false);
        if (system.Count == 0)
        {
            throw new SnmpPollException("no_response", "The device answered with nothing.");
        }

        report["system"] = new Dictionary<string, object?>
        {
            ["descr"] = Clip(Text(system, SysDescr), 512),
            ["name"] = Clip(Text(system, SysName), 253),
            ["uptime_seconds"] = system.FirstOrDefault(v => v.Oid == SysUpTime)?.Number is { } ticks ? ticks / 100 : null,
        };

        try
        {
            if (options.Tables.Contains("interfaces"))
            {
                await Pause(options, ct).ConfigureAwait(false);
                report["interfaces"] = await InterfacesAsync(options, truncated, ct).ConfigureAwait(false);
            }

            if (options.Tables.Contains("lldp"))
            {
                await Pause(options, ct).ConfigureAwait(false);
                report["neighbors"] = await TryAsync("lldp", warnings, () => LldpAsync(options, truncated, ct));
            }

            if (options.Tables.Contains("fdb"))
            {
                await Pause(options, ct).ConfigureAwait(false);
                report["fdb"] = await TryAsync("fdb", warnings, () => FdbAsync(options, truncated, ct));
            }
        }
        catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
        {
            warnings.Add("The time limit of the poll was reached; the tables above are what was read until then.");
            truncated.Add("deadline");
        }

        return report;
    }

    private static async Task<T?> TryAsync<T>(string table, List<string> warnings, Func<Task<T>> read)
    {
        try
        {
            return await read().ConfigureAwait(false);
        }
        catch (SnmpPollException ex)
        {
            warnings.Add($"{table}: {ex.Message}");
            return default;
        }
    }

    private static Task Pause(PollOptions options, CancellationToken ct) => options.Delay > TimeSpan.Zero ? Task.Delay(options.Delay, ct) : Task.CompletedTask;

    private async Task<List<Dictionary<string, object?>>> InterfacesAsync(PollOptions options, List<string> truncated, CancellationToken ct)
    {
        var rows = new SortedDictionary<long, Dictionary<string, object?>>();
        async Task Column(string baseOid, string column, string key, Func<SnmpVar, object?> map)
        {
            IReadOnlyList<SnmpVar> vars = await WalkLimited(baseOid + "." + column, options, truncated, "interfaces", ct).ConfigureAwait(false);
            foreach (SnmpVar v in vars)
            {
                if (SnmpOid.Suffix(v.Oid, baseOid + "." + column) is { Length: 1 } idx)
                {
                    if (!rows.TryGetValue(idx[0], out Dictionary<string, object?>? row))
                    {
                        rows[idx[0]] = row = new Dictionary<string, object?> { ["if_index"] = idx[0] };
                    }

                    row[key] = map(v);
                }
            }

            await Pause(options, ct).ConfigureAwait(false);
        }

        await Column(IfTable, "2", "descr", v => Clip(AsText(v), 128)).ConfigureAwait(false);
        await Column(IfXTable, "1", "name", v => Clip(AsText(v), 64)).ConfigureAwait(false);
        await Column(IfXTable, "18", "alias", v => Clip(AsText(v), 128)).ConfigureAwait(false);
        await Column(IfTable, "3", "type", v => v.Number).ConfigureAwait(false);
        await Column(IfTable, "5", "speed_bps", v => v.Number).ConfigureAwait(false);
        await Column(IfXTable, "15", "high_speed_mbps", v => v.Number).ConfigureAwait(false);
        await Column(IfTable, "7", "admin_status", v => IfStatus(v.Number)).ConfigureAwait(false);
        await Column(IfTable, "8", "oper_status", v => IfStatus(v.Number)).ConfigureAwait(false);
        await Column(IfTable, "10", "in_octets", v => v.Number).ConfigureAwait(false);
        await Column(IfTable, "16", "out_octets", v => v.Number).ConfigureAwait(false);
        await Column(IfXTable, "6", "hc_in_octets", v => v.Number).ConfigureAwait(false);
        await Column(IfXTable, "10", "hc_out_octets", v => v.Number).ConfigureAwait(false);

        var list = new List<Dictionary<string, object?>>();
        foreach (Dictionary<string, object?> row in rows.Values.Take(options.MaxRows))
        {
            long? high = row.TryGetValue("high_speed_mbps", out object? h) ? h as long? : null;
            long? low = row.TryGetValue("speed_bps", out object? s) ? s as long? : null;
            row["speed_mbps"] = high is > 0 ? high : low is > 0 ? low / 1_000_000 : null;
            row["in_octets"] = row.TryGetValue("hc_in_octets", out object? hi) && hi is long hv ? hv : row.GetValueOrDefault("in_octets");
            row["out_octets"] = row.TryGetValue("hc_out_octets", out object? ho) && ho is long ov ? ov : row.GetValueOrDefault("out_octets");
            row.Remove("hc_in_octets");
            row.Remove("hc_out_octets");
            row.Remove("high_speed_mbps");
            row.Remove("speed_bps");
            list.Add(row);
        }

        return list;
    }

    private async Task<List<Dictionary<string, object?>>> LldpAsync(PollOptions options, List<string> truncated, CancellationToken ct)
    {
        var rows = new Dictionary<string, Dictionary<string, object?>>();
        async Task Column(string column, string key, Func<SnmpVar, object?> map)
        {
            string prefix = LldpRem + "." + column;
            foreach (SnmpVar v in await WalkLimited(prefix, options, truncated, "lldp", ct).ConfigureAwait(false))
            {
                long[]? idx = SnmpOid.Suffix(v.Oid, prefix);
                if (idx is not { Length: 3 })
                {
                    continue;
                }

                string id = string.Join('.', idx);
                if (!rows.TryGetValue(id, out Dictionary<string, object?>? row))
                {
                    rows[id] = row = new Dictionary<string, object?> { ["local_port"] = idx[1] };
                }

                row[key] = map(v);
            }

            await Pause(options, ct).ConfigureAwait(false);
        }

        await Column("4", "chassis_id_subtype", v => v.Number).ConfigureAwait(false);
        await Column("5", "chassis_raw", v => v).ConfigureAwait(false);
        await Column("6", "port_id_subtype", v => v.Number).ConfigureAwait(false);
        await Column("7", "port_raw", v => v).ConfigureAwait(false);
        await Column("8", "port_description", v => Clip(AsText(v), 128)).ConfigureAwait(false);
        await Column("9", "system_name", v => Clip(AsText(v), 253)).ConfigureAwait(false);

        var list = new List<Dictionary<string, object?>>();
        foreach (Dictionary<string, object?> row in rows.Values.Take(options.MaxRows))
        {
            row["chassis_id"] = row.GetValueOrDefault("chassis_raw") is SnmpVar c ? LldpId(row.GetValueOrDefault("chassis_id_subtype") as long?, c) : null;
            row["port_id"] = row.GetValueOrDefault("port_raw") is SnmpVar p ? LldpId(row.GetValueOrDefault("port_id_subtype") as long?, p) : null;
            row.Remove("chassis_raw");
            row.Remove("port_raw");
            list.Add(row);
        }

        return list;
    }

    private async Task<List<Dictionary<string, object?>>> FdbAsync(PollOptions options, List<string> truncated, CancellationToken ct)
    {
        // bridge port -> ifIndex (a bridge port number is not an interface index on most switches)
        var portToIf = new Dictionary<long, long>();
        foreach (SnmpVar v in await WalkLimited(BasePortIfIndex, options, truncated, "fdb", ct).ConfigureAwait(false))
        {
            if (SnmpOid.Suffix(v.Oid, BasePortIfIndex) is { Length: 1 } idx && v.Number is { } ifIndex)
            {
                portToIf[idx[0]] = ifIndex;
            }
        }

        await Pause(options, ct).ConfigureAwait(false);

        var entries = new List<Dictionary<string, object?>>();
        IReadOnlyList<SnmpVar> q = await WalkLimited(QFdb + ".2", options, truncated, "fdb", ct).ConfigureAwait(false);
        foreach (SnmpVar v in q)
        {
            if (SnmpOid.Suffix(v.Oid, QFdb + ".2") is { Length: 7 } idx && v.Number is { } port)
            {
                AddFdb(entries, portToIf, idx.Skip(1).ToArray(), port, idx[0]);
            }
        }

        if (entries.Count == 0)
        {
            await Pause(options, ct).ConfigureAwait(false);
            foreach (SnmpVar v in await WalkLimited(DFdb + ".2", options, truncated, "fdb", ct).ConfigureAwait(false))
            {
                if (SnmpOid.Suffix(v.Oid, DFdb + ".2") is { Length: 6 } idx && v.Number is { } port)
                {
                    AddFdb(entries, portToIf, idx, port, null);
                }
            }
        }

        return entries.Take(options.MaxRows).ToList();
    }

    private static void AddFdb(List<Dictionary<string, object?>> entries, Dictionary<long, long> portToIf, long[] macParts, long bridgePort, long? vlan)
    {
        if (bridgePort <= 0 || macParts.Any(p => p is < 0 or > 255))
        {
            return;
        }

        string mac = string.Join('-', macParts.Select(p => ((byte)p).ToString("X2", CultureInfo.InvariantCulture)));
        entries.Add(new Dictionary<string, object?>
        {
            ["mac"] = mac,
            ["vlan"] = vlan is > 0 and < 4095 ? vlan : null,
            ["bridge_port"] = bridgePort,
            ["if_index"] = portToIf.TryGetValue(bridgePort, out long ifIndex) ? ifIndex : bridgePort,
        });
    }

    private async Task<IReadOnlyList<SnmpVar>> WalkLimited(string oid, PollOptions options, List<string> truncated, string table, CancellationToken ct)
    {
        IReadOnlyList<SnmpVar> vars = await client.WalkAsync(oid, options.MaxRows + 1, ct).ConfigureAwait(false);
        if (vars.Count > options.MaxRows)
        {
            if (!truncated.Contains(table))
            {
                truncated.Add(table);
            }

            return vars.Take(options.MaxRows).ToList();
        }

        return vars;
    }

    private static string LldpId(long? subtype, SnmpVar v)
    {
        // chassis subtype 4 and port subtype 3 are MAC addresses
        if (v.Raw is { Length: 6 } mac && (subtype == 4 || subtype == 3))
        {
            return string.Join('-', mac.Select(b => b.ToString("X2", CultureInfo.InvariantCulture)));
        }

        return Clip(AsText(v), 128) ?? string.Empty;
    }

    private static string? IfStatus(long? value) => value switch
    {
        1 => "up",
        2 => "down",
        3 => "testing",
        5 => "dormant",
        6 => "not_present",
        7 => "lower_layer_down",
        _ => null,
    };

    private static string? Text(IReadOnlyList<SnmpVar> vars, string oid) => AsText(vars.FirstOrDefault(v => v.Oid == oid));

    private static string? AsText(SnmpVar? v)
    {
        if (v is null)
        {
            return null;
        }

        if (v.Text is not null)
        {
            return Sanitize(v.Text);
        }

        return v.Raw is null ? v.Number?.ToString(CultureInfo.InvariantCulture) : Sanitize(Encoding.UTF8.GetString(v.Raw));
    }

    private static string Sanitize(string s) => new(s.Select(c => char.IsControl(c) ? ' ' : c).ToArray());

    private static string? Clip(string? s, int max) => s is null ? null : s.Length <= max ? s.Trim() : s[..max].Trim();
}

/// <summary>A poll that cannot continue; the message is safe to show (never contains a credential).</summary>
public sealed class SnmpPollException(string code, string message) : Exception(message)
{
    public string Code { get; } = code;
}

/// <summary>Dotted OID helpers.</summary>
public static class SnmpOid
{
    /// <summary>The sub-identifiers after <paramref name="prefix"/>, or <c>null</c> when <paramref name="oid"/> is not below it.</summary>
    public static long[]? Suffix(string oid, string prefix)
    {
        string o = oid.TrimStart('.');
        string p = prefix.TrimStart('.');
        if (!o.StartsWith(p + ".", StringComparison.Ordinal))
        {
            return null;
        }

        string[] parts = o[(p.Length + 1)..].Split('.');
        var result = new long[parts.Length];
        for (int i = 0; i < parts.Length; i++)
        {
            if (!long.TryParse(parts[i], NumberStyles.None, CultureInfo.InvariantCulture, out result[i]))
            {
                return null;
            }
        }

        return result;
    }
}
