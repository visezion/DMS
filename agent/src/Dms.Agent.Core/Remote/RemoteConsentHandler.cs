using System.Runtime.InteropServices;
using System.Text;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Remote;

/// <summary>What the person at the PC answered.</summary>
public enum ConsentAnswer
{
    Yes,
    No,
    Timeout,
    Failed,
}

/// <summary>
/// Shows a Yes/No question in a user's session. The real implementation (<see cref="Win32ConsentApi"/>) uses <c>WTSSendMessage</c>,
/// which a SYSTEM service may call to show a plain message box on a user's desktop without starting any extra process. Tests use a fake.
/// </summary>
public interface IConsentApi
{
    ConsentAnswer Ask(int sessionId, string title, string message, int timeoutSeconds);
}

/// <summary>WTSSendMessage with MB_YESNO and wait=true. The box closes by itself after the timeout and counts as "no answer".</summary>
public sealed class Win32ConsentApi : IConsentApi
{
    private const int MbYesNoQuestion = 0x00000004 | 0x00000020 | 0x00040000; // MB_YESNO | MB_ICONQUESTION | MB_TOPMOST
    private const int IdYes = 6;
    private const int IdNo = 7;
    private const int IdTimeout = 32000;

    public ConsentAnswer Ask(int sessionId, string title, string message, int timeoutSeconds)
    {
        bool ok = WTSSendMessageW(IntPtr.Zero, sessionId, title, title.Length * 2, message, message.Length * 2,
            MbYesNoQuestion, Math.Clamp(timeoutSeconds, 5, 600), out int response, true);
        if (!ok)
        {
            return ConsentAnswer.Failed;
        }

        return response switch
        {
            IdYes => ConsentAnswer.Yes,
            IdNo => ConsentAnswer.No,
            IdTimeout => ConsentAnswer.Timeout,
            _ => ConsentAnswer.Failed,
        };
    }

    [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSSendMessageW(
        IntPtr server, int sessionId, string title, int titleLength, string message, int messageLength,
        int style, int timeout, out int response, [MarshalAs(UnmanagedType.Bool)] bool wait);
}

/// <summary>
/// <c>remote_consent_request</c>: asks the person signed in at this PC whether a technician may connect. Payload: <c>technician</c>,
/// <c>reason</c>, <c>method</c> (text only), optional <c>mode</c> (<c>consent</c> = Yes/No question, <c>notify</c> = information only), optional
/// <c>timeout_seconds</c> (10 to 300, default 60). The job always finishes successfully when the question was handled; the answer is in
/// <c>result.consent</c>: <c>granted</c>, <c>denied</c>, <c>timeout</c>, <c>no_user</c>, <c>notified</c> or <c>failed</c>. Silence is never consent.
/// The text shown is a fixed template; technician and reason are quoted, stripped of control characters and shortened so they cannot imitate the question.
/// </summary>
public sealed class RemoteConsentRequestHandler(IWtsApi wts, IConsentApi consent) : IJobHandler
{
    public const int DefaultTimeoutSeconds = 60;

    public string JobType => "remote_consent_request";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string technician, reason, method, mode;
        int timeout;
        try
        {
            var payload = PayloadReader.From(envelope);
            technician = Clean(payload.RequireString("technician"), 80);
            reason = Clean(payload.GetString("reason") ?? string.Empty, 200);
            method = Clean(payload.GetString("method") ?? "remote support", 60);
            mode = (payload.GetString("mode") ?? "consent").Trim().ToLowerInvariant();
            timeout = Math.Clamp(payload.GetInt("timeout_seconds") ?? DefaultTimeoutSeconds, 10, 300);
        }
        catch (PayloadException ex)
        {
            return Failed("E_PAYLOAD", ex.Message);
        }

        if (mode is not ("consent" or "notify"))
        {
            return Failed("E_MODE", "mode must be 'consent' or 'notify'.");
        }

        WtsSession? target;
        try
        {
            // The visible session first (Active), then a connected one. Disconnected sessions cannot show a box.
            target = wts.EnumerateSessions().Where(s => s.CanDisplay)
                .OrderBy(s => s.State == WtsConnectState.Active ? 0 : 1).FirstOrDefault();
        }
        catch (Exception)
        {
            return Failed("E_SESSIONS", "The signed-in users could not be listed.");
        }

        if (target is null)
        {
            return ("success", 0, Result("no_user", null));
        }

        string who = string.IsNullOrWhiteSpace(target.Domain) ? target.UserName! : target.Domain + "\\" + target.UserName;
        if (mode == "notify")
        {
            string text = $"IT support ('{technician}') is starting a remote support session on this computer using {method}.\n\nReason: \"{reason}\"\n\nThis message is for your information.";
            bool shown = wts.SendMessage(target.SessionId, "IT support session", text, timeout);

            return ("success", 0, Result(shown ? "notified" : "failed", who));
        }

        string question = $"IT support ('{technician}') asks to connect to this computer using {method}.\n\nReason: \"{reason}\"\n\nAllow the connection? Choose No if you did not expect this. The request is declined if nobody answers within {timeout} seconds.";
        ConsentAnswer answer = await Task.Run(() => consent.Ask(target.SessionId, "IT support request", question, timeout), cancellationToken).ConfigureAwait(false);
        string code = answer switch
        {
            ConsentAnswer.Yes => "granted",
            ConsentAnswer.No => "denied",
            ConsentAnswer.Timeout => "timeout",
            _ => "failed",
        };

        return ("success", 0, Result(code, who));
    }

    private static (string, int, object?) Failed(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error"] = code, ["message"] = message });

    private static Dictionary<string, object?> Result(string code, string? user) => new()
    {
        ["consent"] = code,
        ["session_user"] = user,
        ["answered_at"] = DateTimeOffset.UtcNow.ToString("o"),
    };

    /// <summary>Strips control and bidirectional-override characters and quotes, collapses whitespace, shortens.</summary>
    internal static string Clean(string value, int max)
    {
        var sb = new StringBuilder();
        foreach (char c in value)
        {
            if (char.IsControl(c) || char.GetUnicodeCategory(c) is System.Globalization.UnicodeCategory.Format or System.Globalization.UnicodeCategory.LineSeparator or System.Globalization.UnicodeCategory.ParagraphSeparator || c == '"')
            {
                sb.Append(' ');
            }
            else
            {
                sb.Append(c);
            }
        }

        string flat = string.Join(' ', sb.ToString().Split(' ', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries));

        return flat.Length <= max ? flat : flat[..max];
    }
}

/// <summary>Builds the remote-support handlers. One call site in the job processor.</summary>
public static class RemoteHandlers
{
    internal static IEnumerable<IJobHandler> Create()
    {
        yield return new RemoteConsentRequestHandler(new WtsApi(), new Win32ConsentApi());
    }
}
