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

    private static readonly AsyncLocal<IReadOnlySet<string>?> ScopeLocal = new();

    /// <summary>
    /// The people a per-person DMS policy is for ("DOMAIN\user", case-insensitive) while its rules run; null means every signed-in
    /// person (a device policy). Set by <see cref="Jobs.Handlers.PolicyApplyHandler"/> from the policy's user_scope.
    /// </summary>
    public static IReadOnlySet<string>? Scope
    {
        get => ScopeLocal.Value;
        set => ScopeLocal.Value = value;
    }

    /// <summary>The account ("DOMAIN\user") of a SID, or null. Tests replace it.</summary>
    public static Func<string, string?> AccountOf { get; set; } = Translate;

    /// <summary>The loaded hives a per-user rule reaches now: all of them, or only those of the people in <see cref="Scope"/>.</summary>
    public static IEnumerable<(string Sid, RegistryKey Root)> InScope()
    {
        IReadOnlySet<string>? scope = Scope;
        foreach (var (sid, root) in Provider())
        {
            if (scope is null || (AccountOf(sid) is { } account && scope.Contains(account)))
            {
                yield return (sid, root);
            }
            else
            {
                root.Dispose();
            }
        }
    }

    /// <summary>
    /// The domain accounts signed in now ("DOMAIN\user", sorted): the people whose hives are loaded, without local accounts of this
    /// computer. Reported to the server so it can send the per-person policies of those people.
    /// </summary>
    public static IReadOnlyList<string> SignedInDomainAccounts()
    {
        var accounts = new SortedSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var (sid, root) in Provider())
        {
            using (root)
            {
                if (AccountOf(sid) is { } account && account.IndexOf('\\') is int slash and > 0
                    && !string.Equals(account[..slash], Environment.MachineName, StringComparison.OrdinalIgnoreCase))
                {
                    accounts.Add(account);
                }
            }
        }

        return accounts.ToList();
    }

    private static string? Translate(string sid)
    {
        try
        {
            return new SecurityIdentifier(sid).Translate(typeof(NTAccount)).Value;
        }
        catch (Exception)
        {
            return null; // unknown, or the domain is not reachable: the person is not matched
        }
    }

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
