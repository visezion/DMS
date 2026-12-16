using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text.RegularExpressions;
using Microsoft.Win32.SafeHandles;

namespace Dms.Agent.Core.Protection;

/// <summary>The owner and the access rules of one folder, reduced to what <see cref="TrustedStateLink"/> decides on.</summary>
/// <param name="OwnerSid">The owner's SID, or <c>null</c> when it could not be read.</param>
/// <param name="HasDacl"><c>false</c> for a folder without a DACL (everybody has full access).</param>
/// <param name="Allowed">The allow rules that apply to the folder itself (inherit-only rules are left out): the trustee's SID and the raw access mask.</param>
public sealed record StateAcl(string? OwnerSid, bool HasDacl, IReadOnlyList<StateAclEntry> Allowed);

/// <summary>One allow rule: who, and which rights (<c>FILE_*</c> and generic bits of the Win32 access mask).</summary>
public sealed record StateAclEntry(string Sid, int AccessMask);

/// <summary>What <see cref="TrustedStateLink"/> needs from the machine; tests pass their own.</summary>
public interface IStateLinkSystem
{
    /// <summary>The ACL of the folder, or <c>null</c> when it cannot be read. <paramref name="openLinkItself"/>: read the link's own ACL, do not follow it.</summary>
    StateAcl? ReadAcl(string path, bool openLinkItself);

    /// <summary>True when the drive root (for example <c>C:\</c>) is a local fixed disk.</summary>
    bool IsFixedDrive(string root);

    /// <summary>
    /// Replaces the link's OWN access rules (not its target's) with: SYSTEM and Administrators full control, Users read; protected from
    /// inheritance and with no inheritable entries. Returns false when that could not be done.
    /// </summary>
    bool LockLink(string path);
}

/// <summary>
/// The one link the agent accepts on the way to a security-relevant folder: the agent state directory (<c>C:\ProgramData\DMS\Agent\state</c>)
/// when the protection engine itself turned it into a junction into the host volume, so that the agent state survives the frozen restarts
/// (vhdx provider: <c>VhdxStateLinks</c>; native provider: its state space).
/// <para>
/// Why it is checked so hard: a standard user can create folders under <c>C:\ProgramData</c>, and a planted junction there would redirect the
/// agent's security-relevant writes (SYSTEM, signed command state, the command journal). So a link is accepted only when ALL of these hold,
/// and refused (<see cref="SafeFolder.EnsureNoLinks(string,int,Func{DirectoryInfo,bool})"/> throws) otherwise:
/// <list type="number">
/// <item>it is exactly the agent state directory, not another level (the folders above and below it must still not be links);</item>
/// <item>the active engine reports that directory, or a folder above it, as durable right now (<c>exclusions.durable_paths_current</c>); an
/// absent or unknown report means no;</item>
/// <item>the junction points at a local fixed disk (<c>X:\...</c> of a fixed drive, or a local volume GUID path <c>\\?\Volume{guid}\...</c>, which
/// is how the vhdx provider writes it), never at a network or device path, and the target is not a link itself;</item>
/// <item>the junction and the folder it resolves to are owned by SYSTEM, Administrators or TrustedInstaller, and no other trustee (a standard
/// user, Users, Everyone...) is granted a right to write, append, write attributes, delete, change the permissions or take ownership of
/// either. The junction counts as strictly as the target: write data and write attributes on the junction itself are what Windows checks to
/// re-aim or remove it (FSCTL_SET_REPARSE_POINT). The junction the engine makes inherits <c>C:\ProgramData</c>'s rule that lets Users write
/// data and attributes (found on TESTPC), so once everything else is verified (it is the state folder, the engine reports it durable, it
/// resolves to an admin-only local folder, an administrator owns it), the agent locks the junction's own rules to SYSTEM and Administrators
/// and checks again. A re-aim before that is caught by the target checks; after it, nobody but an administrator can re-aim it.</item>
/// </list>
/// </para>
/// </summary>
public sealed partial class TrustedStateLink
{
    private const string SystemSid = "S-1-5-18";
    private const string Administrators = "S-1-5-32-544";
    private const string TrustedInstaller = "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464";
    private const string CreatorOwner = "S-1-3-0";

    private const int WriteData = 0x2;
    private const int AppendData = 0x4;
    private const int WriteExtendedAttributes = 0x10;
    private const int DeleteChild = 0x40;
    private const int WriteAttributes = 0x100;
    private const int Delete = 0x10000;
    private const int WriteDac = 0x40000;
    private const int WriteOwner = 0x80000;
    private const int GenericAll = 0x10000000;
    private const int GenericWrite = 0x40000000;

