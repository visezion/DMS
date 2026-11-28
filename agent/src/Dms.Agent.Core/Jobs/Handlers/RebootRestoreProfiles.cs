namespace Dms.Agent.Core.Jobs.Handlers;

/// <summary>
/// The built-in profiles of the <c>reboot_restore_mode</c> policy rule. <c>full_restore_fast</c> is the neutral name of the profile that
/// was first published under another, third-party-branded name; that name stays accepted as an alias so that policies stored before the
/// rename keep working, but nothing new uses it.
/// </summary>
public static class RebootRestoreProfiles
{
    public const string LabFast = "lab_fast";
    public const string FullRestoreFast = "full_restore_fast";
    public const string SchoolFast = "school_fast";

    /// <summary>The pre-rename name of <see cref="FullRestoreFast"/> (backward-compatible alias; the wire value is fixed by stored policies).</summary>
    public const string LegacyFullRestoreAlias = "deepfreeze_fast";

    /// <summary>The canonical profile name for a (lower-cased, trimmed) name: the alias maps to <see cref="FullRestoreFast"/>, everything else is unchanged.</summary>
    public static string Canonicalize(string profile) =>
        string.Equals(profile, LegacyFullRestoreAlias, StringComparison.OrdinalIgnoreCase) ? FullRestoreFast : profile;

    /// <summary>True for a canonical profile name the agent can generate a restore manifest for.</summary>
    public static bool IsSupported(string canonicalProfile) =>
        canonicalProfile is LabFast or FullRestoreFast or SchoolFast;
}
