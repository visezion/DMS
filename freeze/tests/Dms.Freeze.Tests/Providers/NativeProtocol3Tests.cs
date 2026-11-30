using System.Buffers.Binary;
using System.Text;
using Dms.Freeze.Core.Providers.Native;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// The pure encoders and parsers of driver protocol 3 (PHASE6_DESIGN.md sections 3, 4 and 7): CRC32C, the layout blob, the control block records
/// and the protocol 3 structures. The CRC32C and control record vectors are the ones of <c>storage-engine/tests</c>.
/// </summary>
public class NativeProtocol3Tests
{
    private static byte[] Hex(string text) => Convert.FromHexString(text);

    // ------------------------------------------------------------------------------------------------------------
    // CRC32C
    // ------------------------------------------------------------------------------------------------------------

    [Fact]
    public void Crc32C_matches_the_vectors_of_the_storage_engine()
    {
        // test_basic.c crc32c_vectors: the standard check value and RFC 3720 (iSCSI) appendix B.4.
        Assert.Equal(0xE3069283u, Crc32C.Compute("123456789"u8));
        Assert.Equal(0u, Crc32C.Compute([]));
        Assert.Equal(0x8A9136AAu, Crc32C.Compute(new byte[32]));
        Assert.Equal(0x62A8AB43u, Crc32C.Compute(Enumerable.Repeat((byte)0xFF, 32).ToArray()));
        Assert.Equal(0x46DD794Eu, Crc32C.Compute(Enumerable.Range(0, 32).Select(i => (byte)i).ToArray()));
        Assert.Equal(0x113FDB5Cu, Crc32C.Compute(Enumerable.Range(0, 32).Select(i => (byte)(31 - i)).ToArray()));
    }

