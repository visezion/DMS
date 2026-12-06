using System.Text.Json;

namespace Dms.Identity.LogonService;

/// <summary>
/// Writes <c>status.json</c> next to the config (last result, latency, whether a bridge answered) for the agent's health report.
/// No user name, no secret. Failures to write are ignored: health reporting must never affect a sign-in.
/// </summary>
public sealed class FileStatusSink : IStatusSink
{
    private readonly string _path;
    private readonly object _gate = new();

    public FileStatusSink(string path)
    {
        _path = path;
    }

    public static string DefaultPath => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Identity", "status.json");

    public void Record(string result, long latencyMs, bool bridgeReachable)
    {
        try
        {
            lock (_gate)
            {
                string now = DateTimeOffset.UtcNow.ToString("O");
                string json = JsonSerializer.Serialize(new
                {
                    schema = 1,
                    updated_at = now,
                    last_request_at = now,
                    last_result = result,
                    last_latency_ms = latencyMs,
                    bridge_reachable = bridgeReachable,
                });
                string temp = _path + ".tmp";
                File.WriteAllText(temp, json);
                File.Move(temp, _path, overwrite: true);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // ignored on purpose
        }
    }
}
