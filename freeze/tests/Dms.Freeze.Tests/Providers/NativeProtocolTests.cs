using System.Buffers.Binary;
using System.Runtime.InteropServices;
using System.Text;
using Dms.Freeze.Core.Providers.Native;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// The user mode copy of freeze/driver/include/DmsFreezeFltIoctl.h. The sizes and offsets here are the ones the driver asserts with
/// <c>C_ASSERT</c> (DmsFreezeFlt.c); a change on either side breaks a test on that side.
/// </summary>
public class NativeProtocolTests
{
    [Fact]
    public void The_structure_sizes_are_pinned_to_the_header()
    {
        // DMSFZ_DRIVER_STATUS: 5 x u32 (20) + 4 padding + 3 x u64 (24) + wchar[32] (64).
        Assert.Equal(112, NativeDriverProtocol.DriverStatusSize);
        Assert.Equal(5 * 4 + 4 + 3 * 8 + 32 * 2, NativeDriverProtocol.DriverStatusSize);

        // DMSFZ_VOLUME_STATUS of protocol 2: wchar[200] (400) + 4 x u32 (16) + 6 x u64 (48) = 464.
        Assert.Equal(464, NativeDriverProtocol.VolumeStatusSizeV2);
        Assert.Equal(200 * 2 + 4 * 4 + 6 * 8, NativeDriverProtocol.VolumeStatusSizeV2);

        // Protocol 3 appends 6 x u32 (24) and 3 x u64 (24): 512 (PHASE6_DESIGN.md section 7).
        Assert.Equal(512, NativeDriverProtocol.VolumeStatusSize);
        Assert.Equal(NativeDriverProtocol.VolumeStatusSizeV2 + 6 * 4 + 3 * 8, NativeDriverProtocol.VolumeStatusSize);
        Assert.Equal(0, NativeDriverProtocol.VolumeStatusSize % 8);

        // DMSFZ_VOLUME_LIST: StructSize + Count + 16 entries.
        Assert.Equal(8 + 16 * 512, NativeDriverProtocol.VolumeListSize);
        Assert.Equal(8200, NativeDriverProtocol.VolumeListSize);
        Assert.Equal(7432, NativeDriverProtocol.VolumeListSizeV2);

        // DMSFZ_SET_NEXT_STATE: 4 x u32 + wchar[200] = 416.
        Assert.Equal(416, NativeDriverProtocol.SetNextStateSize);
    }

    [Fact]
    public void The_constants_match_the_header()
    {
        Assert.Equal(3u, NativeDriverProtocol.ProtocolVersion);
        Assert.Equal(2u, NativeDriverProtocol.MinProtocolVersion);
        Assert.Equal(0x2u, NativeDriverProtocol.CapRamOverlay);
        Assert.Equal(0x4u, NativeDriverProtocol.CapDiskOverlay);
        Assert.Equal(0x8u, NativeDriverProtocol.CapSystemVolume);
        Assert.Equal(0x10u, NativeDriverProtocol.CapPassThroughRanges);
        Assert.Equal(0x20u, NativeDriverProtocol.CapControlBlock);
        Assert.Equal(0x40u, NativeDriverProtocol.CapOverlayEncryption);
        Assert.Equal(16, NativeDriverProtocol.MaxVolumes);
        Assert.Equal(@"\\.\DmsFreezeFlt", NativeDriverProtocol.DeviceUserName);

        // CTL_CODE(0x8F5A, function, METHOD_BUFFERED (0), FILE_READ_ACCESS (1)) = (type << 16) | (access << 14) | (function << 2) | method
        static uint CtlCode(uint type, uint function) => (type << 16) | (1u << 14) | (function << 2);
        Assert.Equal(NativeDriverProtocol.IoctlGetStatus, CtlCode(0x8F5A, 0x800));
        Assert.Equal(NativeDriverProtocol.IoctlGetVolumes, CtlCode(0x8F5A, 0x801));

        // CTL_CODE(0x8F5A, 0x810, METHOD_BUFFERED, FILE_WRITE_ACCESS (2)).
        Assert.Equal(0x8F5AA040u, NativeDriverProtocol.IoctlSetNextState);
        Assert.Equal(NativeDriverProtocol.IoctlSetNextState, (0x8F5Au << 16) | (2u << 14) | (0x810u << 2));
    }

