using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Protection;

/// <summary>
/// Checks for the folders the agent writes security-relevant files into (the maintenance state, the command journal, the engine staging
/// folder). Whatever sits at such a path may have been put there by a standard user, who can create folders under <c>C:\ProgramData</c>,
/// so the agent never follows a link (a junction or a symbolic link) on the way to one.
/// </summary>
internal static partial class SafeFolder
{
    /// <summary>
    /// Creates <paramref name="directory"/> when it is missing and refuses it when it, or one of the <paramref name="levels"/> folders up the path
    /// (the folder itself counts as the first), is a link. An <see cref="IOException"/> says why.
    /// </summary>
    public static void EnsureNoLinks(string directory, int levels) => EnsureNoLinks(directory, levels, allowedLink: null);

    /// <summary>
    /// Same, except that a link for which <paramref name="allowedLink"/> answers <c>true</c> is let through. Only the callers that keep their
    /// folder below the agent state directory pass one (<see cref="TrustedStateLink.Allows"/>): the protection engine itself makes that
    /// directory a junction on a protected PC, and nothing else may be a link. <c>null</c> = no link is accepted.
    /// </summary>
    public static void EnsureNoLinks(string directory, int levels, Func<DirectoryInfo, bool>? allowedLink)
    {
        DirectoryInfo? current = new(directory);
        for (int i = 0; i < levels && current is not null; i++, current = current.Parent)
        {
            if (IsLink(current) && allowedLink?.Invoke(current) != true)
            {
                // When the policy is TrustedStateLink, say which of its conditions failed, so that a refusal on a real PC explains itself.
                string why = allowedLink?.Target is TrustedStateLink policy && policy.Refusal(current) is { } reason ? $" ({reason})" : string.Empty;
                throw new IOException($"'{current.FullName}' is a link: the agent does not keep security-relevant files behind a link{why}.");
            }
        }

        Directory.CreateDirectory(directory); // only after the path is known to be free of links, so that nothing is created behind a planted one
    }

    /// <summary>True for a junction, a symbolic link or any other reparse point.</summary>
    public static bool IsLink(FileSystemInfo entry) =>
        entry.Exists && (entry.Attributes.HasFlag(FileAttributes.ReparsePoint) || entry.LinkTarget is not null);

    /// <summary>True when the name is what the agent itself gives its per-run folders: 32 lower-case hexadecimal characters (a GUID without dashes).</summary>
    public static bool IsAgentFolderName(string name) => AgentFolderName().IsMatch(name);

    [GeneratedRegex("^[0-9a-f]{32}$", RegexOptions.CultureInvariant)]
    private static partial Regex AgentFolderName();
}
