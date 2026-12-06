using System.Text.Json;

namespace Dms.Agent.Core.Policies;

/// <summary>
/// Which DMS policy wins when two policies on this device set the same registry value differently. Every apply_policy command carries
/// the policy's priority (<c>policy_priority</c>, 0-1000, default <see cref="Default"/>; the server sends it). The highest priority
/// wins; the losing rules are left alone (neither applied by their job nor repaired by the drift monitor). When the policies with the
/// highest priority disagree among themselves there is no winner: the value is reported as a conflict and never repaired.
/// </summary>
public static class PolicyPrecedence
{
    public const int Default = 50;
    public const int Max = 1000;

    /// <summary>One stored or arriving policy: its version id, priority and rules.</summary>
    public sealed record Entry(string VersionId, int Priority, JsonElement Rules);

    /// <summary>The result of comparing all policies of the device.</summary>
    public sealed class Resolution
    {
        private readonly Dictionary<(string VersionId, string Key), Entry> _overridden;

        internal Resolution(ISet<string> conflicting, Dictionary<(string VersionId, string Key), Entry> overridden)
        {
            Conflicting = conflicting;
            _overridden = overridden;
        }

        /// <summary>Registry targets the highest-priority policies disagree on.</summary>
        public ISet<string> Conflicting { get; }

        /// <summary>The policy that wins over <paramref name="versionId"/> on <paramref name="key"/>, if any.</summary>
        public Entry? WinnerOver(string versionId, string key)
            => _overridden.TryGetValue((versionId.ToLowerInvariant(), key), out Entry? winner) ? winner : null;
    }

    /// <summary>The priority in an apply_policy payload; a missing or invalid value is <see cref="Default"/>.</summary>
    public static int PriorityOf(IReadOnlyDictionary<string, object?> payload)
    {
        if (!payload.TryGetValue("policy_priority", out object? raw) || raw is null)
        {
            return Default;
        }

        int? value = raw switch
        {
            int i => i,
            long l => (int)Math.Clamp(l, int.MinValue, int.MaxValue),
            JsonElement { ValueKind: JsonValueKind.Number } e when e.TryGetInt32(out int n) => n,
            string s when int.TryParse(s, out int n) => n,
            _ => null,
        };

        return value is null ? Default : Math.Clamp(value.Value, 0, Max);
    }

    public static Resolution Resolve(IEnumerable<Entry> entries)
    {
        var byTarget = new Dictionary<string, List<(Entry Entry, string Value)>>(StringComparer.Ordinal);
        foreach (Entry entry in entries)
        {
            if (entry.Rules.ValueKind != JsonValueKind.Array)
            {
                continue;
            }

            foreach (JsonElement rule in entry.Rules.EnumerateArray())
            {
                if (RegistryTarget(rule) is { } target)
                {
                    if (!byTarget.TryGetValue(target.Key, out var list))
                    {
                        byTarget[target.Key] = list = [];
                    }

                    list.Add((entry, target.Value));
                }
            }
        }

        var conflicting = new HashSet<string>(StringComparer.Ordinal);
        var overridden = new Dictionary<(string, string), Entry>();
        foreach (var (key, wanted) in byTarget)
        {
            if (wanted.Select(w => w.Value).Distinct(StringComparer.OrdinalIgnoreCase).Count() < 2)
            {
                continue;
            }

            int top = wanted.Max(w => w.Entry.Priority);
            var leaders = wanted.Where(w => w.Entry.Priority == top).ToList();
            if (leaders.Select(w => w.Value).Distinct(StringComparer.OrdinalIgnoreCase).Count() > 1)
            {
                conflicting.Add(key);
                continue;
            }

            Entry winner = leaders.OrderBy(w => w.Entry.VersionId, StringComparer.Ordinal).First().Entry;
            foreach (var (entry, value) in wanted)
            {
                if (!string.Equals(value, leaders[0].Value, StringComparison.OrdinalIgnoreCase))
                {
                    overridden[(entry.VersionId.ToLowerInvariant(), key)] = winner;
                }
            }
        }

        return new Resolution(conflicting, overridden);
    }

    /// <summary>An enforced registry rule's target ("HKLM\key|name", lower case) and wanted state ("present:value" or "absent").</summary>
    public static (string Key, string Value)? RegistryTarget(JsonElement rule)
    {
        if (rule.ValueKind != JsonValueKind.Object
            || !rule.TryGetProperty("type", out JsonElement type) || !string.Equals(type.GetString(), "registry", StringComparison.OrdinalIgnoreCase)
            || (rule.TryGetProperty("enforce", out JsonElement enforce) && enforce.ValueKind == JsonValueKind.False)
            || !rule.TryGetProperty("config", out JsonElement config) || config.ValueKind != JsonValueKind.Object)
        {
            return null;
        }

        string path = config.TryGetProperty("path", out JsonElement p) ? (p.GetString() ?? string.Empty) : string.Empty;
        string name = config.TryGetProperty("name", out JsonElement n) ? (n.GetString() ?? string.Empty) : string.Empty;
        if (path.Length == 0 || name.Length == 0)
        {
            return null;
        }

        path = path.Replace('/', '\\').Trim().TrimEnd('\\')
            .Replace("HKEY_LOCAL_MACHINE\\", "HKLM\\", StringComparison.OrdinalIgnoreCase)
            .Replace("HKEY_CURRENT_USER\\", "HKCU\\", StringComparison.OrdinalIgnoreCase);
        bool absent = config.TryGetProperty("ensure", out JsonElement e) && string.Equals(e.GetString(), "absent", StringComparison.OrdinalIgnoreCase);
        string value = absent ? "absent" : "present:" + (config.TryGetProperty("value", out JsonElement v) ? v.ToString() : string.Empty);

        return ((path + "|" + name).ToLowerInvariant(), value);
    }

    /// <summary>The rules array of an apply_policy payload, or false.</summary>
    public static bool TryRules(IReadOnlyDictionary<string, object?> payload, out JsonElement rules)
    {
        rules = default;
        if (!payload.TryGetValue("rules", out object? raw) || raw is null)
        {
            return false;
        }

        rules = raw is JsonElement element ? element.Clone() : JsonSerializer.SerializeToElement(raw);
        return rules.ValueKind == JsonValueKind.Array;
    }
}
