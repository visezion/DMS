using System.Buffers.Binary;

namespace Dms.Identity.LogonService.Protocol;

/// <summary>A malformed or oversized message on the local pipe. The message never contains request content.</summary>
public sealed class ProtocolException : Exception
{
    public ProtocolException(string reason) : base(reason)
    {
    }
}

/// <summary>Contract section 2 framing: a 4-byte little-endian length followed by that many bytes of UTF-8 JSON. Maximum body 16 KiB.</summary>
public static class PipeFraming
{
    public const int MaxMessageBytes = 16 * 1024;

    /// <summary>
    /// Reads one frame and returns the body in a buffer of exactly the body length. The caller owns the buffer and must zero it
    /// (<see cref="System.Security.Cryptography.CryptographicOperations.ZeroMemory(Span{byte})"/>) because it may hold a password.
    /// </summary>
    public static async Task<byte[]> ReadFrameAsync(Stream stream, int maxBytes, CancellationToken cancellationToken)
    {
        byte[] header = new byte[4];
        try
        {
            await stream.ReadExactlyAsync(header, cancellationToken).ConfigureAwait(false);
        }
        catch (EndOfStreamException)
        {
            throw new ProtocolException("truncated_header");
        }

        uint length = BinaryPrimitives.ReadUInt32LittleEndian(header);
        if (length == 0)
        {
            throw new ProtocolException("empty_message");
        }

        if (length > (uint)maxBytes)
        {
            throw new ProtocolException("message_too_large");
        }

        byte[] body = new byte[length];
        try
        {
            await stream.ReadExactlyAsync(body, cancellationToken).ConfigureAwait(false);
        }
        catch (EndOfStreamException)
        {
            System.Security.Cryptography.CryptographicOperations.ZeroMemory(body);
            throw new ProtocolException("truncated_body");
        }
        catch
        {
            System.Security.Cryptography.CryptographicOperations.ZeroMemory(body);
            throw;
        }

        return body;
    }

    public static async Task WriteFrameAsync(Stream stream, ReadOnlyMemory<byte> body, CancellationToken cancellationToken)
    {
        if (body.Length == 0 || body.Length > MaxMessageBytes)
        {
            throw new ProtocolException("message_size");
        }

        byte[] frame = new byte[4 + body.Length];
        BinaryPrimitives.WriteUInt32LittleEndian(frame, (uint)body.Length);
        body.CopyTo(frame.AsMemory(4));
        try
        {
            await stream.WriteAsync(frame, cancellationToken).ConfigureAwait(false);
            await stream.FlushAsync(cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            System.Security.Cryptography.CryptographicOperations.ZeroMemory(frame);
        }
    }
}
