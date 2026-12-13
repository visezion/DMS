using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using System.Xml;
using System.Xml.Linq;
using Dms.Agent.Core.Protection;

namespace Dms.Agent.Core.Printing;

/// <summary>A Print Schema name: namespace URI and local name (contract rules <c>ns</c> and <c>name</c>).</summary>
public sealed record PrintQName(string Ns, string Name)
{
    public string Key => Ns + "|" + Name;
}

public sealed record VendorSetting(PrintQName Feature, PrintQName Option);

/// <summary>
/// The optional printer defaults of the contract (docs/strategy/PRINTING.md, "Printer settings and default printer"). Every field is optional;
/// a null field means "leave it as the printer has it".
/// </summary>
public sealed record PrinterSettings(
    string? Color,
    string? Duplex,
    string? PaperSize,
    string? Orientation,
    bool? Collate,
    string? Quality,
    int? PagesPerSheet,
    PrintQName? InputBin,
    PrintQName? MediaType,
    IReadOnlyList<VendorSetting> Vendor)
{
    public static readonly PrinterSettings Empty = new(null, null, null, null, null, null, null, null, null, []);

    /// <summary>A stable text of the settings (part of the settings hash in the ledger).</summary>
    public string Canonical()
    {
        var sb = new StringBuilder();
        void Add(string key, string? value)
        {
            if (value is not null)
            {
                sb.Append(key).Append('=').Append(value).Append('\n');
            }
        }

        Add("color", Color);
        Add("duplex", Duplex);
        Add("paper_size", PaperSize);
        Add("orientation", Orientation);
        Add("collate", Collate is null ? null : Collate.Value ? "true" : "false");
        Add("quality", Quality);
        Add("pages_per_sheet", PagesPerSheet?.ToString(CultureInfo.InvariantCulture));
        Add("input_bin", InputBin?.Key);
        Add("media_type", MediaType?.Key);
        foreach (VendorSetting v in Vendor)
        {
            Add("vendor", v.Feature.Key + ">" + v.Option.Key);
        }

        return sb.ToString();
    }
}

/// <summary>The default printer the people of this PC should get (<c>default_printer</c> of the contract).</summary>
public sealed record DefaultPrinterDesired(string Name, string Mode, string Stamp)
{
    public const string SetOnce = "set_once";
    public const string Always = "always";
}

/// <summary>Validation of the settings fields of <c>print_sync</c>; one bad value rejects the whole job.</summary>
public static class PrintSettingsRules
{
    public const int MaxTicketBytes = 262144;
    public const int MaxVendor = 20;

    public const string Psf = "http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework";
    public const string Psk = "http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords";

    public static readonly IReadOnlySet<string> Colors = new HashSet<string>(StringComparer.Ordinal) { "color", "mono", "grayscale" };
    public static readonly IReadOnlySet<string> Duplexes = new HashSet<string>(StringComparer.Ordinal) { "one_sided", "long_edge", "short_edge" };
    public static readonly IReadOnlySet<string> Orientations = new HashSet<string>(StringComparer.Ordinal) { "portrait", "landscape" };
    public static readonly IReadOnlySet<string> Qualities = new HashSet<string>(StringComparer.Ordinal) { "draft", "normal", "high" };
    public static readonly IReadOnlySet<int> PagesPerSheetValues = new HashSet<int> { 1, 2, 4, 6, 9, 16 };

    public static readonly IReadOnlySet<string> PaperSizes = new HashSet<string>(StringComparer.Ordinal)
    {
        "ISOA3", "ISOA4", "ISOA5", "ISOA6", "ISOB4", "ISOB5", "JISB4", "JISB5",
        "NorthAmericaLetter", "NorthAmericaLegal", "NorthAmericaTabloid", "NorthAmericaExecutive", "NorthAmericaStatement",
    };

    private static readonly HashSet<string> SettingsKeys = new(StringComparer.Ordinal)
    {
        "color", "duplex", "paper_size", "orientation", "collate", "quality", "pages_per_sheet", "input_bin", "media_type", "vendor",
    };

    private const RegexOptions Options = RegexOptions.CultureInvariant;

    public static Regex NsPattern { get; } = new(@"^[A-Za-z][A-Za-z0-9+.-]*:[^\s""'<>]{1,190}\z", Options);

    public static Regex NamePattern { get; } = new(@"^[A-Za-z_][A-Za-z0-9_.-]{0,99}\z", Options);

    public static Regex StampPattern { get; } = new(@"^[0-9a-f]{16}\z", Options);

    public static bool IsValidQName(string ns, string name) => ns.Length <= 200 && NsPattern.IsMatch(ns) && NamePattern.IsMatch(name);

