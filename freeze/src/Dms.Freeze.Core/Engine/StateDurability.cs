using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

/// <summary>Whether the engine's own data survives a restart.</summary>
/// <param name="Durable"><c>true</c> confirmed durable, <c>false</c> confirmed NOT durable, <c>null</c> could not be confirmed.</param>
/// <param name="NotExcluded">Engine directories that are protected in the current session but not excluded in it.</param>
/// <param name="Detail">Human readable explanation.</param>
public sealed record StateDurabilityResult(bool? Durable, IReadOnlyList<string> NotExcluded, string Detail);

/// <summary>
/// Contract amendments C-2/C-5. The engine keeps its state, events, logs and secrets in four directories that are excluded from the
/// write filter. UWF exclusions only take effect at the NEXT restart, so on a device that is protected in the CURRENT session the
/// directories may not be excluded yet; anything the engine writes there (the recovery challenge and lockout records, the local
/// password lockout, the thaw counters) would then revert at the next restart, which makes single-use recovery codes replayable and
/// resets lockouts. The check reads the CURRENT-session exclusion list back from the provider and only calls the data durable when
/// that list covers every engine directory that lives on a volume protected in the current session.
/// </summary>
public static class StateDurability
{
    public static StateDurabilityResult Evaluate(ProviderState? state, IReadOnlyList<string> engineDirectories)
    {
        if (state is null || state.Outcome == ProbeOutcome.Failed)
        {
            return new StateDurabilityResult(null, Array.Empty<string>(), "the provider state could not be read, so durability cannot be confirmed");
        }

        if (state.FilterCurrent == false)
        {
            return new StateDurabilityResult(true, Array.Empty<string>(), "the write filter is off in the current session");
        }

        if (state.FilterCurrent is null)
        {
            return new StateDurabilityResult(null, Array.Empty<string>(), "the current session state of the write filter is unknown");
        }

        var missing = new List<string>();
        bool unknown = false;
        foreach (string directory in engineDirectories)
        {
            string drive = directory[..2].ToUpperInvariant();
            bool? protectedNow = state.FindVolume(drive)?.ProtectedCurrent;
            if (protectedNow == false)
            {
                continue; // the volume is not write-protected: writes persist
            }

            // A junction into the attached state space: the volume is frozen but this directory is not (the native provider's persistent area).
            if (state.DurablePathsCurrent.Any(p => string.Equals(p.TrimEnd('\\'), directory.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase)))
            {
                continue;
            }

            if (protectedNow is null || state.Exclusions.FilesCurrent is null)
            {
                unknown = true;
                continue;
            }

            if (!ExclusionMatcher.IsCovered(directory, state.Exclusions.FilesCurrent))
            {
                missing.Add(directory);
            }
        }

        if (missing.Count > 0)
        {
            return new StateDurabilityResult(false, missing,
                "the write filter is active in this session but these engine directories are not excluded in it: " + string.Join("; ", missing));
        }

        return unknown
            ? new StateDurabilityResult(null, Array.Empty<string>(), "the current session exclusion list could not be read, so durability cannot be confirmed")
            : new StateDurabilityResult(true, Array.Empty<string>(), "every engine directory is excluded in the current session or not write-protected");
    }
}
