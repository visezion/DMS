namespace Dms.Freeze.Core.Exclusions;

/// <summary>Case-insensitive containment test between a file path and a list of file exclusions (files or directories).</summary>
public static class ExclusionMatcher
{
    /// <summary>True when <paramref name="path"/> equals an exclusion or lies below an excluded directory.</summary>
    public static bool IsCovered(string path, IReadOnlyList<string>? exclusions)
    {
        if (exclusions is null || string.IsNullOrWhiteSpace(path))
        {
            return false;
        }

        string normalized = Trim(path);
        foreach (string exclusion in exclusions)
        {
            string e = Trim(exclusion);
            if (string.Equals(normalized, e, StringComparison.OrdinalIgnoreCase)
                || normalized.StartsWith(e + "\\", StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
        }

        return false;
    }

    private static string Trim(string path) => path.Replace('/', '\\').TrimEnd('\\');
}
