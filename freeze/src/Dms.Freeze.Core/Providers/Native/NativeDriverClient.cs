using System.ComponentModel;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>Whether the driver's control device could be used.</summary>
public enum NativeControlDevice
{
    /// <summary>Opened and answered.</summary>
    Open,

    /// <summary>
    /// <c>ERROR_FILE_NOT_FOUND</c>/<c>ERROR_PATH_NOT_FOUND</c>: the device does not exist. The driver creates it only while at least one volume is filtered,
    /// so this means "nothing is filtered in this session (or the driver is not loaded)", not an error.
    /// </summary>
    Absent,

    /// <summary><c>ERROR_ACCESS_DENIED</c>: only SYSTEM and Administrators can open the device.</summary>
    AccessDenied,

    /// <summary>Any other failure, including an answer that does not match the protocol structures.</summary>
    Error,
}

/// <summary>State of the <c>DmsFreezeFlt</c> kernel driver service.</summary>
public enum NativeServiceState
{
    Unknown,
    NotInstalled,
    Stopped,
    Running,

    /// <summary>Start or stop pending, paused.</summary>
    Other,
}

/// <summary>What the service control manager knows about the <c>DmsFreezeFlt</c> service (read only).</summary>
/// <param name="State">The service state; <c>NotInstalled</c> only when the SCM says the service does not exist.</param>
/// <param name="ServiceType"><c>SERVICE_KERNEL_DRIVER</c> is 1; <c>null</c> when unknown.</param>
/// <param name="ImagePath">The configured binary path (for example the SystemRoot relative drivers path), or <c>null</c>.</param>
public sealed record NativeServiceInfo(NativeServiceState State, uint? ServiceType, string? ImagePath);

/// <summary>Result of one control device call. <see cref="Value"/> is set only when <see cref="Device"/> is <see cref="NativeControlDevice.Open"/>.</summary>
public sealed record NativeDriverReply<T>(NativeControlDevice Device, T? Value, int Win32Error = 0, string? Error = null)
    where T : class
{
    public static NativeDriverReply<T> Ok(T value) => new(NativeControlDevice.Open, value);

    public static NativeDriverReply<T> Failed(NativeControlDevice device, string error, int win32Error = 0) => new(device, null, win32Error, error);
}

/// <summary>
/// The engine's connection to the driver's control device (<c>\\.\DmsFreezeFlt</c>) and to the driver's service state. The two queries
/// are read only; <see cref="INativeDriverClient.SetNextStateAsync"/> writes one volume's control block. Implementations never throw for
/// expected failures; "device absent" and "access denied" are distinct results.
/// </summary>
public interface INativeDriverClient
{
    /// <summary>IOCTL_DMSFZ_GET_STATUS.</summary>
    Task<NativeDriverReply<NativeDriverStatus>> GetStatusAsync(CancellationToken cancellationToken);

    /// <summary>IOCTL_DMSFZ_GET_VOLUMES.</summary>
    Task<NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>> GetVolumesAsync(CancellationToken cancellationToken);

    /// <summary>
    /// IOCTL_DMSFZ_SET_NEXT_STATE (protocol 3): commits the next boot's mode in the control block of one filtered volume and returns that volume's
    /// status read back after the commit. The only call of this interface that changes anything; the control device is opened for write for it.
    /// </summary>
    Task<NativeDriverReply<NativeVolumeStatus>> SetNextStateAsync(NativeNextState request, CancellationToken cancellationToken);

    /// <summary>The service control manager's view of the driver (read only).</summary>
    NativeServiceState QueryServiceState();

    /// <summary>State, type and binary path of the service as the SCM sees it. A bare registry key is NOT a service: only this answers "installed".</summary>
    NativeServiceInfo QueryServiceInfo();
}

/// <summary>The default client of a provider built without one: nothing can be reached.</summary>
public sealed class UnavailableNativeDriverClient : INativeDriverClient
{
    private const string Why = "no driver control client is configured";

    public Task<NativeDriverReply<NativeDriverStatus>> GetStatusAsync(CancellationToken cancellationToken) =>
        Task.FromResult(NativeDriverReply<NativeDriverStatus>.Failed(NativeControlDevice.Error, Why));

    public Task<NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>> GetVolumesAsync(CancellationToken cancellationToken) =>
        Task.FromResult(NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Failed(NativeControlDevice.Error, Why));

