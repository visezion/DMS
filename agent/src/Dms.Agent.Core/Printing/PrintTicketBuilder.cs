using System.Globalization;
using System.Xml;
using System.Xml.Linq;

namespace Dms.Agent.Core.Printing;

/// <summary>The result of building a ticket: the XML to give Windows, what the printer does not offer, and the features DMS set (for the read-back).</summary>
public sealed record PrintTicketBuild(string TicketXml, IReadOnlyList<string> NotSupported, IReadOnlyDictionary<string, string> Wanted, IReadOnlyDictionary<string, string> Sources)
{
    /// <summary>The settings keys (or <c>print_ticket</c>) behind the given feature keys.</summary>
    public IReadOnlyList<string> SettingsOf(IEnumerable<string> featureKeys) =>
        featureKeys.Select(k => Sources.TryGetValue(k, out string? s) ? s : "print_ticket").Distinct(StringComparer.Ordinal).ToList();
}

/// <summary>
/// Builds a PrintTicket from the printer's own PrintCapabilities (docs/strategy/PRINTING.md, "Printer settings"). For each wanted value the
/// matching <c>psf:Option</c> of the capabilities is copied into the ticket (its scored properties, such as media size dimensions, come from the
/// driver itself), so the same settings work for every brand. Pure: no Windows calls; XML is parsed without DTD and without resolver.
/// </summary>
public static class PrintTicketBuilder
{
    public const int MaxCapabilitiesChars = 4 * 1024 * 1024;
    public const int MaxFeatures = 100;
    public const int MaxOptions = 200;
    public const int MaxText = 200;

    /// <summary>Generated PostScript-like driver namespaces carry the Windows build number, so the same driver on two PCs can differ in it.</summary>
    public const string OemNamespacePrefix = "http://schemas.microsoft.com/windows/printing/oemdriverpt/";

    private static readonly XNamespace Psf = PrintSettingsRules.Psf;
    private static readonly XNamespace Psk = PrintSettingsRules.Psk;
    private const string Xsi = "http://www.w3.org/2001/XMLSchema-instance";
    private const string Xsd = "http://www.w3.org/2001/XMLSchema";

    /// <summary>Parses XML with DTDs prohibited, no resolver and a size limit (in characters).</summary>
    public static XDocument LoadXml(string xml, int maxChars)
    {
        var settings = new XmlReaderSettings
        {
            DtdProcessing = DtdProcessing.Prohibit,
            XmlResolver = null,
            MaxCharactersInDocument = maxChars,
            MaxCharactersFromEntities = 1024,
            IgnoreComments = true,
            IgnoreProcessingInstructions = true,
        };
        using var reader = XmlReader.Create(new StringReader(xml), settings);
        return XDocument.Load(reader, LoadOptions.None);
    }

