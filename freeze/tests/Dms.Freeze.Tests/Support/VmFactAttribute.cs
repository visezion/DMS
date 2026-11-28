using Xunit;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// A test that touches the REAL machine (read-only probes of the registry, WMI, PowerShell, DISM output parsing against the real
/// host, the real process runner). Skipped unless <c>DMS_FREEZE_VM_TESTS=1</c> is set, so a developer workstation is never touched by
/// an ordinary test run. Nothing marked with this attribute changes machine state; tests that did would belong on a disposable VM only.
/// </summary>
public sealed class VmFactAttribute : FactAttribute
{
    public const string Variable = "DMS_FREEZE_VM_TESTS";

    public VmFactAttribute()
    {
        if (Environment.GetEnvironmentVariable(Variable) != "1")
        {
            Skip = $"Touches the real machine (read-only). Set {Variable}=1 to run (preferably in a disposable VM).";
        }
    }
}
