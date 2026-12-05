using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Lockdown;

/// <summary>Policy mode of the App Control policy. <c>Audit</c> logs 3076 "would block" events and blocks nothing.</summary>
public enum AppControlMode
{
    Audit,
    Enforce,
}

/// <summary>An allow-by-hash rule. The hash is the Authenticode SHA-256 ("SHA256 Hash" field of event 3076), not the flat file hash.</summary>
public sealed record AppControlHashRule(string Name, string Sha256);

/// <summary>Human approval that the server attaches to an <c>enforce</c> request.</summary>
public sealed record AppControlApproval(string ApprovalId, string ApprovedBy, string ApproverType, DateTimeOffset ApprovedAtUtc);

/// <summary>Parsed <c>config</c> of the <c>app_control</c> rule (contract: docs/strategy/APP_CONTROL_LOCKDOWN.md).</summary>
public sealed class AppControlConfig
{
    /// <summary>The single-policy-format GUID used by the Microsoft sample files. A DMS policy must use the multiple-policy format, so it is never allowed.</summary>
    public static readonly Guid SinglePolicyFormatId = new("A244370E-44C9-4C06-B551-F6016E563076");

    public static readonly Guid DefaultBasePolicyId = new("6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01");
    public static readonly Guid DefaultSupplementalPolicyId = new("6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac02");

    public const int MaxXmlBytes = 2 * 1024 * 1024;
    public const int DefaultMinAuditHours = 72;
    public const int MinAuditHoursFloor = 1;
    public const int MinAuditHoursCeiling = 720;

    public AppControlMode Mode { get; init; } = AppControlMode.Audit;
    public string PolicyName { get; init; } = "DMS App Control";
    public Guid PolicyId { get; init; } = DefaultBasePolicyId;
    public Guid SupplementalPolicyId { get; init; } = DefaultSupplementalPolicyId;

    /// <summary>Incremented by the server whenever the content changes. Becomes the second part of <c>VersionEx</c>.</summary>
    public int Revision { get; init; } = 1;

    /// <summary><c>template</c> (DMS generated) or <c>custom</c> (admin supplied XML or binary).</summary>
    public string Source { get; init; } = "template";

    /// <summary><c>allow_microsoft</c> or <c>default_windows</c>: the inbox sample the DMS template is derived from.</summary>
    public string BaseTemplate { get; init; } = "allow_microsoft";

    /// <summary>Extra path rules for the DMS components (default: the DMS Agent and DMS Freeze program folders).</summary>
    public IReadOnlyList<string> DmsPaths { get; init; } = [];

    /// <summary>Organisation allow rules (go into the supplemental policy).</summary>
    public IReadOnlyList<string> AllowPaths { get; init; } = [];

    public IReadOnlyList<AppControlHashRule> AllowHashes { get; init; } = [];

    public bool IncludeDefaultDeny { get; init; } = true;
    public IReadOnlyList<string> DenyExtraFileNames { get; init; } = [];
    public IReadOnlyList<string> DenyExclude { get; init; } = [];

    /// <summary>Optional deny groups: <c>dotnet_host</c>, <c>tamper_tools</c>.</summary>
    public IReadOnlyList<string> DenyGroups { get; init; } = [];

    public string? CustomXmlBase64 { get; init; }
    public string? CustomSha256 { get; init; }
    public string? SupplementalXmlBase64 { get; init; }

    public int MinAuditHours { get; init; } = DefaultMinAuditHours;
    public bool AdvancedBootMenu { get; init; } = true;
    public AppControlApproval? Approval { get; init; }

    /// <summary>The exact JSON text of the rule config (kept for the kill switch, which rebuilds the policy in audit mode).</summary>
    public string RawJson { get; init; } = "{}";

    public bool IsCustom => string.Equals(Source, "custom", StringComparison.OrdinalIgnoreCase);

