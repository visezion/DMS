using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Protection;

namespace Dms.Agent.Core.Printing;

public sealed record PrinterSpec(
    string Key,
    string Name,
    string Kind,
    string? IppUrl,
    string? Host,
    string? Queue,
    int Port,
    string Protocol,
    string LprQueue,
    string Driver,
    PrinterSettings? Settings = null,
    string? PrintTicket = null)
{
    /// <summary>True when the printer entry carries printer defaults (agent 1.13.0+ field).</summary>
    public bool HasSettings => Settings is not null || PrintTicket is not null;

    public const string Ipp = "ipp";
    public const string Smb = "smb";
    public const string TcpIp = "tcpip";

    /// <summary>The DMS-named TCP/IP port of a <c>tcpip</c> printer.</summary>
    public string PortName => $"DMS_{Host}_{Port}";

    /// <summary>The name Windows gives the printer: a per-machine connection is always <c>\\host\queue</c>.</summary>
    public string LocalName => Kind == Smb ? $"\\\\{Host}\\{Queue}" : Name;

    /// <summary>What identifies the connection DMS made; a different signature means the desired connection changed.</summary>
    public string Signature => Kind switch
    {
        Ipp => $"ipp|{IppUrl}",
        Smb => $"smb|{Host}|{Queue}|{Driver}",
        _ => $"tcpip|{Host}|{Port}|{Protocol}|{LprQueue}|{Driver}",
    };
}

public sealed record PaperCutDesired(bool Present, string ServerName, string ServerIp, string ServerPort);

public sealed record PrintPayload(string DesiredHash, bool ManagePrinters, IReadOnlyList<PrinterSpec> Printers, PaperCutDesired? PaperCut, DefaultPrinterDesired? DefaultPrinter = null)
{
    /// <summary>Parses and validates the whole payload; one bad entry throws <see cref="PayloadException"/> and nothing may change.</summary>
    public static PrintPayload Parse(PayloadReader payload)
    {
        if (payload.GetInt("schema") != 1)
        {
            throw new PayloadException("'schema' must be 1.");
        }

        string hash = payload.RequireString("desired_hash");
        if (!PrintRules.Sha256.IsMatch(hash))
        {
            throw new PayloadException("'desired_hash' must be 64 hex characters.");
        }

        bool manage = payload.GetBool("manage_printers") ?? throw new PayloadException("'manage_printers' is required.");
        var printers = new List<PrinterSpec>();
        var keys = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        var names = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        var locals = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        IReadOnlyList<PayloadReader> entries = payload.GetObjectArray("printers");
        if (entries.Count > PrintRules.MaxPrinters)
        {
            throw new PayloadException("Too many printers.");
        }

        foreach (PayloadReader entry in entries)
        {
            PrinterSpec spec = ParsePrinter(entry);
            if (!keys.Add(spec.Key) || !names.Add(spec.Name) || !locals.Add(spec.LocalName))
            {
                throw new PayloadException("Duplicate printer key or name.");
            }

            printers.Add(spec);
        }

        return new PrintPayload(hash.ToLowerInvariant(), manage, printers, ParsePaperCut(payload), PrintSettingsRules.ParseDefaultPrinter(payload, printers));
    }

    private static PrinterSpec ParsePrinter(PayloadReader e)
    {
        PrinterSpec spec = ParseConnection(e);
        PrinterSettings? settings = e.Has("settings") ? PrintSettingsRules.ParseSettings(e.GetObject("settings")!) : null;
        string? ticket = e.GetString("print_ticket") is { } t ? PrintSettingsRules.ParseTicket(t) : null;
        if (settings is null && ticket is null)
        {
            return spec;
        }

        if (spec.Kind == PrinterSpec.Smb)
        {
            throw new PayloadException("Shared (smb) printers take their settings from the print server; 'settings' and 'print_ticket' are not allowed.");
        }

        return spec with { Settings = settings, PrintTicket = ticket };
    }

    private static PrinterSpec ParseConnection(PayloadReader e)
    {
        string key = e.RequireString("key");
        if (!Guid.TryParseExact(key, "D", out _))
        {
            throw new PayloadException("Printer 'key' must be a UUID.");
        }

        string name = e.RequireString("name");
        if (!PrintRules.Name.IsMatch(name))
        {
            throw new PayloadException("Invalid printer name.");
        }

        string kind = e.RequireString("kind");
        switch (kind)
        {
            case PrinterSpec.Ipp:
                string url = e.RequireString("ipp_url");
                if (!PrintRules.IsValidIppUrl(url))
                {
                    throw new PayloadException("Invalid ipp_url.");
                }

                return new PrinterSpec(key, name, kind, url, null, null, 0, string.Empty, string.Empty, string.Empty);
            case PrinterSpec.Smb:
                string smbHost = Host(e.RequireString("host"));
                string queue = SmbShare(e.RequireString("queue"));
                return new PrinterSpec(key, name, kind, null, smbHost, queue, 0, string.Empty, string.Empty, Driver(e.GetString("driver")));
            case PrinterSpec.TcpIp:
                string tcpHost = Host(e.RequireString("host"));
                int port = e.GetInt("port") ?? throw new PayloadException("'port' is required.");
                if (port is < 1 or > 65535)
                {
                    throw new PayloadException("'port' must be 1-65535.");
                }

                string protocol = e.GetString("protocol") ?? "raw";
                if (protocol is not ("raw" or "lpr"))
                {
                    throw new PayloadException("'protocol' must be raw or lpr.");
                }

                string lpr = e.GetString("lpr_queue") ?? string.Empty;
                if (protocol == "lpr" ? !PrintRules.Queue.IsMatch(lpr) : lpr.Length != 0)
                {
                    throw new PayloadException("Invalid 'lpr_queue'.");
                }

                string driver = Driver(e.GetString("driver"));
                if (driver.Length == 0)
                {
                    throw new PayloadException("'driver' is required for tcpip printers.");
                }

                return new PrinterSpec(key, name, kind, null, tcpHost, null, port, protocol, lpr, driver);
            default:
                throw new PayloadException("Unknown printer kind.");
        }
    }