    /// <summary>
    /// Builds the ticket: <paramref name="baseTicket"/> (an uploaded or captured ticket, else the printer's current one) with the settings on top.
    /// </summary>
    public static PrintTicketBuild Build(string capabilitiesXml, string baseTicket, PrinterSettings? settings, bool verifyBaseTicket = false)
    {
        XElement caps = Root(LoadXml(capabilitiesXml, MaxCapabilitiesChars), "PrintCapabilities");
        XDocument ticketDoc = LoadXml(baseTicket, MaxCapabilitiesChars);
        XElement ticket = Root(ticketDoc, "PrintTicket");
        var notSupported = new List<string>();
        var wanted = new Dictionary<string, string>(StringComparer.Ordinal);
        var sources = new Dictionary<string, string>(StringComparer.Ordinal);

        // An uploaded or captured ticket: its features that the printer offers are part of what must stick (read-back).
        foreach (XElement feature in verifyBaseTicket ? ticket.Elements(Psf + "Feature") : [])
        {
            PrintQName? fname = Resolve(feature, (string?)feature.Attribute("name"));
            XElement? option = feature.Element(Psf + "Option");
            if (fname is not null && option is not null && FindFeature(caps, fname) is not null)
            {
                wanted[fname.Key] = OptionKey(option);
                sources[fname.Key] = "print_ticket";
            }
        }

        if (settings is not null)
        {
            // The first feature the printer has, then the first matcher (in order of preference) that one of its options satisfies.
            void Pick(string key, IEnumerable<PrintQName> features, params Func<XElement, bool>[] optionMatchers)
            {
                foreach (PrintQName f in features)
                {
                    XElement? capFeature = FindFeature(caps, f);
                    if (capFeature is null)
                    {
                        continue;
                    }

                    List<XElement> usable = capFeature.Elements(Psf + "Option").Where(o => !o.Descendants(Psf + "ParameterRef").Any()).ToList();
                    XElement? capOption = optionMatchers.Select(m => usable.FirstOrDefault(m)).FirstOrDefault(o => o is not null);
                    if (capOption is null)
                    {
                        continue;
                    }

                    PrintQName actual = Resolve(capFeature, (string?)capFeature.Attribute("name"))!;
                    XElement copied = CopyOption(capOption, ticket);
                    SetFeature(ticket, actual, copied);
                    wanted[actual.Key] = OptionKey(copied);
                    sources[actual.Key] = key;
                    return;
                }

                notSupported.Add(key);
            }

            Func<XElement, bool> Named(PrintQName option) => o => Matches(Resolve(o, (string?)o.Attribute("name")), option);
            PrintQName K(string name) => new(PrintSettingsRules.Psk, name);

            if (settings.Color is { } color)
            {
                // Many drivers offer only one of Monochrome and Grayscale for black and white: take the other when the asked one is missing.
                switch (color)
                {
                    case "mono": Pick("color", [K("PageOutputColor")], Named(K("Monochrome")), Named(K("Grayscale"))); break;
                    case "grayscale": Pick("color", [K("PageOutputColor")], Named(K("Grayscale")), Named(K("Monochrome"))); break;
                    default: Pick("color", [K("PageOutputColor")], Named(K("Color"))); break;
                }
            }

            if (settings.Duplex is { } duplex)
            {
                Pick("duplex", [K("JobDuplexAllDocumentsContiguously"), K("DocumentDuplex")], Named(K(duplex switch { "long_edge" => "TwoSidedLongEdge", "short_edge" => "TwoSidedShortEdge", _ => "OneSided" })));
            }

            if (settings.PaperSize is { } paper)
            {
                Pick("paper_size", [K("PageMediaSize")], Named(K(paper)));
            }

            if (settings.Orientation is { } orientation)
            {
                Pick("orientation", [K("PageOrientation")], Named(K(orientation == "landscape" ? "Landscape" : "Portrait")));
            }

            if (settings.Collate is { } collate)
            {
                Pick("collate", [K("DocumentCollate"), K("JobCollateAllDocuments")], Named(K(collate ? "Collated" : "Uncollated")));
            }

            if (settings.Quality is { } quality)
            {
                Pick("quality", [K("PageOutputQuality")], Named(K(quality switch { "draft" => "Draft", "high" => "High", _ => "Normal" })));
            }

            if (settings.PagesPerSheet is { } pps)
            {
                Pick("pages_per_sheet", [K("JobNUpAllDocumentsContiguously"), K("DocumentNUp")], o => PagesPerSheet(o) == pps);
            }

            if (settings.InputBin is { } bin)
            {
                Pick("input_bin", [K("PageInputBin"), K("DocumentInputBin"), K("JobInputBin")], Named(bin));
            }

            if (settings.MediaType is { } media)
            {
                Pick("media_type", [K("PageMediaType")], Named(media));
            }

            foreach (VendorSetting v in settings.Vendor)
            {
                Pick("vendor:" + v.Feature.Name, [v.Feature], Named(v.Option));
            }
        }

        string xml = "<?xml version=\"1.0\"?>" + ticket.ToString(SaveOptions.DisableFormatting);
        return new PrintTicketBuild(xml, notSupported, wanted, sources);
    }

    /// <summary>The features of <paramref name="wanted"/> whose option in <paramref name="ticketXml"/> (Windows' read-back) is different.</summary>
    public static IReadOnlyList<string> Differences(string ticketXml, IReadOnlyDictionary<string, string> wanted)
    {
        XElement ticket = Root(LoadXml(ticketXml, MaxCapabilitiesChars), "PrintTicket");
        var current = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (XElement feature in ticket.Elements(Psf + "Feature"))
        {
            PrintQName? name = Resolve(feature, (string?)feature.Attribute("name"));
            XElement? option = feature.Element(Psf + "Option");
            if (name is not null && option is not null)
            {
                current[NormalizeKey(name.Key)] = OptionKey(option);
            }
        }

        return wanted.Where(w => !current.TryGetValue(NormalizeKey(w.Key), out string? have) || NormalizeKey(have) != NormalizeKey(w.Value)).Select(w => w.Key).ToList();
    }

