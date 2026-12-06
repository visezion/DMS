using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService.Config;

public interface ILogonConfigProvider
{
    LogonServiceConfig Current { get; }
}

/// <summary>
/// Reads the config file and reloads it when its timestamp or size changes (checked at most every <c>checkInterval</c>, so no watcher thread is needed
/// and a half-written file is simply retried). An unreadable or invalid file keeps the previous good configuration.
/// </summary>
public sealed class FileConfigProvider : ILogonConfigProvider
{
    private readonly string _path;
    private readonly ILogger<FileConfigProvider> _logger;
    private readonly TimeSpan _checkInterval;
    private readonly TimeProvider _time;
    private readonly object _gate = new();
    private LogonServiceConfig _current = new();
    private (DateTime Stamp, long Length) _fingerprint = (DateTime.MinValue, -1);
    private long _nextCheck;

    public FileConfigProvider(string path, ILogger<FileConfigProvider> logger, TimeSpan? checkInterval = null, TimeProvider? time = null)
    {
        _path = path;
        _logger = logger;
        _checkInterval = checkInterval ?? TimeSpan.FromSeconds(2);
        _time = time ?? TimeProvider.System;
        Reload();
    }

    public LogonServiceConfig Current
    {
        get
        {
            long now = _time.GetTimestamp();
            if (now >= Interlocked.Read(ref _nextCheck))
            {
                lock (_gate)
                {
                    if (now >= _nextCheck)
                    {
                        _nextCheck = now + (long)(_checkInterval.TotalSeconds * _time.TimestampFrequency);
                        ReloadIfChanged();
                    }
                }
            }

            return Volatile.Read(ref _current);
        }
    }

    /// <summary>Forces a reload now (used on service start and by tests).</summary>
    public void Reload()
    {
        lock (_gate)
        {
            _fingerprint = (DateTime.MinValue, -1);
            ReloadIfChanged();
        }
    }

    private void ReloadIfChanged()
    {
        try
        {
            var info = new FileInfo(_path);
            if (!info.Exists)
            {
                if (_fingerprint.Length != -2)
                {
                    _logger.LogWarning("config file not found; using defaults");
                    _fingerprint = (DateTime.MinValue, -2);
                    Volatile.Write(ref _current, new LogonServiceConfig());
                }

                return;
            }

            var fingerprint = (info.LastWriteTimeUtc, info.Length);
            if (fingerprint == _fingerprint)
            {
                return;
            }

            byte[] bytes = File.ReadAllBytes(_path);
            LogonServiceConfig parsed = LogonServiceConfig.Parse(bytes);
            _fingerprint = fingerprint;
            Volatile.Write(ref _current, parsed);
            _logger.LogInformation("config loaded: bridges={Bridges} policy={Policy} timeout_ms={Timeout}", parsed.Bridges.Count, parsed.OnBridgeUnavailable, parsed.BridgeTimeoutMs);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Text.Json.JsonException)
        {
            // Keep the last good configuration; the next interval retries (the agent may still be writing the file).
            _logger.LogWarning("config could not be loaded ({Error}); keeping the previous configuration", ex.GetType().Name);
        }
    }
}
