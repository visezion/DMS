using System.ComponentModel;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text.RegularExpressions;
using Microsoft.Win32.SafeHandles;

namespace Dms.Freeze.Service.Pipe;

/// <summary>
/// The security of the engine pipe: who may connect (SYSTEM and Administrators, nobody else, never the network) and how the pipe
/// instances are created. Created with <c>CreateNamedPipeW</c> because <c>NamedPipeServerStream</c> cannot set
/// <c>PIPE_REJECT_REMOTE_CLIENTS</c> or claim the name exclusively.
/// </summary>
internal static partial class SecurePipe
{
    /// <summary>
    /// What an administrator may do with the pipe: read and write it (FILE_GENERIC_READ and FILE_GENERIC_WRITE) but NOT create further
    /// pipe instances. FILE_CREATE_PIPE_INSTANCE shares its bit (0x4) with FILE_APPEND_DATA, so that bit is left out; it keeps
    /// an administrator from standing up a second server on the pipe name next to the real engine.
    /// </summary>
    internal const string ClientRights = "0x12019b";

    /// <summary>
    /// Protected DACL: deny NETWORK, allow SYSTEM everything, allow Administrators (<see cref="ClientRights"/>). Anybody else,
    /// including Everyone, Authenticated Users and Anonymous, has no ACE and therefore no access.
    /// </summary>
    internal const string BaseSddl = "D:P(D;;GA;;;NU)(A;;GA;;;SY)(A;;" + ClientRights + ";;;BA)";

    /// <summary>
    /// The SDDL for the pipe. <paramref name="testAllowedSid"/> adds one more principal (tests only): in a test the process that
    /// serves the pipe and the process that connects to it are the same unprivileged user, so that user gets full control (creating
    /// further instances needs FILE_CREATE_PIPE_INSTANCE on the existing pipe; in production SYSTEM has it).
    /// </summary>
    internal static string BuildSddl(string? testAllowedSid = null)
    {
        if (testAllowedSid is null)
        {
            return BaseSddl;
        }

        // Round trip through SecurityIdentifier so nothing but a well formed SID can end up in the SDDL string.
        string sid = new SecurityIdentifier(testAllowedSid).Value;
        return BaseSddl + "(A;;GA;;;" + sid + ")";
    }

    [GeneratedRegex("^[A-Za-z0-9_-]{1,64}$")]
    private static partial Regex ValidPipeName();

    internal static void ValidatePipeName(string pipeName)
    {
        if (!ValidPipeName().IsMatch(pipeName))
        {
            throw new ArgumentException("A pipe name is 1 to 64 letters, digits, '-' or '_'.", nameof(pipeName));
        }
    }

    /// <summary>
    /// Creates one instance of the pipe, byte mode, overlapped, remote clients rejected, with <paramref name="sddl"/> as its DACL.
    /// With <paramref name="firstInstance"/> the call fails (<see cref="IOException"/>) when any other server already owns the name.
    /// </summary>
    internal static NamedPipeServerStream CreateInstance(string pipeName, string sddl, bool firstInstance)
    {
        ValidatePipeName(pipeName);

        if (!PipeNative.ConvertStringSecurityDescriptorToSecurityDescriptorW(sddl, PipeNative.SddlRevision1, out IntPtr descriptor, out _))
        {
            throw new Win32Exception(Marshal.GetLastWin32Error(), "The pipe security descriptor could not be built.");
        }

        try
        {
            var attributes = new PipeNative.SecurityAttributes
            {
                nLength = Marshal.SizeOf<PipeNative.SecurityAttributes>(),
                lpSecurityDescriptor = descriptor,
                bInheritHandle = 0,
            };

            uint openMode = PipeNative.PipeAccessDuplex | PipeNative.FileFlagOverlapped | (firstInstance ? PipeNative.FileFlagFirstPipeInstance : 0);
            uint pipeMode = PipeNative.PipeTypeByte | PipeNative.PipeReadModeByte | PipeNative.PipeWait | PipeNative.PipeRejectRemoteClients;

            IntPtr handle = PipeNative.CreateNamedPipeW(
                @"\\.\pipe\" + pipeName, openMode, pipeMode, PipeNative.PipeUnlimitedInstances, 64 * 1024, 64 * 1024, 0, ref attributes);
            if (handle == new IntPtr(-1) || handle == IntPtr.Zero)
            {
                int error = Marshal.GetLastWin32Error();
                string reason = firstInstance && error == PipeNative.ErrorAccessDenied
                    ? $"the pipe name '{pipeName}' is already owned by another server"
                    : new Win32Exception(error).Message;
                throw new IOException($"The engine pipe could not be created: {reason}.", new Win32Exception(error));
            }

            var safeHandle = new SafePipeHandle(handle, ownsHandle: true);
            try
            {
                return new NamedPipeServerStream(PipeDirection.InOut, isAsync: true, isConnected: false, safeHandle);
            }
            catch
            {
                safeHandle.Dispose();
                throw;
            }
        }
        finally
        {
            PipeNative.LocalFree(descriptor);
        }
    }
}
