using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Transport;

namespace Dms.Agent.Core.Printing;

/// <summary>A printer DMS created. <see cref="Port"/>/<see cref="Driver"/> are what Windows reported right after it was added (the "connection" that must still match before DMS removes it).</summary>
public sealed class LedgerPrinter
{
    [JsonPropertyName("name")] public string Name { get; set; } = string.Empty;

    [JsonPropertyName("kind")] public string Kind { get; set; } = string.Empty;

    /// <summary><see cref="PrinterSpec.Signature"/> of the desired connection when DMS created it.</summary>
    [JsonPropertyName("signature")] public string Signature { get; set; } = string.Empty;

    [JsonPropertyName("host")] public string? Host { get; set; }

    [JsonPropertyName("queue")] public string? Queue { get; set; }

    /// <summary>The DMS port name of a tcpip printer (<c>DMS_&lt;host&gt;_&lt;port&gt;</c>).</summary>
    [JsonPropertyName("dms_port")] public string? DmsPort { get; set; }

    [JsonPropertyName("live_port")] public string? LivePort { get; set; }

    [JsonPropertyName("live_driver")] public string? LiveDriver { get; set; }

    /// <summary>Hash of the printer defaults DMS last applied (<see cref="PrintSettingsRules.SettingsHash"/>); null: none applied.</summary>
    [JsonPropertyName("settings_hash")] public string? SettingsHash { get; set; }

    /// <summary>Feature keys Windows did not keep at the last write (not rewritten while the settings stay the same).</summary>
    [JsonPropertyName("settings_unkept")] public List<string>? SettingsUnkept { get; set; }

    /// <summary>The name Windows lists it under (<c>\\host\queue</c> for a machine connection).</summary>
    [JsonIgnore]
    public string LocalName => Kind == PrinterSpec.Smb ? $"\\\\{Host}\\{Queue}" : Name;
}

/// <summary>What DMS wrote for the PaperCut client: per key the value it wrote and the line it replaced (<c>null</c>: there was none).</summary>
public sealed class LedgerPaperCut
{
    [JsonPropertyName("keys")] public Dictionary<string, LedgerPaperCutKey> Keys { get; set; } = new(StringComparer.Ordinal);

    [JsonPropertyName("run_entry_added")] public bool RunEntryAdded { get; set; }

    [JsonIgnore] public bool IsEmpty => Keys.Count == 0 && !RunEntryAdded;
}

public sealed class LedgerPaperCutKey
{
    [JsonPropertyName("written")] public string Written { get; set; } = string.Empty;

    [JsonPropertyName("previous")] public string? Previous { get; set; }
}

/// <summary>The default printer DMS manages for the people of this PC (task and file written by DMS).</summary>
public sealed class LedgerDefaultPrinter
{
    [JsonPropertyName("name")] public string Name { get; set; } = string.Empty;

    [JsonPropertyName("mode")] public string Mode { get; set; } = string.Empty;

    [JsonPropertyName("stamp")] public string Stamp { get; set; } = string.Empty;
}

public sealed class LedgerData
{
    [JsonPropertyName("schema")] public int Schema { get; set; } = 1;

    [JsonPropertyName("printers")] public List<LedgerPrinter> Printers { get; set; } = [];

    [JsonPropertyName("papercut")] public LedgerPaperCut PaperCut { get; set; } = new();

    [JsonPropertyName("default_printer")] public LedgerDefaultPrinter? DefaultPrinter { get; set; }
}

/// <summary>
/// What DMS created on this PC, kept under <c>ProgramData\DMS\Agent\state\printing</c> (admin-only folder). A printer that is not in the ledger is
/// never touched. Next to it, the last signed <c>print_sync</c> command (<see cref="SignedStateFile"/>) so the desired state is re-applied at boot.
/// </summary>
public sealed class PrintLedger
{
    public const string LedgerFileName = "ledger.json";
    public const string DesiredFileName = "desired.signed.json";

    private static readonly JsonSerializerOptions JsonOptions = new() { WriteIndented = true };

    private readonly string _directory;
    private readonly Action<string>? _harden;
    private readonly object _sync = new();
    private LedgerData? _data;

    public PrintLedger(string directory, Action<string>? harden = null)
    {
        _directory = directory;
        _harden = harden;
    }

    /// <summary><c>ProgramData\DMS\Agent\state\printing</c>.</summary>
    public static string DefaultDirectory() => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Agent", "state", "printing");

