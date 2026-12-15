using System.Security.Cryptography;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Agent.Core.Protection;

namespace Dms.Agent.Core.Power;

public sealed class PowerPrepareRequest
{
    public string Mode { get; init; } = "check";

    public bool Nic { get; init; } = true;

    public bool FastStartupOff { get; init; } = true;

    public bool BiosEnable { get; init; }

    public string? BiosPasswordSealed { get; init; }
}

public sealed class NicSaved
{
    public string Mac { get; set; } = string.Empty;

    public string Guid { get; set; } = string.Empty;

    public bool? WakeAllowed { get; set; }

    public bool? MagicOnly { get; set; }

    /// <summary>Original keyword values; null = it was not stored.</summary>
    public Dictionary<string, string?> Keywords { get; set; } = [];
}

public sealed class BiosSaved
{
    public string Vendor { get; set; } = string.Empty;

    public string? WolSetting { get; set; }

    public string? WolOriginal { get; set; }

    public string? DeepSleepSetting { get; set; }

    public string? DeepSleepOriginal { get; set; }
}

/// <summary>What the last <c>apply</c> changed (for undo) and what is wanted (for the re-apply at every agent start on frozen PCs).</summary>
public sealed class PrepareState
{
    public string Schema { get; set; } = "dms.power-prepare-state.v1";

    /// <summary>True from a successful apply until undo: the Windows-side settings are re-applied at every agent start.</summary>
    public bool Desired { get; set; }

    public bool DesiredNic { get; set; }

    public bool DesiredFastStartupOff { get; set; }

    public DateTimeOffset? SavedAt { get; set; }

    public List<NicSaved> Nics { get; set; } = [];

    public int? FastStartupOriginal { get; set; }

    public bool FastStartupSaved { get; set; }

    public BiosSaved? Bios { get; set; }
}

/// <summary>
/// <c>prepare-state.json</c> in the agent's state area (<c>ProgramData\DMS\Agent\state\power</c>, the folder the engine's <c>dms_agent_state</c>
/// exclusion keeps across restarts of a frozen PC), restricted to SYSTEM and Administrators. It holds no secret.
/// </summary>
public sealed class PowerStateStore(string directory, Action<string>? harden)
{
    private static readonly JsonSerializerOptions Json = new() { PropertyNamingPolicy = JsonNamingPolicy.SnakeCaseLower, WriteIndented = true, DefaultIgnoreCondition = JsonIgnoreCondition.Never };

    public string FilePath => Path.Combine(directory, "prepare-state.json");

    public PrepareState? Load()
    {
        try
        {
            return File.Exists(FilePath) ? JsonSerializer.Deserialize<PrepareState>(File.ReadAllText(FilePath), Json) : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or JsonException)
        {
            return null;
        }
    }

    public void Save(PrepareState state)
    {
        Directory.CreateDirectory(directory);
        harden?.Invoke(directory);
        string temp = FilePath + ".tmp";
        File.WriteAllText(temp, JsonSerializer.Serialize(state, Json));
        File.Move(temp, FilePath, overwrite: true);
    }

    public void Delete()
    {
        try
        {
            File.Delete(FilePath);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // best effort
        }
    }
}

public sealed class PowerPlatform
{
    public required INicPowerApi Nics { get; init; }

    public required IPowerRegistry Registry { get; init; }

    public required IWmi Wmi { get; init; }

    public required PowerStateStore Store { get; init; }

    /// <summary>This PC's private key (the one dms-backup-v1 uses); null when none exists yet.</summary>
    public required Func<ECDiffieHellman?> LoadKey { get; init; }

    /// <summary>Creates this PC's key when missing and returns its public part (never rotates an existing key). Null = not offered.</summary>
    public Func<Dms.Agent.Core.Backup.BackupKeyInfo>? EnsureKey { get; init; }

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    public IProtectionLogger Log { get; init; } = NullProtectionLogger.Instance;

    /// <summary>The Freeze engine is installed and protecting (a hint for the report; never blocks anything).</summary>
    public Func<CancellationToken, Task<bool>> FreezeActive { get; init; } = _ => Task.FromResult(false);
}

