using System.ComponentModel;
using System.Runtime.InteropServices;
using Dms.Freeze.Core.Engine;

namespace Dms.Freeze.Service.Platform;

/// <summary>
/// Lists the sessions of this computer with the Remote Desktop Services API (read only). A session counts as a signed-in user when
/// it is not session 0 (services), is not a listener or an idle/initialising session, and has a user name.
/// </summary>
internal sealed class WtsSessionEnumerator : ISessionEnumerator
{
    private const int WtsUserName = 5;
    private const int WtsDomainName = 7;

    public IReadOnlyList<UserSession> GetSessions()
    {
        if (!WTSEnumerateSessionsW(IntPtr.Zero, 0, 1, out IntPtr list, out int count))
        {
            throw new Win32Exception(Marshal.GetLastWin32Error(), "The sessions of this computer could not be listed.");
        }

        try
        {
            var sessions = new List<UserSession>(count);
            int size = Marshal.SizeOf<WtsSessionInfo>();
            for (int i = 0; i < count; i++)
            {
                var info = Marshal.PtrToStructure<WtsSessionInfo>(list + (i * size));
                string? user = Query(info.SessionId, WtsUserName);
                string? domain = Query(info.SessionId, WtsDomainName);
                SessionConnectState state = Map(info.State);
                bool interactive = IsInteractive(info.SessionId, info.State, user);
                sessions.Add(new UserSession(info.SessionId, string.IsNullOrWhiteSpace(user) ? null : user, string.IsNullOrWhiteSpace(domain) ? null : domain, state, interactive));
            }

            return sessions;
        }
        finally
        {
            WTSFreeMemory(list);
        }
    }

    /// <summary>Pure classification, separated for tests.</summary>
    internal static bool IsInteractive(int sessionId, int wtsState, string? userName) =>
        sessionId != 0
        && !string.IsNullOrWhiteSpace(userName)
        && wtsState is 0 or 1 or 3 or 4; // active, connected, shadow, disconnected

    internal static SessionConnectState Map(int wtsState) => wtsState switch
    {
        0 => SessionConnectState.Active,
        1 => SessionConnectState.Connected,
        4 => SessionConnectState.Disconnected,
        _ => SessionConnectState.Other,
    };

    private static string? Query(int sessionId, int infoClass)
    {
        if (!WTSQuerySessionInformationW(IntPtr.Zero, sessionId, infoClass, out IntPtr buffer, out _))
        {
            return null;
        }

        try
        {
            return Marshal.PtrToStringUni(buffer);
        }
        finally
        {
            WTSFreeMemory(buffer);
        }
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct WtsSessionInfo
    {
        public int SessionId;
        public IntPtr WinStationName;
        public int State;
    }

    [DllImport("wtsapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSEnumerateSessionsW(IntPtr server, int reserved, int version, out IntPtr sessionInfo, out int count);

    [DllImport("wtsapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSQuerySessionInformationW(IntPtr server, int sessionId, int infoClass, out IntPtr buffer, out int bytesReturned);

    [DllImport("wtsapi32.dll")]
    private static extern void WTSFreeMemory(IntPtr memory);
}
