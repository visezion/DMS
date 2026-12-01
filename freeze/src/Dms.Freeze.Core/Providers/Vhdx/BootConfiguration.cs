using System.Text.RegularExpressions;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>What a BCD entry is, decided from its identifier and elements (never from its localized section title).</summary>
public enum BootEntryKind
{
    /// <summary>A Windows boot loader (has an <c>osdevice</c> element): the entries the vhdx provider points at a VHDX.</summary>
    OsLoader,

    /// <summary>The Windows boot manager (<c>{9dea862c-5cdd-4e70-acc1-f32b344d4795}</c>): holds <c>default</c>, <c>displayorder</c>, <c>bootsequence</c>, <c>timeout</c>.</summary>
    BootManager,

    /// <summary>Anything else (resume applications, firmware entries, memory tester, device options).</summary>
    Other,
}

/// <summary>
/// A <c>vhd=[X:]\path</c> device value (the BCD "VHD" device form). <see cref="Drive"/> is the drive letter with its colon as BCD records it
/// (<c>C:</c>), <see cref="Path"/> starts with a backslash. <see cref="Options"/> keeps whatever follows the path
/// (<c>locate=custom:12000002</c>) so a read followed by a write does not lose it.
/// </summary>
public sealed record VhdReference(string Drive, string Path, string? Options = null)
{
    private static readonly Regex Pattern = new(@"^vhd=\[(?<drive>[^\]]+)\](?<path>.*?)(?:,(?<opts>[A-Za-z][A-Za-z0-9_]*=.*))?$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);

    /// <summary>Parses <c>vhd=[C:]\dir\base.vhdx</c> (optionally followed by <c>,locate=...</c>); <c>null</c> when the value is not a VHD device.</summary>
    public static VhdReference? TryParse(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        Match match = Pattern.Match(value.Trim());
        if (!match.Success || match.Groups["path"].Length == 0)
        {
            return null;
        }

        return new VhdReference(match.Groups["drive"].Value, match.Groups["path"].Value, match.Groups["opts"].Success ? match.Groups["opts"].Value : null);
    }

    /// <summary>The value bcdedit takes: <c>vhd=[C:]\dir\base.vhdx</c> (plus the options, if any).</summary>
    public string ToBcdValue() => $"vhd=[{Drive}]{Path}" + (Options is null ? string.Empty : "," + Options);

    /// <summary>True when both name the same file (drive and path compared ignoring case; options are not part of the identity).</summary>
    public bool SameFileAs(VhdReference? other) =>
        other is not null
        && string.Equals(Drive, other.Drive, StringComparison.OrdinalIgnoreCase)
        && string.Equals(Path, other.Path, StringComparison.OrdinalIgnoreCase);
}

/// <summary>One BCD object. <see cref="Elements"/> keeps every parsed element (name lowercased, values in order) for what the typed members do not cover.</summary>
public sealed record BootEntry(string Id, BootEntryKind Kind, string? Description, string? Device, string? OsDevice, string? Path,
    IReadOnlyDictionary<string, IReadOnlyList<string>> Elements)
{
    public VhdReference? DeviceVhd => VhdReference.TryParse(Device);

    public VhdReference? OsDeviceVhd => VhdReference.TryParse(OsDevice);
}

/// <summary>The boot manager's list elements. <c>null</c> = not present in the store.</summary>
public sealed record BootManagerState(string? DefaultId, IReadOnlyList<string> DisplayOrder, IReadOnlyList<string> BootSequence, int? TimeoutSeconds);

/// <summary>A BCD read: every entry, the boot manager state, and the identifier of the entry the machine is running (<c>{current}</c>).</summary>
public sealed record BootStoreSnapshot(IReadOnlyList<BootEntry> Entries, BootManagerState Manager, string? CurrentId)
{
    public IEnumerable<BootEntry> OsLoaders => Entries.Where(e => e.Kind == BootEntryKind.OsLoader);

    public BootEntry? Find(string id) => Entries.FirstOrDefault(e => BcdIds.Equal(e.Id, id));
}

/// <summary>Result of a copy: the new identifier, or an error text.</summary>
public sealed record BootCopyResult(string? NewId, string? Error)
{
    public bool Ok => Error is null && NewId is not null;
}

/// <summary>Identifier helpers.</summary>
public static class BcdIds
{
    /// <summary>The well-known <c>{bootmgr}</c> identifier.</summary>
    public const string BootManager = "{9dea862c-5cdd-4e70-acc1-f32b344d4795}";

    public static bool Equal(string? a, string? b) => string.Equals(a, b, StringComparison.OrdinalIgnoreCase);

    private static readonly Regex Guid = new(@"^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$", RegexOptions.CultureInvariant);

    /// <summary>True for a braced GUID (what <c>bcdedit /enum /v</c> prints for every object).</summary>
    public static bool IsGuid(string? id) => id is not null && Guid.IsMatch(id);
}

/// <summary>
/// The boot configuration data store the vhdx provider drives: OS loader entries, their <c>device</c>/<c>osdevice</c> (a VHD), the boot manager's
/// <c>default</c> and one-shot <c>bootsequence</c>. Every mutating call returns an error text (<c>null</c> = success) and has already READ THE
/// VALUE BACK; a store that cannot confirm what it wrote reports an error, never success (the engine's readback rule). The real implementation is
/// <see cref="BcdEditBootConfigurationStore"/>; tests and the provider's unit tests use <c>FakeBootConfigurationStore</c>.
/// </summary>
public interface IBootConfigurationStore
{
    /// <summary>Reads the whole store. Throws <see cref="BootStoreException"/> when it cannot be read or understood (never an empty snapshot for a failed read).</summary>
    Task<BootStoreSnapshot> ReadAsync(CancellationToken cancellationToken);