/// <summary>
/// Makes this PC wake from "off" on a Wake-on-LAN magic packet, and says honestly whether it can. Windows side: wired cards (wake allowed,
/// magic packet only, <c>*WakeOnMagicPacket</c>, Realtek <c>S5WakeOnLan</c>, Intel <c>EnablePME</c>) and Fast Startup. BIOS side (opt-in): the
/// vendor's Wake-on-LAN and deep-sleep switch only. A card is never disabled or restarted: a value that needs a restart is reported
/// <c>pending_restart</c>.
/// </summary>
public sealed class PowerPreparer(PowerPlatform platform)
{
    public const string Schema = "dms.power-readiness.v1";
    public const string FastStartupKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    public const string FastStartupPolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\System";

    private static readonly (string Keyword, string Tag)[] Keywords =
    [
        ("*WakeOnMagicPacket", "wake_magic"),
        ("S5WakeOnLan", "s5_wake_on_lan"),
        ("EnablePME", "enable_pme"),
    ];

    public async Task<Dictionary<string, object?>> RunAsync(PowerPrepareRequest request, string deviceId, CancellationToken ct)
    {
        string mode = request.Mode;
        PrepareState state = platform.Store.Load() ?? new PrepareState();
        var errors = new List<string>();
        bool changed = false;
        bool saveState = false;
        IReadOnlyList<NicAdapter> wired = ListWired(errors);

        if (mode == "apply")
        {
            if (request.Nic)
            {
                state.DesiredNic = true;
                saveState = true;
            }

            if (request.FastStartupOff)
            {
                state.DesiredFastStartupOff = true;
                saveState = true;
            }
        }

        var nicRows = new List<Dictionary<string, object?>>();
        foreach (NicAdapter nic in wired.Take(16))
        {
            ct.ThrowIfCancellationRequested();
            Dictionary<string, object?> row = mode switch
            {
                "apply" when request.Nic => ProcessNic(nic, state, record: true, write: true),
                "undo" => UndoNic(nic, state),
                _ => ProcessNic(nic, state, record: false, write: false),
            };
            changed |= row["changed"] is List<string> { Count: > 0 };
            nicRows.Add(row);
        }

        string fastStartup = mode switch
        {
            "apply" when request.FastStartupOff => ProcessFastStartup(state, write: true, errors, ref changed),
            "undo" => UndoFastStartup(state, errors, ref changed),
            _ => ProcessFastStartup(state, write: false, errors, ref changed),
        };

        Dictionary<string, object?> bios = await RunBiosAsync(request, deviceId, state, errors).ConfigureAwait(false);
        if (bios["status"] is "changed" or "pending_restart")
        {
            changed = true;
            saveState = true;
        }

        if (mode == "apply" && saveState)
        {
            state.Desired = state.DesiredNic || state.DesiredFastStartupOff;
            state.SavedAt = platform.Clock();
            TrySave(state, errors);
        }
        else if (mode == "undo")
        {
            state.Desired = false;
            state.DesiredNic = false;
            state.DesiredFastStartupOff = false;
            state.Nics.Clear();
            state.FastStartupSaved = false;
            if (state.Bios is null)
            {
                platform.Store.Delete();
            }
            else
            {
                TrySave(state, errors); // the BIOS values are still to be restored with the password
            }
        }

        bool freeze = await SafeFreezeAsync(ct).ConfigureAwait(false);
        Dictionary<string, object?>? deviceKey = null;
        if (platform.EnsureKey is { } ensureKey)
        {
            try
            {
                Dms.Agent.Core.Backup.BackupKeyInfo info = ensureKey();
                deviceKey = new Dictionary<string, object?> { ["public_key"] = info.PublicKeySpkiBase64, ["key_id"] = info.KeyId };
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                errors.Add("This PC's key could not be created or read: " + ex.GetType().Name);
            }
        }

        return new Dictionary<string, object?>
        {
            ["schema"] = Schema,
            ["mode"] = mode,
            ["checked_at"] = platform.Clock().UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", System.Globalization.CultureInfo.InvariantCulture),
            ["nics"] = nicRows,
            ["fast_startup"] = fastStartup,
            ["freeze_active"] = freeze,
            ["bios"] = bios,
            ["device_key"] = deviceKey,
            ["methods"] = new Dictionary<string, object?> { ["wol_from_off"] = WolFromOff(nicRows, fastStartup, bios) },
            ["changed"] = changed,
            ["errors"] = errors.Take(16).Select(e => Clip(e)).ToList(),
        };
    }