    [Fact]
    public void The_device_manager_property_codes_are_the_cfgmgr32_values_not_the_setupapi_ones()
    {
        // cfgmgr32.h: CM_DRP_x = SPDRP_x + 1. Using SPDRP_PHYSICAL_DEVICE_OBJECT_NAME (0x0E) reads CM_DRP_LOCATION_INFORMATION instead
        // and no volume letter resolves (seen on the lab VM, 2026-11-30).
        Assert.Equal(0x0Fu, NativeDriverMethods.CmDrpPhysicalDeviceObjectName);
        Assert.Equal(0x12u, NativeDriverMethods.CmDrpUpperFilters);
    }

    [Fact]
    public void A_hand_built_status_buffer_is_parsed_field_by_field()
    {
        var buffer = new byte[112];
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(0), 112);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(4), 2);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(8), 2);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(12), 3);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(16), 1);
        BinaryPrimitives.WriteUInt64LittleEndian(buffer.AsSpan(24), 111);
        BinaryPrimitives.WriteUInt64LittleEndian(buffer.AsSpan(32), 222);
        BinaryPrimitives.WriteUInt64LittleEndian(buffer.AsSpan(40), 333);
        Encoding.Unicode.GetBytes("0.2.0-phase5").CopyTo(buffer, 48);

        NativeDriverStatus? status = NativeDriverProtocol.ParseStatus(buffer);

        Assert.NotNull(status);
        Assert.Equal(2u, status!.ProtocolVersion);
        Assert.True(status.HasRamOverlay);
        Assert.Equal(3u, status.AttachedVolumes);
        Assert.Equal(1u, status.AttachFailures);
        Assert.Equal(111UL, status.ReadsPassed);
        Assert.Equal(222UL, status.WritesPassed);
        Assert.Equal(333UL, status.OtherRequestsPassed);
        Assert.Equal("0.2.0-phase5", status.DriverVersion);
    }

    [Fact]
    public void A_status_buffer_with_the_wrong_size_or_struct_size_is_rejected()
    {
        Assert.Null(NativeDriverProtocol.ParseStatus(new byte[111]));
        var wrong = new byte[112];
        BinaryPrimitives.WriteUInt32LittleEndian(wrong, 96);
        Assert.Null(NativeDriverProtocol.ParseStatus(wrong));
    }

    private static byte[] VolumeList(params (string Id, uint State, uint Level, int LastError, ulong Max, ulong Used)[] volumes) =>
        VolumeList(protocol3: false, volumes);

    private static byte[] VolumeList(bool protocol3, params (string Id, uint State, uint Level, int LastError, ulong Max, ulong Used)[] volumes)
    {
        int entrySize = protocol3 ? 512 : 464;
        var buffer = new byte[8 + 16 * entrySize];
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(0), (uint)buffer.Length);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(4), (uint)volumes.Length);
        for (int i = 0; i < volumes.Length; i++)
        {
            Span<byte> entry = buffer.AsSpan(8 + i * entrySize, entrySize);
            Encoding.Unicode.GetBytes(volumes[i].Id).CopyTo(entry);
            BinaryPrimitives.WriteUInt32LittleEndian(entry[400..], volumes[i].State);
            BinaryPrimitives.WriteUInt32LittleEndian(entry[404..], volumes[i].Level);
            BinaryPrimitives.WriteInt32LittleEndian(entry[408..], volumes[i].LastError);
            BinaryPrimitives.WriteUInt32LittleEndian(entry[412..], 4096);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[416..], 1000);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[424..], volumes[i].Max);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[432..], volumes[i].Used);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[440..], 7);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[448..], 8);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[456..], 9);
        }

        return buffer;
    }

    [Fact]
    public void A_hand_built_volume_list_is_parsed_and_only_count_entries_are_returned()
    {
        byte[] buffer = VolumeList(
            (@"STORAGE\VOLUME\{AAAA}#0000000000100000", 1, 2, 0, 512UL << 20, 100UL << 20),
            (@"STORAGE\VOLUME\{BBBB}#0000000004E00000", 2, 0, unchecked((int)0xC000009A), 0, 0));

        IReadOnlyList<NativeVolumeStatus>? list = NativeDriverProtocol.ParseVolumeList(buffer);

        Assert.NotNull(list);
        Assert.Equal(2, list!.Count);
        Assert.Equal(@"STORAGE\VOLUME\{AAAA}#0000000000100000", list[0].InstanceId);
        Assert.Equal((uint)NativeVolumeState.Protected, list[0].State);
        Assert.Equal((uint)NativeOverlayLevel.Critical, list[0].Level);
        Assert.Equal(4096u, list[0].SectorSize);
        Assert.Equal(1000UL, list[0].VolumeBytes);
        Assert.Equal(512UL << 20, list[0].OverlayMaxBytes);
        Assert.Equal(100UL << 20, list[0].OverlayUsedBytes);
        Assert.Equal(7UL, list[0].WritesRedirected);
        Assert.Equal(8UL, list[0].WritesFailed);
        Assert.Equal(9UL, list[0].ReadsServed);
        Assert.Equal((uint)NativeVolumeState.ProtectionFailed, list[1].State);
        Assert.Equal(unchecked((int)0xC000009A), list[1].LastError);
    }

    [Fact]
    public void A_volume_list_with_a_bad_size_or_count_is_rejected()
    {
        Assert.Null(NativeDriverProtocol.ParseVolumeList(new byte[100]));

        byte[] badSize = VolumeList();
        BinaryPrimitives.WriteUInt32LittleEndian(badSize, 4);
        Assert.Null(NativeDriverProtocol.ParseVolumeList(badSize));

        byte[] badCount = VolumeList();
        BinaryPrimitives.WriteUInt32LittleEndian(badCount.AsSpan(4), 17);
        Assert.Null(NativeDriverProtocol.ParseVolumeList(badCount));
    }

    [Fact]
    public void An_instance_id_that_fills_the_field_without_a_terminator_is_still_read()
    {
        string full = new('X', 200);
        byte[] buffer = VolumeList((full, 0, 0, 0, 0, 0));
        Assert.Equal(full, NativeDriverProtocol.ParseVolumeList(buffer)![0].InstanceId);
    }

    [Fact]
    public void Multi_sz_buffers_round_trip_and_an_empty_list_is_empty()
    {
        string[] filters = ["PartMgrFilter", "DmsFreezeFlt"];
        byte[] bytes = DeviceManagerBuffers.BuildMultiSz(filters);

        Assert.Equal(filters, DeviceManagerBuffers.ParseMultiSz(bytes));
        Assert.Equal((("PartMgrFilter\0DmsFreezeFlt\0\0").Length) * 2, bytes.Length);
        Assert.Empty(DeviceManagerBuffers.BuildMultiSz([]));
        Assert.Empty(DeviceManagerBuffers.ParseMultiSz(Encoding.Unicode.GetBytes("\0\0")));
    }

    [Fact]
    public void A_device_id_list_is_split_and_volume_ids_are_recognised()
    {
        char[] list = ("STORAGE\\VOLUME\\{1}#0000000000100000\0STORAGE\\Volume\\{2}#0000000004E00000\0STORAGE\\OTHER\\x\0\0 junk").ToCharArray();

        IReadOnlyList<string> ids = DeviceManagerBuffers.ParseDeviceIdList(list);

        Assert.Equal(3, ids.Count);
        Assert.Equal(2, ids.Count(DeviceManagerBuffers.IsVolumeInstanceId));
    }

    [Fact]
    public void A_property_string_is_cut_at_the_terminator()
    {
        Assert.Equal(@"\Device\HarddiskVolume5", DeviceManagerBuffers.ParseSz(Encoding.Unicode.GetBytes("\\Device\\HarddiskVolume5\0\0")));
    }

    [Fact]
    public void The_managed_marshalling_assumption_of_x64_alignment_holds_on_this_runtime()
    {
        // The decoder reads fixed offsets. This guards the assumption behind them (a 64 bit process, 8 byte aligned u64).
        Assert.Equal(8, IntPtr.Size);
        Assert.Equal(8, Marshal.SizeOf<ulong>());
    }
}