    private const int TargetForbidden = WriteData | AppendData | WriteExtendedAttributes | DeleteChild | WriteAttributes | Delete | WriteDac | WriteOwner | GenericAll | GenericWrite;
    private const int LinkForbidden = TargetForbidden; // write data/attributes on the junction itself re-aim it, so nothing is let off for the link

    // The folders holding the link: removing or renaming its entry (delete child), deleting them, or changing their permissions/owner.
    private const int AncestorForbidden = DeleteChild | Delete | WriteDac | WriteOwner | GenericAll;

    // Both providers point the agent state junction at <their persist folder>\agent\state (VhdxStateLinks, StateSpace).
    private const string ExpectedTargetTail = @"\agent\state";

    private readonly string _stateDirectory;
    private readonly Func<IReadOnlyList<string>?> _durablePaths;
    private readonly IStateLinkSystem _system;

    /// <param name="agentStateDirectory">The agent state directory, the only link that can be accepted.</param>
    /// <param name="durablePaths">The engine's current <c>exclusions.durable_paths_current</c> from the latest report; <c>null</c> when unknown.</param>
    /// <param name="system">The machine; <c>null</c> = Windows.</param>
    public TrustedStateLink(string agentStateDirectory, Func<IReadOnlyList<string>?> durablePaths, IStateLinkSystem? system = null)
    {
        _stateDirectory = Normalize(agentStateDirectory);
        _durablePaths = durablePaths;
        _system = system ?? new WindowsStateLinkSystem();
    }

    /// <summary>True when this link (found on the path of a security-relevant folder) may stay. Never throws.</summary>
    public bool Allows(DirectoryInfo link) => Refusal(link) is null;

    /// <summary>
    /// Why this link may not stay, in plain words for the job result (no secrets: paths and the failed condition only); <c>null</c> when it may.
    /// Never throws.
    /// </summary>
    public string? Refusal(DirectoryInfo link)
    {
        try
        {
            if (!Normalize(link.FullName).Equals(_stateDirectory, StringComparison.OrdinalIgnoreCase))
            {
                return "only the agent state folder itself may be a link";
            }

            if (!ReportedDurable())
            {
                return "the protection engine does not report this folder as kept across restarts (durable_paths_current)";
            }

            if (AncestorRefusal(link) is { } ancestor)
            {
                return ancestor;
            }

            StateAcl? linkAcl = _system.ReadAcl(link.FullName, openLinkItself: true);
            if (linkAcl is null || !linkAcl.HasDacl || !IsTrustee(linkAcl.OwnerSid, includeCreatorOwner: false))
            {
                return "the link itself is not owned by SYSTEM or Administrators"; // a link someone else made is never adopted
            }

            if (!IsAdminOnly(linkAcl, LinkForbidden))
            {
                // An administrator owns it, it is the state folder and the engine reports it durable: the engine's junction with the rules it
                // inherited from C:\ProgramData (see above). Lock it FIRST and only then resolve and check its target: once locked nobody but an
                // administrator can re-aim it, so the target checked below is the one every later write goes to.
                if (!_system.LockLink(link.FullName) || !IsAdminOnly(_system.ReadAcl(link.FullName, openLinkItself: true), LinkForbidden))
                {
                    return "the link itself can be changed by someone other than SYSTEM or Administrators, and its permissions could not be locked";
                }
            }

            return TargetRefusal(link);
        }
        catch (Exception ex) when (ex is not OutOfMemoryException)
        {
            return $"the link could not be checked ({ex.GetType().Name})"; // anything that stops the check from being made is a refusal
        }
    }

    /// <summary>
    /// The folders that hold the link (<c>C:\ProgramData\DMS\Agent</c> and <c>C:\ProgramData\DMS</c>): not links, owned by an administrator, and
    /// nobody else may delete or rename their entries, delete them, or change their permissions or owner. Otherwise someone could swap the
    /// junction between the check and a write. Creating new entries (which C:\ProgramData lets Users do) cannot replace the existing link.
    /// </summary>
    private string? AncestorRefusal(DirectoryInfo link)
    {
        DirectoryInfo? folder = link.Parent;
        for (int i = 0; i < 2 && folder is not null; i++, folder = folder.Parent)
        {
            if (SafeFolder.IsLink(folder))
            {
                return $"'{folder.FullName}' is a link";
            }

            if (!IsAdminOnly(_system.ReadAcl(folder.FullName, openLinkItself: false), AncestorForbidden))
            {
                return $"'{folder.FullName}' is not owned by SYSTEM or Administrators, or others can delete its entries or change its permissions";
            }
        }

        return null;
    }

