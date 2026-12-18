using System.Net;

namespace Dms.Desktop.Core;

/// <summary>Builds the local HTML shown when the server cannot be reached. The buttons talk to the host app via postMessage.</summary>
public static class OfflinePage
{
    public const string RetryMessage = "dms-retry";
    public const string ChangeServerMessage = "dms-change-server";

    public static string Build(Strings s, string serverOrigin)
    {
        var lang = s.IsTurkish ? "tr" : "en";
        string E(string text) => WebUtility.HtmlEncode(text);

        return $$"""
            <!DOCTYPE html>
            <html lang="{{lang}}">
            <head>
            <meta charset="utf-8">
            <title>{{E(s["AppTitle"])}}</title>
            <style>
              html, body { height: 100%; margin: 0; }
              body { display: flex; align-items: center; justify-content: center; background: #0f172a; color: #e2e8f0; font-family: "Segoe UI", sans-serif; }
              main { max-width: 480px; padding: 32px; text-align: center; }
              h1 { font-size: 22px; margin: 0 0 12px; }
              p { color: #94a3b8; line-height: 1.5; margin: 0 0 12px; }
              code { color: #cbd5e1; word-break: break-all; }
              button { font: inherit; padding: 8px 20px; margin: 8px 6px 0; border-radius: 6px; border: 1px solid #475569; background: #1e293b; color: #e2e8f0; cursor: pointer; }
              button.primary { background: #2563eb; border-color: #2563eb; color: #fff; }
              button:hover { filter: brightness(1.15); }
            </style>
            </head>
            <body>
            <main>
              <h1>{{E(s["OfflineTitle"])}}</h1>
              <p>{{E(s["OfflineBody"])}}</p>
              <p>{{E(s["OfflineServerLabel"])}}: <code>{{E(serverOrigin)}}</code></p>
              <button class="primary" onclick="window.chrome.webview.postMessage('{{RetryMessage}}')">{{E(s["Retry"])}}</button>
              <button onclick="window.chrome.webview.postMessage('{{ChangeServerMessage}}')">{{E(s["ChangeServer"])}}</button>
            </main>
            </body>
            </html>
            """;
    }
}
