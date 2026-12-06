using System.Text;
using System.Text.RegularExpressions;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Exclusions;

/// <summary>A canonical path split into segments. <c>Segments[0]</c> is the drive (<c>C:</c>) or hive (<c>HKLM</c>).</summary>
public sealed class NormalizedPath
{
    public NormalizedPath(IReadOnlyList<string> segments, bool isRegistry)
    {
        Segments = segments;
        IsRegistry = isRegistry;
    }

    public IReadOnlyList<string> Segments { get; }

    public bool IsRegistry { get; }

    /// <summary>Canonical text: <c>C:\Windows\Temp</c>, <c>C:\</c> for a root, <c>HKLM\SOFTWARE\X</c>.</summary>
    public string Text => IsRegistry
        ? string.Join('\\', Segments)
        : Segments.Count == 1 ? Segments[0] + "\\" : string.Join('\\', Segments);

    /// <summary>Volume relative form used by providers (<c>\Windows\Temp</c>); a root is <c>\</c>.</summary>
    public string VolumeRelative => IsRegistry || Segments.Count == 1 ? "\\" : "\\" + string.Join('\\', Segments.Skip(1));

    /// <summary>Case-insensitive identity used for de-duplication.</summary>
    public string Key => Text.ToUpperInvariant();

    public override string ToString() => Text;
}

/// <summary>
/// Turns user supplied exclusion paths into one canonical form so that every comparison (deny-list, duplicates,
/// readback) sees the same thing: case, separators, repeated or trailing separators, <c>.</c>/<c>..</c>, trailing dots
/// and spaces, namespace prefixes, environment variables, 8.3 short names, alternate data streams and junctions.
/// Anything that cannot be normalised with confidence is rejected (fail closed).
/// </summary>
public static partial class PathNormalizer
{
    private const int MaxPathLength = 1024;
    private const int MaxSegmentLength = 255;

    private static readonly Regex VariablePattern = new("%([^%\\\\]+)%", RegexOptions.CultureInvariant);

    // 8.3 short name: up to 8 chars, a tilde and digits, optional 3 char extension.
    private static readonly Regex ShortNamePattern = new(@"^[^\\~]{1,8}~[0-9]+(\.[^\\.]{0,3})?$", RegexOptions.CultureInvariant | RegexOptions.IgnoreCase);

