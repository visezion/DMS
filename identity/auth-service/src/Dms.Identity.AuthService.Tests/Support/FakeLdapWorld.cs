using System.Formats.Asn1;
using System.Text;
using System.Text.RegularExpressions;
using Dms.Identity.AuthService.Directory;

namespace Dms.Identity.AuthService.Tests.Support;

/// <summary>One in-memory directory server (entries plus bind passwords).</summary>
public sealed class FakeServer(string host)
{
    public string Host { get; } = host;
    public Dictionary<string, Dictionary<string, List<string>>> Entries { get; } = new(StringComparer.OrdinalIgnoreCase);
    public Dictionary<string, string> Passwords { get; } = new(StringComparer.OrdinalIgnoreCase);
    public bool Down { get; set; }

    public FakeServer Add(string dn, params (string Name, string Value)[] attrs)
    {
        var entry = new Dictionary<string, List<string>>(StringComparer.OrdinalIgnoreCase);
        foreach (var (name, value) in attrs)
        {
            if (!entry.TryGetValue(name, out var list)) entry[name] = list = new List<string>();
            list.Add(value);
        }

        Entries[dn] = entry;
        return this;
    }
}

/// <summary>A recorded call, with a private copy of any byte values (the production code zeroes its buffers after the call).</summary>
public sealed record FakeOperation(string Server, string Kind, string Dn, IReadOnlyList<(string Name, ModificationKind Kind, byte[][] Values)> Changes, string? Oid = null);

/// <summary>An OpenLDAP server and an AD domain controller that live in memory, plus a log of everything done to them.</summary>
public sealed class FakeLdapWorld : IDirectoryConnectionFactory
{
    public const string LdapHost = "ldap.test";
    public const string AdHost = "dc1.test";

    public FakeServer OpenLdap { get; } = new(LdapHost);
    public FakeServer Ad { get; } = new(AdHost);

