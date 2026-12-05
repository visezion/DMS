using System.Text.Json;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Lockdown;

/// <summary>One policy as listed by <c>CiTool --list-policies</c> (or reconstructed from the policy folder on builds without CiTool).</summary>
public sealed record ActivePolicyInfo(
    string PolicyId,
    string BasePolicyId,
    string Name,
    string Version,
    bool IsSystemPolicy,
    bool IsSigned,
    bool IsEnforced,
    bool IsAuthorized,
    bool HasFileOnDisk,
    string Source);

/// <summary>How a policy is put on this Windows build.</summary>
public enum AppControlDeployMethod
{
    /// <summary>Windows 11 22H2 (build 22621) and later: inbox <c>CiTool --update-policy</c>, no restart.</summary>
    CiTool,

    /// <summary>Windows 10 1903 (18362) to Windows 11 21H2: copy <c>{GUID}.cip</c> to <c>CiPolicies\Active</c>, then refresh through WMI; a restart only if the refresh is refused.</summary>
    FilePlacement,

    /// <summary>Older than Windows 10 1903: no multiple-policy format. DMS does not deploy there.</summary>
    Unsupported,
}

public static class AppControlPlatformRules
{
    public const int Windows10_1903 = 18362;
    public const int Windows11_22H2 = 22621;

    public static AppControlDeployMethod ChooseMethod(int buildNumber)
        => buildNumber >= Windows11_22H2 ? AppControlDeployMethod.CiTool
            : buildNumber >= Windows10_1903 ? AppControlDeployMethod.FilePlacement
            : AppControlDeployMethod.Unsupported;

    /// <summary>Whether <c>ConvertFrom-CIPolicy</c> is expected: the ConfigCI cmdlets are not on Home (policies still work on Home when supplied as a binary).</summary>
    public static bool CompilerExpected(string editionId)
        => !editionId.StartsWith("Core", StringComparison.OrdinalIgnoreCase);
}

public static class CiToolOutputParser
{
    /// <summary>Parses <c>CiTool --list-policies -json</c> (<c>{"Policies":[...]}</c>) or, when the text is not JSON, the plain "Policy ID: ..." blocks.</summary>
    public static IReadOnlyList<ActivePolicyInfo> Parse(string output)
    {
        if (string.IsNullOrWhiteSpace(output))
        {
            return [];
        }

        string trimmed = output.Trim();
        int brace = trimmed.IndexOf('{');
        if (brace >= 0)
        {
            try
            {
                return ParseJson(trimmed[brace..]);
            }
            catch (JsonException)
            {
                // Falls through to the text format.
            }
        }

        return ParseText(trimmed);
    }

    private static IReadOnlyList<ActivePolicyInfo> ParseJson(string json)
    {
        using JsonDocument doc = JsonDocument.Parse(json);
        JsonElement list = doc.RootElement.ValueKind == JsonValueKind.Array
            ? doc.RootElement
            : doc.RootElement.TryGetProperty("Policies", out var p) ? p : default;
        var result = new List<ActivePolicyInfo>();
        if (list.ValueKind != JsonValueKind.Array)
        {
            return result;
        }

        foreach (JsonElement item in list.EnumerateArray())
        {
            if (item.ValueKind != JsonValueKind.Object)
            {
                continue;
            }

            string id = NormalizeId(Str(item, "PolicyID", "PolicyId", "Policy ID"));
            if (id.Length == 0)
            {
                continue;
            }

            result.Add(new ActivePolicyInfo(
                id,
                NormalizeId(Str(item, "BasePolicyID", "BasePolicyId", "Base Policy ID")),
                Clip(Str(item, "FriendlyName", "Friendly Name")),
                Clip(Str(item, "VersionString", "Version")),
                Bool(item, "IsSystemPolicy", "Platform Policy"),
                Bool(item, "IsSignedPolicy", "IsSigned", "Policy is Signed"),
                Bool(item, "IsEnforced", "IsCurrentlyEnforced", "Is Currently Enforced"),
                Bool(item, "IsAuthorized", "Is Authorized"),
                Bool(item, "IsOnDisk", "HasFileOnDisk", "Has File on Disk"),
                "citool"));
            if (result.Count >= 64)
            {
                break;
            }
        }

        return result;
    }

    private static readonly Regex LineRegex = new(@"^\s*(?<key>[A-Za-z][A-Za-z ]*?)\s*:\s*(?<value>.*?)\s*$", RegexOptions.Compiled);

    private static IReadOnlyList<ActivePolicyInfo> ParseText(string text)
    {
        var result = new List<ActivePolicyInfo>();
        Dictionary<string, string>? current = null;
        foreach (string line in text.Split('\n'))
        {
            Match m = LineRegex.Match(line.TrimEnd('\r'));
            if (!m.Success)
            {
                continue;
            }

            string key = m.Groups["key"].Value.Trim();
            string value = m.Groups["value"].Value;
            if (string.Equals(key, "Policy ID", StringComparison.OrdinalIgnoreCase))
            {
                if (current is not null)
                {
                    Add(result, current);
                }

                current = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            }

            current?.TryAdd(key, value);
        }

        if (current is not null)
        {
            Add(result, current);
        }

        return result.Take(64).ToList();
    }

    private static void Add(List<ActivePolicyInfo> result, Dictionary<string, string> d)
    {
        string id = NormalizeId(d.GetValueOrDefault("Policy ID") ?? string.Empty);
        if (id.Length == 0)
        {
            return;
        }

        result.Add(new ActivePolicyInfo(
            id,
            NormalizeId(d.GetValueOrDefault("Base Policy ID") ?? string.Empty),
            Clip(d.GetValueOrDefault("Friendly Name") ?? string.Empty),
            Clip(d.GetValueOrDefault("Version") ?? string.Empty),
            Truthy(d.GetValueOrDefault("Platform Policy")),
            Truthy(d.GetValueOrDefault("Policy is Signed")),
            Truthy(d.GetValueOrDefault("Is Currently Enforced")),
            Truthy(d.GetValueOrDefault("Is Authorized")),
            Truthy(d.GetValueOrDefault("Has File on Disk")),
            "citool"));
    }

    public static string NormalizeId(string id) => id.Trim().Trim('{', '}').ToLowerInvariant();

    private static bool Truthy(string? value) => string.Equals(value?.Trim(), "true", StringComparison.OrdinalIgnoreCase);

    private static string Str(JsonElement e, params string[] names)
    {
        foreach (string n in names)
        {
            if (e.TryGetProperty(n, out var v))
            {
                return v.ValueKind == JsonValueKind.String ? v.GetString() ?? string.Empty : v.ToString();
            }
        }

        return string.Empty;
    }

    /// <summary>CiTool prints booleans as JSON booleans or as the strings "True"/"False" (Microsoft's own sample compares with the string "True").</summary>
    private static bool Bool(JsonElement e, params string[] names)
    {
        foreach (string n in names)
        {
            if (e.TryGetProperty(n, out var v))
            {
                return v.ValueKind == JsonValueKind.True || (v.ValueKind == JsonValueKind.String && Truthy(v.GetString()));
            }
        }

        return false;
    }

    private static string Clip(string text) => text.Length <= 120 ? text : text[..120];
}
