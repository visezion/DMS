using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// Parser for <c>bcdedit /enum all /v</c> output. LOCALE: the section TITLES ("Windows Boot Loader") and the messages are localized, so nothing
/// here depends on them. A section starts at a line of dashes; its object is identified by the <c>identifier</c> element (a GUID because of
/// <c>/v</c>, which also expands <c>{current}</c>, <c>{default}</c> and <c>{bootmgr}</c>); its kind comes from the identifier and from which
/// elements it has (<c>osdevice</c> = OS loader). Element NAMES (<c>device</c>, <c>osdevice</c>, <c>path</c>, <c>description</c>, <c>default</c>,
/// <c>displayorder</c>, <c>bootsequence</c>, <c>timeout</c>) are the BCD element names bcdedit prints in English on every Windows 10/11 build the
/// engine targets; this is the one assumption, and the parser refuses to guess when it does not hold (no OS loader found = an error, not an
/// empty list).
/// </summary>
public static class BcdEditParser
{
    private static readonly Regex Separator = new(@"^-{3,}\s*$", RegexOptions.CultureInvariant);
    private static readonly Regex KeyValue = new(@"^(?<k>[^\s]+)\s+(?<v>\S.*?)\s*$", RegexOptions.CultureInvariant);
    private static readonly Regex AnyGuid = new(@"\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}", RegexOptions.CultureInvariant);

    private sealed class Section
    {
        public Dictionary<string, List<string>> Elements { get; } = new(StringComparer.OrdinalIgnoreCase);
    }

    /// <summary>Parses the entries (every object with an <c>identifier</c>).</summary>
    public static IReadOnlyList<BootEntry> ParseEntries(string output)
    {
        var sections = new List<Section>();
        Section? current = null;
        string? lastKey = null;

        foreach (string raw in output.Replace("\r", string.Empty).Split('\n'))
        {
            if (Separator.IsMatch(raw))
            {
                current = new Section();
                sections.Add(current);
                lastKey = null;
                continue;
            }

            if (current is null || string.IsNullOrWhiteSpace(raw))
            {
                if (string.IsNullOrWhiteSpace(raw))
                {
                    lastKey = null;
                }

                continue;
            }

            if (char.IsWhiteSpace(raw[0]))
            {
                // A continuation of a list element (displayorder, bootsequence): only a value, indented.
                if (lastKey is not null)
                {
                    current.Elements[lastKey].Add(raw.Trim());
                }

                continue;
            }

            Match match = KeyValue.Match(raw);
            if (!match.Success)
            {
                lastKey = null;
                continue;
            }

            string key = match.Groups["k"].Value.ToLowerInvariant();
            if (!current.Elements.TryGetValue(key, out List<string>? values))
            {
                values = new List<string>();
                current.Elements[key] = values;
            }

            values.Add(match.Groups["v"].Value);
            lastKey = key;
        }

        var entries = new List<BootEntry>();
        foreach (Section section in sections)
        {
            if (!section.Elements.TryGetValue("identifier", out List<string>? ids) || ids.Count == 0)
            {
                continue;
            }

            string id = ids[0];
            string? Single(string name) => section.Elements.TryGetValue(name, out List<string>? v) && v.Count > 0 ? v[0] : null;

            BootEntryKind kind = BcdIds.Equal(id, BcdIds.BootManager) ? BootEntryKind.BootManager
                : section.Elements.ContainsKey("osdevice") ? BootEntryKind.OsLoader
                : BootEntryKind.Other;

            entries.Add(new BootEntry(
                id, kind, Single("description"), Single("device"), Single("osdevice"), Single("path"),
                section.Elements.ToDictionary(kv => kv.Key, kv => (IReadOnlyList<string>)kv.Value.ToArray(), StringComparer.OrdinalIgnoreCase)));
        }

        return entries;
    }