    /// <summary>Parses <c>settings</c> of a printer entry (closed key set; an object with no key is invalid).</summary>
    public static PrinterSettings ParseSettings(PayloadReader s)
    {
        if (s.Raw.ValueKind != JsonValueKind.Object)
        {
            throw new PayloadException("'settings' must be an object.");
        }

        int count = 0;
        foreach (JsonProperty property in s.Raw.EnumerateObject())
        {
            if (!SettingsKeys.Contains(property.Name))
            {
                throw new PayloadException("Unknown printer setting.");
            }

            if (property.Value.ValueKind != JsonValueKind.Null)
            {
                count++;
            }
        }

        if (count == 0)
        {
            throw new PayloadException("'settings' has no setting (leave it out instead).");
        }

        string? color = OneOf(s, "color", Colors);
        string? duplex = OneOf(s, "duplex", Duplexes);
        string? paper = OneOf(s, "paper_size", PaperSizes);
        string? orientation = OneOf(s, "orientation", Orientations);
        bool? collate = s.GetBool("collate");
        string? quality = OneOf(s, "quality", Qualities);
        int? pps = s.GetInt("pages_per_sheet");
        if (pps is not null && !PagesPerSheetValues.Contains(pps.Value))
        {
            throw new PayloadException("'pages_per_sheet' must be 1, 2, 4, 6, 9 or 16.");
        }

        PrintQName? bin = QName(s.GetObject("input_bin"), "input_bin");
        PrintQName? media = QName(s.GetObject("media_type"), "media_type");
        var vendor = new List<VendorSetting>();
        if (s.Has("vendor"))
        {
            IReadOnlyList<PayloadReader> entries = s.GetObjectArray("vendor");
            if (entries.Count > MaxVendor)
            {
                throw new PayloadException("Too many vendor settings.");
            }

            var features = new HashSet<string>(StringComparer.Ordinal);
            foreach (PayloadReader entry in entries)
            {
                Closed(entry, "vendor", "feature", "option");
                PrintQName feature = QName(entry.GetObject("feature"), "vendor.feature") ?? throw new PayloadException("'vendor.feature' is required.");
                PrintQName option = QName(entry.GetObject("option"), "vendor.option") ?? throw new PayloadException("'vendor.option' is required.");
                if (!features.Add(feature.Key))
                {
                    throw new PayloadException("A vendor feature is listed twice.");
                }

                vendor.Add(new VendorSetting(feature, option));
            }
        }

        return new PrinterSettings(color, duplex, paper, orientation, collate, quality, pps, bin, media, vendor);
    }

    /// <summary>Validates <c>print_ticket</c>: at most 262144 bytes, well-formed XML without a DTD, root PrintTicket in the framework namespace.</summary>
    public static string ParseTicket(string ticket)
    {
        if (ticket.Length == 0 || Encoding.UTF8.GetByteCount(ticket) > MaxTicketBytes)
        {
            throw new PayloadException("'print_ticket' is empty or too large.");
        }

        try
        {
            XDocument doc = PrintTicketBuilder.LoadXml(ticket, MaxTicketBytes);
            if (doc.Root is null || doc.Root.Name != XName.Get("PrintTicket", Psf))
            {
                throw new PayloadException("'print_ticket' is not a PrintTicket.");
            }
        }
        catch (XmlException)
        {
            throw new PayloadException("'print_ticket' is not valid XML (or contains a DTD).");
        }

        return ticket;
    }

    /// <summary>Parses <c>default_printer</c>; its name must be the local name of a printer of the same payload.</summary>
    public static DefaultPrinterDesired? ParseDefaultPrinter(PayloadReader payload, IReadOnlyList<PrinterSpec> printers)
    {
        if (!payload.Has("default_printer"))
        {
            return null;
        }

        PayloadReader d = payload.GetObject("default_printer")!;
        Closed(d, "default_printer", "name", "mode", "stamp");
        string name = d.RequireString("name");
        string mode = d.RequireString("mode");
        string stamp = d.RequireString("stamp");
        if (mode is not (DefaultPrinterDesired.SetOnce or DefaultPrinterDesired.Always))
        {
            throw new PayloadException("'default_printer.mode' must be set_once or always.");
        }

        if (!StampPattern.IsMatch(stamp))
        {
            throw new PayloadException("'default_printer.stamp' must be 16 lowercase hex characters.");
        }

        PrinterSpec? match = printers.FirstOrDefault(p => string.Equals(p.LocalName, name, StringComparison.OrdinalIgnoreCase));
        if (match is null)
        {
            throw new PayloadException("'default_printer.name' is not a printer of this payload.");
        }

        return new DefaultPrinterDesired(match.LocalName, mode, stamp);
    }

    /// <summary>SHA-256 (lowercase hex) of what the agent applies to one printer.</summary>
    public static string SettingsHash(PrinterSettings? settings, string? ticket) =>
        Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes((settings ?? PrinterSettings.Empty).Canonical() + "\nticket=" + (ticket ?? string.Empty)))).ToLowerInvariant();

    private static string? OneOf(PayloadReader s, string key, IReadOnlySet<string> allowed)
    {
        string? value = s.GetString(key);
        if (value is not null && !allowed.Contains(value))
        {
            throw new PayloadException($"Invalid '{key}'.");
        }

        return value;
    }

    private static PrintQName? QName(PayloadReader? q, string field)
    {
        if (q is null)
        {
            return null;
        }

        Closed(q, field, "ns", "name");
        string ns = q.RequireString("ns");
        string name = q.RequireString("name");
        if (!IsValidQName(ns, name))
        {
            throw new PayloadException($"Invalid '{field}' name or namespace.");
        }

        return new PrintQName(ns, name);
    }

    private static void Closed(PayloadReader reader, string field, params string[] keys)
    {
        foreach (JsonProperty property in reader.Raw.EnumerateObject())
        {
            if (!keys.Contains(property.Name, StringComparer.Ordinal))
            {
                throw new PayloadException($"Unknown key in '{field}'.");
            }
        }
    }
}