    /// <summary>The settings of the contract that a ticket expresses (capture <c>current</c>; values it cannot map are left out).</summary>
    public static Dictionary<string, object?> Decode(string ticketXml)
    {
        XElement ticket = Root(LoadXml(ticketXml, MaxCapabilitiesChars), "PrintTicket");
        var result = new Dictionary<string, object?>(StringComparer.Ordinal);
        string? Psk(string feature)
        {
            XElement? f = ticket.Elements(Psf + "Feature").FirstOrDefault(e => Matches(Resolve(e, (string?)e.Attribute("name")), new PrintQName(PrintSettingsRules.Psk, feature)));
            XElement? o = f?.Element(Psf + "Option");
            PrintQName? on = o is null ? null : Resolve(o, (string?)o.Attribute("name"));
            return on is not null && on.Ns == PrintSettingsRules.Psk ? on.Name : null;
        }

        PrintQName? Option(params string[] features)
        {
            foreach (string feature in features)
            {
                XElement? f = ticket.Elements(Psf + "Feature").FirstOrDefault(e => Matches(Resolve(e, (string?)e.Attribute("name")), new PrintQName(PrintSettingsRules.Psk, feature)));
                XElement? o = f?.Element(Psf + "Option");
                PrintQName? on = o is null ? null : Resolve(o, (string?)o.Attribute("name"));
                if (on is not null && PrintSettingsRules.IsValidQName(on.Ns, on.Name))
                {
                    return on;
                }
            }

            return null;
        }

        switch (Psk("PageOutputColor"))
        {
            case "Color": result["color"] = "color"; break;
            case "Monochrome": result["color"] = "mono"; break;
            case "Grayscale": result["color"] = "grayscale"; break;
        }

        switch (Psk("JobDuplexAllDocumentsContiguously") ?? Psk("DocumentDuplex"))
        {
            case "OneSided": result["duplex"] = "one_sided"; break;
            case "TwoSidedLongEdge": result["duplex"] = "long_edge"; break;
            case "TwoSidedShortEdge": result["duplex"] = "short_edge"; break;
        }

        if (Psk("PageMediaSize") is { } size && PrintSettingsRules.PaperSizes.Contains(size))
        {
            result["paper_size"] = size;
        }

        switch (Psk("PageOrientation"))
        {
            case "Portrait": result["orientation"] = "portrait"; break;
            case "Landscape": result["orientation"] = "landscape"; break;
        }

        switch (Psk("DocumentCollate") ?? Psk("JobCollateAllDocuments"))
        {
            case "Collated": result["collate"] = true; break;
            case "Uncollated": result["collate"] = false; break;
        }

        switch (Psk("PageOutputQuality"))
        {
            case "Draft": result["quality"] = "draft"; break;
            case "Normal": result["quality"] = "normal"; break;
            case "High": result["quality"] = "high"; break;
        }

        foreach (string nup in new[] { "JobNUpAllDocumentsContiguously", "DocumentNUp" })
        {
            XElement? f = ticket.Elements(Psf + "Feature").FirstOrDefault(e => Matches(Resolve(e, (string?)e.Attribute("name")), new PrintQName(PrintSettingsRules.Psk, nup)));
            if (f?.Element(Psf + "Option") is { } o && PagesPerSheet(o) is { } pps && PrintSettingsRules.PagesPerSheetValues.Contains(pps))
            {
                result["pages_per_sheet"] = pps;
                break;
            }
        }

        if (Option("PageInputBin", "DocumentInputBin", "JobInputBin") is { } bin)
        {
            result["input_bin"] = new Dictionary<string, object?> { ["ns"] = bin.Ns, ["name"] = bin.Name };
        }

        if (Option("PageMediaType") is { } media)
        {
            result["media_type"] = new Dictionary<string, object?> { ["ns"] = media.Ns, ["name"] = media.Name };
        }

        return result;
    }