    public string Directory => _directory;

    public string LedgerPath => Path.Combine(_directory, LedgerFileName);

    public string DesiredPath => Path.Combine(_directory, DesiredFileName);

    private LedgerData Data
    {
        get
        {
            lock (_sync)
            {
                return _data ??= Load();
            }
        }
    }

    public IReadOnlyList<LedgerPrinter> Printers
    {
        get
        {
            lock (_sync)
            {
                return Data.Printers.ToList();
            }
        }
    }

    public LedgerPaperCut PaperCut
    {
        get
        {
            lock (_sync)
            {
                return Data.PaperCut;
            }
        }
    }

    public LedgerPrinter? Find(string name)
    {
        lock (_sync)
        {
            return Data.Printers.FirstOrDefault(p => string.Equals(p.Name, name, StringComparison.OrdinalIgnoreCase));
        }
    }

    public void Upsert(LedgerPrinter printer)
    {
        lock (_sync)
        {
            Data.Printers.RemoveAll(p => string.Equals(p.Name, printer.Name, StringComparison.OrdinalIgnoreCase));
            Data.Printers.Add(printer);
            Save();
        }
    }

    public void Remove(string name)
    {
        lock (_sync)
        {
            if (Data.Printers.RemoveAll(p => string.Equals(p.Name, name, StringComparison.OrdinalIgnoreCase)) > 0)
            {
                Save();
            }
        }
    }

    /// <summary>The default printer DMS manages now (null: none).</summary>
    public LedgerDefaultPrinter? DefaultPrinter
    {
        get
        {
            lock (_sync)
            {
                return Data.DefaultPrinter;
            }
        }
    }

    public void SetDefaultPrinter(LedgerDefaultPrinter? value)
    {
        lock (_sync)
        {
            Data.DefaultPrinter = value;
            Save();
        }
    }

    /// <summary>Records the hash of the defaults applied to a printer of the ledger (no-op for a printer DMS does not own).</summary>
    public void SetSettingsHash(string name, string? hash, IReadOnlyList<string>? unkept = null)
    {
        lock (_sync)
        {
            LedgerPrinter? printer = Data.Printers.FirstOrDefault(p => string.Equals(p.Name, name, StringComparison.OrdinalIgnoreCase));
            if (printer is null)
            {
                return;
            }

            List<string>? list = unkept is { Count: > 0 } ? unkept.ToList() : null;
            if (printer.SettingsHash != hash || !(printer.SettingsUnkept ?? []).SequenceEqual(list ?? []))
            {
                printer.SettingsHash = hash;
                printer.SettingsUnkept = list;
                Save();
            }
        }
    }

    /// <summary>Persists changes made to <see cref="PaperCut"/>.</summary>
    public void SavePaperCut()
    {
        lock (_sync)
        {
            Save();
        }
    }

    private LedgerData Load()
    {
        try
        {
            if (File.Exists(LedgerPath))
            {
                LedgerData? loaded = JsonSerializer.Deserialize<LedgerData>(File.ReadAllText(LedgerPath), JsonOptions);
                if (loaded is { Schema: 1 })
                {
                    loaded.Printers ??= [];
                    loaded.PaperCut ??= new LedgerPaperCut();
                    return loaded;
                }
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or JsonException)
        {
            // An unreadable ledger owns nothing: DMS then touches nothing (fail safe).
        }

        return new LedgerData();
    }

    private void Save()
    {
        EnsureDirectory();
        string temp = LedgerPath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        File.WriteAllText(temp, JsonSerializer.Serialize(Data, JsonOptions));
        File.Move(temp, LedgerPath, true);
    }

    private void EnsureDirectory()
    {
        System.IO.Directory.CreateDirectory(_directory);
        _harden?.Invoke(_directory);
    }

    /// <summary>Stores the signed command of the last valid <c>print_sync</c> for the boot-time re-apply.</summary>
    public void WriteDesired(SignedCommandDto command)
    {
        EnsureDirectory();
        SignedStateFile.Write(DesiredPath, command, null);
    }

    public bool HasDesired() => File.Exists(DesiredPath);

    public SignedStateReadResult ReadDesired(CommandEnvelopeVerifier verifier, string deviceId, TimeSpan maxAge, DateTimeOffset? now = null) =>
        SignedStateFile.Read(DesiredPath, verifier, deviceId, maxAge, now);
}
