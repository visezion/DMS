using System.Text.Json;
using Xunit;

namespace Dms.Identity.LogonService.Tests;

public class StatusSinkTests
{
    [Fact]
    public void Status_file_has_the_agreed_shape_and_no_user_or_secret()
    {
        string dir = Path.Combine(Path.GetTempPath(), "dms-status-test-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(dir);
        string path = Path.Combine(dir, "status.json");
        try
        {
            var sink = new FileStatusSink(path);
            sink.Record("denied", 42, true);
            sink.Record("ok", 17, false);

            using JsonDocument doc = JsonDocument.Parse(File.ReadAllText(path));
            JsonElement root = doc.RootElement;
            Assert.Equal(1, root.GetProperty("schema").GetInt32());
            Assert.Equal("ok", root.GetProperty("last_result").GetString());
            Assert.Equal(17, root.GetProperty("last_latency_ms").GetInt64());
            Assert.True(DateTimeOffset.TryParse(root.GetProperty("updated_at").GetString(), out _));
            Assert.True(DateTimeOffset.TryParse(root.GetProperty("last_request_at").GetString(), out _));
            Assert.False(root.TryGetProperty("username", out _));
            Assert.Empty(Directory.GetFiles(dir, "*.tmp"));
        }
        finally
        {
            Directory.Delete(dir, true);
        }
    }
}
