using System.Security.Principal;
using System.Text.RegularExpressions;
using Microsoft.Win32;

namespace Dms.Agent.Core.Policies;

/// <summary>
/// Per-user registry rules (HKCU paths). The agent runs as SYSTEM, whose own HKEY_CURRENT_USER is not any person's, so a per-user
/// rule is applied to the hive of every person who is signed in (HKEY_USERS\&lt;SID&gt;, loaded while they are signed in). People
/// who sign in later get it at the next drift check (<see cref="PolicyDriftMonitor"/>). Profiles that are not loaded are not
/// touched: DMS never loads another person's NTUSER.DAT.
/// </summary>
public static class UserRegistryHives
{
    // Local and domain accounts (S-1-5-21-…) and Microsoft Entra ID accounts (S-1-12-1-…); not the _Classes hives, not system accounts.
    private static readonly Regex UserSid = new(@"^S-1-(5-21|12-1)(-\d+){4,}$", RegexOptions.CultureInvariant);

    /// <summary>The loaded user hives (SID, writable root key). Tests replace it with keys of their own.</summary>
    public static Func<IEnumerable<(string Sid, RegistryKey Root)>> Provider { get; set; } = Loaded;

    /// <summary>Whether HKCU paths mean "every signed-in person" (true when the agent runs as a service account). Tests set it.</summary>
    public static Func<bool> PerUserMode { get; set; } = RunningAsServiceAccount;

    public static bool IsUserSid(string name) => UserSid.IsMatch(name);

    private static IEnumerable<(string Sid, RegistryKey Root)> Loaded()
    {
        string[] names;
        try
        {
            names = Registry.Users.GetSubKeyNames();
        }
        catch (Exception)
        {
            yield break;
        }

        foreach (string name in names)
        {
            if (!IsUserSid(name))
            {
                continue;
            }

            RegistryKey? root = null;
            try
            {
                root = Registry.Users.OpenSubKey(name, writable: true);
            }
            catch (Exception)
            {
                // Unloaded meanwhile, or no access: skipped and reported by the caller as not reached.
            }

            if (root is not null)
            {
                yield return (name, root);
            }
        }
    }

    private static bool RunningAsServiceAccount()
    {
        try
        {
            using WindowsIdentity identity = WindowsIdentity.GetCurrent();
            return identity.IsSystem
                || identity.User?.IsWellKnown(WellKnownSidType.LocalServiceSid) == true
                || identity.User?.IsWellKnown(WellKnownSidType.NetworkServiceSid) == true;
        }
        catch (Exception)
        {
            return false;
        }
    }
}
