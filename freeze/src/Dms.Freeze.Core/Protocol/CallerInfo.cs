namespace Dms.Freeze.Core.Protocol;

/// <summary>What the engine decided about the process on the other end of the pipe.</summary>
public enum CallerKind
{
    /// <summary>Running as SYSTEM (the DMS agent). Trusted by identity.</summary>
    System,

    /// <summary>A member of Administrators with an elevated token. Interactive: needs the local password for privileged operations.</summary>
    Administrator,

    /// <summary>A member of Administrators whose token is not elevated (UAC filtered). Must elevate.</summary>
    NotElevated,

    /// <summary>A network logon (a remote client). Never allowed.</summary>
    Network,

    /// <summary>Anybody else.</summary>
    Other,
}

/// <summary>The verified identity of one request's caller.</summary>
public sealed record CallerInfo(CallerKind Kind, string Sid, string Name)
{
    public bool IsAuthorised => Kind is CallerKind.System or CallerKind.Administrator;

    public static CallerInfo System { get; } = new(CallerKind.System, "S-1-5-18", "NT AUTHORITY\\SYSTEM");

    public static CallerInfo Admin(string name = "BUILTIN\\Administrator") => new(CallerKind.Administrator, "S-1-5-21-0-0-0-500", name);
}

/// <summary>One group of a token with its attributes.</summary>
public sealed record TokenGroup(string Sid, bool Enabled, bool DenyOnly);

/// <summary>The facts about a token that matter for authorisation. Extracted by the Windows layer, classified here (pure, testable).</summary>
public sealed record TokenFacts(string UserSid, string UserName, IReadOnlyList<TokenGroup> Groups);

/// <summary>Decides what kind of caller a token belongs to. Pure function of <see cref="TokenFacts"/>.</summary>
public static class CallerClassifier
{
    public const string LocalSystemSid = "S-1-5-18";
    public const string AdministratorsSid = "S-1-5-32-544";
    public const string NetworkSid = "S-1-5-2";

    /// <param name="facts">The token facts.</param>
    /// <param name="testAllowedSid">
    /// Test hook only (set through an internal member, never from configuration): a SID that is treated like an elevated
    /// administrator so an in-process round trip can run unelevated.
    /// </param>
    public static CallerInfo Classify(TokenFacts facts, string? testAllowedSid = null)
    {
        // A remote caller carries the NETWORK group; no identity makes it acceptable (SYSTEM never arrives over the network).
        if (facts.Groups.Any(g => g.Sid == NetworkSid && g.Enabled))
        {
            return new CallerInfo(CallerKind.Network, facts.UserSid, facts.UserName);
        }

        if (string.Equals(facts.UserSid, LocalSystemSid, StringComparison.OrdinalIgnoreCase))
        {
            return new CallerInfo(CallerKind.System, facts.UserSid, facts.UserName);
        }

        TokenGroup? admins = facts.Groups.FirstOrDefault(g => g.Sid == AdministratorsSid);
        if (admins is { Enabled: true, DenyOnly: false })
        {
            return new CallerInfo(CallerKind.Administrator, facts.UserSid, facts.UserName);
        }

        if (testAllowedSid is not null && string.Equals(facts.UserSid, testAllowedSid, StringComparison.OrdinalIgnoreCase))
        {
            return new CallerInfo(CallerKind.Administrator, facts.UserSid, facts.UserName);
        }

        if (admins is not null)
        {
            // A member of Administrators whose group is deny-only: a UAC filtered (non elevated) token.
            return new CallerInfo(CallerKind.NotElevated, facts.UserSid, facts.UserName);
        }

        return new CallerInfo(CallerKind.Other, facts.UserSid, facts.UserName);
    }
}
