namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>
/// Which Windows editions may use the Unified Write Filter, decided by an explicit <c>EditionID</c> allowlist.
/// <para>
/// Microsoft documents UWF as supported on Windows Enterprise, Education and IoT Enterprise and NOT on Home or Pro
/// (Microsoft Learn: "Unified Write Filter (UWF) feature", Requirements table; "UnifiedWriteFilter CSP", edition column:
/// Pro no; Enterprise, Education, IoT Enterprise / IoT Enterprise LTSC yes). The previous implementation used a substring
/// match on the product name, which wrongly accepted editions such as "Pro Education". The registry <c>EditionID</c> values
/// below are the identifiers of exactly those documented editions (and their N / LTSC variants). The mapping from the
/// documented family names to <c>EditionID</c> strings is an inference: Microsoft does not publish the identifiers next to
/// the table. Anything not listed (Pro, ProfessionalEducation, ProfessionalWorkstation, Core, ServerRdsh, subscription
/// IoT variants, unknown future values) is reported unavailable: availability claims fail closed.
/// </para>
/// </summary>
public static class UwfEditionPolicy
{
    /// <summary>Registry EditionID values that map to a documented UWF-capable edition.</summary>
    public static readonly IReadOnlySet<string> SupportedEditionIds = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "Enterprise",
        "EnterpriseN",
        "EnterpriseS",
        "EnterpriseSN",
        "Education",
        "EducationN",
        "IoTEnterprise",
        "IoTEnterpriseS",
    };

    /// <summary>Exact (not substring) match against the allowlist. <c>null</c>/blank is never supported.</summary>
    public static bool IsSupported(string? editionId) =>
        !string.IsNullOrWhiteSpace(editionId) && SupportedEditionIds.Contains(editionId.Trim());
}