    public Task<NativeDriverReply<NativeVolumeStatus>> SetNextStateAsync(NativeNextState request, CancellationToken cancellationToken) =>
        Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, Why));

    public NativeServiceState QueryServiceState() => NativeServiceState.Unknown;

    public NativeServiceInfo QueryServiceInfo() => new(NativeServiceState.Unknown, null, null);
}

/// <summary>
/// The real client: <c>CreateFileW</c> + <c>DeviceIoControl</c> (METHOD_BUFFERED) on the control device, and a read only service query.
/// Opens the device for <c>GENERIC_READ</c> only, per call, and closes it again, so no handle is held while the driver could unload.
/// </summary>
public sealed class WindowsNativeDriverClient : INativeDriverClient
{
    private const int ErrorFileNotFound = 2;
    private const int ErrorPathNotFound = 3;
    private const int ErrorAccessDenied = 5;

    public Task<NativeDriverReply<NativeDriverStatus>> GetStatusAsync(CancellationToken cancellationToken)
    {
        NativeDriverReply<byte[]> raw = Call(NativeDriverProtocol.IoctlGetStatus, NativeDriverProtocol.DriverStatusSize);
        if (raw.Value is null)
        {
            return Task.FromResult(NativeDriverReply<NativeDriverStatus>.Failed(raw.Device, raw.Error ?? "failed", raw.Win32Error));
        }

        NativeDriverStatus? status = NativeDriverProtocol.ParseStatus(raw.Value);
        return Task.FromResult(status is null
            ? NativeDriverReply<NativeDriverStatus>.Failed(NativeControlDevice.Error, "the driver's status structure does not match what this engine expects")
            : NativeDriverReply<NativeDriverStatus>.Ok(status));
    }

    public Task<NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>> GetVolumesAsync(CancellationToken cancellationToken)
    {
        // The buffer is the protocol 3 size; a protocol 2 driver answers with its shorter list (StructSize tells which).
        NativeDriverReply<byte[]> raw = Call(NativeDriverProtocol.IoctlGetVolumes, NativeDriverProtocol.VolumeListSize, null, NativeDriverProtocol.VolumeListSizeV2);
        if (raw.Value is null)
        {
            return Task.FromResult(NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Failed(raw.Device, raw.Error ?? "failed", raw.Win32Error));
        }

        IReadOnlyList<NativeVolumeStatus>? list = NativeDriverProtocol.ParseVolumeList(raw.Value);
        return Task.FromResult(list is null
            ? NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Failed(NativeControlDevice.Error, "the driver's volume list does not match what this engine expects")
            : NativeDriverReply<IReadOnlyList<NativeVolumeStatus>>.Ok(list));
    }

