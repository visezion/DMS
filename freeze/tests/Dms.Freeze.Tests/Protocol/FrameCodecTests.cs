using System.Buffers.Binary;
using System.Text;
using Dms.Freeze.Core.Protocol;
using Xunit;

namespace Dms.Freeze.Tests.Protocol;

/// <summary>A read-only stream that delivers scripted chunks and can stall (until cancelled) in between.</summary>
internal sealed class ScriptedStream : Stream
{
    private readonly Queue<object> _script = new();
    private byte[] _current = [];
    private int _offset;

    /// <summary>Bytes handed out so far.</summary>
    public long Consumed { get; private set; }

    public ScriptedStream Bytes(params byte[] chunk)
    {
        _script.Enqueue(chunk);
        return this;
    }

    /// <summary>The following read never completes (until its token is cancelled).</summary>
    public ScriptedStream Stall()
    {
        _script.Enqueue("stall");
        return this;
    }

    public static byte[] Frame(string json, uint? declared = null)
    {
        byte[] payload = Encoding.UTF8.GetBytes(json);
        byte[] frame = new byte[4 + payload.Length];
        BinaryPrimitives.WriteUInt32LittleEndian(frame, declared ?? (uint)payload.Length);
        payload.CopyTo(frame, 4);
        return frame;
    }

    public override async ValueTask<int> ReadAsync(Memory<byte> buffer, CancellationToken cancellationToken = default)
    {
        while (_offset >= _current.Length)
        {
            if (_script.Count == 0)
            {
                return 0;
            }

            object next = _script.Dequeue();
            if (next is string)
            {
                await Task.Delay(Timeout.Infinite, cancellationToken).ConfigureAwait(false);
            }

            _current = (byte[])next;
            _offset = 0;
        }

        int count = Math.Min(buffer.Length, _current.Length - _offset);
        _current.AsMemory(_offset, count).CopyTo(buffer);
        _offset += count;
        Consumed += count;
        return count;
    }

    public override bool CanRead => true;

    public override bool CanSeek => false;

    public override bool CanWrite => false;

    public override long Length => throw new NotSupportedException();

    public override long Position
    {
        get => throw new NotSupportedException();
        set => throw new NotSupportedException();
    }

    public override void Flush()
    {
    }

    public override int Read(byte[] buffer, int offset, int count) => throw new NotSupportedException();

    public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();

    public override void SetLength(long value) => throw new NotSupportedException();

    public override void Write(byte[] buffer, int offset, int count) => throw new NotSupportedException();
}

public class FrameCodecTests
{
    private static readonly TimeSpan Short = TimeSpan.FromMilliseconds(250);
    private static readonly TimeSpan Long = TimeSpan.FromSeconds(30);

    [Fact]
    public async Task A_frame_is_a_little_endian_length_followed_by_the_utf8_json()
    {
        using var stream = new MemoryStream();

        await FrameCodec.WriteAsync(stream, Encoding.UTF8.GetBytes("{\"a\":1}"), CancellationToken.None);

        Assert.Equal(new byte[] { 7, 0, 0, 0 }, stream.ToArray()[..4]);
        Assert.Equal("{\"a\":1}", Encoding.UTF8.GetString(stream.ToArray()[4..]));
    }