    /// <summary>The features of a printer and their options, bounded (capture result <c>features</c>).</summary>
    public static List<Dictionary<string, object?>> DescribeCapabilities(string capabilitiesXml)
    {
        XElement caps = Root(LoadXml(capabilitiesXml, MaxCapabilitiesChars), "PrintCapabilities");
        var features = new List<Dictionary<string, object?>>();
        foreach (XElement feature in caps.Elements(Psf + "Feature"))
        {
            if (features.Count >= MaxFeatures)
            {
                break;
            }

            PrintQName? name = Resolve(feature, (string?)feature.Attribute("name"));
            if (name is null || !PrintSettingsRules.IsValidQName(name.Ns, name.Name))
            {
                continue;
            }

            var options = new List<Dictionary<string, object?>>();
            foreach (XElement option in feature.Elements(Psf + "Option"))
            {
                if (options.Count >= MaxOptions)
                {
                    break;
                }

                string? raw = (string?)option.Attribute("name");
                PrintQName? on = raw is null ? null : Resolve(option, raw);
                if (raw is not null && (on is null || !PrintSettingsRules.IsValidQName(on.Ns, on.Name)))
                {
                    continue;
                }

                var entry = new Dictionary<string, object?>
                {
                    ["ns"] = on?.Ns ?? string.Empty,
                    ["name"] = on?.Name ?? string.Empty,
                    ["display"] = Text(DisplayName(option)),
                };
                if (PagesPerSheet(option) is { } pps)
                {
                    entry["pages_per_sheet"] = pps;
                }

                options.Add(entry);
            }

            features.Add(new Dictionary<string, object?>
            {
                ["ns"] = name.Ns,
                ["name"] = name.Name,
                ["display"] = Text(DisplayName(feature)),
                ["options"] = options,
            });
        }

        return features;
    }

    private static XElement Root(XDocument doc, string localName) =>
        doc.Root is { } root && root.Name == Psf + localName ? root : throw new XmlException($"Not a {localName} document.");

    private static XElement? FindFeature(XElement caps, PrintQName wanted) =>
        caps.Elements(Psf + "Feature").FirstOrDefault(f => Matches(Resolve(f, (string?)f.Attribute("name")), wanted));

    /// <summary>Same namespace and name; for generated OEM driver namespaces (they embed the Windows build) the same name in another OEM namespace.</summary>
    private static bool Matches(PrintQName? actual, PrintQName wanted)
    {
        if (actual is null || !string.Equals(actual.Name, wanted.Name, StringComparison.Ordinal))
        {
            return false;
        }

        return string.Equals(actual.Ns, wanted.Ns, StringComparison.Ordinal)
            || (actual.Ns.StartsWith(OemNamespacePrefix, StringComparison.Ordinal) && wanted.Ns.StartsWith(OemNamespacePrefix, StringComparison.Ordinal));
    }

    private static string NormalizeKey(string key) =>
        key.StartsWith(OemNamespacePrefix, StringComparison.Ordinal) ? "oem|" + key[(key.IndexOf('|', StringComparison.Ordinal) + 1)..] : key;

    /// <summary>A QName attribute value (<c>prefix:local</c>) resolved against the element's namespace declarations.</summary>
    private static PrintQName? Resolve(XElement scope, string? qname)
    {
        if (string.IsNullOrEmpty(qname))
        {
            return null;
        }

        int colon = qname.IndexOf(':', StringComparison.Ordinal);
        if (colon < 0)
        {
            return new PrintQName(scope.GetDefaultNamespace().NamespaceName, qname);
        }

        XNamespace? ns = scope.GetNamespaceOfPrefix(qname[..colon]);
        return ns is null ? null : new PrintQName(ns.NamespaceName, qname[(colon + 1)..]);
    }

    /// <summary>The option's identity for comparing tickets: its name, else its PagesPerSheet value.</summary>
    private static string OptionKey(XElement option)
    {
        PrintQName? name = Resolve(option, (string?)option.Attribute("name"));
        if (name is not null)
        {
            return name.Key;
        }

        return PagesPerSheet(option) is { } pps ? "pps=" + pps.ToString(CultureInfo.InvariantCulture) : string.Empty;
    }