    /// <summary>
    /// Agent start on a PC that was prepared and not undone: writes again only the Windows-side values that differ (a frozen PC loses registry
    /// changes at each restart). Returns how many values were written. Never touches the BIOS or restarts a card.
    /// </summary>
    public int Reapply()
    {
        PrepareState? state = platform.Store.Load();
        if (state is null || !state.Desired)
        {
            return 0;
        }

        var errors = new List<string>();
        int count = 0;
        if (state.DesiredNic)
        {
            foreach (NicAdapter nic in ListWired(errors).Take(16))
            {
                Dictionary<string, object?> row = ProcessNic(nic, state, record: false, write: true);
                count += (row["changed"] as List<string>)?.Count ?? 0;
            }
        }

        if (state.DesiredFastStartupOff)
        {
            bool changed = false;
            ProcessFastStartup(state, write: true, errors, ref changed);
            count += changed ? 1 : 0;
        }

        platform.Log.Info($"DMS power: re-applied {count} Wake-on-LAN value(s) after the agent started.");
        return count;
    }

    private IReadOnlyList<NicAdapter> ListWired(List<string> errors)
    {
        try
        {
            return platform.Nics.GetAdapters().Where(NicFilter.IsWiredPhysical).ToList();
        }
        catch (Exception ex)
        {
            errors.Add("The network cards could not be listed: " + ex.GetType().Name);
            return [];
        }
    }

    private Dictionary<string, object?> ProcessNic(NicAdapter nic, PrepareState state, bool record, bool write)
    {
        var changed = new List<string>();
        bool pending = false;
        string? error = null;
        NicSaved? saved = record ? SavedFor(nic, state) : null;
        try
        {
            bool? wake = platform.Nics.GetWakeEnable(nic);
            if (wake is not null && saved is { } && saved.WakeAllowed is null)
            {
                saved.WakeAllowed = wake;
            }

            if (write && wake == false)
            {
                platform.Nics.SetWakeEnable(nic, true);
                changed.Add("wake_allowed");
            }

            bool? magic = platform.Nics.GetMagicOnly(nic);
            if (magic is not null && saved is { } && saved.MagicOnly is null)
            {
                saved.MagicOnly = magic;
            }

            if (write && magic == false)
            {
                platform.Nics.SetMagicOnly(nic, true);
                changed.Add("magic_only");
            }

            foreach ((string keyword, string tag) in Keywords)
            {
                KeywordState current = platform.Nics.GetKeyword(nic, keyword);
                if (!current.Present)
                {
                    continue;
                }

                if (saved is { } && !saved.Keywords.ContainsKey(keyword))
                {
                    saved.Keywords[keyword] = current.Value;
                }

                if (write && current.Value?.Trim() != "1")
                {
                    platform.Nics.SetKeyword(nic, keyword, "1");
                    changed.Add(tag);
                    pending = true; // the driver reads advanced values when the adapter starts; the adapter is not restarted here
                }
            }
        }
        catch (Exception ex)
        {
            error = Clip($"{ex.GetType().Name}: {ex.Message}");
        }

        return ReadBack(nic, changed, pending, error);
    }

