using System.IO.Pipes;
using System.Security.AccessControl;
using System.Security.Principal;

namespace Dms.Identity.LogonService.Pipe;

public static class PipeSecurityFactory
{
    public const string PipeName = "DmsLogon.v1";

    /// <summary>
    /// The descriptor of the production pipe: one allow ACE, SYSTEM with full control, inheritance protected. No Administrators, no Users, no
    /// Everyone, no ANONYMOUS and no NETWORK (so remote clients cannot connect either). LogonUI runs as SYSTEM.
    /// </summary>
    public static PipeSecurity CreateSystemOnly()
    {
        var security = new PipeSecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        security.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), PipeAccessRights.FullControl, AccessControlType.Allow));
        return security;
    }

    /// <summary>For in-process tests only: the current user instead of SYSTEM (a non-elevated test cannot be SYSTEM).</summary>
    public static PipeSecurity CreateCurrentUserOnly()
    {
        var security = new PipeSecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        security.AddAccessRule(new PipeAccessRule(WindowsIdentity.GetCurrent().User!, PipeAccessRights.FullControl, AccessControlType.Allow));
        return security;
    }
}
