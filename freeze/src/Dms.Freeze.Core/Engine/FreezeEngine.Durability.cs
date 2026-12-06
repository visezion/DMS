using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // Durability of the engine's own data (contract amendments C-2 / C-5)
    // ------------------------------------------------------------------------------------------------------------

    private IReadOnlyList<string> EngineDirectories() =>
        _planner.EngineRequired(_deps.Layout).Select(e => e.Path).ToList();

    /// <summary>
    /// Whether the engine's directories are effectively excluded in the CURRENT session. With no active provider there is no write
    /// filter that could revert anything, so the data is trivially durable.
    /// </summary>
    private async Task<StateDurabilityResult> CheckDurabilityAsync(bool refresh, CancellationToken cancellationToken)
    {
        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(_state), cancellationToken).ConfigureAwait(false);
        if (selection.Active is null)
        {
            return new StateDurabilityResult(true, Array.Empty<string>(), "no write filter provider is active, nothing can revert the engine's data");
        }

        ProviderState? state = refresh
            ? await ReadFreshAsync(selection.Active, VolumesToRead(_state.Configuration), cancellationToken).ConfigureAwait(false)
            : await GetCachedProviderStateAsync(selection.Active, refresh: false, cancellationToken).ConfigureAwait(false);
        return StateDurability.Evaluate(state, EngineDirectories());
    }

    /// <summary>
    /// The report error for a data directory set that is not durable: critical, code <c>state_not_durable</c>. A confirmed problem is an
    /// error; "could not be confirmed" while the filter is active is reported as a warning.
    /// </summary>
    private static ReportError? DurabilityError(StateDurabilityResult durability, ProviderState? state)
    {
        if (durability.Durable == false)
        {
            return new ReportError
            {
                Code = ErrorCodes.StateNotDurable,
                Message = durability.Detail + ". Engine state could revert at the next restart; the exclusions are queued for the next boot.",
                Severity = EventSeverity.Critical,
            };
        }

        if (durability.Durable is null && state is { Outcome: not ProbeOutcome.Failed, FilterCurrent: true })
        {
            return new ReportError
            {
                Code = ErrorCodes.StateNotDurable,
                Message = durability.Detail + ".",
                Severity = EventSeverity.Warning,
            };
        }

        return null;
    }

    /// <summary>
    /// Refuses to continue unless the engine's data is confirmed durable. Used before a single-use recovery code is spent: if the
    /// record of "this code was used" (or the lockout counter) could revert at the next restart, the code could be replayed.
    /// The missing exclusions are queued for the next boot before the refusal is returned.
    /// </summary>
    private async Task RequireDurableStateAsync(EngineState working, CancellationToken cancellationToken)
    {
        StateDurabilityResult durability = await CheckDurabilityAsync(refresh: true, cancellationToken).ConfigureAwait(false);
        if (durability.Durable == true)
        {
            return;
        }

        if (durability.Durable == false)
        {
            await QueueEngineExclusionsAsync(working, cancellationToken).ConfigureAwait(false);
        }

        throw new FreezeException(ErrorCodes.StateConflict,
            "Recovery codes cannot be redeemed right now: " + durability.Detail
            + ". A used code or the lockout counter could be reverted by the next restart and the code replayed. "
            + (durability.Durable == false ? "The exclusions have been queued; restart the device and try again." : "Try again when the write filter state can be read."),
            new Dictionary<string, object?> { ["not_excluded"] = durability.NotExcluded.ToArray(), ["durable"] = durability.Durable });
    }

    /// <summary>
    /// Adds the engine's directories to the provider's NEXT session exclusion list when they are missing from it (creating the
    /// directories first: Microsoft requires an excluded folder to exist). Only adds; never removes anything. Returns true when
    /// something was added.
    /// </summary>
    private async Task<bool> QueueEngineExclusionsAsync(EngineState working, CancellationToken cancellationToken)
    {
        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(working), cancellationToken).ConfigureAwait(false);
        if (selection.Active is null || !selection.Active.SupportsExclusions)
        {
            // A provider without exclusions (native) never protects the engine's volume, so there is nothing to queue.
            return false;
        }

        IReadOnlyList<ExclusionEntry> required = _planner.EngineRequired(_deps.Layout);
        foreach (ExclusionEntry entry in required)
        {
            try
            {
                if (!_deps.FileSystem.DirectoryExists(entry.Path))
                {
                    _deps.FileSystem.CreateDirectory(entry.Path);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                Emit("provider_error", EventSeverity.Critical, new Dictionary<string, object?>
                {
                    ["message"] = $"cannot create the engine directory '{entry.Path}': {ex.Message}",
                });
                return false;
            }
        }

        var drives = VolumesToRead(working.Configuration)
            .Concat(required.Select(r => r.Path[..2].ToUpperInvariant()))
            .Distinct(StringComparer.OrdinalIgnoreCase)
            .ToList();
        ProviderState before = await ReadFreshAsync(selection.Active, drives, cancellationToken).ConfigureAwait(false);
        if (before.Outcome == ProbeOutcome.Failed)
        {
            return false;
        }

        var missing = required.Where(r => !ProviderStateAnalysis.ContainsPath(before.Exclusions.FilesNext, r.Path)).ToList();
        if (missing.Count == 0)
        {
            return false;
        }

        ProviderOpResult added = await selection.Active.AddExclusionsAsync(missing, cancellationToken).ConfigureAwait(false);
        if (!added.Success)
        {
            Emit("provider_error", EventSeverity.Critical, new Dictionary<string, object?>
            {
                ["message"] = "the engine directories could not be added to the exclusion list: " + added.Message,
            });
            return false;
        }

        ProviderState after = await ReadFreshAsync(selection.Active, drives, cancellationToken).ConfigureAwait(false);
        bool confirmed = after.Outcome != ProbeOutcome.Failed
            && required.All(r => ProviderStateAnalysis.ContainsPath(after.Exclusions.FilesNext, r.Path));
        foreach (ExclusionEntry entry in required)
        {
            if (!working.ManagedFileExclusions.Contains(entry.Path, StringComparer.OrdinalIgnoreCase))
            {
                working.ManagedFileExclusions.Add(entry.Path);
            }
        }

        Emit(confirmed ? "engine_exclusions_queued" : "provider_error",
            confirmed ? EventSeverity.Warning : EventSeverity.Critical,
            new Dictionary<string, object?>
            {
                ["directories"] = missing.Select(m => m.Path).ToArray(),
                ["note"] = confirmed
                    ? "the exclusions take effect at the next restart; until then engine data is kept durable by committing it"
                    : "the exclusions could not be confirmed by readback",
            });
        return confirmed;
    }
}