    private Dictionary<string, object?> ReadBack(NicAdapter nic, List<string> changed, bool pending, string? error)
    {
        bool? wake = null, magic = null;
        KeywordState magicKeyword = new(false, null);
        try
        {
            wake = platform.Nics.GetWakeEnable(nic);
            magic = platform.Nics.GetMagicOnly(nic);
            magicKeyword = platform.Nics.GetKeyword(nic, "*WakeOnMagicPacket");
        }
        catch (Exception ex)
        {
            error ??= Clip($"{ex.GetType().Name}: {ex.Message}");
        }

        return new Dictionary<string, object?>
        {
            ["name"] = Clip(nic.Name),
            ["mac"] = NicFilter.FormatMac(nic.Mac),
            ["link_up"] = nic.LinkUp,
            ["wake_allowed"] = wake == true,
            ["magic_only"] = magic == true,
            ["wake_magic"] = magicKeyword.Present ? magicKeyword.Value?.Trim() == "1" : magic == true,
            ["changed"] = changed,
            ["pending_restart"] = pending,
            ["error"] = error,
        };
    }

    private Dictionary<string, object?> UndoNic(NicAdapter nic, PrepareState state)
    {
        var changed = new List<string>();
        bool pending = false;
        string? error = null;
        NicSaved? saved = state.Nics.FirstOrDefault(n => NicFilter.NormalizeMac(n.Mac) == NicFilter.NormalizeMac(nic.Mac));
        try
        {
            if (saved is not null)
            {
                if (saved.WakeAllowed is { } w && platform.Nics.GetWakeEnable(nic) is { } cw && cw != w)
                {
                    platform.Nics.SetWakeEnable(nic, w);
                    changed.Add("wake_allowed");
                }

                if (saved.MagicOnly is { } m && platform.Nics.GetMagicOnly(nic) is { } cm && cm != m)
                {
                    platform.Nics.SetMagicOnly(nic, m);
                    changed.Add("magic_only");
                }

                foreach ((string keyword, string tag) in Keywords)
                {
                    if (!saved.Keywords.TryGetValue(keyword, out string? original))
                    {
                        continue;
                    }

                    KeywordState current = platform.Nics.GetKeyword(nic, keyword);
                    if (current.Value == original)
                    {
                        continue;
                    }

                    if (original is null)
                    {
                        platform.Nics.ClearKeyword(nic, keyword);
                    }
                    else
                    {
                        platform.Nics.SetKeyword(nic, keyword, original);
                    }

                    changed.Add(tag);
                    pending = true;
                }
            }
        }
        catch (Exception ex)
        {
            error = Clip($"{ex.GetType().Name}: {ex.Message}");
        }

        return ReadBack(nic, changed, pending, error);
    }

    private static NicSaved SavedFor(NicAdapter nic, PrepareState state)
    {
        NicSaved? existing = state.Nics.FirstOrDefault(n => NicFilter.NormalizeMac(n.Mac) == NicFilter.NormalizeMac(nic.Mac));
        if (existing is not null)
        {
            return existing;
        }

        var created = new NicSaved { Mac = NicFilter.FormatMac(nic.Mac), Guid = nic.InterfaceGuid };
        state.Nics.Add(created);
        return created;
    }

    private string ProcessFastStartup(PrepareState state, bool write, List<string> errors, ref bool changed)
    {
        try
        {
            if (platform.Registry.GetDword(FastStartupPolicyKey, "HiberbootEnabled") == 1)
            {
                return "forced_on_by_policy";
            }

            int? value = platform.Registry.GetDword(FastStartupKey, "HiberbootEnabled");
            if (value is null)
            {
                return "unknown";
            }

            if (write && value != 0)
            {
                if (!state.FastStartupSaved)
                {
                    state.FastStartupOriginal = value;
                    state.FastStartupSaved = true;
                }

                platform.Registry.SetDword(FastStartupKey, "HiberbootEnabled", 0);
                changed = true;
                value = platform.Registry.GetDword(FastStartupKey, "HiberbootEnabled");
            }

            return value == 0 ? "off" : "on";
        }
        catch (Exception ex)
        {
            errors.Add("Fast Startup could not be read or set: " + ex.GetType().Name);
            return "unknown";
        }
    }

