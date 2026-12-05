using System.Buffers.Binary;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>
/// CRC32C (Castagnoli, reflected polynomial 0x82F63B78): the checksum of the layout blob and of the control block records. It is
/// byte for byte the storage engine's <c>dmsfz_crc32c</c> (check value of "123456789" is 0xE3069283); the test vectors of
/// <c>storage-engine/tests</c> are repeated in the engine's tests.
/// </summary>
public static class Crc32C
{
    private static readonly uint[] Table = BuildTable();

    private static uint[] BuildTable()
    {
        var table = new uint[256];
        for (uint i = 0; i < 256; i++)
        {
            uint value = i;
            for (int bit = 0; bit < 8; bit++)
            {
                value = (value & 1) != 0 ? (value >> 1) ^ 0x82F63B78u : value >> 1;
            }

            table[i] = value;
        }

        return table;
    }

    public static uint Compute(ReadOnlySpan<byte> data) => Extend(0, data);

    /// <summary>Continues a checksum: <c>Extend(Compute(a), b) == Compute(a + b)</c>.</summary>
    public static uint Extend(uint crc, ReadOnlySpan<byte> data)
    {
        uint value = ~crc;
        foreach (byte b in data)
        {
            value = Table[(value ^ b) & 0xFF] ^ (value >> 8);
        }

        return ~value;
    }
}

/// <summary>What an extent of the persistent area is for (<c>DMSFZ_EXTENT_*</c>, PHASE6_DESIGN.md section 3).</summary>
public enum LayoutExtentKind : uint
{
    Control = 1,
    Overlay = 2,
    StateSpace = 3,
    PersistentSpace = 4,
}

/// <summary>One pass-through extent: a byte range of the volume. Both members are sector aligned.</summary>
public sealed record LayoutExtent(ulong Offset, ulong Length, LayoutExtentKind Kind);

/// <summary>
/// The layout blob the driver reads when a volume starts (<c>HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Layout</c>, one
/// REG_BINARY per volume, value name = device instance id). Pure encoder and validating parser; the format is fixed by PHASE6_DESIGN.md
/// section 3 and the driver parses the same bytes.
/// </summary>
public sealed record NativeLayout(uint OverlayType, uint OverlayMb, uint Flags, uint SectorSize, IReadOnlyList<LayoutExtent> Extents)
{
    public const uint Magic = 0x4C5A4644; // "DFZL" read as a little endian u32
    public const uint Version = 1;
    public const int HeaderSize = 32;
    public const int ExtentSize = 24;
    public const int MaxExtents = 1024;
    public const uint MinControlExtentBytes = 8192;

    public const uint OverlayRam = 1;
    public const uint OverlayDisk = 2;

    public const uint FlagSystemVolume = 0x1;
    public const uint FlagEncryptOverlay = 0x2;

    public bool IsSystemVolume => (Flags & FlagSystemVolume) != 0;

    public bool IsDiskOverlay => OverlayType == OverlayDisk;

    public ulong PassThroughBytes => Extents.Aggregate(0UL, (sum, e) => sum + e.Length);

    /// <summary>Encodes the blob. Throws <see cref="ArgumentException"/> when it would not pass <see cref="TryParse"/>.</summary>
    public byte[] Encode(ulong? volumeBytes = null)
    {
        string? problem = Validate(volumeBytes);
        if (problem is not null)
        {
            throw new ArgumentException("the layout is not valid: " + problem);
        }

        int count = Extents.Count;
        var buffer = new byte[HeaderSize + ExtentSize * count + 4];
        Span<byte> span = buffer;
        BinaryPrimitives.WriteUInt32LittleEndian(span, Magic);
        BinaryPrimitives.WriteUInt32LittleEndian(span[4..], Version);
        BinaryPrimitives.WriteUInt32LittleEndian(span[8..], HeaderSize);
        BinaryPrimitives.WriteUInt32LittleEndian(span[12..], (uint)count);
        BinaryPrimitives.WriteUInt32LittleEndian(span[16..], OverlayType);
        BinaryPrimitives.WriteUInt32LittleEndian(span[20..], OverlayMb);
        BinaryPrimitives.WriteUInt32LittleEndian(span[24..], Flags);
        BinaryPrimitives.WriteUInt32LittleEndian(span[28..], SectorSize);
        for (int i = 0; i < count; i++)
        {
            Span<byte> entry = span.Slice(HeaderSize + i * ExtentSize, ExtentSize);
            BinaryPrimitives.WriteUInt64LittleEndian(entry, Extents[i].Offset);
            BinaryPrimitives.WriteUInt64LittleEndian(entry[8..], Extents[i].Length);
            BinaryPrimitives.WriteUInt32LittleEndian(entry[16..], (uint)Extents[i].Kind);
            BinaryPrimitives.WriteUInt32LittleEndian(entry[20..], 0);
        }

        int crcOffset = HeaderSize + ExtentSize * count;
        BinaryPrimitives.WriteUInt32LittleEndian(span[crcOffset..], Crc32C.Compute(span[..crcOffset]));
        return buffer;
    }

