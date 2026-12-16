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
/// user, Users, Everyone...) is granted a right to write, append, delete, change the permissions or take ownership of the target. For the
/// junction itself the rights to create entries are not counted, because they act on the target, not on the link; the rights that could
/// replace or re-aim it are.</item>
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
    private const int LinkForbidden = DeleteChild | WriteAttributes | Delete | WriteDac | WriteOwner | GenericAll | GenericWrite;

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

            return TrustedLocalFolderRefusal(link);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException or NotSupportedException or Win32Exception)
        {
            return $"the link could not be checked ({ex.GetType().Name})"; // anything that stops the check from being made is a refusal
        }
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

    private string? TrustedLocalFolderRefusal(DirectoryInfo link)
    {
        if (!SafeFolder.IsLink(link) || link.LinkTarget is not { Length: > 0 } rawTarget)
        {
            return "the link's target could not be read";
        }

        if (!TryLocalTarget(rawTarget, out string target, out string? driveRoot))
        {
            return $"the link points to '{rawTarget}', which is not a folder on a local disk";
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

        if (!IsAdminOnly(_system.ReadAcl(link.FullName, openLinkItself: true), LinkForbidden))
        {
            return "the link itself can be changed by someone other than SYSTEM or Administrators";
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

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern SafeFileHandle CreateFileW(
        string fileName, uint desiredAccess, uint shareMode, IntPtr securityAttributes, uint creationDisposition, uint flags, IntPtr template);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool GetKernelObjectSecurity(SafeFileHandle handle, uint requestedInformation, IntPtr descriptor, uint length, out uint lengthNeeded);
}