    private string UndoFastStartup(PrepareState state, List<string> errors, ref bool changed)
    {
        try
        {
            if (state.FastStartupSaved && state.FastStartupOriginal is { } original
                && platform.Registry.GetDword(FastStartupPolicyKey, "HiberbootEnabled") != 1
                && platform.Registry.GetDword(FastStartupKey, "HiberbootEnabled") != original)
            {
                platform.Registry.SetDword(FastStartupKey, "HiberbootEnabled", original);
                changed = true;
            }
        }
        catch (Exception ex)
        {
            errors.Add("Fast Startup could not be restored: " + ex.GetType().Name);
        }

        bool unused = false;
        return ProcessFastStartup(state, write: false, errors, ref unused);
    }

    private async Task<bool> SafeFreezeAsync(CancellationToken ct)
    {
        try
        {
            return await platform.FreezeActive(ct).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return false;
        }
    }

    private static string WolFromOff(List<Dictionary<string, object?>> nics, string fastStartup, Dictionary<string, object?> bios)
    {
        if (nics.Count == 0)
        {
            return "no_wired_nic";
        }

        bool cardOk = nics.Any(n => n["error"] is null && n["wake_allowed"] is true && n["magic_only"] is true && n["wake_magic"] is true);
        if (!cardOk || fastStartup is "on" or "forced_on_by_policy")
        {
            return "unknown";
        }

        if (bios["vendor"] is "other" || bios["interface"] is not true)
        {
            return "unknown";
        }

        return bios["wol"] switch
        {
            "enabled" => "ready",
            "disabled" => "needs_bios",
            _ => "unknown",
        };
    }

    private async Task<Dictionary<string, object?>> RunBiosAsync(PowerPrepareRequest request, string deviceId, PrepareState state, List<string> errors)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        string vendor = "other";
        try
        {
            string? manufacturer = platform.Wmi.Query(@"root\cimv2", "SELECT Manufacturer FROM Win32_ComputerSystem").FirstOrDefault() is { } cs ? BiosClients.Str(cs, "Manufacturer") : null;
            vendor = BiosClients.VendorOf(manufacturer);
            if (vendor == "other" && platform.Wmi.Query(@"root\cimv2", "SELECT Manufacturer FROM Win32_BIOS").FirstOrDefault() is { } bios)
            {
                vendor = BiosClients.VendorOf(BiosClients.Str(bios, "Manufacturer"));
            }
        }
        catch (Exception ex)
        {
            errors.Add("The PC's manufacturer could not be read: " + ex.GetType().Name);
        }

        IBiosVendorClient? client = BiosClients.Create(vendor, platform.Wmi);
        BiosSnapshot? snapshot = null;
        if (client is not null)
        {
            try
            {
                snapshot = client.Read();
            }
            catch (Exception ex)
            {
                errors.Add("The BIOS could not be read: " + ex.GetType().Name);
            }
        }

        const string NoInterface = "This PC's BIOS has no interface DMS can use; Wake-on-LAN has to be switched on in the BIOS by hand.";
        string status = "not_requested";
        string message = "BIOS changes were not requested.";
        bool wantsChange = request.Mode == "apply" && request.BiosEnable;
        bool wantsRestore = request.Mode == "undo" && state.Bios is not null;

        if ((wantsChange || wantsRestore) && (client is null || snapshot is null || !snapshot.Interface))
        {
            status = "not_supported";
            message = NoInterface;
        }
        else if (wantsChange || wantsRestore)
        {
            (status, message, snapshot) = ChangeBios(client!, snapshot!, request, deviceId, state, restore: wantsRestore);
        }
        else if (request.Mode == "undo")
        {
            message = "No BIOS change was saved; nothing to restore.";
        }

