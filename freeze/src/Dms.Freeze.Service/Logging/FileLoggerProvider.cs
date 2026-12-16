using System.Globalization;
using System.Text;
using Dms.Freeze.Core.Abstractions;
using Microsoft.Extensions.Logging;

namespace Dms.Freeze.Service.Logging;

/// <summary>
/// Rolling log files for the engine (<c>dmsfreeze-yyyyMMdd.log</c>, UTF-8, one line per entry, UTC timestamps) plus an in-memory tail
/// that <c>diagnostics</c> returns. A file that grows past <see cref="MaxFileBytes"/> is moved aside (<c>.1.log</c>, <c>.2.log</c>, ...),
/// files older than <see cref="RetentionDays"/> days are deleted. Logging never throws: a disk problem must not take the engine down.
/// The engine never logs request arguments or credentials, so nothing sensitive reaches this file.
/// </summary>
internal sealed class FileLoggerProvider : ILoggerProvider
{
    private readonly string _directory;
    private readonly LogLevel _minimumLevel;
    private readonly IClock _clock;
    private readonly object _gate = new();
    private readonly Queue<string> _tail = new();
    private readonly int _tailCapacity;
    private readonly List<(DateTimeOffset At, string Line)> _held = [];
    private bool _fileOpen;
    private DateOnly _lastPurge;

    /// <summary>The most lines kept in memory while the log file is not open yet.</summary>
    private const int HeldCapacity = 2000;

    public FileLoggerProvider(
        string directory,
        LogLevel minimumLevel = LogLevel.Information,
        IClock? clock = null,
        long maxFileBytes = 10L * 1024 * 1024,
        int retentionDays = 14,
        int tailCapacity = 500,
        bool deferFileWrites = false)
    {
        _fileOpen = !deferFileWrites;
        _directory = directory;
        _minimumLevel = minimumLevel;
        _clock = clock ?? SystemClock.Instance;
        MaxFileBytes = maxFileBytes;
        RetentionDays = retentionDays;
        _tailCapacity = tailCapacity;
    }

    public long MaxFileBytes { get; }

    /// <summary>
    /// With <c>deferFileWrites</c> the provider keeps lines in memory (and in the tail) and touches no file or directory until this is called.
    /// The engine opens the file only after it attached the state space, because a log directory created earlier would be in the way of the junction.
    /// </summary>
    public void OpenFile()
    {
        lock (_gate)
        {
            if (_fileOpen)
            {
                return;
            }

            _fileOpen = true;
            foreach ((DateTimeOffset at, string heldLine) in _held)
            {
                AppendToFile(at, heldLine);
            }

            _held.Clear();
        }
    }

    public int RetentionDays { get; }

    public ILogger CreateLogger(string categoryName) => new FileLogger(this, categoryName);

    public void Dispose()
    {
    }

    /// <summary>The most recent log lines, oldest first.</summary>
    public IReadOnlyList<string> Tail(int lines)
    {
        lock (_gate)
        {
            return _tail.TakeLast(Math.Clamp(lines, 0, _tailCapacity)).ToList();
        }
    }

    private void Write(LogLevel level, string category, string message, Exception? exception)
    {
        DateTimeOffset now = _clock.UtcNow;
        string line = Format(now, level, category, message, exception);

        lock (_gate)
        {
            _tail.Enqueue(line);
            while (_tail.Count > _tailCapacity)
            {
                _tail.Dequeue();
            }

            if (!_fileOpen)
            {
                if (_held.Count < HeldCapacity)
                {
                    _held.Add((now, line));
                }

                return;
            }

            AppendToFile(now, line);
        }
    }

    private void AppendToFile(DateTimeOffset now, string line)
    {
        try
        {
            Directory.CreateDirectory(_directory);
            string path = CurrentFile(now);
            File.AppendAllText(path, line + Environment.NewLine, new UTF8Encoding(false));
            PurgeOldFiles(now);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Intentionally ignored; the tail still has the line.
        }
    }

    internal static string Format(DateTimeOffset now, LogLevel level, string category, string message, Exception? exception)
    {
        string text = message.Replace("\r\n", " | ", StringComparison.Ordinal).Replace('\n', ' ').Replace('\r', ' ');
        if (exception is not null)
        {
            text += " | " + exception.GetType().Name + ": " + exception.Message.Replace("\r\n", " | ", StringComparison.Ordinal).Replace('\n', ' ');
        }

        string shortCategory = category.Contains('.', StringComparison.Ordinal) ? category[(category.LastIndexOf('.') + 1)..] : category;
        return string.Create(CultureInfo.InvariantCulture, $"{now.UtcDateTime:yyyy-MM-dd'T'HH:mm:ss.fff'Z'} [{Abbreviate(level)}] {shortCategory}: {text}");
    }

    private static string Abbreviate(LogLevel level) => level switch
    {
        LogLevel.Trace => "TRC",
        LogLevel.Debug => "DBG",
        LogLevel.Information => "INF",
        LogLevel.Warning => "WRN",
        LogLevel.Error => "ERR",
        LogLevel.Critical => "CRT",
        _ => "???",
    };

    private string CurrentFile(DateTimeOffset now)
    {
        string baseName = "dmsfreeze-" + now.UtcDateTime.ToString("yyyyMMdd", CultureInfo.InvariantCulture);
        string path = Path.Combine(_directory, baseName + ".log");
        if (File.Exists(path) && new FileInfo(path).Length >= MaxFileBytes)
        {
            int index = 1;
            string rolled;
            do
            {
                rolled = Path.Combine(_directory, $"{baseName}.{index}.log");
                index++;
            }
            while (File.Exists(rolled));

            File.Move(path, rolled);
        }

        return path;
    }

    private void PurgeOldFiles(DateTimeOffset now)
    {
        DateOnly today = DateOnly.FromDateTime(now.UtcDateTime);
        if (_lastPurge == today)
        {
            return;
        }

        _lastPurge = today;
        DateTime cutoff = now.UtcDateTime.AddDays(-RetentionDays);
        foreach (string file in Directory.EnumerateFiles(_directory, "dmsfreeze-*.log"))
        {
            try
            {
                if (File.GetLastWriteTimeUtc(file) < cutoff)
                {
                    File.Delete(file);
                }
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                // Next day.
            }
        }
    }

    private sealed class FileLogger : ILogger
    {
        private readonly FileLoggerProvider _provider;
        private readonly string _category;

        public FileLogger(FileLoggerProvider provider, string category)
        {
            _provider = provider;
            _category = category;
        }

        public IDisposable? BeginScope<TState>(TState state)
            where TState : notnull => null;

        public bool IsEnabled(LogLevel logLevel) => logLevel != LogLevel.None && logLevel >= _provider._minimumLevel;

        public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter)
        {
            if (!IsEnabled(logLevel))
            {
                return;
            }

            _provider.Write(logLevel, _category, formatter(state, exception), exception);
        }
    }
}