    public Task<NativeDriverReply<NativeVolumeStatus>> SetNextStateAsync(NativeNextState request, CancellationToken cancellationToken)
    {
        byte[] input;
        try
        {
            input = NativeDriverProtocol.BuildSetNextState(request);
        }
        catch (ArgumentException ex)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, ex.Message));
        }

        NativeDriverReply<byte[]> raw = Call(NativeDriverProtocol.IoctlSetNextState, NativeDriverProtocol.VolumeStatusSize, input, NativeDriverProtocol.VolumeStatusSize, write: true);
        if (raw.Value is null)
        {
            return Task.FromResult(NativeDriverReply<NativeVolumeStatus>.Failed(raw.Device, raw.Error ?? "failed", raw.Win32Error));
        }

        NativeVolumeStatus? status = NativeDriverProtocol.ParseVolumeStatus(raw.Value);
        return Task.FromResult(status is null
            ? NativeDriverReply<NativeVolumeStatus>.Failed(NativeControlDevice.Error, "the driver's answer to SET_NEXT_STATE does not match what this engine expects")
            : NativeDriverReply<NativeVolumeStatus>.Ok(status));
    }

    public NativeServiceInfo QueryServiceInfo()
    {
        IntPtr manager = NativeDriverMethods.OpenSCManagerW(null, null, NativeDriverMethods.ScManagerConnect);
        if (manager == IntPtr.Zero)
        {
            return new NativeServiceInfo(NativeServiceState.Unknown, null, null);
        }

        try
        {
            IntPtr service = NativeDriverMethods.OpenServiceW(manager, "DmsFreezeFlt", NativeDriverMethods.ServiceQueryStatus | NativeDriverMethods.ServiceQueryConfig);
            if (service == IntPtr.Zero)
            {
                NativeServiceState missing = Marshal.GetLastWin32Error() == NativeDriverMethods.ErrorServiceDoesNotExist ? NativeServiceState.NotInstalled : NativeServiceState.Unknown;
                return new NativeServiceInfo(missing, null, null);
            }

            try
            {
                NativeServiceState state = NativeServiceState.Unknown;
                if (NativeDriverMethods.QueryServiceStatus(service, out NativeDriverMethods.ServiceStatus status))
                {
                    state = status.CurrentState switch
                    {
                        NativeDriverMethods.ServiceStopped => NativeServiceState.Stopped,
                        NativeDriverMethods.ServiceRunning => NativeServiceState.Running,
                        _ => NativeServiceState.Other,
                    };
                }

                NativeDriverMethods.QueryServiceConfigW(service, IntPtr.Zero, 0, out uint needed);
                if (needed == 0 || needed > 65536)
                {
                    return new NativeServiceInfo(state, null, null);
                }

                IntPtr buffer = Marshal.AllocHGlobal((int)needed);
                try
                {
                    if (!NativeDriverMethods.QueryServiceConfigW(service, buffer, needed, out _))
                    {
                        return new NativeServiceInfo(state, null, null);
                    }

                    // QUERY_SERVICE_CONFIGW (x64): dwServiceType @0, dwStartType @4, dwErrorControl @8, lpBinaryPathName @16.
                    uint type = (uint)Marshal.ReadInt32(buffer, 0);
                    string? path = Marshal.PtrToStringUni(Marshal.ReadIntPtr(buffer, 16));
                    return new NativeServiceInfo(state, type, path);
                }
                finally
                {
                    Marshal.FreeHGlobal(buffer);
                }
            }
            finally
            {
                NativeDriverMethods.CloseServiceHandle(service);
            }
        }
        finally
        {
            NativeDriverMethods.CloseServiceHandle(manager);
        }
    }

    public NativeServiceState QueryServiceState()
    {
        IntPtr manager = NativeDriverMethods.OpenSCManagerW(null, null, NativeDriverMethods.ScManagerConnect);
        if (manager == IntPtr.Zero)
        {
            return NativeServiceState.Unknown;
        }

        try
        {
            IntPtr service = NativeDriverMethods.OpenServiceW(manager, "DmsFreezeFlt", NativeDriverMethods.ServiceQueryStatus);
            if (service == IntPtr.Zero)
            {
                return Marshal.GetLastWin32Error() == NativeDriverMethods.ErrorServiceDoesNotExist ? NativeServiceState.NotInstalled : NativeServiceState.Unknown;
            }

            try
            {
                if (!NativeDriverMethods.QueryServiceStatus(service, out NativeDriverMethods.ServiceStatus status))
                {
                    return NativeServiceState.Unknown;
                }

                return status.CurrentState switch
                {
                    NativeDriverMethods.ServiceStopped => NativeServiceState.Stopped,
                    NativeDriverMethods.ServiceRunning => NativeServiceState.Running,
                    _ => NativeServiceState.Other,
                };
            }
            finally
            {
                NativeDriverMethods.CloseServiceHandle(service);
            }
        }
        finally
        {
            NativeDriverMethods.CloseServiceHandle(manager);
        }
    }

    private static NativeDriverReply<byte[]> Call(uint ioctl, int outputSize, byte[]? input = null, int? minimumReturned = null, bool write = false)
    {
        using SafeFileHandle handle = NativeDriverMethods.CreateFileW(
            NativeDriverProtocol.DeviceUserName, write ? NativeDriverMethods.GenericRead | NativeDriverMethods.GenericWrite : NativeDriverMethods.GenericRead,
            NativeDriverMethods.ShareReadWrite, IntPtr.Zero, NativeDriverMethods.OpenExisting, 0, IntPtr.Zero);
        if (handle.IsInvalid)
        {
            int code = Marshal.GetLastWin32Error();
            return Classify(code, $"cannot open {NativeDriverProtocol.DeviceUserName}");
        }

        var buffer = new byte[outputSize];
        if (!NativeDriverMethods.DeviceIoControl(handle, ioctl, input, (uint)(input?.Length ?? 0), buffer, (uint)buffer.Length, out uint returned, IntPtr.Zero))
        {
            return Classify(Marshal.GetLastWin32Error(), $"DeviceIoControl 0x{ioctl:X8} failed");
        }

        int needed = minimumReturned ?? outputSize;
        return returned < needed
            ? NativeDriverReply<byte[]>.Failed(NativeControlDevice.Error, $"DeviceIoControl 0x{ioctl:X8} returned {returned} of {needed} bytes")
            : NativeDriverReply<byte[]>.Ok(buffer.AsSpan(0, (int)returned).ToArray());
    }

    private static NativeDriverReply<byte[]> Classify(int win32, string what)
    {
        string text = $"{what} (Win32 error {win32}: {new Win32Exception(win32).Message})";
        NativeControlDevice device = win32 switch
        {
            ErrorFileNotFound or ErrorPathNotFound => NativeControlDevice.Absent,
            ErrorAccessDenied => NativeControlDevice.AccessDenied,
            _ => NativeControlDevice.Error,
        };
        return NativeDriverReply<byte[]>.Failed(device, text, win32);
    }
}

