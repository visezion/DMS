using System.Buffers.Binary;
using System.Text;
using System.Text.Json;
using Dms.Identity.LogonService.Protocol;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

public class ProtocolTests
{
    [Fact]
    public async Task Frame_roundtrip_uses_4_byte_little_endian_length()
    {
        byte[] body = Encoding.UTF8.GetBytes("{\"v\":1}");
        using var stream = new MemoryStream();
        await PipeFraming.WriteFrameAsync(stream, body, default);

        byte[] raw = stream.ToArray();
        Assert.Equal((uint)body.Length, BinaryPrimitives.ReadUInt32LittleEndian(raw));
        Assert.Equal(4 + body.Length, raw.Length);

        stream.Position = 0;
        Assert.Equal(body, await PipeFraming.ReadFrameAsync(stream, PipeFraming.MaxMessageBytes, default));
    }

    [Fact]
    public async Task Frame_larger_than_16KiB_is_rejected_before_the_body_is_read()
    {
        byte[] header = new byte[4];
        BinaryPrimitives.WriteUInt32LittleEndian(header, (uint)PipeFraming.MaxMessageBytes + 1);
        using var stream = new MemoryStream(header);
        var ex = await Assert.ThrowsAsync<ProtocolException>(() => PipeFraming.ReadFrameAsync(stream, PipeFraming.MaxMessageBytes, default));
        Assert.Equal("message_too_large", ex.Message);
    }

    [Fact]
    public async Task Frame_of_exactly_16KiB_is_accepted()
    {
        byte[] body = new byte[PipeFraming.MaxMessageBytes];
        Array.Fill(body, (byte)'x');
        using var stream = new MemoryStream();
        await PipeFraming.WriteFrameAsync(stream, body, default);
        stream.Position = 0;
        Assert.Equal(PipeFraming.MaxMessageBytes, (await PipeFraming.ReadFrameAsync(stream, PipeFraming.MaxMessageBytes, default)).Length);
    }

    [Fact]
    public async Task Zero_length_and_truncated_frames_are_rejected()
    {
        using var zero = new MemoryStream(new byte[4]);
        Assert.Equal("empty_message", (await Assert.ThrowsAsync<ProtocolException>(() => PipeFraming.ReadFrameAsync(zero, 100, default))).Message);

        using var shortHeader = new MemoryStream(new byte[2]);
        Assert.Equal("truncated_header", (await Assert.ThrowsAsync<ProtocolException>(() => PipeFraming.ReadFrameAsync(shortHeader, 100, default))).Message);

        byte[] data = [10, 0, 0, 0, 1, 2, 3];
        using var shortBody = new MemoryStream(data);
        Assert.Equal("truncated_body", (await Assert.ThrowsAsync<ProtocolException>(() => PipeFraming.ReadFrameAsync(shortBody, 100, default))).Message);
    }

    [Fact]
    public void Valid_request_is_parsed_with_all_fields()
    {
        using LogonRequest request = T.Request("change_password", "jdoe", "old\\u00e9pw", "new\\\"pw");
        Assert.Equal("change_password", request.Op);
        Assert.Equal("jdoe", request.Username);
        Assert.Equal("oldépw", new string(request.Password));
        Assert.Equal("new\"pw", new string(request.NewPassword));
        Assert.Equal(1, request.SessionId);
        Assert.Equal("CPUS_LOGON", request.Usage);
    }

    [Theory]
    [InlineData("not json")]
    [InlineData("[]")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"a\"")]
    [InlineData("{\"v\":2,\"op\":\"logon\",\"username\":\"a\",\"password\":\"b\"}")]
    [InlineData("{\"v\":1,\"op\":\"drop_tables\",\"username\":\"a\",\"password\":\"b\"}")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"\",\"password\":\"b\"}")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"a\",\"password\":\"\"}")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"a\",\"password\":5}")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"a\\nb\",\"password\":\"x\"}")]
    [InlineData("{\"v\":1,\"op\":\"change_password\",\"username\":\"a\",\"password\":\"x\"}")]
    [InlineData("{\"v\":1,\"op\":\"logon\",\"username\":\"a\",\"password\":\"x\",\"new_password\":\"y\"}")]
    public void Bad_requests_are_rejected_with_a_content_free_reason(string json)
    {
        var ex = Assert.Throws<ProtocolException>(() => LogonRequest.Parse(Encoding.UTF8.GetBytes(json)));
        Assert.Matches("^[a-z_]+$", ex.Message);
    }

    [Fact]
    public void Missing_or_unsafe_request_id_is_replaced()
    {
        using LogonRequest request = LogonRequest.Parse(Encoding.UTF8.GetBytes("{\"v\":1,\"op\":\"logon\",\"username\":\"a\",\"password\":\"x\",\"request_id\":\"bad\\nid\"}"));
        Assert.True(Guid.TryParse(request.RequestId, out _));
    }

    [Fact]
    public void Dispose_zeroes_password_buffers_and_ToString_has_no_secret()
    {
        LogonRequest request = T.Request();
        char[] password = request.Password;
        Assert.DoesNotContain(T.Secret, request.ToString());
        request.Dispose();
        Assert.All(password, c => Assert.Equal('\0', c));
    }

    [Fact]
    public void Response_json_matches_the_contract_shape()
    {
        var response = new LogonResponse("rid", "ok", "Signing in.", new LogonIdentity("DMSLAB", "jdoe", "jdoe@dmslab.example"), 12, 140);
        using JsonDocument doc = JsonDocument.Parse(response.ToJsonBytes());
        JsonElement root = doc.RootElement;
        Assert.Equal(1, root.GetProperty("v").GetInt32());
        Assert.Equal("rid", root.GetProperty("request_id").GetString());
        Assert.Equal("ok", root.GetProperty("result").GetString());
        Assert.Equal("DMSLAB", root.GetProperty("logon").GetProperty("domain").GetString());
        Assert.Equal("jdoe@dmslab.example", root.GetProperty("logon").GetProperty("upn").GetString());
        Assert.Equal(140, root.GetProperty("timings_ms").GetProperty("bridge").GetInt64());
    }
}
