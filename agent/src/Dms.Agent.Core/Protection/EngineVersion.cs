using System.Globalization;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Protection;

/// <summary>A parsed engine version: <c>major.minor.patch</c>, an optional <c>-prerelease</c> and an optional <c>+build</c> suffix.</summary>
public sealed record ParsedEngineVersion(ulong Major, ulong Minor, ulong Patch, string[] PreRelease)
{
    public bool IsPreRelease => PreRelease.Length > 0;
}

/// <summary>
/// Version handling for engine releases. The server only offers versions shaped like <c>1.2.3</c> with an optional <c>-prerelease</c> or
/// <c>+build</c> suffix (the same shape this parser accepts), and the engine reports its own version the same way, usually with the source
/// commit as build metadata (<c>0.1.0+abc123</c>). Ordering follows semantic versioning: build metadata is ignored, and a pre-release
/// sorts before the release it leads up to.
/// </summary>
public static partial class EngineVersion
{
    [GeneratedRegex(@"^v?(?<major>\d+)\.(?<minor>\d+)\.(?<patch>\d+)(?:-(?<pre>[0-9A-Za-z.-]+))?(?:\+(?<build>[0-9A-Za-z.-]+))?$", RegexOptions.CultureInvariant)]
    private static partial Regex Pattern();

    /// <summary>True when <paramref name="text"/> has the shape of a release version (what the server sends in <c>protection_engine_install</c>).</summary>
    public static bool IsWellFormed(string? text) => TryParse(text, out _);

    public static bool TryParse(string? text, out ParsedEngineVersion version)
    {
        version = new ParsedEngineVersion(0, 0, 0, []);
        if (string.IsNullOrWhiteSpace(text) || text.Length > 64)
        {
            return false;
        }

        Match match = Pattern().Match(text.Trim());
        if (!match.Success
            || !ulong.TryParse(match.Groups["major"].Value, NumberStyles.None, CultureInfo.InvariantCulture, out ulong major)
            || !ulong.TryParse(match.Groups["minor"].Value, NumberStyles.None, CultureInfo.InvariantCulture, out ulong minor)
            || !ulong.TryParse(match.Groups["patch"].Value, NumberStyles.None, CultureInfo.InvariantCulture, out ulong patch))
        {
            return false;
        }

        string[] pre = match.Groups["pre"].Success ? match.Groups["pre"].Value.Split('.') : [];
        if (pre.Any(identifier => identifier.Length == 0))
        {
            return false;
        }

        version = new ParsedEngineVersion(major, minor, patch, pre);
        return true;
    }

    /// <summary>Negative when <paramref name="left"/> is the lower version, zero when they are the same, positive when it is the higher one.</summary>
    public static int Compare(ParsedEngineVersion left, ParsedEngineVersion right)
    {
        int result = left.Major.CompareTo(right.Major);
        if (result != 0)
        {
            return result;
        }

        result = left.Minor.CompareTo(right.Minor);
        if (result != 0)
        {
            return result;
        }

        result = left.Patch.CompareTo(right.Patch);
        if (result != 0)
        {
            return result;
        }

        // 1.0.0-rc.1 < 1.0.0
        if (left.IsPreRelease != right.IsPreRelease)
        {
            return left.IsPreRelease ? -1 : 1;
        }

        int shared = Math.Min(left.PreRelease.Length, right.PreRelease.Length);
        for (int i = 0; i < shared; i++)
        {
            result = CompareIdentifier(left.PreRelease[i], right.PreRelease[i]);
            if (result != 0)
            {
                return result;
            }
        }

        return left.PreRelease.Length.CompareTo(right.PreRelease.Length);
    }

    private static int CompareIdentifier(string left, string right)
    {
        bool leftNumeric = left.All(char.IsAsciiDigit);
        bool rightNumeric = right.All(char.IsAsciiDigit);
        if (leftNumeric && rightNumeric)
        {
            // Numeric identifiers compare as numbers (without overflowing on absurdly long ones).
            string l = left.TrimStart('0');
            string r = right.TrimStart('0');
            return l.Length != r.Length ? l.Length.CompareTo(r.Length) : string.CompareOrdinal(l, r);
        }

        if (leftNumeric != rightNumeric)
        {
            return leftNumeric ? -1 : 1; // numeric identifiers sort before alphanumeric ones
        }

        return string.CompareOrdinal(left, right);
    }
}
