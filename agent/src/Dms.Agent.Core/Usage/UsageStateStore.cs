using System.Text.Json;

namespace Dms.Agent.Core.Usage;

/// <summary>
/// The meter's state in memory and in <c>ProgramData\DMS\usage\usage-state.json</c>. The folder is restricted to SYSTEM and Administrators.
/// A file that cannot be read (corrupt, a half-written copy) is replaced by a fresh state: usage numbers are never worth stopping the agent for.
/// Thread safe: the sampler and the reporter share one instance.
/// </summary>
public sealed class UsageStateStore
{
    public const string FileName = "usage-state.json";

    private static readonly JsonSerializerOptions JsonOptions = new() { WriteIndented = false };

    private readonly string _directory;
    private readonly Action<string>? _harden;
    private readonly object _sync = new();
    private UsageState? _state;
    private bool _hardened;

    public UsageStateStore(string directory, Action<string>? harden = null)
    {
        _directory = directory;
        _harden = harden;
    }

    /// <summary><c>ProgramData\DMS\usage</c>.</summary>
    public static string DefaultDirectory() => Path.Combine(Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData", "DMS", "usage");

    public string FilePath => Path.Combine(_directory, FileName);

    /// <summary>Reads something from the state under the lock (no save).</summary>
    public T Read<T>(Func<UsageState, T> read)
    {
        lock (_sync)
        {
            return read(Load());
        }
    }

    /// <summary>Changes the state under the lock and saves it. A save that fails is not an error: the change stays in memory.</summary>
    public void Update(Action<UsageState> change)
    {
        lock (_sync)
        {
            change(Load());
            TrySave();
        }
    }

    /// <summary>Like <see cref="Update(Action{UsageState})"/>, returning a value computed from the changed state.</summary>
    public T Update<T>(Func<UsageState, T> change)
    {
        lock (_sync)
        {
            T value = change(Load());
            TrySave();
            return value;
        }
    }

    private UsageState Load()
    {
        if (_state is not null)
        {
            return _state;
        }

        try
        {
            if (File.Exists(FilePath))
            {
                UsageState? read = JsonSerializer.Deserialize<UsageState>(File.ReadAllText(FilePath), JsonOptions);
                if (read is not null && read.Schema == 1)
                {
                    read.Days ??= new Dictionary<string, DayUsage>(StringComparer.Ordinal);
                    read.Known ??= [];
                    foreach (DayUsage day in read.Days.Values)
                    {
                        day.Programs = new Dictionary<string, ProgramUsage>(day.Programs ?? [], StringComparer.OrdinalIgnoreCase);
                    }

                    _state = read;
                    return _state;
                }
            }
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException or NotSupportedException or ArgumentException)
        {
            // Corrupt or unreadable: start fresh (the next save replaces the file).
        }

        _state = new UsageState();
        return _state;
    }

    private void TrySave()
    {
        try
        {
            Directory.CreateDirectory(_directory);
            if (!_hardened)
            {
                _harden?.Invoke(_directory);
                _hardened = true;
            }

            string temp = FilePath + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(_state, JsonOptions));
            File.Move(temp, FilePath, overwrite: true);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or NotSupportedException)
        {
            // Disk full, folder locked: the numbers stay in memory and are saved by the next sample.
        }
    }
}
