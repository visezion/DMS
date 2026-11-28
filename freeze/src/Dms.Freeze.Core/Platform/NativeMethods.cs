using System.Runtime.InteropServices;
using System.Text;

namespace Dms.Freeze.Core.Platform;

/// <summary>
/// Minimal P/Invoke surface. Every call here is read-only or purely computational (DPAPI) and is used only by the
/// real Windows implementations, never by unit tests that use fakes.
/// </summary>
internal static class NativeMethods
{
    internal const uint CryptProtectUiForbidden = 0x1;
    internal const uint CryptProtectLocalMachine = 0x4;

    [StructLayout(LayoutKind.Sequential)]
    internal struct DataBlob
    {
        public int cbData;
        public IntPtr pbData;
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern uint GetLongPathNameW(string lpszShortPath, StringBuilder lpszLongPath, uint cchBuffer);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool GetFirmwareType(out uint firmwareType);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    internal static extern int NetGetJoinInformation(string? server, out IntPtr nameBuffer, out int bufferType);

    [DllImport("netapi32.dll")]
    internal static extern int NetApiBufferFree(IntPtr buffer);

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool CryptProtectData(
        ref DataBlob pDataIn, string? szDataDescr, ref DataBlob pOptionalEntropy, IntPtr pvReserved,
        IntPtr pPromptStruct, uint dwFlags, out DataBlob pDataOut);

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool CryptUnprotectData(
        ref DataBlob pDataIn, IntPtr ppszDataDescr, ref DataBlob pOptionalEntropy, IntPtr pvReserved,
        IntPtr pPromptStruct, uint dwFlags, out DataBlob pDataOut);

    [DllImport("kernel32.dll")]
    internal static extern IntPtr LocalFree(IntPtr hMem);
}