    /// <summary>The boot manager's list elements from the entries (an absent manager gives all-null/empty).</summary>
    public static BootManagerState ParseManager(IReadOnlyList<BootEntry> entries)
    {
        BootEntry? manager = entries.FirstOrDefault(e => e.Kind == BootEntryKind.BootManager);
        if (manager is null)
        {
            return new BootManagerState(null, Array.Empty<string>(), Array.Empty<string>(), null);
        }

        IReadOnlyList<string> List(string name) =>
            manager.Elements.TryGetValue(name, out IReadOnlyList<string>? v) ? v.Where(BcdIds.IsGuid).ToArray() : Array.Empty<string>();

        string? defaultId = List("default").FirstOrDefault();
        int? timeout = manager.Elements.TryGetValue("timeout", out IReadOnlyList<string>? t) && t.Count > 0 && int.TryParse(t[0], out int seconds) ? seconds : null;
        return new BootManagerState(defaultId, List("displayorder"), List("bootsequence"), timeout);
    }

    /// <summary>The first braced GUID in a text (<c>bcdedit /copy</c> prints the new identifier inside a localized sentence).</summary>
    public static string? FirstGuid(string text)
    {
        Match match = AnyGuid.Match(text);
        return match.Success ? match.Value : null;
    }
}

/// <summary>
/// <see cref="IBootConfigurationStore"/> over <c>bcdedit.exe</c> (System32), run through <see cref="IProcessRunner"/> (arguments are a list, never
/// a shell string). Every mutating call reads the store back with <c>/enum all /v</c> and fails when the value is not what was asked for.
/// <para>
/// <b>Why bcdedit and not the WMI BCD provider (<c>root\WMI</c> <c>BcdStore</c>/<c>BcdObject</c>):</b> the WMI provider addresses elements by numeric
/// type (immune to localization) but needs object references passed between methods (<c>OpenStore</c> returns a store object that every later call
/// needs), which PowerShell CIM cmdlets marshal poorly (the supported route is the legacy <c>Invoke-WmiMethod</c> on <c>[wmiclass]</c> instances
/// with a long, untestable script), and it cannot be exercised on the development host. bcdedit is the documented, supported tool; its output is
/// parsed with <see cref="BcdEditParser"/> in a locale independent way (see there). The interface hides the choice: if the lab shows a bcdedit
/// output that cannot be parsed on a localized build, a WMI implementation replaces this class without touching the provider.
/// </para>
/// <para>
/// BCD writes are not documented as atomic. The provider therefore always keeps the original boot entry as the fallback and never leaves
/// <c>default</c> pointing at a VHDX it has not verified. Never run by unit tests against a real store.
/// </para>
/// </summary>
public sealed class BcdEditBootConfigurationStore : IBootConfigurationStore
{
    private static readonly TimeSpan CommandTimeout = TimeSpan.FromSeconds(30);

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public BcdEditBootConfigurationStore(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    public string ExecutablePath => Path.Combine(_platform.SystemDirectory, "bcdedit.exe");

    public async Task<BootStoreSnapshot> ReadAsync(CancellationToken cancellationToken)
    {
        ProcessResult all = await RunAsync(["/enum", "all", "/v"], cancellationToken).ConfigureAwait(false);
        string? error = Describe("bcdedit /enum all /v", all);
        if (error is not null)
        {
            throw new BootStoreException(error);
        }

        IReadOnlyList<BootEntry> entries = BcdEditParser.ParseEntries(all.StandardOutput);
        if (!entries.Any(e => e.Kind == BootEntryKind.OsLoader) && !entries.Any(e => e.Kind == BootEntryKind.BootManager))
        {
            throw new BootStoreException("bcdedit /enum all /v produced no boot manager and no OS loader the parser recognises (unexpected or localized element names?)");
        }

        // {current} is only a name for one of the GUIDs above; ask bcdedit which one (the literal works on every locale).
        string? currentId = null;
        ProcessResult current = await RunAsync(["/enum", "{current}", "/v"], cancellationToken).ConfigureAwait(false);
        if (current.Succeeded)
        {
            BootEntry? running = BcdEditParser.ParseEntries(current.StandardOutput).FirstOrDefault();
            currentId = running?.Id;

            // bcdedit may print the alias ({current}) as the identifier even with /v: then the entry is found by what it says (description, devices, path).
            if (running is not null && (!BcdIds.IsGuid(currentId) || entries.All(e => !BcdIds.Equal(e.Id, currentId))))
            {
                currentId = entries.FirstOrDefault(e => e.Kind == BootEntryKind.OsLoader
                    && string.Equals(e.Description, running.Description, StringComparison.Ordinal)
                    && string.Equals(e.OsDevice, running.OsDevice, StringComparison.OrdinalIgnoreCase)
                    && string.Equals(e.Path, running.Path, StringComparison.OrdinalIgnoreCase))?.Id;
            }
        }

        return new BootStoreSnapshot(entries, BcdEditParser.ParseManager(entries), currentId);
    }

    public async Task<BootCopyResult> CopyEntryAsync(string sourceId, string description, CancellationToken cancellationToken)
    {
        if (!BcdIds.IsGuid(sourceId))
        {
            return new BootCopyResult(null, $"'{sourceId}' is not a boot entry identifier");
        }

        ProcessResult result = await RunAsync(["/copy", sourceId, "/d", description], cancellationToken).ConfigureAwait(false);
        string? error = Describe("bcdedit /copy", result);
        if (error is not null)
        {
            return new BootCopyResult(null, error);
        }

        string? newId = BcdEditParser.FirstGuid(result.StandardOutput);
        if (newId is null)
        {
            return new BootCopyResult(null, "bcdedit /copy succeeded but no new identifier was found in its output");
        }

        return await ReadBack(s => s.Find(newId) is not null, $"the copied entry {newId} is not in the store", cancellationToken).ConfigureAwait(false) is { } readBack
            ? new BootCopyResult(null, readBack)
            : new BootCopyResult(newId, null);
    }

    public async Task<string?> DeleteEntryAsync(string id, CancellationToken cancellationToken)
    {
        if (!BcdIds.IsGuid(id) || BcdIds.Equal(id, BcdIds.BootManager))
        {
            return $"'{id}' cannot be deleted (not a boot entry identifier, or the boot manager)";
        }

        ProcessResult result = await RunAsync(["/delete", id], cancellationToken).ConfigureAwait(false);
        string? error = Describe("bcdedit /delete", result);
        BootStoreSnapshot? after = await TryReadAsync(cancellationToken).ConfigureAwait(false);
        if (after is not null && after.Find(id) is null)
        {
            return null; // gone: a failed command for an entry that did not exist is still a success
        }

        return error ?? $"the entry {id} is still in the store after bcdedit /delete";
    }

    public async Task<string?> SetVhdDeviceAsync(string id, VhdReference vhd, CancellationToken cancellationToken)
    {
        if (!BcdIds.IsGuid(id))
        {
            return $"'{id}' is not a boot entry identifier";
        }

        string value = vhd.ToBcdValue();
        foreach (string element in new[] { "device", "osdevice" })
        {
            string? error = Describe($"bcdedit /set {element}", await RunAsync(["/set", id, element, value], cancellationToken).ConfigureAwait(false));
            if (error is not null)
            {
                return error;
            }
        }

        return await ReadBack(
            s => s.Find(id) is { } e && vhd.SameFileAs(e.DeviceVhd) && vhd.SameFileAs(e.OsDeviceVhd),
            $"the entry {id} does not read back device/osdevice {value}", cancellationToken).ConfigureAwait(false);
    }

    public async Task<string?> SetDescriptionAsync(string id, string description, CancellationToken cancellationToken)
    {
        if (!BcdIds.IsGuid(id))
        {
            return $"'{id}' is not a boot entry identifier";
        }

        string? error = Describe("bcdedit /set description", await RunAsync(["/set", id, "description", description], cancellationToken).ConfigureAwait(false));
        return error ?? await ReadBack(s => s.Find(id)?.Description == description, $"the entry {id} does not read back its description", cancellationToken).ConfigureAwait(false);
    }

    public async Task<string?> SetDefaultAsync(string id, CancellationToken cancellationToken)
    {
        if (!BcdIds.IsGuid(id))
        {
            return $"'{id}' is not a boot entry identifier";
        }

        string? error = Describe("bcdedit /default", await RunAsync(["/default", id], cancellationToken).ConfigureAwait(false));
        return error ?? await ReadBack(s => BcdIds.Equal(s.Manager.DefaultId, id), $"the boot manager does not read back default {id}", cancellationToken).ConfigureAwait(false);
    }

    public async Task<string?> SetBootSequenceAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
    {
        if (ids.Count == 0)
        {
            return await ClearBootSequenceAsync(cancellationToken).ConfigureAwait(false);
        }

        if (ids.Any(i => !BcdIds.IsGuid(i)))
        {
            return "bootsequence needs boot entry identifiers";
        }

        string? error = Describe("bcdedit /bootsequence", await RunAsync(["/bootsequence", .. ids], cancellationToken).ConfigureAwait(false));
        return error ?? await ReadBack(
            s => s.Manager.BootSequence.Count == ids.Count && s.Manager.BootSequence.Zip(ids).All(p => BcdIds.Equal(p.First, p.Second)),
            "the boot manager does not read back the bootsequence", cancellationToken).ConfigureAwait(false);
    }

    public async Task<string?> ClearBootSequenceAsync(CancellationToken cancellationToken)
    {
        // The command fails when the value does not exist; the readback decides, not the exit code.
        ProcessResult result = await RunAsync(["/deletevalue", BcdIds.BootManager, "bootsequence"], cancellationToken).ConfigureAwait(false);
        BootStoreSnapshot? after = await TryReadAsync(cancellationToken).ConfigureAwait(false);
        if (after is not null && after.Manager.BootSequence.Count == 0)
        {
            return null;
        }

        return Describe("bcdedit /deletevalue bootsequence", result) ?? "the boot manager still has a bootsequence";
    }


    public async Task<string?> SetDisplayOrderAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken)
    {
        if (ids.Count == 0 || ids.Any(i => !BcdIds.IsGuid(i)))
        {
            return "displayorder needs at least one boot entry identifier";
        }

        string? error = Describe("bcdedit /displayorder", await RunAsync(["/displayorder", .. ids], cancellationToken).ConfigureAwait(false));
        return error ?? await ReadBack(
            s => s.Manager.DisplayOrder.Count == ids.Count && s.Manager.DisplayOrder.Zip(ids).All(p => BcdIds.Equal(p.First, p.Second)),
            "the boot manager does not read back the displayorder", cancellationToken).ConfigureAwait(false);
    }

