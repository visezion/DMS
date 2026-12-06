using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security.Principal;

namespace Dms.Agent.Core.Identity;

public enum GroupChange
{
    Changed,
    /// <summary>The account was already a member (add) or was not a member (remove).</summary>
    NoChange,
}

/// <summary>What the identity jobs need from the Windows account database. The production implementation calls the Win32 NetAPI directly (never PowerShell); tests use a fake.</summary>
public interface ILocalAccountApi
{
    bool UserExists(string name);

    void SetPassword(string name, string password);

    string AdministratorsGroupName();

    GroupChange AddToGroup(string group, string account);

    GroupChange RemoveFromGroup(string group, string account);
}

public sealed class AccountApiException(string code, string message) : Exception(message)
{
    public string Code { get; } = code;
}

/// <summary><c>netapi32</c>: NetUserGetInfo, NetUserSetInfo (level 1003), NetLocalGroupAddMembers / DelMembers (level 3, "DOMAIN\name").</summary>
public sealed class Win32LocalAccountApi : ILocalAccountApi
{
    private const int NerrSuccess = 0;
    private const int NerrUserNotFound = 2221;
    private const int ErrorNoSuchMember = 1387;
    private const int ErrorMemberInAlias = 1378;
    private const int ErrorAccessDenied = 5;

    public bool UserExists(string name)
    {
        int rc = NetUserGetInfo(null, name, 0, out IntPtr buffer);
        if (buffer != IntPtr.Zero)
        {
            NetApiBufferFree(buffer);
        }

        return rc switch
        {
            NerrSuccess => true,
            NerrUserNotFound => false,
            _ => throw Fail(rc, "read the account"),
        };
    }

    public void SetPassword(string name, string password)
    {
        IntPtr secret = Marshal.StringToCoTaskMemUni(password);
        IntPtr info = Marshal.AllocHGlobal(IntPtr.Size);
        try
        {
            Marshal.WriteIntPtr(info, secret); // USER_INFO_1003 { LPWSTR usri1003_password }
            int rc = NetUserSetInfo(null, name, 1003, info, out _);
            if (rc != NerrSuccess)
            {
                throw Fail(rc, "set the password");
            }
        }
        finally
        {
            Marshal.FreeHGlobal(info);
            Marshal.ZeroFreeCoTaskMemUnicode(secret); // wipes the native copy
        }
    }

    public string AdministratorsGroupName()
    {
        // The group is localised ("Administratoren", "Administrateurs"); resolve it from the well-known SID S-1-5-32-544.
        var sid = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);
        string full = sid.Translate(typeof(NTAccount)).Value;
        int slash = full.IndexOf('\\');

        return slash >= 0 ? full[(slash + 1)..] : full;
    }

    public GroupChange AddToGroup(string group, string account)
    {
        int rc = Members(group, account, add: true);
        return rc switch
        {
            NerrSuccess => GroupChange.Changed,
            ErrorMemberInAlias => GroupChange.NoChange,
            _ => throw Fail(rc, "add the account to the group"),
        };
    }

    public GroupChange RemoveFromGroup(string group, string account)
    {
        int rc = Members(group, account, add: false);
        return rc switch
        {
            NerrSuccess => GroupChange.Changed,
            ErrorNoSuchMember => GroupChange.NoChange,
            _ => throw Fail(rc, "remove the account from the group"),
        };
    }

    private static int Members(string group, string account, bool add)
    {
        IntPtr name = Marshal.StringToCoTaskMemUni(account);
        IntPtr info = Marshal.AllocHGlobal(IntPtr.Size);
        try
        {
            Marshal.WriteIntPtr(info, name); // LOCALGROUP_MEMBERS_INFO_3 { LPWSTR lgrmi3_domainandname }
            return add ? NetLocalGroupAddMembers(null, group, 3, info, 1) : NetLocalGroupDelMembers(null, group, 3, info, 1);
        }
        finally
        {
            Marshal.FreeHGlobal(info);
            Marshal.FreeCoTaskMem(name);
        }
    }

    private static AccountApiException Fail(int rc, string what)
    {
        string code = rc == ErrorAccessDenied ? "E_ACCESS_DENIED" : "E_ACCOUNT_API";
        return new AccountApiException(code, $"Windows refused to {what}: {new Win32Exception(rc).Message} (code {rc}).");
    }

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetUserGetInfo(string? servername, string username, int level, out IntPtr bufptr);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetUserSetInfo(string? servername, string username, int level, IntPtr buf, out int parmErr);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetLocalGroupAddMembers(string? servername, string groupname, int level, IntPtr buf, int totalentries);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetLocalGroupDelMembers(string? servername, string groupname, int level, IntPtr buf, int totalentries);

    [DllImport("netapi32.dll")]
    private static extern int NetApiBufferFree(IntPtr buffer);
}