    private static string Host(string value) => PrintRules.Host.IsMatch(value) ? value : throw new PayloadException("Invalid host.");

    private static string Queue(string value, string field) => PrintRules.Queue.IsMatch(value) ? value : throw new PayloadException($"Invalid '{field}'.");

    private static string SmbShare(string value) => PrintRules.SmbShare.IsMatch(value) ? value : throw new PayloadException("Invalid 'queue'.");

    private static string Driver(string? value)
    {
        string driver = value ?? string.Empty;
        return driver.Length == 0 || PrintRules.Driver.IsMatch(driver) ? driver : throw new PayloadException("Invalid driver name.");
    }

    private static PaperCutDesired? ParsePaperCut(PayloadReader payload)
    {
        if (!payload.Has("papercut"))
        {
            return null;
        }

        PayloadReader pc = payload.GetObject("papercut")!;
        bool present = pc.GetBool("present") ?? throw new PayloadException("'papercut.present' is required.");
        if (!present)
        {
            return new PaperCutDesired(false, string.Empty, string.Empty, string.Empty);
        }

        PayloadReader config = pc.GetObject("config") ?? throw new PayloadException("'papercut.config' is required.");
        foreach (JsonProperty property in config.Raw.EnumerateObject())
        {
            if (property.Name is not ("server-name" or "server-ip" or "server-port"))
            {
                throw new PayloadException("Unknown papercut config key.");
            }
        }

        string name = config.GetString("server-name") ?? string.Empty;
        string ip = config.GetString("server-ip") ?? string.Empty;
        string port = config.GetString("server-port") ?? string.Empty;
        if ((name.Length != 0 && !PrintRules.Host.IsMatch(name)) || (ip.Length != 0 && !PrintRules.Host.IsMatch(ip)))
        {
            throw new PayloadException("Invalid papercut server name or address.");
        }

        if (!PrintRules.PortText.IsMatch(port) || int.Parse(port, System.Globalization.CultureInfo.InvariantCulture) is < 1 or > 65535)
        {
            throw new PayloadException("Invalid papercut server-port.");
        }

        return new PaperCutDesired(true, name, ip, port);
    }
}

/// <summary>The validation table of the printing contract (the backend's <c>PrintingRules</c> uses the same expressions). <c>\z</c>, not <c>$</c>: a trailing newline must not pass.</summary>
public static class PrintRules
{
    public const int MaxPrinters = 200;

    private const RegexOptions Options = RegexOptions.CultureInvariant;

    public static Regex Name { get; } = new(@"^[A-Za-z0-9][A-Za-z0-9 ._()-]{0,63}\z", Options);

    public static Regex Host { get; } = new(@"^[A-Za-z0-9](?:[A-Za-z0-9-]{0,62})(?:\.[A-Za-z0-9-]{1,63})*\z", Options);

    public static Regex Queue { get; } = new(@"^[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z", Options);

    /// <summary>A shared printer name (agent 1.13.1+): like <see cref="Queue"/>, plus single spaces inside the name (never first or last).</summary>
    public static Regex SmbShare { get; } = new(@"^[A-Za-z0-9](?:[A-Za-z0-9._ -]{0,78}[A-Za-z0-9._-])?\z", Options);

    public static Regex Driver { get; } = new(@"^[A-Za-z0-9][A-Za-z0-9 ()._+,/-]{0,199}\z", Options);

    public static Regex Sha256 { get; } = new(@"^[0-9a-fA-F]{64}\z", Options);

    public static Regex PortText { get; } = new(@"^[0-9]{1,5}\z", Options);

    /// <summary>A name Windows lists a DMS printer under: a printer name, or <c>\\host\queue</c> of a machine connection.</summary>
    public static bool IsLocalName(string value)
    {
        if (Name.IsMatch(value))
        {
            return true;
        }

        if (!value.StartsWith(@"\\", StringComparison.Ordinal))
        {
            return false;
        }

        string[] parts = value[2..].Split('\\');
        return parts.Length == 2 && Host.IsMatch(parts[0]) && SmbShare.IsMatch(parts[1]);
    }

    private static readonly Regex IppUrlPattern = new(@"^(ipps?)://([^/:?#@\s]+)(?::([0-9]{1,5}))?(/[A-Za-z0-9._/-]{0,200})\z", Options);

    public static bool IsValidIppUrl(string url)
    {
        Match m = IppUrlPattern.Match(url);
        if (!m.Success || !Host.IsMatch(m.Groups[2].Value))
        {
            return false;
        }

        if (m.Groups[3].Success && int.Parse(m.Groups[3].Value, System.Globalization.CultureInfo.InvariantCulture) is < 1 or > 65535)
        {
            return false;
        }

        return !m.Groups[4].Value.Split('/').Contains("..");
    }
}