/// <summary>P/Invoke surface of the driver client. Read only calls.</summary>
internal static class NativeDriverMethods
{
    internal const uint GenericRead = 0x80000000;
    internal const uint GenericWrite = 0x40000000;
    internal const uint ShareReadWrite = 3;
    internal const uint OpenExisting = 3;
    internal const uint ScManagerConnect = 0x1;
    internal const uint ServiceQueryStatus = 0x4;
    internal const uint ServiceQueryConfig = 0x1;
    internal const uint ServiceStopped = 1;
    internal const uint ServiceRunning = 4;
    internal const int ErrorServiceDoesNotExist = 1060;

    [StructLayout(LayoutKind.Sequential)]
    internal struct ServiceStatus
    {
        public uint ServiceType;
        public uint CurrentState;
        public uint ControlsAccepted;
        public uint Win32ExitCode;
        public uint ServiceSpecificExitCode;
        public uint CheckPoint;
        public uint WaitHint;
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern SafeFileHandle CreateFileW(
        string fileName, uint desiredAccess, uint shareMode, IntPtr securityAttributes, uint creationDisposition, uint flags, IntPtr template);

    [DllImport("kernel32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool DeviceIoControl(
        SafeFileHandle device, uint code, byte[]? inBuffer, uint inSize, byte[] outBuffer, uint outSize, out uint returned, IntPtr overlapped);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern IntPtr OpenSCManagerW(string? machine, string? database, uint access);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern IntPtr OpenServiceW(IntPtr manager, string name, uint access);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool QueryServiceStatus(IntPtr service, out ServiceStatus status);

    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool QueryServiceConfigW(IntPtr service, IntPtr buffer, uint bufferSize, out uint bytesNeeded);

    [DllImport("advapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    internal static extern bool CloseServiceHandle(IntPtr handle);

    // ---- Device manager (volume devnodes and their UpperFilters) ----

    // cfgmgr32.h: every CM_DRP_* value is the SPDRP_* value plus one (SPDRP_PHYSICAL_DEVICE_OBJECT_NAME is 0x0E).
    internal const uint CmDrpPhysicalDeviceObjectName = 0x0000000F;
    internal const uint CmDrpUpperFilters = 0x00000012;
    internal const uint CmGetIdListFilterEnumerator = 0x1;
    internal const uint CrSuccess = 0;
    internal const uint CrBufferSmall = 0x1A;
    internal const uint CrNoSuchValue = 0x25;

    [DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
    internal static extern uint CM_Get_Device_ID_List_SizeW(out uint length, string? filter, uint flags);

    [DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
    internal static extern uint CM_Get_Device_ID_ListW(string? filter, [Out] char[] buffer, uint length, uint flags);

    [DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
    internal static extern uint CM_Locate_DevNodeW(out uint devInst, string deviceId, uint flags);

    [DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
    internal static extern uint CM_Get_DevNode_Registry_PropertyW(uint devInst, uint property, out uint regDataType, byte[]? buffer, ref uint length, uint flags);

    [DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
    internal static extern uint CM_Set_DevNode_Registry_PropertyW(uint devInst, uint property, byte[]? buffer, uint length, uint flags);

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    internal static extern uint QueryDosDeviceW(string deviceName, [Out] char[] targetPath, uint maxChars);
}