    /// <summary>Copies an entry (<c>bcdedit /copy</c>) under a new identifier with the given description. The new entry is NOT added to the display order by the caller's wish alone: bcdedit adds it.</summary>
    Task<BootCopyResult> CopyEntryAsync(string sourceId, string description, CancellationToken cancellationToken);

    /// <summary>Deletes an entry. Refuses the boot manager. Succeeds when the entry is already gone.</summary>
    Task<string?> DeleteEntryAsync(string id, CancellationToken cancellationToken);

    /// <summary>Sets both <c>device</c> and <c>osdevice</c> of an OS loader to the VHD, then reads both back.</summary>
    Task<string?> SetVhdDeviceAsync(string id, VhdReference vhd, CancellationToken cancellationToken);

    Task<string?> SetDescriptionAsync(string id, string description, CancellationToken cancellationToken);

    /// <summary>Makes the entry the boot manager's <c>default</c>.</summary>
    Task<string?> SetDefaultAsync(string id, CancellationToken cancellationToken);

    /// <summary>Sets the one-shot <c>bootsequence</c> (the entries are tried once, in order, at the next boot; the manager clears it afterwards).</summary>
    Task<string?> SetBootSequenceAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken);

    /// <summary>Removes the <c>bootsequence</c> value. Succeeds when there was none.</summary>
    Task<string?> ClearBootSequenceAsync(CancellationToken cancellationToken);

    /// <summary>Replaces the boot manager's <c>displayorder</c> (the entries shown in the boot menu; the others stay in the store and can still be booted with a bootsequence), read back.</summary>
    Task<string?> SetDisplayOrderAsync(IReadOnlyList<string> ids, CancellationToken cancellationToken);

    /// <summary>Sets the boot menu timeout in seconds (<c>bcdedit /timeout</c>), read back.</summary>
    Task<string?> SetTimeoutAsync(int seconds, CancellationToken cancellationToken);
}

/// <summary>The store could not be read or its output could not be understood.</summary>
public sealed class BootStoreException : Exception
{
    public BootStoreException(string message)
        : base(message)
    {
    }
}

/// <summary>
/// The ONE way the boot manager's <c>default</c> is changed (engine 0.5.2). With <c>timeout 0</c> and a <c>default</c> that is not in <c>displayorder</c>, Windows Boot Manager boots the first
/// <c>displayorder</c> entry instead (lab: a refreeze looped because an older engine in the transition session set the default but not the display order). So the default is never changed
/// alone: every write leaves the default in the display order. Sequence: (1) the display order is widened to hold the current default, the new default and the old order, (2) the default is
/// set, (3) the display order is set to <paramref name="finalOrder"/> (the new default first). A crash between the writes leaves a bootable configuration.
/// </summary>
public static class BootDefaultOrder
{
    /// <summary>Sets <paramref name="newDefault"/> and the final display order. Returns an error text, or <c>null</c>. Nothing is written when nothing differs.</summary>
    public static async Task<string?> SetAsync(IBootConfigurationStore bcd, BootManagerState current, string newDefault, IReadOnlyList<string> finalOrder, CancellationToken cancellationToken)
    {
        var final = new List<string>(finalOrder);
        if (!final.Any(id => BcdIds.Equal(id, newDefault)))
        {
            final.Insert(0, newDefault);
        }

        var widened = new List<string>(current.DisplayOrder);
        foreach (string id in new[] { current.DefaultId, newDefault }.Where(id => id is not null).Cast<string>())
        {
            if (!widened.Any(w => BcdIds.Equal(w, id)))
            {
                widened.Add(id);
            }
        }

        bool defaultChanges = !BcdIds.Equal(current.DefaultId, newDefault);
        if (!defaultChanges)
        {
            // the default stays: the final order holds it, one write (or none)
            return Same(current.DisplayOrder, final) ? null : await bcd.SetDisplayOrderAsync(final, cancellationToken).ConfigureAwait(false);
        }

        if (!Same(current.DisplayOrder, widened) && await bcd.SetDisplayOrderAsync(widened, cancellationToken).ConfigureAwait(false) is { } widenError)
        {
            return widenError;
        }

        if (await bcd.SetDefaultAsync(newDefault, cancellationToken).ConfigureAwait(false) is { } defaultError)
        {
            return defaultError;
        }

        return Same(widened, final) ? null : await bcd.SetDisplayOrderAsync(final, cancellationToken).ConfigureAwait(false);
    }

    private static bool Same(IReadOnlyList<string> a, IReadOnlyList<string> b) => a.Count == b.Count && a.Zip(b).All(p => BcdIds.Equal(p.First, p.Second));

    /// <summary>True when the default is missing from a non-empty display order (the boot manager then boots the first entry of the order).</summary>
    public static bool DefaultOutsideOrder(BootManagerState manager) =>
        manager.DefaultId is not null && manager.DisplayOrder.Count > 0 && !manager.DisplayOrder.Any(id => BcdIds.Equal(id, manager.DefaultId));
}