    [Fact]
    public async Task A_frame_survives_a_round_trip()
    {
        using var stream = new MemoryStream();
        string json = "{\"text\":\"héllo 世界 😀\"}";
        await FrameCodec.WriteAsync(stream, Encoding.UTF8.GetBytes(json), CancellationToken.None);
        stream.Position = 0;

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.Ok, result.Status);
        Assert.Equal(json, Encoding.UTF8.GetString(result.Payload!));
    }

    [Fact]
    public async Task The_length_counts_bytes_not_characters()
    {
        using var stream = new MemoryStream();
        byte[] payload = Encoding.UTF8.GetBytes("世界"); // 2 characters, 6 bytes
        await FrameCodec.WriteAsync(stream, payload, CancellationToken.None);

        Assert.Equal(6u, BinaryPrimitives.ReadUInt32LittleEndian(stream.ToArray()));
    }

    [Fact]
    public async Task Several_frames_follow_each_other_on_one_stream()
    {
        using var stream = new MemoryStream();
        foreach (string json in new[] { "{\"n\":1}", "{\"n\":2}", "{\"n\":3}" })
        {
            await FrameCodec.WriteAsync(stream, Encoding.UTF8.GetBytes(json), CancellationToken.None);
        }

        stream.Position = 0;
        for (int i = 1; i <= 3; i++)
        {
            FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None);
            Assert.Equal($"{{\"n\":{i}}}", Encoding.UTF8.GetString(result.Payload!));
        }

        Assert.Equal(FrameStatus.Closed, (await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None)).Status);
    }

    [Fact]
    public async Task An_empty_frame_cannot_be_sent()
    {
        using var stream = new MemoryStream();

        await Assert.ThrowsAsync<ArgumentException>(() => FrameCodec.WriteAsync(stream, ReadOnlyMemory<byte>.Empty, CancellationToken.None));
        Assert.Equal(0, stream.Length);
    }

    [Fact]
    public async Task A_declared_length_of_zero_is_an_empty_frame()
    {
        var stream = new ScriptedStream().Bytes(0, 0, 0, 0);

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.Empty, result.Status);
    }

    [Fact]
    public async Task A_frame_over_the_limit_is_rejected_before_its_body_is_read()
    {
        // Only the header is available: if the codec tried to read the body it would hit the end of the stream (Truncated).
        var stream = new ScriptedStream().Bytes(ScriptedStream.Frame(string.Empty, declared: 2_000_000)[..4]);

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024 * 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.TooLarge, result.Status);
        Assert.Equal(2_000_000, result.DeclaredLength);
        Assert.Null(result.Payload);
        Assert.Equal(4, stream.Consumed);
    }

    [Fact]
    public async Task The_limit_itself_is_allowed_and_one_more_byte_is_not()
    {
        byte[] atLimit = ScriptedStream.Frame(new string('x', 100));
        byte[] overLimit = ScriptedStream.Frame(new string('x', 101));

        Assert.Equal(FrameStatus.Ok, (await FrameCodec.ReadAsync(new ScriptedStream().Bytes(atLimit), 100, Long, Long, CancellationToken.None)).Status);
        Assert.Equal(FrameStatus.TooLarge, (await FrameCodec.ReadAsync(new ScriptedStream().Bytes(overLimit), 100, Long, Long, CancellationToken.None)).Status);
    }

    [Theory]
    [InlineData(0xFFFFFFFFu)]
    [InlineData(0x80000000u)]
    [InlineData(0x7FFFFFFFu)]
    [InlineData(1_048_577u)]
    public async Task Huge_declared_lengths_never_overflow_or_allocate(uint declared)
    {
        var stream = new ScriptedStream().Bytes(ScriptedStream.Frame(string.Empty, declared)[..4]);

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024 * 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.TooLarge, result.Status);
        Assert.Equal(declared, (uint)result.DeclaredLength);
    }

    [Fact]
    public async Task A_stream_that_ends_between_frames_is_closed()
    {
        Assert.Equal(FrameStatus.Closed, (await FrameCodec.ReadAsync(new ScriptedStream(), 1024, Long, Long, CancellationToken.None)).Status);
    }

    [Theory]
    [InlineData(1)]
    [InlineData(2)]
    [InlineData(3)]
    public async Task A_stream_that_ends_inside_the_header_is_truncated(int headerBytes)
    {
        var stream = new ScriptedStream().Bytes(new byte[] { 9, 0, 0, 0 }[..headerBytes]);

        Assert.Equal(FrameStatus.Truncated, (await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None)).Status);
    }

    [Fact]
    public async Task A_stream_that_ends_inside_the_body_is_truncated()
    {
        var stream = new ScriptedStream().Bytes(ScriptedStream.Frame("{\"a\":1,\"b\":2}")[..10]);

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.Truncated, result.Status);
        Assert.Null(result.Payload);
    }

    [Fact]
    public async Task A_frame_that_arrives_one_byte_at_a_time_is_reassembled()
    {
        var stream = new ScriptedStream();
        foreach (byte b in ScriptedStream.Frame("{\"slow\":true}"))
        {
            stream.Bytes(b);
        }

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.Ok, result.Status);
        Assert.Equal("{\"slow\":true}", Encoding.UTF8.GetString(result.Payload!));
    }

    [Fact]
    public async Task Nothing_arriving_within_the_idle_timeout_is_an_idle_timeout()
    {
        var stream = new ScriptedStream().Stall();
        var watch = System.Diagnostics.Stopwatch.StartNew();

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Short, Long, CancellationToken.None);

        Assert.Equal(FrameStatus.IdleTimeout, result.Status);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(10), watch.Elapsed.ToString());
    }

    [Fact]
    public async Task A_frame_that_starts_and_stalls_is_a_read_timeout()
    {
        // First byte arrives, then nothing: the slow client defence, independent of the (long) idle timeout.
        var stream = new ScriptedStream().Bytes(5).Stall();
        var watch = System.Diagnostics.Stopwatch.StartNew();

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Short, CancellationToken.None);

        Assert.Equal(FrameStatus.ReadTimeout, result.Status);
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(10), watch.Elapsed.ToString());
    }

    [Fact]
    public async Task A_body_that_stalls_is_a_read_timeout_too()
    {
        var stream = new ScriptedStream().Bytes(ScriptedStream.Frame("{\"a\":1,\"b\":2}")[..8]).Stall();

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, Short, CancellationToken.None);

        Assert.Equal(FrameStatus.ReadTimeout, result.Status);
    }

    [Fact]
    public async Task A_client_that_trickles_bytes_cannot_hold_the_connection_beyond_the_frame_deadline()
    {
        // One byte every 80 ms never stalls long enough for a per read timeout, but the whole frame has one deadline.
        var stream = new TrickleStream(ScriptedStream.Frame(new string('x', 400)), TimeSpan.FromMilliseconds(80));

        FrameReadResult result = await FrameCodec.ReadAsync(stream, 1024, Long, TimeSpan.FromMilliseconds(500), CancellationToken.None);

        Assert.Equal(FrameStatus.ReadTimeout, result.Status);
    }

    [Fact]
    public async Task Cancelling_the_caller_token_is_not_a_timeout()
    {
        var stream = new ScriptedStream().Stall();
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMilliseconds(100));

        await Assert.ThrowsAnyAsync<OperationCanceledException>(
            () => FrameCodec.ReadAsync(stream, 1024, Long, Long, cancellation.Token));
    }

    private sealed class TrickleStream : Stream
    {
        private readonly byte[] _data;
        private readonly TimeSpan _delay;
        private int _position;

        public TrickleStream(byte[] data, TimeSpan delay)
        {
            _data = data;
            _delay = delay;
        }

        public override async ValueTask<int> ReadAsync(Memory<byte> buffer, CancellationToken cancellationToken = default)
        {
            if (_position >= _data.Length)
            {
                return 0;
            }

            await Task.Delay(_delay, cancellationToken).ConfigureAwait(false);
            buffer.Span[0] = _data[_position++];
            return 1;
        }

        public override bool CanRead => true;

        public override bool CanSeek => false;

        public override bool CanWrite => false;

        public override long Length => throw new NotSupportedException();

        public override long Position
        {
            get => throw new NotSupportedException();
            set => throw new NotSupportedException();
        }

        public override void Flush()
        {
        }

        public override int Read(byte[] buffer, int offset, int count) => throw new NotSupportedException();

        public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();

        public override void SetLength(long value) => throw new NotSupportedException();

        public override void Write(byte[] buffer, int offset, int count) => throw new NotSupportedException();
    }
}
