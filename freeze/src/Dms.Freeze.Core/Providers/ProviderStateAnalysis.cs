using Dms.Freeze.Core.Exclusions;

namespace Dms.Freeze.Core.Providers;

/// <summary>Pure helpers over <see cref="ProviderState"/>. All logic is tri-state: unknown never becomes false.</summary>
public static class ProviderStateAnalysis
{
    /// <summary>Tri-state AND: false if either side is false, true only if both are true, otherwise unknown.</summary>
    public static bool? And(bool? left, bool? right)
    {
        if (left == false || right == false)
        {
            return false;
        }

        return left == true && right == true ? true : null;
    }

    /// <summary>Whether <paramref name="volume"/> is write-protected in the CURRENT session (filter on AND volume protected).</summary>
    public static bool? ProtectedCurrent(ProviderState state, string volume) =>
        And(state.FilterCurrent, state.FindVolume(volume)?.ProtectedCurrent);

    /// <summary>Whether <paramref name="volume"/> will be write-protected in the NEXT session.</summary>
    public static bool? ProtectedNext(ProviderState state, string volume) =>
        And(state.FilterNext, state.FindVolume(volume)?.ProtectedNext);

    /// <summary>
    /// True when the current session differs from the configured next session (or the provider reports a pending
    /// prerequisite). <c>false</c> only when every comparison was possible and equal; <c>null</c> when the answer is unknown.
    /// </summary>
    public static bool? RestartRequired(ProviderState state)
    {
        if (state.Outcome == ProbeOutcome.Failed)
        {
            return null;
        }

        if (state.RestartRequired == true)
        {
            return true;
        }

        bool unknown = false;

        bool Differs<T>(T? current, T? next) where T : struct
        {
            if (current is null || next is null)
            {
                unknown = true;
                return false;
            }

            return !current.Value.Equals(next.Value);
        }

        if (Differs(state.FilterCurrent, state.FilterNext))
        {
            return true;
        }

        foreach (VolumeProviderState volume in state.Volumes)
        {
            if (Differs(volume.ProtectedCurrent, volume.ProtectedNext))
            {
                return true;
            }
        }

        if (state.Overlay is { } overlay)
        {
            if (!overlay.IgnoreSizeInRestartCheck
                && (Differs(overlay.CurrentType, overlay.NextType) || Differs(overlay.CurrentMaxSizeMb, overlay.NextMaxSizeMb)))
            {
                return true;
            }
        }
        else
        {
            unknown = true;
        }

        if (state.Servicing is { } servicing)
        {
            if (Differs(servicing.Current, servicing.Next))
            {
                return true;
            }
        }

        ExclusionProviderState exclusions = state.Exclusions;
        if (SetsDiffer(exclusions.FilesCurrent, exclusions.FilesNext, ref unknown)
            || SetsDiffer(exclusions.RegistryCurrent, exclusions.RegistryNext, ref unknown)
            || Differs(exclusions.PersistDomainSecretCurrent, exclusions.PersistDomainSecretNext))
        {
            return true;
        }

        return unknown ? null : false;
    }

    private static bool SetsDiffer(IReadOnlyList<string>? current, IReadOnlyList<string>? next, ref bool unknown)
    {
        if (current is null || next is null)
        {
            unknown = true;
            return false;
        }

        var left = new HashSet<string>(current, StringComparer.OrdinalIgnoreCase);
        return !left.SetEquals(next);
    }

    /// <summary>
    /// Drive letters (<c>C:</c>) referenced by the state, upper-cased and ordered, for building report volume entries.
    /// </summary>
    public static IReadOnlyList<string> ListedVolumes(ProviderState state) =>
        state.Volumes.Select(v => v.Volume.ToUpperInvariant()).Distinct().OrderBy(v => v, StringComparer.Ordinal).ToList();

    /// <summary>Exclusion list comparison helper used by verification (case-insensitive, canonical forms).</summary>
    public static bool ContainsPath(IReadOnlyList<string>? list, string path) =>
        list is not null && list.Any(p => string.Equals(p, path, StringComparison.OrdinalIgnoreCase));
}
