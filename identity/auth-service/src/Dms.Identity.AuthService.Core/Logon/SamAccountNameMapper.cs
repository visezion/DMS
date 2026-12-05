namespace Dms.Identity.AuthService.Logon;

/// <summary>
/// Turns the OpenLDAP logon name into a sAMAccountName. The name is used as is: if it breaks an Active Directory rule the
/// mapping fails with a reason, because silently renaming a person would create a second identity and break file shares and group policy.
/// </summary>
public static class SamAccountNameMapper
{
    public const int MaxLength = 20;
    private const string Forbidden = "\"/\\[]:;|=,+*?<>@";

    public static bool TryMap(string username, out string samAccountName, out string reason)
    {
        samAccountName = username;
        reason = "";

        if (string.IsNullOrEmpty(username))
        {
            reason = "invalid_sam_account_name: empty";
        }
        else if (username.Length > MaxLength)
        {
            reason = $"invalid_sam_account_name: longer than {MaxLength} characters";
        }
        else if (username.Any(c => char.IsControl(c) || Forbidden.Contains(c)))
        {
            reason = "invalid_sam_account_name: contains a character Active Directory does not allow";
        }
        else if (username.StartsWith(' ') || username.EndsWith(' ') || username.EndsWith('.'))
        {
            reason = "invalid_sam_account_name: starts or ends with a space, or ends with a dot";
        }

        return reason.Length == 0;
    }
}
