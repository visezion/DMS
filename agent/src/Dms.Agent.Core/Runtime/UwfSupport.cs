using Dms.Freeze.Core.Providers.Uwf;
using Microsoft.Win32;

namespace Dms.Agent.Core.Runtime;

/// <summary>
/// Whether the Unified Write Filter can be used on this computer. The old check was "this is Windows", which is wrong for Pro and Pro
/// Education. The decision is the engine's own exact <c>EditionID</c> allowlist (<see cref="UwfEditionPolicy"/>: Enterprise,
/// EnterpriseN, Education, EducationN, IoTEnterprise, IoTEnterpriseS, EnterpriseS, EnterpriseSN; exact match, never a substring), so the
/// agent and the engine cannot disagree.
/// </summary>
internal static class UwfSupport
{
    /// <summary>True only for a Windows computer whose <c>EditionID</c> is on the allowlist. An unknown edition is not supported.</summary>
    public static bool IsSupported(string? editionId, bool isWindows) => isWindows && UwfEditionPolicy.IsSupported(editionId);

    /// <summary>The registry <c>EditionID</c> (64-bit view), or <c>null</c> when it cannot be read.</summary>
    public static string? ReadEditionId()
    {
        if (!OperatingSystem.IsWindows())
        {
            return null;
        }

        try
        {
            using RegistryKey baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
            using RegistryKey? key = baseKey.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion");
            return key?.GetValue("EditionID") as string;
        }
        catch (Exception)
        {
            return null;
        }
    }

    /// <summary>
    /// The initial runtime-diagnostics entries about UWF. All legacy keys keep their names (the backend reads them); the edition that
    /// decided <c>uwf_supported</c> is added as <c>uwf_edition_id</c>.
    /// </summary>
    public static Dictionary<string, object?> NewDiagnostics(string? editionId, bool isWindows) => new()
    {
        ["uwf_supported"] = IsSupported(editionId, isWindows),
        ["uwf_edition_id"] = editionId,
        ["uwf_feature_enabled"] = false,
        ["uwf_tool_available"] = false,
        ["uwf_filter_enabled"] = null,
        ["uwf_filter_next_enabled"] = null,
        ["uwf_volume_c_protected"] = null,
        ["uwf_volume_c_next_protected"] = null,
    };
}