    private static int? PagesPerSheet(XElement option)
    {
        XElement? sp = option.Elements(Psf + "ScoredProperty").FirstOrDefault(e => Matches(Resolve(e, (string?)e.Attribute("name")), new PrintQName(PrintSettingsRules.Psk, "PagesPerSheet")));
        string? value = sp?.Element(Psf + "Value")?.Value;
        return int.TryParse(value, NumberStyles.Integer, CultureInfo.InvariantCulture, out int n) ? n : null;
    }

    private static string? DisplayName(XElement element)
    {
        XElement? p = element.Elements(Psf + "Property").FirstOrDefault(e => Matches(Resolve(e, (string?)e.Attribute("name")), new PrintQName(PrintSettingsRules.Psk, "DisplayName")));
        return p?.Element(Psf + "Value")?.Value;
    }

    private static string Text(string? value)
    {
        string text = (value ?? string.Empty).Trim();
        return text.Length <= MaxText ? text : text[..MaxText];
    }

    /// <summary>Copies a capabilities option into the ticket: only its name and scored properties (display properties belong to capabilities).</summary>
    private static XElement CopyOption(XElement capOption, XElement ticket)
    {
        var option = new XElement(Psf + "Option");
        if ((string?)capOption.Attribute("name") is { } name)
        {
            option.SetAttributeValue("name", Rewrite(capOption, name, ticket));
        }

        foreach (XElement sp in capOption.Elements(Psf + "ScoredProperty"))
        {
            option.Add(CopyNode(sp, ticket));
        }

        return option;
    }

    /// <summary>Deep copy of a scored property with every QName (name attributes, xsi:type, QName values) re-prefixed for the ticket.</summary>
    private static XElement CopyNode(XElement source, XElement ticket)
    {
        var copy = new XElement(source.Name);
        foreach (XAttribute attribute in source.Attributes().Where(a => !a.IsNamespaceDeclaration))
        {
            if (attribute.Name == "name" || attribute.Name == XName.Get("type", Xsi))
            {
                copy.SetAttributeValue(attribute.Name, Rewrite(source, attribute.Value, ticket));
            }
            else if (attribute.Name.Namespace == XNamespace.None)
            {
                copy.SetAttributeValue(attribute.Name, attribute.Value);
            }
        }

        if (source.HasElements)
        {
            foreach (XElement child in source.Elements())
            {
                copy.Add(CopyNode(child, ticket));
            }
        }
        else
        {
            string text = source.Value;
            PrintQName? type = Resolve(source, (string?)source.Attribute(XName.Get("type", Xsi)));
            copy.Value = type is { Ns: Xsd, Name: "QName" } ? Rewrite(source, text, ticket) : text;
        }

        return copy;
    }

    private static string Rewrite(XElement scope, string qname, XElement ticket)
    {
        PrintQName? resolved = Resolve(scope, qname) ?? throw new XmlException("Unresolvable name in the printer capabilities.");
        if (resolved.Ns.Length == 0)
        {
            return resolved.Name;
        }

        string prefix = ticket.GetPrefixOfNamespace(resolved.Ns) ?? Declare(ticket, resolved.Ns);
        return prefix + ":" + resolved.Name;
    }

    private static string Declare(XElement ticket, string ns)
    {
        for (int i = 0; ; i++)
        {
            string prefix = "dms" + i.ToString(CultureInfo.InvariantCulture);
            if (ticket.GetNamespaceOfPrefix(prefix) is null)
            {
                ticket.Add(new XAttribute(XNamespace.Xmlns + prefix, ns));
                return prefix;
            }
        }
    }

    /// <summary>Replaces the option of a top-level feature (or adds the feature).</summary>
    private static void SetFeature(XElement ticket, PrintQName feature, XElement option)
    {
        XElement? existing = ticket.Elements(Psf + "Feature").FirstOrDefault(f => Matches(Resolve(f, (string?)f.Attribute("name")), feature));
        if (existing is null)
        {
            string name = (ticket.GetPrefixOfNamespace(feature.Ns) ?? Declare(ticket, feature.Ns)) + ":" + feature.Name;
            existing = new XElement(Psf + "Feature", new XAttribute("name", name));
            ticket.Add(existing);
        }
        else
        {
            existing.SetAttributeValue("name", (ticket.GetPrefixOfNamespace(feature.Ns) ?? Declare(ticket, feature.Ns)) + ":" + feature.Name);
        }

        existing.Elements(Psf + "Option").Remove();
        existing.AddFirst(option);
    }
}