    /// <summary>More domain controllers by host name (multi-DC alignment tests). Each is its own in-memory server.</summary>
    public Dictionary<string, FakeServer> ExtraDcs { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Optional artificial latency per host, to prove a slow DC is cut off by its own timeout.</summary>
    public Dictionary<string, TimeSpan> Delays { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Adds another DC with the same service account and a copy of every AD entry (a fully replicated starting point).</summary>
    public FakeServer AddDc(string host, bool copyEntries = true)
    {
        var dc = new FakeServer(host);
        foreach (var (dn, pw) in Ad.Passwords) dc.Passwords[dn] = pw;
        if (copyEntries)
        {
            foreach (var (dn, attrs) in Ad.Entries) dc.Entries[dn] = attrs.ToDictionary(a => a.Key, a => a.Value.ToList(), StringComparer.OrdinalIgnoreCase);
        }

        ExtraDcs[host] = dc;
        return dc;
    }
    public List<FakeOperation> Operations { get; } = new();
    public List<string> Connections { get; } = new();
    public int PwdChangedCounter { get; set; } = 1;

    /// <summary>Modify operations on these DNs fail with "insufficient rights" (the operation is still recorded). Used to prove failures are tolerated.</summary>
    public HashSet<string> FailModify { get; } = new(StringComparer.OrdinalIgnoreCase);
    private readonly object _gate = new();

    public IDirectoryConnection Create(DirectoryEndpoint endpoint)
    {
        string host = endpoint.Hosts[0];
        var server = host == AdHost ? Ad : ExtraDcs.TryGetValue(host, out var extra) ? extra : OpenLdap;
        lock (_gate) { Connections.Add(server.Host); }
        return new Connection(this, server);
    }

    public IEnumerable<FakeOperation> AdWrites => Operations.Where(o => o.Server == AdHost && o.Kind is "modify" or "add");

    /// <summary>Writes (modify/add) recorded on one named server.</summary>
    public IEnumerable<FakeOperation> WritesOn(string host) => Operations.Where(o => o.Server == host && o.Kind is "modify" or "add");

    private sealed class Connection(FakeLdapWorld world, FakeServer server) : IDirectoryConnection
    {
        private async Task PauseAsync(CancellationToken ct)
        {
            if (world.Delays.TryGetValue(server.Host, out var delay)) await Task.Delay(delay, ct);
        }

        public Task<BindResult> BindAsync(string dn, string password, CancellationToken ct)
        {
            if (server.Down) return Task.FromResult(new BindResult(BindOutcome.Unavailable));
            bool ok = server.Passwords.TryGetValue(dn, out var expected) && expected == password;
            return Task.FromResult(new BindResult(ok ? BindOutcome.Success : BindOutcome.InvalidCredentials));
        }

        public Task<IReadOnlyList<DirectoryEntry>> SearchAsync(string baseDn, SearchScope scope, string filter, IReadOnlyList<string> attributes, int sizeLimit, CancellationToken ct)
        {
            if (server.Down) throw new DirectoryException(DirectoryErrorKind.Unavailable, "down");
            var conditions = Regex.Matches(filter, @"\((?<n>[A-Za-z0-9;.-]+)=(?<v>(?:[^()\\]|\\[0-9a-fA-F]{2})*)\)")
                .Select(m => (Name: m.Groups["n"].Value, Value: Unescape(m.Groups["v"].Value))).ToList();
            var results = new List<DirectoryEntry>();
            lock (world._gate)
            {
                foreach (var (dn, attrs) in server.Entries)
                {
                    if (!dn.EndsWith(baseDn, StringComparison.OrdinalIgnoreCase)) continue;
                    if (!conditions.All(c => attrs.TryGetValue(c.Name, out var vals) && vals.Contains(c.Value, StringComparer.OrdinalIgnoreCase))) continue;
                    var picked = new Dictionary<string, IReadOnlyList<string>>(StringComparer.OrdinalIgnoreCase);
                    foreach (string a in attributes)
                    {
                        if (attrs.TryGetValue(a, out var v)) picked[a] = v.ToList();
                    }

                    results.Add(new DirectoryEntry(dn, picked));
                }
            }

            return Task.FromResult<IReadOnlyList<DirectoryEntry>>(results.Take(sizeLimit).ToList());
        }

        public async Task ModifyAsync(string dn, IReadOnlyList<AttributeModification> changes, CancellationToken ct)
        {
            await PauseAsync(ct);
            if (server.Down) throw new DirectoryException(DirectoryErrorKind.Unavailable, "down");
            if (world.FailModify.Contains(dn)) throw new DirectoryException(DirectoryErrorKind.InsufficientRights, "denied");
            lock (world._gate)
            {
                world.Operations.Add(new FakeOperation(server.Host, "modify", dn, Copy(changes)));
                if (!server.Entries.TryGetValue(dn, out var entry)) throw new DirectoryException(DirectoryErrorKind.NoSuchObject, "no such object");
                foreach (var c in changes)
                {
                    if (c.Name.Equals("unicodePwd", StringComparison.OrdinalIgnoreCase))
                    {
                        string quoted = Encoding.Unicode.GetString(c.Values[0]);
                        string pw = quoted.Trim('"');
                        if (pw == "weak") throw new DirectoryException(DirectoryErrorKind.ConstraintViolation, "complexity");
                        server.Passwords[dn] = pw;
                        continue;
                    }

                    var values = c.Values.Select(Encoding.UTF8.GetString).ToList();
                    if (c.Kind == ModificationKind.Add && entry.TryGetValue(c.Name, out var existing))
                    {
                        if (values.Any(v => existing.Contains(v, StringComparer.OrdinalIgnoreCase))) throw new DirectoryException(DirectoryErrorKind.ConstraintViolation, "value exists");
                        existing.AddRange(values);
                        continue;
                    }

                    entry[c.Name] = values;
                }
            }
        }

        public Task AddAsync(string dn, IReadOnlyList<AttributeModification> attributes, CancellationToken ct)
        {
            if (server.Down) throw new DirectoryException(DirectoryErrorKind.Unavailable, "down");
            lock (world._gate)
            {
                world.Operations.Add(new FakeOperation(server.Host, "add", dn, Copy(attributes)));
                if (server.Entries.ContainsKey(dn)) throw new DirectoryException(DirectoryErrorKind.AlreadyExists, "exists");
                server.Entries[dn] = attributes.ToDictionary(a => a.Name, a => a.Values.Select(Encoding.UTF8.GetString).ToList(), StringComparer.OrdinalIgnoreCase);
                // Active Directory derives objectCategory from the object class; the bridge's lookup filters on it.
                if (server.Entries[dn].TryGetValue("objectClass", out var classes) && classes.Contains("user")) server.Entries[dn]["objectCategory"] = new List<string> { "person" };
            }

            return Task.CompletedTask;
        }

        public Task<byte[]?> ExtendedAsync(string oid, byte[] requestValue, CancellationToken ct)
        {
            if (server.Down) throw new DirectoryException(DirectoryErrorKind.Unavailable, "down");
            var seq = new AsnReader(requestValue, AsnEncodingRules.BER).ReadSequence();
            string dn = Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 0)));
            string oldPw = Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 1)));
            string newPw = Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 2)));
            lock (world._gate)
            {
                world.Operations.Add(new FakeOperation(server.Host, "extended", dn, Array.Empty<(string, ModificationKind, byte[][])>(), oid));
                if (server.Passwords.GetValueOrDefault(dn) != oldPw) throw new DirectoryException(DirectoryErrorKind.InvalidCredentials, "bad old password");
                if (newPw.Length < 6) throw new DirectoryException(DirectoryErrorKind.ConstraintViolation, "too short");
                server.Passwords[dn] = newPw;
                server.Entries[dn]["pwdChangedTime"] = new List<string> { $"2026120{3}1200{world.PwdChangedCounter++:00}Z" };
            }

            return Task.FromResult<byte[]?>(null);
        }

        public void Dispose() { }

        private static IReadOnlyList<(string, ModificationKind, byte[][])> Copy(IReadOnlyList<AttributeModification> changes) =>
            changes.Select(c => (c.Name, c.Kind, c.Values.Select(v => (byte[])v.Clone()).ToArray())).ToList();

        private static string Unescape(string s) =>
            Regex.Replace(s, @"\\([0-9a-fA-F]{2})", m => ((char)Convert.ToByte(m.Groups[1].Value, 16)).ToString());
    }
}
