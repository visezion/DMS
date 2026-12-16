using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;

namespace Dms.Freeze.Core.Platform;

/// <summary>
/// "The engine has attached its state space and switched its state junctions": a named, manual-reset event that the engine service sets as soon as its
/// start-up bootstrap is done (before the pipe opens, which needs the whole initialisation). The agent waits for it before it opens files under its own
/// state directory, because that directory can be a junction that does not lead anywhere until then. The event belongs to the engine process, so it is
/// gone when the engine stops; an old signal can never be mistaken for a new one. Only SYSTEM and Administrators can open it.
/// </summary>
public static class EngineReadySignal
{
    /// <summary>The kernel object name (machine wide).</summary>
    public const string Name = @"Global\DmsFreezeReady";

    private const string Sddl = "D:(A;;GA;;;SY)(A;;GA;;;BA)";

    /// <summary>Creates the event (not set) and returns it. The caller keeps it alive for the life of the process and calls <see cref="EventWaitHandle.Set"/>.</summary>
    public static EventWaitHandle Create(string name = Name)
    {
        if (!ConvertStringSecurityDescriptorToSecurityDescriptorW(Sddl, 1, out IntPtr descriptor, out _))
        {
            throw new IOException("The ready signal's security descriptor could not be built (error " + Marshal.GetLastWin32Error() + ").");
        }

        try
        {
            var attributes = new SecurityAttributes { Length = Marshal.SizeOf<SecurityAttributes>(), SecurityDescriptor = descriptor, InheritHandle = 0 };
            IntPtr handle = CreateEventW(ref attributes, true, false, name);
            if (handle == IntPtr.Zero)
            {
                throw new IOException("The ready signal could not be created (error " + Marshal.GetLastWin32Error() + ").");
            }

            return new EventWaitHandle(false, EventResetMode.ManualReset) { SafeWaitHandle = new SafeWaitHandle(handle, true) };
        }
        finally
        {
            LocalFree(descriptor);
        }
    }

    /// <summary>True when the event exists and is set. A missing event, or one that cannot be opened, is "not ready" (never an error).</summary>
    public static bool IsSet(string name = Name)
    {
        try
        {
            if (!EventWaitHandle.TryOpenExisting(name, out EventWaitHandle? handle) || handle is null)
            {
                return false;
            }

            using (handle)
            {
                return handle.WaitOne(0);
            }
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or IOException or WaitHandleCannotBeOpenedException)
        {
            return false;
        }
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct SecurityAttributes
    {
        public int Length;
        public IntPtr SecurityDescriptor;
        public int InheritHandle;
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern IntPtr CreateEventW(ref SecurityAttributes attributes, [MarshalAs(UnmanagedType.Bool)] bool manualReset, [MarshalAs(UnmanagedType.Bool)] bool initialState, string name);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool ConvertStringSecurityDescriptorToSecurityDescriptorW(string sddl, uint revision, out IntPtr descriptor, out uint size);

    [DllImport("kernel32.dll")]
    private static extern IntPtr LocalFree(IntPtr memory);
}