    /// <summary>
    /// The rules of section 3: exactly one control extent of at least 8 KiB; overlay extents (kind 2) form the overlay medium and exist
    /// only with a disk overlay; extents are sector aligned, non empty, do not overlap and (when the size is known) lie inside the volume.
    /// </summary>
    public string? Validate(ulong? volumeBytes = null)
    {
        if (OverlayType is not (OverlayRam or OverlayDisk))
        {
            return $"overlay type {OverlayType} is not 1 (RAM) or 2 (disk)";
        }

        if (SectorSize is not (512 or 1024 or 2048 or 4096))
        {
            return $"sector size {SectorSize} is not 512, 1024, 2048 or 4096";
        }

        if (Extents.Count is < 1 or > MaxExtents)
        {
            return $"{Extents.Count} extents (1 to {MaxExtents} are allowed)";
        }

        int controls = 0;
        bool anyOverlay = false;
        foreach (LayoutExtent e in Extents)
        {
            if (e.Kind is < LayoutExtentKind.Control or > LayoutExtentKind.PersistentSpace)
            {
                return $"unknown extent kind {(uint)e.Kind}";
            }

            if (e.Length == 0 || e.Offset % SectorSize != 0 || e.Length % SectorSize != 0)
            {
                return $"extent at {e.Offset} (length {e.Length}) is empty or not sector aligned";
            }

            if (e.Offset + e.Length < e.Offset || (volumeBytes is { } size && e.Offset + e.Length > size))
            {
                return $"extent at {e.Offset} (length {e.Length}) lies outside the volume";
            }

            if (e.Kind == LayoutExtentKind.Control)
            {
                controls++;
                if (e.Length < MinControlExtentBytes)
                {
                    return $"the control extent is {e.Length} bytes (at least {MinControlExtentBytes} are needed)";
                }
            }

            anyOverlay |= e.Kind == LayoutExtentKind.Overlay;
        }

        if (controls != 1)
        {
            return $"{controls} control extents (exactly one is needed)";
        }

        if (OverlayType == OverlayDisk && !anyOverlay)
        {
            return "a disk overlay needs at least one overlay extent";
        }

        LayoutExtent[] ordered = Extents.OrderBy(e => e.Offset).ToArray();
        for (int i = 1; i < ordered.Length; i++)
        {
            if (ordered[i].Offset < ordered[i - 1].Offset + ordered[i - 1].Length)
            {
                return $"extents at {ordered[i - 1].Offset} and {ordered[i].Offset} overlap";
            }
        }

        return null;
    }