        return new Dictionary<string, object?>
        {
            ["vendor"] = vendor,
            ["interface"] = snapshot?.Interface == true,
            ["wol"] = snapshot?.Wol ?? "unknown",
            ["password_set"] = snapshot?.PasswordSet,
            ["status"] = status,
            ["message"] = Clip(message),
        };
    }

    private (string Status, string Message, BiosSnapshot Snapshot) ChangeBios(
        IBiosVendorClient client, BiosSnapshot snapshot, PowerPrepareRequest request, string deviceId, PrepareState state, bool restore)
    {
        // What to write: (setting, value) pairs.
        var work = new List<(string Setting, string Value)>();
        if (restore)
        {
            BiosSaved saved = state.Bios!;
            if (saved.WolSetting is not null && saved.WolOriginal is not null && snapshot.WolValue != saved.WolOriginal)
            {
                work.Add((saved.WolSetting, saved.WolOriginal));
            }

            if (saved.DeepSleepSetting is not null && saved.DeepSleepOriginal is not null && snapshot.DeepSleepValue != saved.DeepSleepOriginal)
            {
                work.Add((saved.DeepSleepSetting, saved.DeepSleepOriginal));
            }
        }
        else
        {
            if (snapshot.Wol != "enabled")
            {
                string? target = client.PickWolValue(snapshot);
                if (target is null || snapshot.WolSetting is null)
                {
                    return ("not_supported", "This BIOS offers no Wake-on-LAN value DMS may use.", snapshot);
                }

                work.Add((snapshot.WolSetting, target));
            }

            if (snapshot.DeepSleepSetting is not null && client.DeepSleepOffValue is { } off
                && !string.Equals(snapshot.DeepSleepValue, off, StringComparison.OrdinalIgnoreCase))
            {
                work.Add((snapshot.DeepSleepSetting, off));
            }
        }

        if (work.Count == 0)
        {
            return (restore ? "enabled" : "enabled", restore ? "The BIOS already has its saved values." : "Wake-on-LAN is already enabled in the BIOS.", snapshot);
        }

        if (snapshot.PasswordSet == true && request.BiosPasswordSealed is null)
        {
            return ("password_required", "The BIOS has an administrator password. Enter it in the power schedule settings.", snapshot);
        }

        BiosPassword? password = null;
        try
        {
            if (request.BiosPasswordSealed is not null && snapshot.PasswordSet != false)
            {
                try
                {
                    using ECDiffieHellman? key = platform.LoadKey();
                    if (key is null)
                    {
                        return ("failed", "This PC has no key to open the BIOS password yet.", snapshot);
                    }

                    password = BiosSealedPassword.Open(request.BiosPasswordSealed, key, deviceId);
                }
                catch (Exception ex) when (ex is CryptographicException or FormatException or ArgumentException)
                {
                    return ("failed", "The BIOS password could not be opened with this computer's key.", snapshot);
                }
            }

            if (!restore)
            {
                state.Bios ??= new BiosSaved
                {
                    Vendor = client.Vendor,
                    WolSetting = snapshot.WolSetting,
                    WolOriginal = snapshot.WolValue,
                    DeepSleepSetting = snapshot.DeepSleepSetting,
                    DeepSleepOriginal = snapshot.DeepSleepValue,
                };
            }

            foreach ((string setting, string value) in work)
            {
                BiosSetResult result = client.Set(setting, value, password);
                if (result.Outcome == BiosSetOutcome.PasswordRefused)
                {
                    return password is null
                        ? ("password_required", "The BIOS wants an administrator password.", snapshot)
                        : ("failed", "The BIOS password was refused.", snapshot);
                }

                if (result.Outcome != BiosSetOutcome.Ok)
                {
                    return ("failed", "The BIOS did not accept the change" + (result.Detail is null ? "." : ": " + result.Detail), snapshot);
                }
            }
        }
        finally
        {
            password?.Dispose();
        }

        BiosSnapshot after = snapshot;
        try
        {
            after = client.Read();
        }
        catch (Exception)
        {
            // keep the old snapshot; the status below says "pending_restart"
        }

        bool applied = restore ? after.WolValue == state.Bios!.WolOriginal : after.Wol == "enabled";
        if (restore)
        {
            state.Bios = null;
        }

        return (applied ? "changed" : "pending_restart",
            applied ? "The BIOS setting was changed." : "The BIOS accepted the change; it applies at the next restart.", after);
    }

    private void TrySave(PrepareState state, List<string> errors)
    {
        try
        {
            platform.Store.Save(state);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            errors.Add("The undo state could not be saved: " + ex.GetType().Name);
        }
    }

    private static string Clip(string text) => text.Length <= 200 ? text : text[..200];
}