    /// <summary>Fingerprint of everything that decides what the BASE policy contains (not the mode, the approval or the supplemental rules).</summary>
    public string BaseFingerprint()
    {
        var sb = new StringBuilder();
        sb.Append("v1|").Append(Source.ToLowerInvariant()).Append('|').Append(BaseTemplate.ToLowerInvariant()).Append('|').Append(PolicyId).Append('|').Append(PolicyName);
        sb.Append("|dp:").Append(string.Join(';', DmsPaths.Select(p => p.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|deny:").Append(IncludeDefaultDeny);
        sb.Append("|x:").Append(string.Join(';', DenyExtraFileNames.Select(p => p.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|e:").Append(string.Join(';', DenyExclude.Select(p => p.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|g:").Append(string.Join(';', DenyGroups.Select(p => p.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|c:").Append(CustomXmlBase64 is null ? "" : Sha(CustomXmlBase64));
        sb.Append("|boot:").Append(AdvancedBootMenu);
        return Sha(sb.ToString());
    }

    /// <summary>Fingerprint of the organisation allow rules (the supplemental policy).</summary>
    public string SupplementalFingerprint()
    {
        if (!HasSupplemental)
        {
            return "none";
        }

        var sb = new StringBuilder();
        sb.Append("s1|").Append(SupplementalPolicyId);
        sb.Append("|p:").Append(string.Join(';', AllowPaths.Select(p => p.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|h:").Append(string.Join(';', AllowHashes.Select(h => h.Sha256.ToLowerInvariant()).OrderBy(x => x, StringComparer.Ordinal)));
        sb.Append("|x:").Append(SupplementalXmlBase64 is null ? "" : Sha(SupplementalXmlBase64));
        return Sha(sb.ToString());
    }

    public bool HasSupplemental => AllowPaths.Count > 0 || AllowHashes.Count > 0 || !string.IsNullOrEmpty(SupplementalXmlBase64);

    private static string Sha(string text) => Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(text))).ToLowerInvariant();

    private static readonly Regex Sha256Pattern = new("^[0-9a-fA-F]{64}$", RegexOptions.Compiled);

    /// <summary>Parses and validates a rule config. Returns <c>null</c> and an error code/message when it is not acceptable.</summary>
    public static AppControlConfig? TryParse(JsonElement config, out string error)
    {
        error = string.Empty;
        if (config.ValueKind != JsonValueKind.Object)
        {
            error = "invalid_config: config must be an object";
            return null;
        }

        string raw = config.GetRawText();
        AppControlMode mode;
        string modeText = GetString(config, "mode") ?? "audit";
        if (string.Equals(modeText, "audit", StringComparison.OrdinalIgnoreCase)) mode = AppControlMode.Audit;
        else if (string.Equals(modeText, "enforce", StringComparison.OrdinalIgnoreCase)) mode = AppControlMode.Enforce;
        else
        {
            error = $"invalid_config: mode must be audit or enforce (got '{Trim(modeText)}')";
            return null;
        }

        string source = (GetString(config, "source") ?? "template").ToLowerInvariant();
        if (source is not ("template" or "custom"))
        {
            error = "invalid_config: source must be template or custom";
            return null;
        }

        string baseTemplate = (GetString(config, "base_template") ?? "allow_microsoft").ToLowerInvariant();
        if (baseTemplate is not ("allow_microsoft" or "default_windows"))
        {
            error = "invalid_config: base_template must be allow_microsoft or default_windows";
            return null;
        }

        Guid policyId = DefaultBasePolicyId;
        if (GetString(config, "policy_id") is { } pid && !TryGuid(pid, out policyId))
        {
            error = "invalid_config: policy_id is not a GUID";
            return null;
        }

        Guid suppId = DefaultSupplementalPolicyId;
        if (GetString(config, "supplemental_policy_id") is { } sid && !TryGuid(sid, out suppId))
        {
            error = "invalid_config: supplemental_policy_id is not a GUID";
            return null;
        }

        if (policyId == SinglePolicyFormatId || suppId == SinglePolicyFormatId || policyId == suppId)
        {
            error = "invalid_config: policy ids must be distinct and must not be the single-policy-format GUID";
            return null;
        }

        int revision = 1;
        if (config.TryGetProperty("revision", out var rev))
        {
            if (rev.ValueKind != JsonValueKind.Number || !rev.TryGetInt32(out revision) || revision < 1 || revision > 65535)
            {
                error = "invalid_config: revision must be an integer from 1 to 65535";
                return null;
            }
        }

        int minAudit = DefaultMinAuditHours;
        if (config.TryGetProperty("min_audit_hours", out var mah))
        {
            if (mah.ValueKind != JsonValueKind.Number || !mah.TryGetInt32(out minAudit))
            {
                error = "invalid_config: min_audit_hours must be an integer";
                return null;
            }

            minAudit = Math.Clamp(minAudit, MinAuditHoursFloor, MinAuditHoursCeiling);
        }

        var allowHashes = new List<AppControlHashRule>();
        if (config.TryGetProperty("allow_hashes", out var hashes) && hashes.ValueKind == JsonValueKind.Array)
        {
            foreach (var h in hashes.EnumerateArray())
            {
                string? sha = GetString(h, "sha256");
                if (sha is null || !Sha256Pattern.IsMatch(sha))
                {
                    error = "invalid_config: allow_hashes[].sha256 must be 64 hex characters (Authenticode SHA-256)";
                    return null;
                }

                string name = Trim(GetString(h, "name") ?? "approved file");
                allowHashes.Add(new AppControlHashRule(name, sha.ToUpperInvariant()));
            }
        }

        if (allowHashes.Count > 2000)
        {
            error = "invalid_config: too many allow_hashes (max 2000)";
            return null;
        }

        string? customXml = GetString(config, "custom_xml_base64");
        string? customSha = GetString(config, "custom_sha256");
        string? suppXml = GetString(config, "supplemental_xml_base64");
        if (source == "custom")
        {
            if (string.IsNullOrEmpty(customXml))
            {
                error = "invalid_config: custom source needs custom_xml_base64 (a pre-compiled binary is not accepted: it could not be deployed in audit mode first)";
                return null;
            }

            string payload = customXml;
            if (customSha is null || !Sha256Pattern.IsMatch(customSha))
            {
                error = "invalid_config: custom source needs custom_sha256 (SHA-256 of the decoded bytes)";
                return null;
            }

            if (!TryDecode(payload, out byte[] bytes))
            {
                error = "invalid_config: custom payload is not valid base64";
                return null;
            }

            if (bytes.Length > MaxXmlBytes)
            {
                error = "invalid_config: custom payload is too large";
                return null;
            }

            if (!string.Equals(Convert.ToHexString(SHA256.HashData(bytes)), customSha, StringComparison.OrdinalIgnoreCase))
            {
                error = "invalid_config: custom_sha256 does not match the payload";
                return null;
            }
        }

        if (suppXml is not null && (!TryDecode(suppXml, out byte[] sb) || sb.Length > MaxXmlBytes))
        {
            error = "invalid_config: supplemental_xml_base64 is not valid base64 or too large";
            return null;
        }

        AppControlApproval? approval = null;
        if (config.TryGetProperty("approval", out var ap) && ap.ValueKind == JsonValueKind.Object)
        {
            string? approvalId = GetString(ap, "approval_id");
            string? by = GetString(ap, "approved_by");
            string? type = GetString(ap, "approver_type");
            string? at = GetString(ap, "approved_at_utc");
            if (!string.IsNullOrWhiteSpace(approvalId) && !string.IsNullOrWhiteSpace(by) && !string.IsNullOrWhiteSpace(type)
                && DateTimeOffset.TryParse(at, System.Globalization.CultureInfo.InvariantCulture, System.Globalization.DateTimeStyles.AssumeUniversal | System.Globalization.DateTimeStyles.AdjustToUniversal, out var when))
            {
                approval = new AppControlApproval(Trim(approvalId), Trim(by), type.Trim().ToLowerInvariant(), when);
            }
        }

        var cfg = new AppControlConfig
        {
            Mode = mode,
            PolicyName = Trim(GetString(config, "policy_name") ?? "DMS App Control"),
            PolicyId = policyId,
            SupplementalPolicyId = suppId,
            Revision = revision,
            Source = source,
            BaseTemplate = baseTemplate,
            DmsPaths = Strings(config, "dms_paths"),
            AllowPaths = Strings(config, "allow_paths"),
            AllowHashes = allowHashes,
            IncludeDefaultDeny = !config.TryGetProperty("include_default_deny", out var idd) || idd.ValueKind != JsonValueKind.False,
            DenyExtraFileNames = Strings(config, "deny_file_names"),
            DenyExclude = Strings(config, "deny_exclude"),
            DenyGroups = Strings(config, "deny_groups"),
            CustomXmlBase64 = customXml,
            CustomSha256 = customSha,
            SupplementalXmlBase64 = suppXml,
            MinAuditHours = minAudit,
            AdvancedBootMenu = !config.TryGetProperty("advanced_boot_menu", out var abm) || abm.ValueKind != JsonValueKind.False,
            Approval = approval,
            RawJson = raw,
        };

        string? problem = AppControlPolicyBuilder.ValidateRules(cfg);
        if (problem is not null)
        {
            error = "invalid_config: " + problem;
            return null;
        }

        return cfg;
    }

    private static string? GetString(JsonElement e, string name)
        => e.ValueKind == JsonValueKind.Object && e.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;

    private static List<string> Strings(JsonElement e, string name)
    {
        var list = new List<string>();
        if (e.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.Array)
        {
            foreach (var item in v.EnumerateArray())
            {
                if (item.ValueKind == JsonValueKind.String && !string.IsNullOrWhiteSpace(item.GetString()))
                {
                    list.Add(item.GetString()!.Trim());
                }
            }
        }

        return list;
    }

    private static bool TryGuid(string text, out Guid guid) => Guid.TryParse(text.Trim().Trim('{', '}'), out guid);

    private static bool TryDecode(string text, out byte[] bytes)
    {
        try
        {
            bytes = Convert.FromBase64String(text);
            return true;
        }
        catch (FormatException)
        {
            bytes = [];
            return false;
        }
    }

    private static string Trim(string text) => text.Length <= 120 ? text : text[..120];
}