    private bool ReportedDurable()
    {
        IReadOnlyList<string>? reported = _durablePaths();
        return reported is not null && reported.Any(entry =>
        {
            string covered = Normalize(entry);
            return covered.Length > 0
                && (_stateDirectory.Equals(covered, StringComparison.OrdinalIgnoreCase) || _stateDirectory.StartsWith(covered + "\\", StringComparison.OrdinalIgnoreCase));
        });
    }

    private string? TargetRefusal(DirectoryInfo link)
    {
        link.Refresh();
        if (!SafeFolder.IsLink(link) || link.LinkTarget is not { Length: > 0 } rawTarget)
        {
            return "the link's target could not be read";
        }

        if (!TryLocalTarget(rawTarget, out string target, out string? driveRoot))
        {
            return $"the link points to '{rawTarget}', which is not a folder on a local disk";
        }

        if (!Normalize(target).EndsWith(ExpectedTargetTail, StringComparison.OrdinalIgnoreCase))
        {
            return $"the link points to '{target}', which is not the engine's agent state folder (it ends in agent\\state)";
        }

        if (driveRoot is not null && !_system.IsFixedDrive(driveRoot))
        {
            return $"the link points to drive {driveRoot}, which is not a fixed disk";
        }

        var targetInfo = new DirectoryInfo(target);
        if (!targetInfo.Exists || SafeFolder.IsLink(targetInfo))
        {
            return $"the link's target '{target}' is missing or is itself a link"; // not what the engine made
        }

        return IsAdminOnly(_system.ReadAcl(target, openLinkItself: false), TargetForbidden)
            ? null
            : $"the link's target '{target}' can be changed by someone other than SYSTEM or Administrators";
    }

