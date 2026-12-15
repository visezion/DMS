using System.Text.Json;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Diagnostics;

/// <summary>
/// Every free-text string of a diagnostics result (event messages, agent log lines, error texts) goes through here before it leaves the PC.
/// It removes what looks like a secret and bounds the length. It is deliberately greedy: a harmless value that is hidden costs nothing,
/// a secret that is sent cannot be taken back.
/// </summary>
public static class DiagnosticsRedactor
{
    public const string Mask = "[redacted]";

    private static readonly TimeSpan RegexTimeout = TimeSpan.FromMilliseconds(250);

    // JWT: three base64url parts, the first starts with {"
    private static readonly Regex Jwt = new(@"\beyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]*", RegexOptions.Compiled, RegexTimeout);

    // Authorization: Bearer xxx / Basic xxx / Negotiate xxx, and a bare "Bearer xxx".
    private static readonly Regex AuthScheme = new(@"\b(Bearer|Basic|Negotiate|NTLM|Digest)\s+[A-Za-z0-9\-._~+/=:]{6,}", RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    // Authorization: <anything up to the end of the line> (covers "Authorization: token abc").
    private static readonly Regex AuthHeader = new(@"(?<n>\bAuthorization\b[""']?\s*[:=]\s*)(?<v>[^\r\n]+)", RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    // name = value, name: value, "name":"value", name='value'. The value is quoted (may hold spaces and ;) or runs to a separator.
    private static readonly Regex NameValue = new(
        @"(?<n>[""']?\b(?:[A-Za-z0-9_.\-]*(?:password|passwd|passphrase|pwd|secret|token|apikey|api[_\-]key|access[_\-]?key|private[_\-]?key|credential|credentials|authcode|auth[_\-]code|license[_\-]?key|licence[_\-]?key)[A-Za-z0-9_.\-]*)[""']?\s*[:=]\s*)(?<v>""[^""]*""|'[^']*'|[^\s;,&""'<>]+)",
        RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    // scheme://user:password@host
    private static readonly Regex UrlUserInfo = new(@"(?<s>\b[A-Za-z][A-Za-z0-9+.\-]*://)[^\s/@:]*:[^\s/@]*@", RegexOptions.Compiled, RegexTimeout);

    // Hex run of 32 or more digits (hashes, keys), not part of a longer word.
    private static readonly Regex HexRun = new(@"(?<![A-Za-z0-9])[0-9a-fA-F]{32,}(?![A-Za-z0-9])", RegexOptions.Compiled, RegexTimeout);

    // base64 run of 32 or more characters, possibly with = padding.
    private static readonly Regex Base64Run = new(@"(?<![A-Za-z0-9+/])[A-Za-z0-9+/]{32,}={0,2}", RegexOptions.Compiled, RegexTimeout);

    private static readonly Regex Whitespace = new(@"\s+", RegexOptions.Compiled, RegexTimeout);

    // ---- personal data: profile folder names, SIDs, account names ----

    public const string UserMask = "<user>";
    public const string SidMask = "<sid>";
    public const string AccountMask = "<account>";

    // [\\?\][X:]\Users\<name>  (back or forward slashes, any drive letter, any case). The name runs to the next separator (it may hold spaces),
    // or to the next white space when no separator follows.
    private static readonly Regex ProfilePath = new(
        @"(?<p>(?:\\\\[?.]\\)?(?:[A-Za-z]:)?[\\/]+Users[\\/]+)(?<n>[^\\/:*?""<>|\r\n]+(?=[\\/])|[^\s\\/:*?""<>|]+)",
        RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    private static readonly HashSet<string> SharedProfiles = new(StringComparer.OrdinalIgnoreCase) { "Public", "Default", "Default User", "All Users" };

    // Domain and local user SIDs and Entra ID SIDs (well-known SIDs such as S-1-5-18 are not personal).
    private static readonly Regex Sid = new(@"\bS-1-(?:5-21|12-1)(?:-\d+)+\b", RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    // "Account Name: jsmith", "User: CORP\jsmith", "Target User Name: x" (the value stops at white space on the same line).
    private static readonly Regex AccountLabel = new(
        @"(?<n>\b(?:Account\s+Name|Account\s+Domain|User\s*Name|Target\s+User\s*Name|Caller\s+User\s*Name|Logon\s+Account|User|Username)[ \t]*[:=][ \t]*)(?<v>[^\s,;]+)",
        RegexOptions.Compiled | RegexOptions.IgnoreCase, RegexTimeout);

    // DOMAIN\user: an upper-case NetBIOS-style domain (so "Program Files\Microsoft" is not touched), one backslash, not part of a longer path.
    private static readonly Regex DomainUser = new(
        @"(?<![\w:\\/.$<>-])[A-Z][A-Z0-9_-]{1,14}\\[A-Za-z0-9._$-]{1,40}(?![\\\w.])",
        RegexOptions.Compiled, RegexTimeout);

    private static readonly Regex EmailLike = new(@"\b[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+\b", RegexOptions.Compiled, RegexTimeout);

    /// <summary>Removes secrets from <paramref name="text"/>, folds whitespace and cuts it to at most <paramref name="maxLength"/> characters.</summary>
    public static string Redact(string? text, int maxLength = 300)
    {
        if (string.IsNullOrEmpty(text) || maxLength <= 0)
        {
            return string.Empty;
        }

        // Bound the work first: nothing useful is lost, as the result is cut anyway, and a huge message cannot make the matching slow.
        string work = text.Length > 20000 ? text[..20000] : text;
        try
        {
            work = StripControl(work);
            work = UrlUserInfo.Replace(work, m => m.Groups["s"].Value + Mask + "@");
            work = ProfilePath.Replace(work, m => SharedProfiles.Contains(m.Groups["n"].Value.Trim()) ? m.Value : m.Groups["p"].Value + UserMask);
            work = Sid.Replace(work, SidMask);
            work = AccountLabel.Replace(work, m => m.Groups["n"].Value + AccountMask);
            work = DomainUser.Replace(work, AccountMask);
            work = EmailLike.Replace(work, AccountMask);
            work = AuthHeader.Replace(work, m => m.Groups["n"].Value + Mask);
            work = AuthScheme.Replace(work, m => m.Groups[1].Value + " " + Mask);
            work = Jwt.Replace(work, Mask);
            work = NameValue.Replace(work, m => m.Groups["n"].Value + Mask);
            work = HexRun.Replace(work, Mask);
            work = Base64Run.Replace(work, m => LooksLikeBase64Secret(m.Value) ? Mask : m.Value);
            work = Whitespace.Replace(work, " ").Trim();
        }
        catch (RegexMatchTimeoutException)
        {
            return "[text withheld: could not be checked for secrets]";
        }

        return Truncate(work, maxLength);
    }

    /// <summary>Redacts and truncates a value that must not be null (an empty string stays empty).</summary>
    public static string Short(string? text, int maxLength) => Redact(text, maxLength);

    public static string Truncate(string text, int maxLength)
    {
        if (text.Length <= maxLength)
        {
            return text;
        }

        const string Suffix = "...";
        if (maxLength <= Suffix.Length)
        {
            return text[..maxLength];
        }

        int cut = maxLength - Suffix.Length;
        // Do not split a surrogate pair.
        if (cut > 0 && char.IsHighSurrogate(text[cut - 1]))
        {
            cut--;
        }

        return text[..cut] + Suffix;
    }

    // Property names that look like a secret. A plain substring check, not a regex: a regex with a wall-clock timeout fails closed under CPU
    // load and would then drop harmless properties such as "state" at random.
    private static readonly string[] SecretNameParts = { "password", "passwd", "pwd", "secret", "token", "credential", "private", "recovery", "apikey" };

    internal static bool IsSecretName(string name)
    {
        foreach (string part in SecretNameParts)
        {
            if (name.Contains(part, StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
        }

        // "key" on its own or as a whole _-separated part ("key", "bitlocker_key", "key_id"), not inside a word such as "keyboard" or "monkey".
        foreach (string segment in name.Split('_'))
        {
            if (segment.Equals("key", StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
        }

        return false;
    }

    /// <summary>
    /// Turns a JSON document that the agent built itself (the protection status) into plain objects for the result: properties whose name looks
    /// like a secret are dropped, every string is redacted and cut to <paramref name="maxString"/>, depth, array length and property count are bounded.
    /// </summary>
    public static object? SanitizeJson(JsonElement element, int maxString = 300, int depth = 0)
    {
        const int MaxDepth = 8;
        const int MaxItems = 100;
        if (depth > MaxDepth)
        {
            return null;
        }

        switch (element.ValueKind)
        {
            case JsonValueKind.Object:
                var map = new Dictionary<string, object?>();
                foreach (JsonProperty property in element.EnumerateObject())
                {
                    if (map.Count >= MaxItems)
                    {
                        break;
                    }

                    if (!IsSecretName(property.Name))
                    {
                        map[property.Name] = SanitizeJson(property.Value, maxString, depth + 1);
                    }
                }

                return map;
            case JsonValueKind.Array:
                return element.EnumerateArray().Take(MaxItems).Select(item => SanitizeJson(item, maxString, depth + 1)).ToList();
            case JsonValueKind.String:
                return Redact(element.GetString(), maxString);
            case JsonValueKind.Number:
                return element.TryGetInt64(out long whole) ? (object)whole : element.GetDouble();
            case JsonValueKind.True:
                return true;
            case JsonValueKind.False:
                return false;
            default:
                return null;
        }
    }

    private static string StripControl(string text)
    {
        bool any = false;
        foreach (char c in text)
        {
            if (char.IsControl(c) && c is not ('\r' or '\n' or '\t'))
            {
                any = true;
                break;
            }
        }

        if (!any)
        {
            return text;
        }

        return string.Create(text.Length, text, static (span, source) =>
        {
            for (int i = 0; i < source.Length; i++)
            {
                char c = source[i];
                span[i] = char.IsControl(c) && c is not ('\r' or '\n' or '\t') ? ' ' : c;
            }
        });
    }

    /// <summary>
    /// A long run of base64 characters is a secret unless it is plain letters (a long class or file name): random data of this length has a
    /// digit, a plus or a slash with near certainty.
    /// </summary>
    private static bool LooksLikeBase64Secret(string run)
    {
        foreach (char c in run)
        {
            if (char.IsDigit(c) || c is '+' or '/' or '=')
            {
                return true;
            }
        }

        return false;
    }
}