    /// <summary>Parses and validates a blob exactly as the driver does. <paramref name="error"/> says why a blob was rejected.</summary>
    public static bool TryParse(ReadOnlySpan<byte> data, out NativeLayout? layout, out string? error, ulong? volumeBytes = null)
    {
        layout = null;
        if (data.Length < HeaderSize + 4)
        {
            error = $"{data.Length} bytes is shorter than the smallest layout";
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data) != Magic)
        {
            error = "bad magic";
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data[4..]) != Version)
        {
            error = "unsupported version";
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data[8..]) != HeaderSize)
        {
            error = "bad header size";
            return false;
        }

        uint count = BinaryPrimitives.ReadUInt32LittleEndian(data[12..]);
        if (count is < 1 or > MaxExtents)
        {
            error = $"bad extent count {count}";
            return false;
        }

        int crcOffset = HeaderSize + ExtentSize * (int)count;
        if (data.Length != crcOffset + 4)
        {
            error = $"length {data.Length} does not match {count} extents";
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data[crcOffset..]) != Crc32C.Compute(data[..crcOffset]))
        {
            error = "bad checksum";
            return false;
        }

        var extents = new List<LayoutExtent>((int)count);
        for (int i = 0; i < count; i++)
        {
            ReadOnlySpan<byte> entry = data.Slice(HeaderSize + i * ExtentSize, ExtentSize);
            if (BinaryPrimitives.ReadUInt32LittleEndian(entry[20..]) != 0)
            {
                error = $"extent {i} has a non zero reserved field";
                return false;
            }

            extents.Add(new LayoutExtent(
                BinaryPrimitives.ReadUInt64LittleEndian(entry),
                BinaryPrimitives.ReadUInt64LittleEndian(entry[8..]),
                (LayoutExtentKind)BinaryPrimitives.ReadUInt32LittleEndian(entry[16..])));
        }

        var parsed = new NativeLayout(
            BinaryPrimitives.ReadUInt32LittleEndian(data[16..]),
            BinaryPrimitives.ReadUInt32LittleEndian(data[20..]),
            BinaryPrimitives.ReadUInt32LittleEndian(data[24..]),
            BinaryPrimitives.ReadUInt32LittleEndian(data[28..]),
            extents);
        error = parsed.Validate(volumeBytes);
        if (error is not null)
        {
            return false;
        }

        layout = parsed;
        return true;
    }
}

/// <summary>The decoded state of a control block record (<c>dmsfz_ctl_state</c>).</summary>
public sealed record ControlState(uint Mode, uint ThawRestartsRemaining, ulong Generation, uint Flags)
{
    public const uint ModeFrozen = 1;
    public const uint ModeThawed = 2;
    public const uint ModeThawedRestarts = 3;

    // DMSFZ_CTL_FLAG_*: recommended assignment of dmsfz_ctl.h, used by the engine.
    public const uint FlagLocked = 0x1;
    public const uint FlagMaintenance = 0x2;
    public const uint FlagAuditOnly = 0x4;
    public const uint FlagEmergency = 0x8;

    /// <summary>The fail-safe state of a block with no valid slot: FROZEN, generation 0, no flags.</summary>
    public static ControlState FailSafe { get; } = new(ModeFrozen, 0, 0, 0);

    public string ModeName => Mode switch
    {
        ModeFrozen => "frozen",
        ModeThawed => "thawed",
        ModeThawedRestarts => "thawed_restarts",
        _ => "unknown",
    };

    public string? Validate() => Mode switch
    {
        ModeFrozen or ModeThawed when ThawRestartsRemaining != 0 => "restarts are only valid with mode 3",
        ModeFrozen or ModeThawed => null,
        ModeThawedRestarts when ThawRestartsRemaining is >= 1 and <= 50 => null,
        ModeThawedRestarts => "mode 3 needs 1 to 50 restarts",
        _ => $"mode {Mode} is not 1, 2 or 3",
    };
}

/// <summary>
/// The control block of <c>control.bin</c> (<c>storage-engine/include/dmsfz_ctl.h</c>): two 4096 byte slots, each with one 64 byte record
/// protected by CRC32C; the valid slot with the highest sequence wins; no valid slot means FROZEN. The engine writes the first record itself
/// (when it creates the file) and, only when the driver is not loaded, a later one; the driver writes every other record.
/// </summary>
public static class ControlBlock
{
    public const int SlotSize = 4096;
    public const int RegionSize = 2 * SlotSize;
    public const int RecordSize = 64;
    public const uint RecordVersion = 1;

    private static readonly byte[] RecordMagic = "DMSFZCTL"u8.ToArray();

