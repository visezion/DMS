using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>Outcome of loading <c>control</c>.</summary>
public enum VhdxControlStatus
{
    /// <summary>No slot file exists: the layout was never prepared.</summary>
    Empty,

    Ok,

    /// <summary>Slot files exist but none is valid. The provider refuses every change and never reinitialises silently.</summary>
    Corrupt,
}

public sealed record VhdxControlLoad(VhdxControlStatus Status, VhdxControl? Value, long Sequence, IReadOnlyList<string> Problems);

/// <summary>
/// <c>control</c> persistence with the pattern of <see cref="Persistence.SlotFileStore{T}"/>: two alternating slot files
/// (<c>control.a.json</c>, <c>control.b.json</c>), each a one line header (format, sequence, length, SHA-256) followed by the payload. A write goes
/// to the slot that does NOT hold the newest valid copy, so a torn write can only damage the older generation. It goes through
/// <see cref="IVhdxHost"/> because the host volume is addressed by volume GUID path and the tests inject torn writes.
/// </summary>
public sealed class VhdxControlStore
{
    public const string Format = "dms-freeze-vhdx-control-v1";
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = false };

    private readonly IVhdxHost _host;
    private readonly VhdxPaths _paths;
    private long _lastSequence;
    private string? _lastSlot;

    public VhdxControlStore(IVhdxHost host, VhdxPaths paths)
    {
        _host = host;
        _paths = paths;
    }

    public VhdxControlLoad Load()
    {
        var problems = new List<string>();
        (VhdxControl Value, long Sequence, string Slot)? best = null;
        bool anyFile = false;
        foreach (string slot in new[] { "a", "b" })
        {
            byte[]? bytes = _host.ReadAllBytes(_paths.ControlSlot(slot));
            if (bytes is null)
            {
                continue;
            }

            anyFile = true;
            string? problem = TryParse(bytes, out VhdxControl? value, out long sequence);
            if (problem is not null)
            {
                problems.Add($"slot {slot}: {problem}");
                continue;
            }

            if (best is null || sequence > best.Value.Sequence)
            {
                best = (value!, sequence, slot);
            }
        }

        if (best is null)
        {
            return new VhdxControlLoad(anyFile ? VhdxControlStatus.Corrupt : VhdxControlStatus.Empty, null, 0, problems);
        }

        _lastSequence = best.Value.Sequence;
        _lastSlot = best.Value.Slot;
        return new VhdxControlLoad(VhdxControlStatus.Ok, best.Value.Value, best.Value.Sequence, problems);
    }

    /// <summary>Writes the next generation into the other slot. Returns an error text, or <c>null</c>.</summary>
    public string? Write(VhdxControl value)
    {
        string slot = _lastSlot == "a" ? "b" : "a";
        long sequence = _lastSequence + 1;
        byte[] payload = JsonSerializer.SerializeToUtf8Bytes(value, Options);
        string hash = Convert.ToHexString(SHA256.HashData(payload)).ToLowerInvariant();
        byte[] header = Encoding.ASCII.GetBytes($"{Format} {sequence} {payload.Length} {hash}\n");
        string? error = _host.WriteAllBytes(_paths.ControlSlot(slot), header.Concat(payload).ToArray());
        if (error is not null)
        {
            return error;
        }

        _lastSequence = sequence;
        _lastSlot = slot;
        return null;
    }

    private static string? TryParse(byte[] bytes, out VhdxControl? value, out long sequence)
    {
        value = null;
        sequence = 0;
        int newline = Array.IndexOf(bytes, (byte)'\n');
        if (newline <= 0 || newline > 256)
        {
            return "no header line";
        }

        string[] parts = Encoding.ASCII.GetString(bytes, 0, newline).Split(' ');
        if (parts.Length != 4 || parts[0] != Format || !long.TryParse(parts[1], out sequence) || !int.TryParse(parts[2], out int length))
        {
            return "unrecognised header";
        }

        if (bytes.Length - newline - 1 != length)
        {
            return "truncated payload";
        }

        ReadOnlySpan<byte> payload = bytes.AsSpan(newline + 1);
        if (!string.Equals(Convert.ToHexString(SHA256.HashData(payload)), parts[3], StringComparison.OrdinalIgnoreCase))
        {
            return "checksum mismatch";
        }

        try
        {
            value = JsonSerializer.Deserialize<VhdxControl>(payload, Options);
        }
        catch (JsonException ex)
        {
            return "invalid JSON: " + ex.Message;
        }

        return value is null ? "empty payload" : null;
    }
}
