using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// The engine's and the agent's state directories live on the HOST volume (<c>\DMSNative\persist\freeze\...</c>, <c>\persist\agent\...</c>) behind
/// directory junctions created in the baseline, so a restore never reverts them. Same idea as the native provider's state space
/// (<see cref="StateSpaceManager"/>), but the target is a host-volume path (preferably a volume GUID path, so a changed drive letter does not
/// break the junction), not an attached VHDX. The real directory operations are <see cref="IStateDirectoryOps"/>.
/// </summary>
public sealed class VhdxStateLinks
{
    private readonly IStateDirectoryOps _directories;
    private readonly string _engineRoot;
    private readonly string _agentStateDirectory;

    public VhdxStateLinks(IStateDirectoryOps directories, string engineRoot, string agentStateDirectory)
    {
        _directories = directories;
        _engineRoot = engineRoot;
        _agentStateDirectory = agentStateDirectory;
    }

    /// <summary>The directory pairs for a persist root (<c>&lt;host&gt;\DMSNative\persist</c>).</summary>
    public IReadOnlyList<StateLink> Links(string persistRoot) =>
    [
        new(Path.Combine(_engineRoot, "state"), Path.Combine(persistRoot, "freeze", "state"), "engine"),
        new(Path.Combine(_engineRoot, "events"), Path.Combine(persistRoot, "freeze", "events"), "engine"),
        new(Path.Combine(_engineRoot, "logs"), Path.Combine(persistRoot, "freeze", "logs"), "engine"),
        new(Path.Combine(_engineRoot, "secrets"), Path.Combine(persistRoot, "freeze", "secrets"), "engine"),
        new(_agentStateDirectory, Path.Combine(persistRoot, "agent", "state"), "agent"),
    ];

    /// <summary>True when the link is a junction whose target ends in the expected host-volume path (the drive letter or volume prefix is ignored).</summary>
    public bool IsDurable(StateLink link)
    {
        if (!_directories.IsJunction(link.Link, out string? target) || target is null)
        {
            return false;
        }

        // A junction whose target does not resolve (a volume GUID that is not this system's) is not durable.
        return Normalize(target).EndsWith(Tail(link.Target), StringComparison.OrdinalIgnoreCase) && _directories.DirectoryExists(link.Link);
    }

    /// <summary>Links that are not junctions into the persist folder yet.</summary>
    public IReadOnlyList<StateLink> NotDurable(string persistRoot) => Links(persistRoot).Where(l => !IsDurable(l)).ToList();

    /// <summary>The link paths that are durable (the provider reports them as <c>DurablePathsCurrent</c>).</summary>
    public IReadOnlyList<string> DurablePaths(string persistRoot) => Links(persistRoot).Where(IsDurable).Select(l => l.Link).ToList();

    /// <summary>
    /// Makes every directory a junction into the persist folder: copies the content, renames the original aside, creates the junction. Only in a
    /// session whose writes persist (thawed or the baseline). A directory that cannot be renamed because a file inside is open stays as it is and is
    /// reported (the service's bootstrap runs this before anything opens a file). Returns the problems; empty = all durable.
    /// </summary>
    public async Task<IReadOnlyList<string>> EnsureAsync(string persistRoot, CancellationToken cancellationToken)
    {
        var problems = new List<string>();
        foreach (StateLink link in Links(persistRoot))
        {
            if (IsDurable(link))
            {
                continue;
            }

            try
            {
                _directories.CreateDirectory(link.Target);
                if (_directories.IsJunction(link.Link, out _))
                {
                    _directories.RemoveJunction(link.Link); // a junction to somewhere else
                }
                else if (_directories.DirectoryExists(link.Link))
                {
                    _directories.SyncTree(link.Link, link.Target);
                    _directories.Rename(link.Link, link.Link + ".dmsmigrated");
                }
                else
                {
                    string? parent = Path.GetDirectoryName(link.Link);
                    if (parent is not null)
                    {
                        _directories.CreateDirectory(parent);
                    }
                }

                string? error = await _directories.CreateJunctionAsync(link.Link, link.Target, cancellationToken).ConfigureAwait(false);
                if (error is not null)
                {
                    RestoreAside(link);
                    problems.Add($"{link.Link}: {error}");
                    continue;
                }

                if (!IsDurable(link))
                {
                    problems.Add($"{link.Link}: the junction could not be read back");
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                RestoreAside(link);
                problems.Add($"{link.Link}: {ex.Message} (a file inside is open; the service bootstrap switches it before the engine starts)");
            }
        }

        return problems;
    }

    private void RestoreAside(StateLink link)
    {
        try
        {
            string aside = link.Link + ".dmsmigrated";
            if (!_directories.DirectoryExists(link.Link) && _directories.DirectoryExists(aside))
            {
                _directories.Rename(aside, link.Link);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Nothing more can be done here; the next EnsureAsync reports the same state.
        }
    }

    private static string Normalize(string path) => path.Replace('/', '\\').TrimEnd('\\');

    private static string Tail(string target)
    {
        string normalized = Normalize(target);
        int i = normalized.IndexOf(@"\" + VhdxPaths.RootName + @"\", StringComparison.OrdinalIgnoreCase);
        return i >= 0 ? normalized[i..] : normalized;
    }
}
