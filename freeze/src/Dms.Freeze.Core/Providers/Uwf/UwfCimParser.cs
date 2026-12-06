using System.Text.Json;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>Why a section of the UWF read failed.</summary>
internal sealed record SectionError(string Type, string Message, string Native)
{
    /// <summary>The class or namespace does not exist: the optional feature is not installed (or the edition has no UWF).</summary>
    public bool IsClassAbsent =>
        Native.Equals("InvalidClass", StringComparison.OrdinalIgnoreCase)
        || Native.Equals("InvalidNamespace", StringComparison.OrdinalIgnoreCase)
        || Message.Contains("Invalid class", StringComparison.OrdinalIgnoreCase)
        || Message.Contains("Invalid namespace", StringComparison.OrdinalIgnoreCase);

    public bool IsAccessDenied =>
        Native.Equals("AccessDenied", StringComparison.OrdinalIgnoreCase)
        || Message.Contains("Access is denied", StringComparison.OrdinalIgnoreCase)
        || Message.Contains("Access denied", StringComparison.OrdinalIgnoreCase);

    public override string ToString() => $"{Type}: {Message}".Trim();
}

/// <summary>Result of parsing the CIM read script output.</summary>
internal sealed class UwfReadResult
{
    public required ProviderState State { get; init; }

    /// <summary>The UWF_Filter class (or the namespace) does not exist.</summary>
    public bool ClassesAbsent { get; init; }

    public bool AccessDenied { get; init; }
}

/// <summary>
/// Converts the JSON produced by <see cref="UwfScripts.Read"/> into a <see cref="ProviderState"/>. The conversion is strictly
/// tri-state: a section that failed to read yields <c>null</c> values and an issue, never "false".
/// </summary>
internal static class UwfCimParser
{
    private sealed record Section(bool Ok, IReadOnlyList<JsonElement> Items, SectionError? Error);

    /// <param name="root">The script output object.</param>
    /// <param name="requestedVolumes">Volumes (<c>C:</c>) the caller wants entries for even when UWF does not list them.</param>
    public static UwfReadResult Parse(JsonElement root, IReadOnlyCollection<string> requestedVolumes)
    {
        if (root.ValueKind != JsonValueKind.Object)
        {
            return Failed("UWF read returned an unexpected document.");
        }

        Section filter = ReadSection(root, "filter");
        if (!filter.Ok)
        {
            string text = $"UWF_Filter could not be read: {filter.Error}";
            return new UwfReadResult
            {
                State = ProviderState.Failure("uwf", text, "cim"),
                ClassesAbsent = filter.Error?.IsClassAbsent == true,
                AccessDenied = filter.Error?.IsAccessDenied == true,
            };
        }

        JsonElement? filterItem = filter.Items
            .Cast<JsonElement?>()
            .FirstOrDefault(i => string.Equals(Str(i!.Value, "Id"), "UWF_Filter", StringComparison.OrdinalIgnoreCase));
        if (filterItem is null && filter.Items.Count > 0)
        {
            filterItem = filter.Items[0];
        }

        if (filterItem is null)
        {
            // The class exists but returned no instance: nothing can be confirmed.
            return Failed("UWF_Filter returned no instance.");
        }

        var issues = new List<string>();
        bool? filterCurrent = Bool(filterItem.Value, "CurrentEnabled");
        bool? filterNext = Bool(filterItem.Value, "NextEnabled");

        Section volumes = ReadSection(root, "volumes");
        Section overlay = ReadSection(root, "overlay");
        Section overlayConfig = ReadSection(root, "overlay_config");
        Section registry = ReadSection(root, "registry");
        Section servicing = ReadSection(root, "servicing");

        NoteFailure(issues, "volumes", volumes);
        NoteFailure(issues, "overlay", overlay);
        NoteFailure(issues, "overlay_config", overlayConfig);
        NoteFailure(issues, "registry", registry);
        NoteFailure(issues, "servicing", servicing);

        var volumeStates = BuildVolumes(volumes, requestedVolumes, issues);
        ExclusionProviderState exclusions = BuildExclusions(volumes, registry, issues);

        bool anyFailure = !volumes.Ok || !overlay.Ok || !overlayConfig.Ok || !registry.Ok || !servicing.Ok;
        var state = new ProviderState
        {
            ProviderId = "uwf",
            Outcome = anyFailure ? ProbeOutcome.Partial : ProbeOutcome.Ok,
            Source = "cim",
            FilterCurrent = filterCurrent,
            FilterNext = filterNext,
            Volumes = volumeStates,
            Overlay = BuildOverlay(overlay, overlayConfig),
            Exclusions = exclusions,
            Servicing = BuildServicing(servicing),
            Issues = issues,
        };

        return new UwfReadResult { State = state };
    }