    public async Task<string?> SetTimeoutAsync(int seconds, CancellationToken cancellationToken)
    {
        if (seconds is < 0 or > 999)
        {
            return "the timeout must be 0-999 seconds";
        }

        string? error = Describe("bcdedit /timeout", await RunAsync(["/timeout", seconds.ToString(System.Globalization.CultureInfo.InvariantCulture)], cancellationToken).ConfigureAwait(false));
        return error ?? await ReadBack(s => s.Manager.TimeoutSeconds == seconds, "the boot manager does not read back the timeout", cancellationToken).ConfigureAwait(false);
    }

    private Task<ProcessResult> RunAsync(IReadOnlyList<string> arguments, CancellationToken cancellationToken) =>
        _runner.RunAsync(new ProcessRequest(ExecutablePath, arguments, CommandTimeout), cancellationToken);

    private async Task<BootStoreSnapshot?> TryReadAsync(CancellationToken cancellationToken)
    {
        try
        {
            return await ReadAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (BootStoreException)
        {
            return null;
        }
    }

    /// <summary>Reads the store and checks the predicate; returns an error text when the read fails or the predicate does not hold.</summary>
    private async Task<string?> ReadBack(Func<BootStoreSnapshot, bool> confirmed, string mismatch, CancellationToken cancellationToken)
    {
        try
        {
            BootStoreSnapshot snapshot = await ReadAsync(cancellationToken).ConfigureAwait(false);
            return confirmed(snapshot) ? null : mismatch;
        }
        catch (BootStoreException ex)
        {
            return "the store could not be read back: " + ex.Message;
        }
    }

    /// <summary>An error text for a failed bcdedit run; <c>null</c> when it succeeded.</summary>
    private static string? Describe(string what, ProcessResult result)
    {
        if (!result.Started)
        {
            return $"{what}: bcdedit.exe could not be started: {result.StartError}";
        }

        if (result.TimedOut)
        {
            return $"{what}: bcdedit.exe timed out";
        }

        if (result.ExitCode == 0)
        {
            return null;
        }

        string text = (result.StandardError + " " + result.StandardOutput).Trim();
        if (text.Length > 300)
        {
            text = text[..300];
        }

        return $"{what} failed (exit {result.ExitCode}): {text}";
    }
}