    /// <summary>Encodes one 64 byte record (the layout of <c>dmsfz_ctl_record_encode</c>).</summary>
    public static byte[] EncodeRecord(ControlState state, ulong sequence)
    {
        string? problem = state.Validate();
        if (problem is not null)
        {
            throw new ArgumentException("the control state is not valid: " + problem);
        }

        var record = new byte[RecordSize];
        Span<byte> span = record;
        RecordMagic.CopyTo(span);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x08..], RecordVersion);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x0C..], RecordSize);
        BinaryPrimitives.WriteUInt64LittleEndian(span[0x10..], sequence);
        BinaryPrimitives.WriteUInt64LittleEndian(span[0x18..], state.Generation);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x20..], state.Mode);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x24..], state.ThawRestartsRemaining);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x28..], state.Flags);
        BinaryPrimitives.WriteUInt32LittleEndian(span[0x3C..], Crc32C.Compute(span[..0x3C]));
        return record;
    }

    /// <summary>Decodes one record; <c>false</c> for anything that is not a valid, supported record (bad magic, size, CRC, version or fields).</summary>
    public static bool TryDecodeRecord(ReadOnlySpan<byte> data, out ControlState? state, out ulong sequence)
    {
        state = null;
        sequence = 0;
        if (data.Length < RecordSize || !data[..8].SequenceEqual(RecordMagic))
        {
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data[0x3C..]) != Crc32C.Compute(data[..0x3C]))
        {
            return false;
        }

        if (BinaryPrimitives.ReadUInt32LittleEndian(data[0x08..]) != RecordVersion || BinaryPrimitives.ReadUInt32LittleEndian(data[0x0C..]) != RecordSize)
        {
            return false;
        }

        var decoded = new ControlState(
            BinaryPrimitives.ReadUInt32LittleEndian(data[0x20..]),
            BinaryPrimitives.ReadUInt32LittleEndian(data[0x24..]),
            BinaryPrimitives.ReadUInt64LittleEndian(data[0x18..]),
            BinaryPrimitives.ReadUInt32LittleEndian(data[0x28..]));
        if (decoded.Validate() is not null)
        {
            return false;
        }

        state = decoded;
        sequence = BinaryPrimitives.ReadUInt64LittleEndian(data[0x10..]);
        return true;
    }

    /// <summary>The first 8 KiB of a new <c>control.bin</c>: slot A holds the record with sequence 1, slot B is erased.</summary>
    public static byte[] InitialRegion(ControlState state)
    {
        var region = new byte[RegionSize];
        EncodeRecord(state, 1).CopyTo(region, 0);
        return region;
    }

    /// <summary>The committed state of a region: the valid slot with the highest sequence, or <c>null</c> when neither slot is valid (fail safe FROZEN).</summary>
    public static (ControlState State, ulong Sequence, int Slot)? Read(ReadOnlySpan<byte> region)
    {
        (ControlState State, ulong Sequence, int Slot)? best = null;
        for (int slot = 0; slot < 2 && region.Length >= (slot + 1) * SlotSize; slot++)
        {
            if (TryDecodeRecord(region.Slice(slot * SlotSize, RecordSize), out ControlState? state, out ulong sequence)
                && (best is null || sequence > best.Value.Sequence))
            {
                best = (state!, sequence, slot);
            }
        }

        return best;
    }

    /// <summary>
    /// The write that commits <paramref name="next"/> after the state read from <paramref name="region"/>: the inactive slot, sequence + 1.
    /// Used only when the driver is not loaded (otherwise the driver commits through <c>IOCTL_DMSFZ_SET_NEXT_STATE</c>).
    /// </summary>
    public static (int Offset, byte[] Slot) NextCommit(ReadOnlySpan<byte> region, ControlState next)
    {
        var current = Read(region);
        int slot = current is null ? 0 : 1 - current.Value.Slot;
        ulong sequence = (current?.Sequence ?? 0) + 1;
        var bytes = new byte[SlotSize];
        EncodeRecord(next, sequence).CopyTo(bytes, 0);
        return (slot * SlotSize, bytes);
    }
}