    private static UwfReadResult Failed(string message) => new()
    {
        State = ProviderState.Failure("uwf", message, "cim"),
    };

    private static void NoteFailure(List<string> issues, string name, Section section)
    {
        if (!section.Ok)
        {
            issues.Add($"{name}: {section.Error}");
        }
    }

    private static List<VolumeProviderState> BuildVolumes(Section volumes, IReadOnlyCollection<string> requested, List<string> issues)
    {
        var result = new List<VolumeProviderState>();
        var wanted = requested.Select(NormalizeDrive).Where(d => d is not null).Select(d => d!).Distinct(StringComparer.OrdinalIgnoreCase).ToList();

        if (!volumes.Ok)
        {
            // Unknown, not "unprotected".
            foreach (string drive in wanted)
            {
                result.Add(new VolumeProviderState(drive, null, null) { Listed = false });
            }

            return result;
        }

        var current = new Dictionary<string, bool?>(StringComparer.OrdinalIgnoreCase);
        var next = new Dictionary<string, bool?>(StringComparer.OrdinalIgnoreCase);
        foreach (JsonElement item in volumes.Items)
        {
            string? drive = NormalizeDrive(Str(item, "DriveLetter"));
            if (drive is null)
            {
                issues.Add($"volume without drive letter ignored ({Str(item, "VolumeName")})");
                continue;
            }

            bool? isCurrent = Bool(item, "CurrentSession");
            bool? isProtected = Bool(item, "Protected");
            if (isCurrent == true)
            {
                current[drive] = isProtected;
            }
            else if (isCurrent == false)
            {
                next[drive] = isProtected;
            }
        }

        var all = current.Keys.Concat(next.Keys).Concat(wanted).Distinct(StringComparer.OrdinalIgnoreCase)
            .OrderBy(d => d, StringComparer.OrdinalIgnoreCase);

        foreach (string drive in all)
        {
            // The list was read successfully: a volume that is not in a session's list is not protected in that session.
            bool listedCurrent = current.TryGetValue(drive, out bool? protectedCurrent);
            bool listedNext = next.TryGetValue(drive, out bool? protectedNext);
            result.Add(new VolumeProviderState(
                drive.ToUpperInvariant(),
                listedCurrent ? protectedCurrent : false,
                listedNext ? protectedNext : false)
            {
                Listed = listedCurrent || listedNext,
            });
        }

        return result;
    }

    private static ExclusionProviderState BuildExclusions(Section volumes, Section registry, List<string> issues)
    {
        List<string>? filesCurrent = FileExclusionsFor(volumes, current: true, issues);
        List<string>? filesNext = FileExclusionsFor(volumes, current: false, issues);

        List<string>? registryCurrent = null;
        List<string>? registryNext = null;
        bool? persistCurrent = null;
        bool? persistNext = null;

        if (registry.Ok)
        {
            registryCurrent = RegistryExclusionsFor(registry, current: true, issues, out persistCurrent);
            registryNext = RegistryExclusionsFor(registry, current: false, issues, out persistNext);
        }

        return new ExclusionProviderState
        {
            FilesCurrent = filesCurrent,
            FilesNext = filesNext,
            RegistryCurrent = registryCurrent,
            RegistryNext = registryNext,
            PersistDomainSecretCurrent = persistCurrent,
            PersistDomainSecretNext = persistNext,
        };
    }