    /// <summary>
    /// The local folder a junction target names: <c>X:\...</c> (with <paramref name="driveRoot"/> set so that the drive type can be checked) or a
    /// local volume GUID path (<c>\\?\Volume{guid}\...</c>, also as <c>\??\Volume{guid}\...</c>). UNC (<c>\\server\share</c>, <c>\\?\UNC\...</c>),
    /// relative paths and every other device path are refused.
    /// </summary>
    public static bool TryLocalTarget(string rawTarget, out string path, out string? driveRoot)
    {
        path = string.Empty;
        driveRoot = null;
        string text = rawTarget.Replace('/', '\\');
        if (text.StartsWith(@"\??\", StringComparison.Ordinal))
        {
            text = @"\\?\" + text[4..];
        }
        else if (text.StartsWith("Volume{", StringComparison.OrdinalIgnoreCase))
        {
            // DirectoryInfo.LinkTarget returns a junction's substitute name with its \??\ prefix cut off, so the junction the vhdx provider
            // makes (mklink /J to \\?\Volume{guid}\...) reads back as Volume{guid}\... (found on TESTPC). A junction target is always an absolute
            // NT path, so this bare form can only be that volume GUID path.
            text = @"\\?\" + text;
        }

        if (VolumeGuidPath().IsMatch(text))
        {
            path = text;
            return true;
        }

        // Plain drive path, also in the \\?\C:\ form; anything else that starts with \\ (UNC, \\?\UNC, \\.\device) is refused below.
        string plain = text.StartsWith(@"\\?\", StringComparison.Ordinal) ? text[4..] : text;
        if (DrivePath().IsMatch(plain))
        {
            path = plain;
            driveRoot = plain[..3];
            return true;
        }

        return false;
    }

    private static bool IsAdminOnly(StateAcl? acl, int forbidden)
    {
        if (acl is null || !acl.HasDacl || !IsTrustee(acl.OwnerSid, includeCreatorOwner: false))
        {
            return false;
        }

        return acl.Allowed.All(entry => IsTrustee(entry.Sid, includeCreatorOwner: true) || (entry.AccessMask & forbidden) == 0);
    }

    private static bool IsTrustee(string? sid, bool includeCreatorOwner) =>
        sid is SystemSid or Administrators or TrustedInstaller || (includeCreatorOwner && sid == CreatorOwner);

    private static string Normalize(string path) => path.Replace('/', '\\').TrimEnd('\\');

    [GeneratedRegex(@"^\\\\\?\\Volume\{[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\}\\.+$", RegexOptions.CultureInvariant)]
    private static partial Regex VolumeGuidPath();

    [GeneratedRegex(@"^[A-Za-z]:\\.+$", RegexOptions.CultureInvariant)]
    private static partial Regex DrivePath();
}

/// <summary>The real machine: security descriptors through the kernel (the link's own, not its target's) and the drive types.</summary>
public sealed class WindowsStateLinkSystem : IStateLinkSystem
{
    private const uint ReadControl = 0x20000;
    private const uint ShareAll = 7;
    private const uint OpenExisting = 3;
    private const uint BackupSemantics = 0x02000000;
    private const uint OpenReparsePoint = 0x00200000;
    private const uint OwnerAndDacl = 0x1 | 0x4; // OWNER_SECURITY_INFORMATION | DACL_SECURITY_INFORMATION
    private const byte InheritOnly = 0x08;
    private const uint WriteDacAccess = 0x40000;
    private const uint DaclInformation = 0x4; // DACL_SECURITY_INFORMATION

    // Protected (no inheritance from C:\ProgramData\DMS\Agent), no inheritable entries: SYSTEM and Administrators full control, Users read and
    // list (0x1200a9 = FILE_GENERIC_READ | FILE_EXECUTE). Nothing that writes data or attributes, deletes or changes permissions.
    private const string LockedLinkSddl = "D:PAI(A;;FA;;;SY)(A;;FA;;;BA)(A;;0x1200a9;;;BU)";

    public bool IsFixedDrive(string root)
    {
        try
        {
            return new DriveInfo(root).DriveType == DriveType.Fixed;
        }
        catch (Exception ex) when (ex is ArgumentException or IOException)
        {
            return false;
        }
    }

    public StateAcl? ReadAcl(string path, bool openLinkItself)
    {
        using SafeFileHandle handle = CreateFileW(
            path, ReadControl, ShareAll, IntPtr.Zero, OpenExisting, BackupSemantics | (openLinkItself ? OpenReparsePoint : 0), IntPtr.Zero);
        if (handle.IsInvalid)
        {
            return null;
        }

        GetKernelObjectSecurity(handle, OwnerAndDacl, IntPtr.Zero, 0, out uint needed);
        if (needed == 0 || needed > 1024 * 1024)
        {
            return null;
        }

        IntPtr buffer = Marshal.AllocHGlobal((int)needed);
        try
        {
            if (!GetKernelObjectSecurity(handle, OwnerAndDacl, buffer, needed, out _))
            {
                return null;
            }

            var bytes = new byte[needed];
            Marshal.Copy(buffer, bytes, 0, bytes.Length);
            var descriptor = new RawSecurityDescriptor(bytes, 0);
            var allowed = new List<StateAclEntry>();
            if (descriptor.DiscretionaryAcl is null)
            {
                return new StateAcl(descriptor.Owner?.Value, HasDacl: false, allowed);
            }

            foreach (GenericAce ace in descriptor.DiscretionaryAcl)
            {
                if (ace is QualifiedAce { AceQualifier: AceQualifier.AccessAllowed } qualified && ((byte)ace.AceFlags & InheritOnly) == 0)
                {
                    allowed.Add(new StateAclEntry(qualified.SecurityIdentifier.Value, qualified.AccessMask));
                }
            }

            return new StateAcl(descriptor.Owner?.Value, HasDacl: true, allowed);
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    public bool LockLink(string path)
    {
        // Opened with FILE_FLAG_OPEN_REPARSE_POINT, so the rules are set on the junction itself, never on its target. SetKernelObjectSecurity
        // does not propagate anything to children (SetSecurityInfo/SetNamedSecurityInfo would walk the target's tree through the link).
        using SafeFileHandle handle = CreateFileW(path, WriteDacAccess | ReadControl, ShareAll, IntPtr.Zero, OpenExisting, BackupSemantics | OpenReparsePoint, IntPtr.Zero);
        if (handle.IsInvalid)
        {
            return false;
        }

        var descriptor = new RawSecurityDescriptor(LockedLinkSddl);
        var bytes = new byte[descriptor.BinaryLength];
        descriptor.GetBinaryForm(bytes, 0);
        IntPtr buffer = Marshal.AllocHGlobal(bytes.Length);
        try
        {
            Marshal.Copy(bytes, 0, buffer, bytes.Length);
            return SetKernelObjectSecurity(handle, DaclInformation, buffer);
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool SetKernelObjectSecurity(SafeFileHandle handle, uint securityInformation, IntPtr descriptor);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFileW(
        string fileName, uint desiredAccess, uint shareMode, IntPtr securityAttributes, uint creationDisposition, uint flags, IntPtr template);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool GetKernelObjectSecurity(SafeFileHandle handle, uint requestedInformation, IntPtr descriptor, uint length, out uint lengthNeeded);
}
