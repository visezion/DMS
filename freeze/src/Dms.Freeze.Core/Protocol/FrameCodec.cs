using System.Buffers.Binary;

namespace Dms.Freeze.Core.Protocol;

/// <summary>Outcome of reading one frame.</summary>
public enum FrameStatus
{
    /// <summary>A complete frame was read.</summary>
    Ok,

    /// <summary>The peer closed the connection cleanly between frames.</summary>
    Closed,

    /// <summary>The peer closed the connection in the middle of a frame.</summary>
    Truncated,

    /// <summary>The declared length is larger than the limit. The payload was NOT read; the stream cannot be resynchronised.</summary>
    TooLarge,

    /// <summary>The declared length is zero (an empty frame is not a valid request).</summary>
    Empty,

    /// <summary>Nothing arrived within the idle timeout (before the first byte of a frame).</summary>
    IdleTimeout,

    /// <summary>The frame started but did not complete within the read timeout (a slow or stalled client).</summary>
    ReadTimeout,
}

/// <summary>The result of <see cref="FrameCodec.ReadAsync"/>.</summary>
public sealed class FrameReadResult
{
    public FrameStatus Status { get; init; }

    public byte[]? Payload { get; init; }

    /// <summary>The length the peer declared (0 when none could be read).</summary>
    public long DeclaredLength { get; init; }
}

/// <summary>
/// The wire framing of the local API: a 4 byte little-endian length prefix followed by that many bytes of UTF-8 JSON.
/// Reading is bounded three ways: a maximum frame size (checked BEFORE the payload is read), an idle timeout while waiting for a
/// frame to start and a deadline for the whole frame once it has started (slow client defence).
/// </summary>
public static class FrameCodec
{
    public const int HeaderSize = 4;

    public static async Task WriteAsync(Stream stream, ReadOnlyMemory<byte> payload, CancellationToken cancellationToken)
    {
        if (payload.Length == 0)
        {
            throw new ArgumentException("An empty frame cannot be sent.", nameof(payload));
        }

        byte[] header = new byte[HeaderSize];
        BinaryPrimitives.WriteUInt32LittleEndian(header, (uint)payload.Length);

        // One write so a frame is never interleaved with another writer.
        byte[] frame = new byte[HeaderSize + payload.Length];
        header.CopyTo(frame, 0);
        payload.CopyTo(frame.AsMemory(HeaderSize));
        await stream.WriteAsync(frame, cancellationToken).ConfigureAwait(false);
        await stream.FlushAsync(cancellationToken).ConfigureAwait(false);
    }

    /// <param name="stream">The pipe.</param>
    /// <param name="maxPayloadBytes">Largest payload accepted.</param>
    /// <param name="idleTimeout">How long to wait for the first byte of a frame.</param>
    /// <param name="readTimeout">How long the rest of the frame may take once it has started.</param>
    public static async Task<FrameReadResult> ReadAsync(
        Stream stream,
        int maxPayloadBytes,
        TimeSpan idleTimeout,
        TimeSpan readTimeout,
        CancellationToken cancellationToken)
    {
        byte[] header = new byte[HeaderSize];

        // First byte: bounded by the idle timeout only.
        int first;
        using (var idle = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken))
        {
            idle.CancelAfter(idleTimeout);
            try
            {
                first = await stream.ReadAsync(header.AsMemory(0, 1), idle.Token).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
            {
                return new FrameReadResult { Status = FrameStatus.IdleTimeout };
            }
        }

        if (first == 0)
        {
            return new FrameReadResult { Status = FrameStatus.Closed };
        }

        // The rest of the frame has one overall deadline.
        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        deadline.CancelAfter(readTimeout);
        try
        {
            if (!await ReadExactAsync(stream, header.AsMemory(1), deadline.Token).ConfigureAwait(false))
            {
                return new FrameReadResult { Status = FrameStatus.Truncated };
            }

            uint declared = BinaryPrimitives.ReadUInt32LittleEndian(header);
            if (declared == 0)
            {
                return new FrameReadResult { Status = FrameStatus.Empty, DeclaredLength = 0 };
            }

            if (declared > (uint)maxPayloadBytes)
            {
                return new FrameReadResult { Status = FrameStatus.TooLarge, DeclaredLength = declared };
            }

            byte[] payload = new byte[declared];
            if (!await ReadExactAsync(stream, payload, deadline.Token).ConfigureAwait(false))
            {
                return new FrameReadResult { Status = FrameStatus.Truncated, DeclaredLength = declared };
            }

            return new FrameReadResult { Status = FrameStatus.Ok, Payload = payload, DeclaredLength = declared };
        }
        catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
        {
            return new FrameReadResult { Status = FrameStatus.ReadTimeout };
        }
    }

    private static async Task<bool> ReadExactAsync(Stream stream, Memory<byte> buffer, CancellationToken cancellationToken)
    {
        int read = 0;
        while (read < buffer.Length)
        {
            int n = await stream.ReadAsync(buffer[read..], cancellationToken).ConfigureAwait(false);
            if (n == 0)
            {
                return false;
            }

            read += n;
        }

        return true;
    }
}