    private static List<string>? FileExclusionsFor(Section volumes, bool current, List<string> issues)
    {
        if (!volumes.Ok)
        {
            return null;
        }

        var list = new List<string>();
        foreach (JsonElement item in volumes.Items)
        {
            bool? isCurrent = Bool(item, "CurrentSession");
            if (isCurrent != current)
            {
                continue;
            }

            string? drive = NormalizeDrive(Str(item, "DriveLetter"));
            if (drive is null)
            {
                continue;
            }

            if (Bool(item, "ExclusionsOk") != true)
            {
                issues.Add($"file exclusions of {drive} ({(current ? "current" : "next")} session) could not be read: {Str(item, "ExclusionsError")}");
                return null;
            }

            if (item.TryGetProperty("Exclusions", out JsonElement exclusions) && exclusions.ValueKind == JsonValueKind.Array)
            {
                foreach (JsonElement entry in exclusions.EnumerateArray())
                {
                    if (entry.ValueKind == JsonValueKind.String && !string.IsNullOrWhiteSpace(entry.GetString()))
                    {
                        list.Add(CanonicalFilePath(drive, entry.GetString()!));
                    }
                }
            }
        }

        return list.Distinct(StringComparer.OrdinalIgnoreCase).ToList();
    }

    private static List<string>? RegistryExclusionsFor(Section registry, bool current, List<string> issues, out bool? persistDomainSecret)
    {
        persistDomainSecret = null;
        JsonElement? item = registry.Items.Cast<JsonElement?>().FirstOrDefault(i => Bool(i!.Value, "CurrentSession") == current);
        if (item is null)
        {
            return null;
        }

        persistDomainSecret = Bool(item.Value, "PersistDomainSecretKey");
        if (Bool(item.Value, "ExclusionsOk") != true)
        {
            issues.Add($"registry exclusions ({(current ? "current" : "next")} session) could not be read: {Str(item.Value, "ExclusionsError")}");
            return null;
        }

        var list = new List<string>();
        if (item.Value.TryGetProperty("Exclusions", out JsonElement exclusions) && exclusions.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement entry in exclusions.EnumerateArray())
            {
                string? raw = entry.ValueKind == JsonValueKind.String ? entry.GetString() : null;
                if (!string.IsNullOrWhiteSpace(raw))
                {
                    list.Add(CanonicalRegistryKey(raw));
                }
            }
        }

        // PersistDomainSecretKey means the machine account secret key is (implicitly) in the exclusion list.
        if (persistDomainSecret == true && !ProviderStateAnalysis.ContainsPath(list, ExclusionPolicy.DomainSecretKey))
        {
            list.Add(ExclusionPolicy.DomainSecretKey);
        }