    /// <summary>Normalises a file or directory path. Throws <see cref="FreezeException"/> (<c>invalid_request</c> / <c>exclusion_denied</c>).</summary>
    public static NormalizedPath NormalizeFile(string? raw, IPlatform platform, IFileSystem? fileSystem = null)
    {
        if (string.IsNullOrWhiteSpace(raw))
        {
            throw Invalid("path is empty");
        }

        string text = raw.Trim().Replace('/', '\\');

        // Namespace prefixes are stripped BEFORE the character check: the prefix legitimately contains a question mark.
        if (text.StartsWith(@"\\?\UNC\", StringComparison.OrdinalIgnoreCase) || text.StartsWith(@"\\.\UNC\", StringComparison.OrdinalIgnoreCase))
        {
            throw Invalid("network (UNC) paths cannot be excluded");
        }

        if (text.StartsWith(@"\\?\", StringComparison.Ordinal) || text.StartsWith(@"\\.\", StringComparison.Ordinal)
            || text.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            text = text[4..];
        }

        text = Prepare(text);
        text = ExpandVariables(text, platform);

        if (text.StartsWith(@"\\", StringComparison.Ordinal))
        {
            throw Invalid("network (UNC) paths cannot be excluded");
        }

        if (text.StartsWith('\\'))
        {
            throw Invalid("the path must start with a drive letter such as C:\\");
        }

        if (text.Length < 2 || !char.IsAsciiLetter(text[0]) || text[1] != ':')
        {
            throw Invalid("the path must start with a drive letter such as C:\\ (volume GUID and device paths are not supported)");
        }

        string drive = char.ToUpperInvariant(text[0]) + ":";
        string rest = text[2..];
        if (rest.Length > 0 && rest[0] != '\\')
        {
            throw Invalid("drive relative paths are not supported");
        }

        if (rest.Contains(':'))
        {
            throw Invalid("alternate data stream syntax is not allowed in exclusions");
        }

        var segments = new List<string> { drive };
        foreach (string segment in rest.Split('\\'))
        {
            if (segment.Length == 0 || segment == ".")
            {
                continue;
            }

            if (segment == "..")
            {
                if (segments.Count == 1)
                {
                    throw Invalid("the path escapes the volume root");
                }

                segments.RemoveAt(segments.Count - 1);
                continue;
            }

            string trimmed = segment.TrimEnd('.', ' ');
            if (trimmed.Length == 0)
            {
                throw Invalid($"invalid path segment '{segment}'");
            }

            if (trimmed.Length > MaxSegmentLength)
            {
                throw Invalid("a path segment is too long");
            }

            segments.Add(trimmed);
        }

        segments = ResolveShortNames(segments, fileSystem);

        if (fileSystem is not null && segments.Count > 1 && fileSystem.HasReparsePoint(string.Join('\\', segments)))
        {
            throw new FreezeException(ErrorCodes.ExclusionDenied,
                "the path crosses a junction, symbolic link or mount point, which cannot be verified against the deny-list");
        }

        return new NormalizedPath(segments, isRegistry: false);
    }

    /// <summary>Normalises a registry key path under HKLM. Other hives are denied.</summary>
    public static NormalizedPath NormalizeRegistry(string? raw)
    {
        string text = Prepare(raw);
        var parts = new List<string>(text.Split('\\'));
        while (parts.Count > 0 && parts[0].Length == 0)
        {
            parts.RemoveAt(0);
        }

        if (parts.Count > 0 && parts[0].Equals("Computer", StringComparison.OrdinalIgnoreCase))
        {
            parts.RemoveAt(0);
        }

        if (parts.Count == 0)
        {
            throw Invalid("registry path is empty");
        }

        string hive = parts[0].ToUpperInvariant();
        int consumed = 1;
        switch (hive)
        {
            case "HKLM":
            case "HKEY_LOCAL_MACHINE":
            case "MACHINE":
                break;
            case "REGISTRY":
                if (parts.Count > 1 && parts[1].Equals("MACHINE", StringComparison.OrdinalIgnoreCase))
                {
                    consumed = 2;
                    break;
                }

                throw new FreezeException(ErrorCodes.ExclusionDenied, "only keys under HKEY_LOCAL_MACHINE can be excluded");
            case "HKCU":
            case "HKEY_CURRENT_USER":
            case "HKU":
            case "HKEY_USERS":
            case "HKCR":
            case "HKEY_CLASSES_ROOT":
            case "HKCC":
            case "HKEY_CURRENT_CONFIG":
                throw new FreezeException(ErrorCodes.ExclusionDenied, "only keys under HKEY_LOCAL_MACHINE can be excluded");
            default:
                throw Invalid($"unknown registry hive '{parts[0]}'");
        }

        var segments = new List<string> { "HKLM" };
        for (int i = consumed; i < parts.Count; i++)
        {
            string part = parts[i];
            if (part.Length == 0)
            {
                // A trailing separator is tolerated; an empty segment in the middle is not.
                if (i == parts.Count - 1)
                {
                    continue;
                }

                throw Invalid("registry path contains an empty segment");
            }

            if (part is "." or "..")
            {
                throw Invalid("registry path contains a relative segment");
            }

            if (part.Length > MaxSegmentLength)
            {
                throw Invalid("a registry path segment is too long");
            }

            segments.Add(part);
        }

        return new NormalizedPath(segments, isRegistry: true);
    }

    /// <summary>
    /// Comparison segments for the registry deny-list: <c>ControlSet00N</c> is the same hive as <c>CurrentControlSet</c> and the
    /// 32-bit view (<c>WOW6432Node</c>) of SOFTWARE is the same set of autorun keys.
    /// </summary>
    internal static string[] RegistryComparisonSegments(NormalizedPath path)
    {
        var result = new List<string>(path.Segments.Count);
        for (int i = 0; i < path.Segments.Count; i++)
        {
            string segment = path.Segments[i];
            if (i == 2 && path.Segments[1].Equals("SYSTEM", StringComparison.OrdinalIgnoreCase)
                && ControlSetPattern().IsMatch(segment))
            {
                segment = "CurrentControlSet";
            }

            if (i >= 2 && path.Segments[1].Equals("SOFTWARE", StringComparison.OrdinalIgnoreCase)
                && segment.Equals("WOW6432Node", StringComparison.OrdinalIgnoreCase))
            {
                continue;
            }

            result.Add(segment);
        }

        return result.ToArray();
    }

    private static string Prepare(string? raw)
    {
        if (string.IsNullOrWhiteSpace(raw))
        {
            throw Invalid("path is empty");
        }

        string text = raw.Trim();
        if (text.Length > MaxPathLength)
        {
            throw Invalid("path is too long");
        }

        foreach (char c in text)
        {
            if (c < 0x20 || c is '"' or '<' or '>' or '|' or '*' or '?')
            {
                throw Invalid("path contains characters that are not allowed");
            }
        }

        return text;
    }

    private static string ExpandVariables(string text, IPlatform platform)
    {
        if (!text.Contains('%'))
        {
            return text;
        }

        var result = new StringBuilder();
        int last = 0;
        foreach (Match match in VariablePattern.Matches(text))
        {
            result.Append(text, last, match.Index - last);
            string? value = platform.GetKnownVariable(match.Groups[1].Value);
            if (value is null)
            {
                throw Invalid($"unknown or disallowed variable %{match.Groups[1].Value}%");
            }

            result.Append(value.TrimEnd('\\'));
            last = match.Index + match.Length;
        }

        result.Append(text, last, text.Length - last);
        string expanded = result.ToString();
        if (expanded.Contains('%'))
        {
            throw Invalid("unbalanced % in path");
        }

        return expanded;
    }

    private static List<string> ResolveShortNames(List<string> segments, IFileSystem? fileSystem)
    {
        bool hasShortLooking = segments.Skip(1).Any(s => ShortNamePattern.IsMatch(s));
        if (!hasShortLooking)
        {
            return segments;
        }

        string joined = string.Join('\\', segments);
        string? resolved = fileSystem?.ResolveLongPath(joined);
        if (resolved is not null)
        {
            string[] parts = resolved.Replace('/', '\\').Split('\\', StringSplitOptions.RemoveEmptyEntries);
            if (parts.Length == segments.Count)
            {
                var candidate = new List<string>(parts) { [0] = segments[0] };
                bool stillShortLooking = candidate.Skip(1).Any(s => ShortNamePattern.IsMatch(s));

                // A name that still looks like 8.3 is accepted only when the full path exists, i.e. it is a genuine long name.
                bool exists = fileSystem!.DirectoryExists(resolved) || fileSystem.FileExists(resolved);
                if (!stillShortLooking || exists)
                {
                    return candidate;
                }
            }
        }

        throw Invalid("a path segment looks like an 8.3 short name that cannot be resolved; use the long path name");
    }

    private static FreezeException Invalid(string message) => new(ErrorCodes.InvalidRequest, message);

    [GeneratedRegex(@"^ControlSet\d{3}$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)]
    private static partial Regex ControlSetPattern();
}