    [Fact]
    public void Crc32C_extends_at_every_split_point()
    {
        byte[] data = Enumerable.Range(0, 100).Select(i => (byte)(i * 7 + 3)).ToArray();
        uint whole = Crc32C.Compute(data);
        for (int i = 0; i <= data.Length; i++)
        {
            Assert.Equal(whole, Crc32C.Extend(Crc32C.Compute(data.AsSpan(0, i)), data.AsSpan(i)));
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // The control block
    // ------------------------------------------------------------------------------------------------------------

    private const string DocumentedRecord =
        "444d53465a43544c010000004000000005000000000000002a00000000000000" +
        "03000000020000000300000000000000000000000000000000000000b9920342";

    private const string FirstBootRecord =
        "444d53465a43544c010000004000000001000000000000000100000000000000" +
        "0100000000000000000000000000000000000000000000000000000074d9f905";

    [Fact]
    public void The_control_record_encoder_produces_the_documented_bytes()
    {
        // test_ctl.c: mode 3, 2 restarts, generation 42, flags 3, sequence 5.
        byte[] record = ControlBlock.EncodeRecord(new ControlState(ControlState.ModeThawedRestarts, 2, 42, ControlState.FlagLocked | ControlState.FlagMaintenance), 5);
        Assert.Equal(Hex(DocumentedRecord), record);
        Assert.Equal(0x420392B9u, Crc32C.Compute(record.AsSpan(0, 60)));

        // The record the very first boot of a fresh medium writes: frozen, generation 1, sequence 1.
        byte[] first = ControlBlock.EncodeRecord(new ControlState(ControlState.ModeFrozen, 0, 1, 0), 1);
        Assert.Equal(Hex(FirstBootRecord), first);
        Assert.Equal(0x05F9D974u, Crc32C.Compute(first.AsSpan(0, 60)));
    }

    [Fact]
    public void The_control_record_decoder_reads_the_documented_bytes_and_rejects_any_flipped_bit()
    {
        byte[] bytes = Hex(DocumentedRecord);
        Assert.True(ControlBlock.TryDecodeRecord(bytes, out ControlState? state, out ulong sequence));
        Assert.Equal(new ControlState(3, 2, 42, 3), state);
        Assert.Equal(5UL, sequence);

        for (int offset = 0; offset < ControlBlock.RecordSize; offset++)
        {
            for (int bit = 0; bit < 8; bit++)
            {
                byte[] bad = (byte[])bytes.Clone();
                bad[offset] ^= (byte)(1 << bit);
                Assert.False(ControlBlock.TryDecodeRecord(bad, out _, out _), $"byte {offset} bit {bit}");
            }
        }
    }

    [Fact]
    public void A_record_with_impossible_fields_or_a_wrong_version_is_rejected_even_with_a_valid_crc()
    {
        byte[] Rebuild(Action<byte[]> change)
        {
            byte[] record = ControlBlock.EncodeRecord(new ControlState(ControlState.ModeThawed, 0, 1, 0), 2);
            change(record);
            BinaryPrimitives.WriteUInt32LittleEndian(record.AsSpan(0x3C), Crc32C.Compute(record.AsSpan(0, 0x3C)));
            return record;
        }

        Assert.False(ControlBlock.TryDecodeRecord(Rebuild(r => BinaryPrimitives.WriteUInt32LittleEndian(r.AsSpan(0x20), 0)), out _, out _));
        Assert.False(ControlBlock.TryDecodeRecord(Rebuild(r => BinaryPrimitives.WriteUInt32LittleEndian(r.AsSpan(0x20), 4)), out _, out _));
        Assert.False(ControlBlock.TryDecodeRecord(Rebuild(r => BinaryPrimitives.WriteUInt32LittleEndian(r.AsSpan(0x24), 3)), out _, out _), "restarts with mode 2");
        Assert.False(ControlBlock.TryDecodeRecord(Rebuild(r => BinaryPrimitives.WriteUInt32LittleEndian(r.AsSpan(0x08), 2)), out _, out _), "unknown version");
        Assert.False(ControlBlock.TryDecodeRecord(Rebuild(r => BinaryPrimitives.WriteUInt32LittleEndian(r.AsSpan(0x0C), 128)), out _, out _), "wrong record size");
        Assert.Throws<ArgumentException>(() => ControlBlock.EncodeRecord(new ControlState(ControlState.ModeThawedRestarts, 0, 0, 0), 1));
        Assert.Throws<ArgumentException>(() => ControlBlock.EncodeRecord(new ControlState(ControlState.ModeThawedRestarts, 51, 0, 0), 1));
    }

    [Fact]
    public void The_initial_region_has_the_first_record_in_slot_A_and_an_erased_slot_B()
    {
        byte[] region = ControlBlock.InitialRegion(new ControlState(ControlState.ModeThawed, 0, 0, 0));

        Assert.Equal(8192, region.Length);
        Assert.True(ControlBlock.TryDecodeRecord(region.AsSpan(0, 64), out ControlState? state, out ulong sequence));
        Assert.Equal(ControlState.ModeThawed, state!.Mode);
        Assert.Equal(1UL, sequence);
        Assert.All(region.AsSpan(64, 4096 - 64).ToArray(), b => Assert.Equal(0, b));
        Assert.All(region.AsSpan(4096).ToArray(), b => Assert.Equal(0, b));
        Assert.Equal(0, ControlBlock.Read(region)!.Value.Slot);
    }

    [Fact]
    public void The_highest_valid_sequence_wins_and_an_update_writes_the_inactive_slot()
    {
        byte[] region = ControlBlock.InitialRegion(new ControlState(ControlState.ModeFrozen, 0, 7, 0));

        (int offset, byte[] slot) = ControlBlock.NextCommit(region, new ControlState(ControlState.ModeThawed, 0, 7, 0));
        Assert.Equal(4096, offset); // slot A is active, so B is written
        Assert.Equal(4096, slot.Length);
        slot.CopyTo(region, offset);

        var now = ControlBlock.Read(region)!.Value;
        Assert.Equal(ControlState.ModeThawed, now.State.Mode);
        Assert.Equal(2UL, now.Sequence);
        Assert.Equal(1, now.Slot);

        (int next, _) = ControlBlock.NextCommit(region, new ControlState(ControlState.ModeFrozen, 0, 7, 0));
        Assert.Equal(0, next); // and back to A
    }

    [Fact]
    public void A_torn_slot_leaves_the_previous_committed_state_and_two_bad_slots_fail_safe_to_frozen()
    {
        byte[] region = ControlBlock.InitialRegion(new ControlState(ControlState.ModeThawed, 0, 3, 0));
        (int offset, byte[] slot) = ControlBlock.NextCommit(region, new ControlState(ControlState.ModeFrozen, 0, 3, 0));
        slot.CopyTo(region, offset);
        region[offset + 20] ^= 0xFF; // tear the new slot

        Assert.Equal(ControlState.ModeThawed, ControlBlock.Read(region)!.Value.State.Mode);

        region[10] ^= 0xFF; // and the old one
        Assert.Null(ControlBlock.Read(region));
        Assert.Equal(ControlState.ModeFrozen, ControlState.FailSafe.Mode);
    }

    // ------------------------------------------------------------------------------------------------------------
    // The layout blob
    // ------------------------------------------------------------------------------------------------------------

    private static NativeLayout SampleLayout() => new(
        NativeLayout.OverlayDisk, 4096, NativeLayout.FlagSystemVolume | NativeLayout.FlagEncryptOverlay, 512,
        [
            new LayoutExtent(1_048_576, 1_048_576, LayoutExtentKind.Control),
            new LayoutExtent(8_388_608, 4_294_967_296, LayoutExtentKind.Overlay),
            new LayoutExtent(5_000_000_000UL / 512 * 512, 272_629_760, LayoutExtentKind.StateSpace),
        ]);

    [Fact]
    public void The_layout_blob_has_the_documented_layout_byte_for_byte()
    {
        var layout = new NativeLayout(
            NativeLayout.OverlayRam, 1024, NativeLayout.FlagEncryptOverlay, 4096,
            [new LayoutExtent(0x0010_0000, 0x0010_0000, LayoutExtentKind.Control)]);

        byte[] blob = layout.Encode();

        Assert.Equal(32 + 24 + 4, blob.Length);
        Assert.Equal(0x4C5A4644u, BinaryPrimitives.ReadUInt32LittleEndian(blob));        // magic "DFZL"
        Assert.Equal("DFZL", Encoding.ASCII.GetString(blob, 0, 4));
        Assert.Equal(1u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(4)));       // version
        Assert.Equal(32u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(8)));      // header size
        Assert.Equal(1u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(12)));      // extent count
        Assert.Equal(1u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(16)));      // overlay type RAM
        Assert.Equal(1024u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(20)));   // overlay MiB
        Assert.Equal(2u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(24)));      // flags
        Assert.Equal(4096u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(28)));   // sector size
        Assert.Equal(0x0010_0000UL, BinaryPrimitives.ReadUInt64LittleEndian(blob.AsSpan(32)));
        Assert.Equal(0x0010_0000UL, BinaryPrimitives.ReadUInt64LittleEndian(blob.AsSpan(40)));
        Assert.Equal(1u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(48)));      // kind control
        Assert.Equal(0u, BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(52)));      // reserved
        Assert.Equal(Crc32C.Compute(blob.AsSpan(0, 56)), BinaryPrimitives.ReadUInt32LittleEndian(blob.AsSpan(56)));
    }

    [Fact]
    public void A_layout_round_trips_and_a_disk_layout_reports_its_pass_through_bytes()
    {
        NativeLayout layout = SampleLayout();

        Assert.True(NativeLayout.TryParse(layout.Encode(), out NativeLayout? parsed, out string? error), error);
        Assert.Equal(layout.OverlayType, parsed!.OverlayType);
        Assert.Equal(layout.OverlayMb, parsed.OverlayMb);
        Assert.Equal(layout.Flags, parsed.Flags);
        Assert.Equal(layout.SectorSize, parsed.SectorSize);
        Assert.Equal(layout.Extents, parsed.Extents);
        Assert.True(parsed.IsSystemVolume);
        Assert.True(parsed.IsDiskOverlay);
        Assert.Equal(1_048_576UL + 4_294_967_296UL + 272_629_760UL, parsed.PassThroughBytes);
    }

    [Fact]
    public void A_damaged_blob_is_rejected_for_the_reason_the_driver_would_give()
    {
        byte[] good = SampleLayout().Encode();

        byte[] Mutated(int offset, byte value)
        {
            byte[] copy = (byte[])good.Clone();
            copy[offset] = value;
            return copy;
        }

        Assert.False(NativeLayout.TryParse(Mutated(0, 0), out _, out string? magic)); Assert.Equal("bad magic", magic);
        Assert.False(NativeLayout.TryParse(Mutated(4, 2), out _, out string? version)); Assert.Equal("unsupported version", version);
        Assert.False(NativeLayout.TryParse(Mutated(8, 40), out _, out string? header)); Assert.Equal("bad header size", header);
        Assert.False(NativeLayout.TryParse(Mutated(12, 0), out _, out string? count0)); Assert.Contains("extent count", count0);
        Assert.False(NativeLayout.TryParse(Mutated(40, 0xFF), out _, out string? crc)); Assert.Equal("bad checksum", crc);
        Assert.False(NativeLayout.TryParse(good.AsSpan(0, good.Length - 1), out _, out string? shortBlob)); Assert.Contains("does not match", shortBlob);
        Assert.False(NativeLayout.TryParse(new byte[10], out _, out _));

        // Too many extents (1025) is rejected by count, before anything else.
        byte[] many = (byte[])good.Clone();
        BinaryPrimitives.WriteUInt32LittleEndian(many.AsSpan(12), 1025);
        Assert.False(NativeLayout.TryParse(many, out _, out string? tooMany));
        Assert.Contains("extent count", tooMany);
    }

    [Fact]
    public void The_layout_rules_of_section_3_are_enforced()
    {
        LayoutExtent control = new(1_048_576, 8192, LayoutExtentKind.Control);

        // exactly one control extent of at least 8 KiB
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [new LayoutExtent(0, 4096, LayoutExtentKind.Control)]).Validate());
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [new LayoutExtent(0, 8192, LayoutExtentKind.StateSpace)]).Validate());
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [control, new LayoutExtent(2_097_152, 8192, LayoutExtentKind.Control)]).Validate());
        Assert.Null(new NativeLayout(1, 64, 2, 512, [control]).Validate());

        // a disk overlay needs an overlay extent; a RAM overlay does not
        Assert.NotNull(new NativeLayout(2, 64, 2, 512, [control]).Validate());
        Assert.Null(new NativeLayout(2, 64, 2, 512, [control, new LayoutExtent(2_097_152, 1_048_576, LayoutExtentKind.Overlay)]).Validate());

        // overlay type 1 or 2 only; sector sizes 512 to 4096
        Assert.NotNull(new NativeLayout(3, 64, 2, 512, [control]).Validate());
        Assert.NotNull(new NativeLayout(1, 64, 2, 100, [control]).Validate());

        // sector aligned, non empty
        Assert.NotNull(new NativeLayout(1, 64, 2, 4096, [new LayoutExtent(1_048_576 + 512, 8192, LayoutExtentKind.Control)]).Validate());
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [control, new LayoutExtent(4_194_304, 0, LayoutExtentKind.StateSpace)]).Validate());

        // no overlap (in any order)
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [control, new LayoutExtent(1_048_576 + 4096, 8192, LayoutExtentKind.StateSpace)]).Validate());
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [new LayoutExtent(1_048_576 + 4096, 8192, LayoutExtentKind.StateSpace), control]).Validate());

        // inside the volume
        Assert.NotNull(new NativeLayout(1, 64, 2, 512, [control]).Validate(volumeBytes: 1_048_576));
        Assert.Null(new NativeLayout(1, 64, 2, 512, [control]).Validate(volumeBytes: 1_048_576 + 8192));
        Assert.Throws<ArgumentException>(() => new NativeLayout(1, 64, 2, 512, [new LayoutExtent(0, 4096, LayoutExtentKind.Control)]).Encode());
    }

    // ------------------------------------------------------------------------------------------------------------
    // Protocol 3 structures
    // ------------------------------------------------------------------------------------------------------------

    private static byte[] Volume3(string id, uint overlayType, uint flags, uint session, uint next, uint restarts, uint control, ulong generation, ulong passBytes, ulong passWrites)
    {
        var entry = new byte[512];
        Encoding.Unicode.GetBytes(id).CopyTo(entry, 0);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(400), 1);       // State protected
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(412), 512);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(464), overlayType);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(468), flags);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(472), session);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(476), next);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(480), restarts);
        BinaryPrimitives.WriteUInt32LittleEndian(entry.AsSpan(484), control);
        BinaryPrimitives.WriteUInt64LittleEndian(entry.AsSpan(488), generation);
        BinaryPrimitives.WriteUInt64LittleEndian(entry.AsSpan(496), passBytes);
        BinaryPrimitives.WriteUInt64LittleEndian(entry.AsSpan(504), passWrites);
        return entry;
    }

    [Fact]
    public void A_protocol_3_volume_entry_is_parsed_field_by_field_at_the_documented_offsets()
    {
        byte[] entry = Volume3(@"STORAGE\VOLUME\{AAAA}#0000000000100000", 2, 0x1 | 0x2 | 0x4 | 0x8, 1, 3, 2, 0, 77, 4_294_967_296UL, 12);

        NativeVolumeStatus? status = NativeDriverProtocol.ParseVolumeStatus(entry);

        Assert.NotNull(status);
        Assert.True(status!.Protocol3);
        Assert.Equal(2u, status.OverlayType);
        Assert.Equal(0xFu, status.Flags);
        Assert.True(status.IsSystemVolume);
        Assert.True(status.LayoutPresent);
        Assert.False(status.LayoutInvalid);
        Assert.True(status.OverlayEncrypted);
        Assert.True(status.HasControlBlock);
        Assert.Equal(1u, status.SessionMode);
        Assert.Equal(3u, status.NextMode);
        Assert.Equal(2u, status.ThawRestartsRemaining);
        Assert.Equal(0u, status.ControlStatus);
        Assert.Equal(77UL, status.Generation);
        Assert.Equal(4_294_967_296UL, status.PassThroughBytes);
        Assert.Equal(12UL, status.PassThroughWrites);
        Assert.Equal(@"STORAGE\VOLUME\{AAAA}#0000000000100000", status.InstanceId);
        Assert.Null(NativeDriverProtocol.ParseVolumeStatus(new byte[511]));
    }

    [Fact]
    public void A_volume_with_an_invalid_layout_does_not_have_a_control_block()
    {
        NativeVolumeStatus invalid = NativeDriverProtocol.ParseVolumeStatus(Volume3("x", 0, 0x4 | 0x10, 0, 0, 0, 3, 0, 0, 0))!;
        Assert.True(invalid.LayoutInvalid);
        Assert.False(invalid.HasControlBlock);

        NativeVolumeStatus none = NativeDriverProtocol.ParseVolumeStatus(Volume3("x", 0, 0, 0, 0, 0, 3, 0, 0, 0))!;
        Assert.False(none.HasControlBlock);
    }

    [Fact]
    public void The_protocol_3_list_is_8200_bytes_and_a_protocol_2_list_is_still_read()
    {
        var list3 = new byte[NativeDriverProtocol.VolumeListSize];
        BinaryPrimitives.WriteUInt32LittleEndian(list3, (uint)list3.Length);
        BinaryPrimitives.WriteUInt32LittleEndian(list3.AsSpan(4), 2);
        Volume3("A", 1, 0, 1, 1, 0, 0, 1, 0, 0).CopyTo(list3, 8);
        Volume3("B", 2, 0x4, 2, 2, 0, 0, 9, 5, 0).CopyTo(list3, 8 + 512);

        IReadOnlyList<NativeVolumeStatus>? parsed = NativeDriverProtocol.ParseVolumeList(list3);

        Assert.Equal(2, parsed!.Count);
        Assert.All(parsed, v => Assert.True(v.Protocol3));
        Assert.Equal("B", parsed[1].InstanceId);
        Assert.Equal(9UL, parsed[1].Generation);

        // A protocol 2 driver answers with its 7432 byte list: no protocol 3 member is invented.
        var list2 = new byte[NativeDriverProtocol.VolumeListSizeV2];
        BinaryPrimitives.WriteUInt32LittleEndian(list2, (uint)list2.Length);
        BinaryPrimitives.WriteUInt32LittleEndian(list2.AsSpan(4), 1);
        Encoding.Unicode.GetBytes("OLD").CopyTo(list2, 8);
        NativeVolumeStatus old = NativeDriverProtocol.ParseVolumeList(list2)!.Single();
        Assert.False(old.Protocol3);
        Assert.Equal("OLD", old.InstanceId);
        Assert.Equal(0u, old.NextMode);
        Assert.False(old.HasControlBlock);

        // A struct size that is neither is rejected, and so is a buffer shorter than its own struct size.
        BinaryPrimitives.WriteUInt32LittleEndian(list3, 9000);
        Assert.Null(NativeDriverProtocol.ParseVolumeList(list3));
        BinaryPrimitives.WriteUInt32LittleEndian(list3, (uint)NativeDriverProtocol.VolumeListSize);
        Assert.Null(NativeDriverProtocol.ParseVolumeList(list3.AsSpan(0, 4000)));
    }

    [Fact]
    public void SET_NEXT_STATE_input_is_416_bytes_with_the_documented_offsets()
    {
        byte[] input = NativeDriverProtocol.BuildSetNextState(new NativeNextState(@"STORAGE\VOLUME\{AAAA}#0000000000100000", 3, 5, ControlState.FlagMaintenance));

        Assert.Equal(416, input.Length);
        Assert.Equal(416u, BinaryPrimitives.ReadUInt32LittleEndian(input.AsSpan(0)));  // StructSize
        Assert.Equal(3u, BinaryPrimitives.ReadUInt32LittleEndian(input.AsSpan(4)));    // Mode
        Assert.Equal(5u, BinaryPrimitives.ReadUInt32LittleEndian(input.AsSpan(8)));    // ThawRestarts
        Assert.Equal(2u, BinaryPrimitives.ReadUInt32LittleEndian(input.AsSpan(12)));   // Flags
        Assert.Equal(@"STORAGE\VOLUME\{AAAA}#0000000000100000", Encoding.Unicode.GetString(input, 16, 200 * 2).TrimEnd('\0'));
        Assert.Throws<ArgumentException>(() => NativeDriverProtocol.BuildSetNextState(new NativeNextState(string.Empty, 1, 0, 0)));
        Assert.Throws<ArgumentException>(() => NativeDriverProtocol.BuildSetNextState(new NativeNextState(new string('X', 200), 1, 0, 0)));
    }

    [Fact]
    public void Capability_names_map_to_the_header_flags_and_back()
    {
        Assert.Equal(0x7Eu, NativeProtectionProvider.CapabilityMask(
            ["ram_overlay", "disk_overlay", "system_volume", "pass_through_ranges", "control_block", "overlay_encryption"]));
        Assert.Equal(0x2u, NativeProtectionProvider.CapabilityMask(["RAM_OVERLAY", "something_new"]));
        Assert.Equal(0u, NativeProtectionProvider.CapabilityMask([]));
    }

    [Fact]
    public void The_virtdisk_parameter_blocks_are_version_2_at_the_documented_offsets()
    {
        // 0.3.1: a VHDX needs CREATE_VIRTUAL_DISK_PARAMETERS version 2 (version 1 with mask 0 was ERROR_ACCESS_DENIED on the lab VM).
        byte[] create = VirtDiskNative.CreateParametersV2(268_435_456);
        Assert.Equal(256, create.Length);
        Assert.Equal(2u, BinaryPrimitives.ReadUInt32LittleEndian(create));
        Assert.Equal(268_435_456L, BinaryPrimitives.ReadInt64LittleEndian(create.AsSpan(24)));
        Assert.Equal(0u, VirtDiskNative.AccessNone);

        byte[] info = VirtDiskNative.OpenParametersV2(infoOnly: true);
        Assert.Equal(2u, BinaryPrimitives.ReadUInt32LittleEndian(info));
        Assert.Equal(1u, BinaryPrimitives.ReadUInt32LittleEndian(info.AsSpan(4)));
        Assert.Equal(0u, BinaryPrimitives.ReadUInt32LittleEndian(VirtDiskNative.OpenParametersV2(false).AsSpan(4)));
        Assert.Equal(3u, VirtDiskNative.VhdxType().DeviceId);
    }
}