        return list.Distinct(StringComparer.OrdinalIgnoreCase).ToList();
    }

    private static OverlayProviderState? BuildOverlay(Section overlay, Section overlayConfig)
    {
        double? consumption = null;
        double? available = null;
        int? warning = null;
        int? critical = null;
        OverlayType? currentType = null;
        OverlayType? nextType = null;
        int? currentSize = null;
        int? nextSize = null;

        if (overlay.Ok && overlay.Items.Count > 0)
        {
            JsonElement item = overlay.Items[0];
            consumption = Number(item, "OverlayConsumption");
            available = Number(item, "AvailableSpace");
            warning = Whole(item, "WarningOverlayThreshold");
            critical = Whole(item, "CriticalOverlayThreshold");
        }

        if (overlayConfig.Ok)
        {
            foreach (JsonElement item in overlayConfig.Items)
            {
                bool? isCurrent = Bool(item, "CurrentSession");
                OverlayType? type = Number(item, "Type") switch { 0 => OverlayType.Ram, 1 => OverlayType.Disk, _ => null };
                int? size = Whole(item, "MaximumSize");
                if (isCurrent == true)
                {
                    currentType = type;
                    currentSize = size;
                }
                else if (isCurrent == false)
                {
                    nextType = type;
                    nextSize = size;
                }
            }
        }

        if (!overlay.Ok && !overlayConfig.Ok)
        {
            return null;
        }

        return new OverlayProviderState
        {
            CurrentType = currentType,
            NextType = nextType,
            CurrentMaxSizeMb = currentSize,
            NextMaxSizeMb = nextSize,
            ConsumptionMb = consumption,
            AvailableMb = available,
            WarningThresholdMb = warning,
            CriticalThresholdMb = critical,
        };
    }

    private static ServicingProviderState? BuildServicing(Section servicing)
    {
        if (!servicing.Ok)
        {
            return null;
        }

        bool? current = null;
        bool? next = null;
        foreach (JsonElement item in servicing.Items)
        {
            bool? isCurrent = Bool(item, "CurrentSession");
            bool? enabled = Bool(item, "ServicingEnabled");
            if (isCurrent == true)
            {
                current = enabled;
            }
            else if (isCurrent == false)
            {
                next = enabled;
            }
        }

        return new ServicingProviderState(current, next);
    }

    /// <summary>Joins a drive and a volume relative path into the canonical absolute form.</summary>
    internal static string CanonicalFilePath(string drive, string volumeRelative)
    {
        string relative = volumeRelative.Replace('/', '\\').Trim();
        if (relative.Length > 1 && char.IsAsciiLetter(relative[0]) && relative[1] == ':')
        {
            relative = relative[2..];
        }

        relative = relative.Trim('\\');
        return relative.Length == 0 ? drive.ToUpperInvariant() + "\\" : drive.ToUpperInvariant() + "\\" + relative;
    }

    /// <summary>Canonical registry key text (<c>HKLM\...</c>); the raw text is kept when it cannot be normalised.</summary>
    internal static string CanonicalRegistryKey(string raw)
    {
        try
        {
            return PathNormalizer.NormalizeRegistry(raw).Text;
        }
        catch (FreezeException)
        {
            return raw.Trim();
        }
    }

    internal static string? NormalizeDrive(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        string text = value.Trim().TrimEnd('\\');
        return text.Length == 2 && char.IsAsciiLetter(text[0]) && text[1] == ':' ? text.ToUpperInvariant() : null;
    }

    private static Section ReadSection(JsonElement root, string name)
    {
        if (!root.TryGetProperty(name, out JsonElement section) || section.ValueKind != JsonValueKind.Object)
        {
            return new Section(false, Array.Empty<JsonElement>(), new SectionError("Missing", $"section '{name}' missing", string.Empty));
        }

        if (Bool(section, "ok") != true)
        {
            SectionError error = new("Unknown", "section failed", string.Empty);
            if (section.TryGetProperty("error", out JsonElement e) && e.ValueKind == JsonValueKind.Object)
            {
                error = new SectionError(Str(e, "type") ?? "Unknown", Str(e, "message") ?? "section failed", Str(e, "native") ?? string.Empty);
            }

            return new Section(false, Array.Empty<JsonElement>(), error);
        }

        var items = new List<JsonElement>();
        if (section.TryGetProperty("items", out JsonElement array))
        {
            if (array.ValueKind == JsonValueKind.Array)
            {
                items.AddRange(array.EnumerateArray().Select(a => a.Clone()));
            }
            else if (array.ValueKind == JsonValueKind.Object)
            {
                // ConvertTo-Json unwraps single element arrays in some PowerShell versions.
                items.Add(array.Clone());
            }
        }

        return new Section(true, items, null);
    }

    private static bool? Bool(JsonElement element, string name)
    {
        if (element.ValueKind != JsonValueKind.Object || !element.TryGetProperty(name, out JsonElement value))
        {
            return null;
        }

        return value.ValueKind switch
        {
            JsonValueKind.True => true,
            JsonValueKind.False => false,
            _ => null,
        };
    }

    private static string? Str(JsonElement element, string name)
    {
        if (element.ValueKind != JsonValueKind.Object || !element.TryGetProperty(name, out JsonElement value))
        {
            return null;
        }

        return value.ValueKind == JsonValueKind.String ? value.GetString() : null;
    }

    private static double? Number(JsonElement element, string name)
    {
        if (element.ValueKind != JsonValueKind.Object || !element.TryGetProperty(name, out JsonElement value))
        {
            return null;
        }

        return value.ValueKind == JsonValueKind.Number && value.TryGetDouble(out double number) ? number : null;
    }

    private static int? Whole(JsonElement element, string name)
    {
        double? number = Number(element, name);
        return number is { } n && n >= int.MinValue && n <= int.MaxValue && Math.Abs(n - Math.Floor(n)) < double.Epsilon
            ? (int)n
            : null;
    }
}
