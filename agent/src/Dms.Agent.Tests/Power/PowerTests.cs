using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Backup;
using Dms.Agent.Core.Power;
using Dms.Agent.Core.Protection;
using Dms.Agent.Tests.Protection;
using Xunit;

namespace Dms.Agent.Tests.Power;

internal sealed class FakeNicApi : INicPowerApi
{
    public List<NicAdapter> Adapters { get; } = [];

    public Dictionary<string, bool> Wake { get; } = [];

    public Dictionary<string, bool> Magic { get; } = [];

    /// <summary>"mac|keyword" to the stored value (null value = present but not stored).</summary>
    public Dictionary<string, string?> Keywords { get; } = [];

    public List<string> Writes { get; } = [];

    public IReadOnlyList<NicAdapter> GetAdapters() => Adapters;

    public bool? GetWakeEnable(NicAdapter nic) => Wake.TryGetValue(nic.Mac, out bool v) ? v : null;

    public void SetWakeEnable(NicAdapter nic, bool enable)
    {
        Writes.Add($"wake:{nic.Mac}={enable}");
        Wake[nic.Mac] = enable;
    }

    public bool? GetMagicOnly(NicAdapter nic) => Magic.TryGetValue(nic.Mac, out bool v) ? v : null;

    public void SetMagicOnly(NicAdapter nic, bool enable)
    {
        Writes.Add($"magic:{nic.Mac}={enable}");
        Magic[nic.Mac] = enable;
    }

    public KeywordState GetKeyword(NicAdapter nic, string keyword) =>
        Keywords.TryGetValue(nic.Mac + "|" + keyword, out string? v) ? new KeywordState(true, v) : new KeywordState(false, null);

    public void SetKeyword(NicAdapter nic, string keyword, string value)
    {
        Writes.Add($"kw:{nic.Mac}:{keyword}={value}");
        Keywords[nic.Mac + "|" + keyword] = value;
    }

    public void ClearKeyword(NicAdapter nic, string keyword)
    {
        Writes.Add($"kwclear:{nic.Mac}:{keyword}");
        Keywords[nic.Mac + "|" + keyword] = null;
    }
}

internal sealed class FakeRegistry : IPowerRegistry
{
    public Dictionary<string, int> Values { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Writes { get; } = [];

    public int? GetDword(string keyPath, string name) => Values.TryGetValue(keyPath + "|" + name, out int v) ? v : null;

    public void SetDword(string keyPath, string name, int value)
    {
        Writes.Add($"{name}={value}");
        Values[keyPath + "|" + name] = value;
    }
}

/// <summary>A BIOS behind a vendor's WMI interface (just enough of Dell, HP and Lenovo to drive the clients).</summary>
internal sealed class FakeVendorWmi(string manufacturer, string vendor) : IWmi
{
    public string Wol { get; set; } = "Disabled";

    public string? DeepSleep { get; set; }

    public bool PasswordSet { get; set; }

    public string RequiredPassword { get; set; } = "Secret-Admin-1";

    public string[] WolChoices { get; set; } = [];

    public bool NoInterface { get; set; }

    public List<string> Calls { get; } = [];

    public List<string> PasswordsSeen { get; } = [];

    public IReadOnlyList<IReadOnlyDictionary<string, object?>> Query(string ns, string wql)
    {
        if (wql.Contains("Win32_ComputerSystem"))
        {
            return [new Dictionary<string, object?> { ["Manufacturer"] = manufacturer }];
        }

        if (wql.Contains("Win32_BIOS"))
        {
            return [new Dictionary<string, object?> { ["Manufacturer"] = manufacturer }];
        }

        if (NoInterface)
        {
            throw new WmiUnavailableException("no namespace");
        }

        switch (vendor)
        {
            case "dell":
                if (wql.Contains("WakeOnLan"))
                {
                    return [new Dictionary<string, object?> { ["CurrentValue"] = new[] { Wol }, ["PossibleValue"] = WolChoices }];
                }

                if (wql.Contains("DeepSleepCtrl"))
                {
                    return DeepSleep is null ? [] : [new Dictionary<string, object?> { ["CurrentValue"] = new[] { DeepSleep }, ["PossibleValue"] = new[] { "Disabled", "S4AndS5", "S5" } }];
                }

                if (wql.Contains("PasswordObject"))
                {
                    return [new Dictionary<string, object?> { ["IsPasswordSet"] = PasswordSet ? 1u : 0u }];
                }

                break;
            case "hp":
                if (wql.Contains("'Wake On LAN'"))
                {
                    return [new Dictionary<string, object?> { ["CurrentValue"] = Wol, ["PossibleValues"] = WolChoices }];
                }

                if (wql.Contains("S5 Maximum Power Savings"))
                {
                    return DeepSleep is null ? [] : [new Dictionary<string, object?> { ["CurrentValue"] = DeepSleep, ["PossibleValues"] = new[] { "Enable", "Disable" } }];
                }

                if (wql.Contains("Setup Password"))
                {
                    return [new Dictionary<string, object?> { ["IsSet"] = PasswordSet ? 1u : 0u }];
                }

                break;
            case "lenovo":
                if (wql.Contains("Lenovo_BiosSetting"))
                {
                    return [new Dictionary<string, object?> { ["CurrentSetting"] = "Boot Order,USB" }, new Dictionary<string, object?> { ["CurrentSetting"] = $"WakeOnLAN,{Wol};[Optional:Disable,ACOnly,Primary]" }];
                }

                if (wql.Contains("Lenovo_BiosPasswordSettings"))
                {
                    return [new Dictionary<string, object?> { ["PasswordState"] = PasswordSet ? 2 : 0 }];
                }

                break;
        }

        return [];
    }

    public IReadOnlyDictionary<string, object?> Invoke(string ns, string cls, string method, IReadOnlyDictionary<string, object?> args)
    {
        if (NoInterface)
        {
            throw new WmiUnavailableException("no namespace");
        }

        switch (vendor)
        {
            case "dell" when method == "SetAttribute":
            {
                string name = (string)args["AttributeName"]!;
                string value = (string)args["AttributeValue"]!;
                string pw = Encoding.UTF8.GetString((byte[])args["SecHandle"]!);
                Calls.Add($"{name}={value}");
                PasswordsSeen.Add(pw);
                if (PasswordSet && pw != RequiredPassword)
                {
                    return new Dictionary<string, object?> { ["Status"] = 3u };
                }

                if (name == "WakeOnLan")
                {
                    Wol = value;
                }
                else
                {
                    DeepSleep = value;
                }

                return new Dictionary<string, object?> { ["Status"] = 0u };
            }

            case "hp" when method == "SetBIOSSetting":
            {
                string name = (string)args["Name"]!;
                string value = (string)args["Value"]!;
                string raw = (string)args["Password"]!;
                string pw = raw.StartsWith("<utf-16/>", StringComparison.Ordinal) ? raw["<utf-16/>".Length..] : raw;
                Calls.Add($"{name}={value}");
                PasswordsSeen.Add(pw);
                if (PasswordSet && pw != RequiredPassword)
                {
                    return new Dictionary<string, object?> { ["Return"] = 6u };
                }

                if (name == "Wake On LAN")
                {
                    Wol = value;
                }
                else
                {
                    DeepSleep = value;
                }

                return new Dictionary<string, object?> { ["Return"] = 0u };
            }

            case "lenovo" when cls == "Lenovo_GetBiosSelections":
                return new Dictionary<string, object?> { ["Selections"] = string.Join(",", WolChoices) };
            case "lenovo" when cls == "Lenovo_SetBiosSetting":
            {
                string[] parts = ((string)args["parameter"]!).Split(',');
                Calls.Add($"{parts[0]}={parts[1]}");
                string pw = parts.Length > 2 ? parts[2] : string.Empty;
                PasswordsSeen.Add(pw);
                if (PasswordSet && pw != RequiredPassword)
                {
                    return new Dictionary<string, object?> { ["return"] = "Access Denied" };
                }

                Wol = parts[1];
                return new Dictionary<string, object?> { ["return"] = "Success" };
            }

            case "lenovo" when cls == "Lenovo_SaveBiosSettings":
                Calls.Add("save");
                return new Dictionary<string, object?> { ["return"] = "Success" };
        }

        throw new WmiUnavailableException("unexpected call " + method);
    }
}

public sealed class PowerTests : IDisposable
{
    private const string DeviceId = "0F3A9C52-1111-4222-8333-444455556666";
    private const string Password = "Secret-Admin-1";

    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-power-tests", Guid.NewGuid().ToString("N"));
    private readonly FakeNicApi _nics = new();
    private readonly FakeRegistry _registry = new();
    private readonly CapturingLogger _log = new();
    private readonly ECDiffieHellman _key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
    private FakeVendorWmi _wmi = new("Some Maker", "other");
    private bool _freeze;
    private readonly List<string> _hardened = [];

    private PowerPlatform Platform() => new()
    {
        Nics = _nics,
        Registry = _registry,
        Wmi = _wmi,
        Store = new PowerStateStore(Path.Combine(_root, "power"), d => _hardened.Add(d)),
        LoadKey = () =>
        {
            var copy = ECDiffieHellman.Create();
            copy.ImportPkcs8PrivateKey(_key.ExportPkcs8PrivateKey(), out _);
            return copy;
        },
        Clock = () => new DateTimeOffset(2026, 12, 15, 6, 0, 0, TimeSpan.Zero),
        Log = _log,
        FreezeActive = _ => Task.FromResult(_freeze),
    };

    private PowerPreparer Preparer() => new(Platform());

    private static NicAdapter Wired(string mac = "AA-BB-CC-DD-EE-01", string name = "Ethernet") =>
        new(name, "Realtek PCIe GbE Family Controller", mac, "{GUID-" + mac + "}", @"PCI\VEN_10EC&DEV_8168\4&1", true, 6, 14, true, false);

    private void WiredCard(string mac = "AA-BB-CC-DD-EE-01", bool wake = false, bool magic = false, bool realtek = true)
    {
        _nics.Adapters.Add(Wired(mac));
        _nics.Wake[mac] = wake;
        _nics.Magic[mac] = magic;
        _nics.Keywords[mac + "|*WakeOnMagicPacket"] = "0";
        if (realtek)
        {
            _nics.Keywords[mac + "|S5WakeOnLan"] = "0";
        }
    }

    private static PowerPrepareRequest Req(string mode, bool bios = false, string? sealedPw = null) =>
        new() { Mode = mode, BiosEnable = bios, BiosPasswordSealed = sealedPw };

    private static JsonElement Json(object value) => JsonSerializer.SerializeToElement(value);

    private string Seal(string password = Password, string? deviceId = null)
    {
        byte[] spki = _key.ExportSubjectPublicKeyInfo();
        return BiosSealedPassword.Seal(password, spki, "kid1", deviceId ?? DeviceId);
    }

    // ---- network card filter ----

    [Theory]
    [InlineData("Wi-Fi", "Intel(R) Wi-Fi 6 AX201 160MHz", 71, 9, @"PCI\VEN_8086&DEV_1", false)]
    [InlineData("vEthernet (Default Switch)", "Hyper-V Virtual Ethernet Adapter", 6, 14, @"ROOT\VMS_MP\0000", false)]
    [InlineData("Ethernet 2", "VMware Virtual Ethernet Adapter for VMnet8", 6, 14, @"ROOT\VMWARE\0001", false)]
    [InlineData("Ethernet 3", "TAP-Windows Adapter V9", 6, 14, @"ROOT\NET\0000", false)]
    [InlineData("Ethernet 4", "ExpressVPN TAP Adapter", 6, 14, @"PCI\FAKE", false)]
    [InlineData("Bluetooth Network Connection", "Bluetooth Device (Personal Area Network)", 6, 14, @"BTH\MS_BTHPAN\7", false)]
    [InlineData("Ethernet", "Realtek PCIe GbE Family Controller", 6, 14, @"PCI\VEN_10EC&DEV_8168\4&1", true)]
    [InlineData("Ethernet 5", "Realtek USB GbE Family Controller", 6, 14, @"USB\VID_0BDA&PID_8153\000001", true)]
    public void NicFilter_KeepsOnlyPhysicalWiredEthernet(string name, string description, int ifType, int medium, string pnp, bool expected)
    {
        var nic = new NicAdapter(name, description, "AA-BB-CC-DD-EE-FF", "{g}", pnp, true, ifType, medium, true, false);

        Assert.Equal(expected, NicFilter.IsWiredPhysical(nic));
    }

    [Fact]
    public void NicFilter_SkipsAdaptersFlaggedVirtualOrNotHardware()
    {
        Assert.False(NicFilter.IsWiredPhysical(Wired() with { Virtual = true }));
        Assert.False(NicFilter.IsWiredPhysical(Wired() with { HardwareInterface = false }));
    }

    // ---- apply / check / undo ----

    [Fact]
    public async Task Check_ReadsOnly_AndWritesNothing()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;

        var report = Json(await Preparer().RunAsync(Req("check"), DeviceId, default));

        Assert.Empty(_nics.Writes);
        Assert.Empty(_registry.Writes);
        Assert.False(File.Exists(Path.Combine(_root, "power", "prepare-state.json")));
        Assert.Equal("dms.power-readiness.v1", report.GetProperty("schema").GetString());
        Assert.Equal("on", report.GetProperty("fast_startup").GetString());
        Assert.False(report.GetProperty("changed").GetBoolean());
        Assert.False(report.GetProperty("nics")[0].GetProperty("wake_allowed").GetBoolean());
        Assert.False(report.TryGetProperty("wake_timers", out _));
        Assert.False(report.TryGetProperty("hibernate_enabled", out _));
        Assert.False(report.GetProperty("methods").TryGetProperty("timer_wake", out _));
    }

    [Fact]
    public async Task Apply_SetsEachSetting_AndReadsItBack()
    {
        WiredCard();
        _nics.Adapters.Add(Wired("AA-BB-CC-DD-EE-02") with { Name = "Wi-Fi", Description = "Intel Wi-Fi 6", InterfaceType = 71, NdisPhysicalMedium = 9 });
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;

        var report = Json(await Preparer().RunAsync(Req("apply"), DeviceId, default));

        JsonElement nic = Assert.Single(report.GetProperty("nics").EnumerateArray());
        Assert.True(nic.GetProperty("wake_allowed").GetBoolean());
        Assert.True(nic.GetProperty("magic_only").GetBoolean());
        Assert.True(nic.GetProperty("wake_magic").GetBoolean());
        Assert.True(nic.GetProperty("pending_restart").GetBoolean());
        Assert.Equal(["wake_allowed", "magic_only", "wake_magic", "s5_wake_on_lan"], nic.GetProperty("changed").EnumerateArray().Select(e => e.GetString()).ToArray());
        Assert.Equal("AA-BB-CC-DD-EE-01", nic.GetProperty("mac").GetString());
        Assert.Equal("off", report.GetProperty("fast_startup").GetString());
        Assert.Equal(0, _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"]);
        Assert.True(report.GetProperty("changed").GetBoolean());
        Assert.DoesNotContain(_nics.Writes, w => w.Contains("EE-02"));
        Assert.DoesNotContain(_nics.Writes, w => w.Contains("EnablePME")); // the card has no such keyword
    }

    [Fact]
    public async Task Apply_WithoutNicOrFastStartup_LeavesThemAlone()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;

        await Preparer().RunAsync(new PowerPrepareRequest { Mode = "apply", Nic = false, FastStartupOff = false }, DeviceId, default);

        Assert.Empty(_nics.Writes);
        Assert.Empty(_registry.Writes);
    }

    [Fact]
    public async Task Apply_RespectsGroupPolicyThatForcesFastStartupOn()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        _registry.Values[PowerPreparer.FastStartupPolicyKey + "|HiberbootEnabled"] = 1;

        var report = Json(await Preparer().RunAsync(Req("apply"), DeviceId, default));

        Assert.Equal("forced_on_by_policy", report.GetProperty("fast_startup").GetString());
        Assert.Empty(_registry.Writes);
        Assert.Equal("unknown", report.GetProperty("methods").GetProperty("wol_from_off").GetString());
    }

    [Fact]
    public async Task Apply_ReportsACardWhoseWriteFailed_WithoutFailingTheJob()
    {
        WiredCard();
        var failing = new ThrowingNics(_nics);
        var platform = Platform();
        var preparer = new PowerPreparer(new PowerPlatform { Nics = failing, Registry = _registry, Wmi = _wmi, Store = platform.Store, LoadKey = platform.LoadKey });

        var report = Json(await preparer.RunAsync(Req("apply"), DeviceId, default));

        Assert.NotEqual(JsonValueKind.Null, report.GetProperty("nics")[0].GetProperty("error").ValueKind);
    }

    private sealed class ThrowingNics(FakeNicApi inner) : INicPowerApi
    {
        public IReadOnlyList<NicAdapter> GetAdapters() => inner.GetAdapters();

        public bool? GetWakeEnable(NicAdapter nic) => inner.GetWakeEnable(nic);

        public void SetWakeEnable(NicAdapter nic, bool enable) => throw new UnauthorizedAccessException("denied");

        public bool? GetMagicOnly(NicAdapter nic) => inner.GetMagicOnly(nic);

        public void SetMagicOnly(NicAdapter nic, bool enable) => inner.SetMagicOnly(nic, enable);

        public KeywordState GetKeyword(NicAdapter nic, string keyword) => inner.GetKeyword(nic, keyword);

        public void SetKeyword(NicAdapter nic, string keyword, string value) => inner.SetKeyword(nic, keyword, value);

        public void ClearKeyword(NicAdapter nic, string keyword) => inner.ClearKeyword(nic, keyword);
    }

    [Fact]
    public async Task Undo_RestoresTheSavedValues_AndRemovesTheState()
    {
        WiredCard(realtek: true);
        _nics.Keywords["AA-BB-CC-DD-EE-01|S5WakeOnLan"] = null; // present, but never stored
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        Assert.True(File.Exists(Path.Combine(_root, "power", "prepare-state.json")));

        var report = Json(await Preparer().RunAsync(Req("undo"), DeviceId, default));

        Assert.False(_nics.Wake["AA-BB-CC-DD-EE-01"]);
        Assert.False(_nics.Magic["AA-BB-CC-DD-EE-01"]);
        Assert.Equal("0", _nics.Keywords["AA-BB-CC-DD-EE-01|*WakeOnMagicPacket"]);
        Assert.Null(_nics.Keywords["AA-BB-CC-DD-EE-01|S5WakeOnLan"]);
        Assert.Equal(1, _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"]);
        Assert.False(File.Exists(Path.Combine(_root, "power", "prepare-state.json")));
        Assert.True(report.GetProperty("changed").GetBoolean());
    }

    [Fact]
    public async Task ApplyTwice_KeepsTheFirstOriginalsForUndo()
    {
        WiredCard();
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        await Preparer().RunAsync(Req("apply"), DeviceId, default);

        await Preparer().RunAsync(Req("undo"), DeviceId, default);

        Assert.False(_nics.Wake["AA-BB-CC-DD-EE-01"]);
    }

    // ---- re-apply at agent start (frozen PCs) ----

    [Fact]
    public async Task Reapply_WritesOnlyTheDifferingValues_AndLogsTheCount()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        // A restart of a frozen PC brings back the old registry values for two of the settings.
        _nics.Keywords["AA-BB-CC-DD-EE-01|S5WakeOnLan"] = "0";
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        _nics.Writes.Clear();
        _registry.Writes.Clear();

        int count = Preparer().Reapply();

        Assert.Equal(2, count);
        Assert.Equal(["kw:AA-BB-CC-DD-EE-01:S5WakeOnLan=1"], _nics.Writes);
        Assert.Equal(["HiberbootEnabled=0"], _registry.Writes);
        Assert.Contains("re-applied 2 Wake-on-LAN value(s)", _log.Text);
        Assert.Equal(1, _log.Lines.Count(l => l.Contains("re-applied")));
    }

    [Fact]
    public async Task Reapply_WithNothingToDo_WritesNothing()
    {
        WiredCard();
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        _nics.Writes.Clear();
        _registry.Writes.Clear();

        Assert.Equal(0, Preparer().Reapply());
        Assert.Empty(_nics.Writes);
        Assert.Empty(_registry.Writes);
    }

    [Fact]
    public async Task Reapply_DoesNothingAfterUndo()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        await Preparer().RunAsync(Req("undo"), DeviceId, default);
        _nics.Writes.Clear();
        _registry.Writes.Clear();

        Assert.Equal(0, Preparer().Reapply());
        Assert.Empty(_nics.Writes);
        Assert.Empty(_registry.Writes);
    }

    [Fact]
    public void Reapply_DoesNothingWhenNeverPrepared()
    {
        WiredCard();

        Assert.Equal(0, Preparer().Reapply());
        Assert.Empty(_nics.Writes);
        Assert.Empty(_registry.Writes);
        Assert.Empty(_log.Lines);
    }

    [Fact]
    public async Task Reapply_SkipsAValueThatGroupPolicyForces()
    {
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        await Preparer().RunAsync(Req("apply"), DeviceId, default);
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 1;
        _registry.Values[PowerPreparer.FastStartupPolicyKey + "|HiberbootEnabled"] = 1; // a policy was added later
        _registry.Writes.Clear();

        Preparer().Reapply();

        Assert.Empty(_registry.Writes);
    }

    [Fact]
    public async Task Reapply_NeverTouchesTheBios()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"] };
        WiredCard();
        await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default);
        _wmi.Wol = "Disabled"; // somebody put it back
        _wmi.Calls.Clear();

        Preparer().Reapply();

        Assert.Empty(_wmi.Calls);
    }

    [Fact]
    public void PowerRuntime_ReappliesOnlyOncePerProcess_AndNeverThrows()
    {
        var runtime = new PowerRuntime(new PowerPlatform { Nics = new ThrowOnListNics(), Registry = _registry, Wmi = _wmi, Store = new PowerStateStore(Path.Combine(_root, "power"), null), LoadKey = () => null });

        runtime.Start();
        runtime.Start();

        Assert.Equal(0, runtime.ReapplyNow());
    }

    private sealed class ThrowOnListNics : INicPowerApi
    {
        public IReadOnlyList<NicAdapter> GetAdapters() => throw new InvalidOperationException("wmi down");

        public bool? GetWakeEnable(NicAdapter nic) => null;

        public void SetWakeEnable(NicAdapter nic, bool enable) { }

        public bool? GetMagicOnly(NicAdapter nic) => null;

        public void SetMagicOnly(NicAdapter nic, bool enable) { }

        public KeywordState GetKeyword(NicAdapter nic, string keyword) => new(false, null);

        public void SetKeyword(NicAdapter nic, string keyword, string value) { }

        public void ClearKeyword(NicAdapter nic, string keyword) { }
    }

    // ---- state file ----

    [Fact]
    public async Task StateFile_IsHardened_AndHoldsNoSecret()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"], PasswordSet = true };
        WiredCard();

        await Preparer().RunAsync(Req("apply", bios: true, sealedPw: Seal()), DeviceId, default);

        Assert.Contains(Path.Combine(_root, "power"), _hardened);
        string text = File.ReadAllText(Path.Combine(_root, "power", "prepare-state.json"));
        Assert.DoesNotContain(Password, text);
        Assert.Contains("\"desired\": true", text);
    }

    [Fact]
    public void ProductionState_LivesInTheAgentStateFolderThatSurvivesFreeze()
    {
        using var env = new TestEnv();

        PowerRuntime runtime = PowerRuntime.CreateDefault(env.Runtime); // constructed without touching Windows

        Assert.Equal(Path.Combine(env.Paths.AgentStateDirectory, "power", "prepare-state.json"), runtime.StateFile);
    }

    // ---- BIOS ----

    [Fact]
    public async Task Dell_EnablesWakeOnLan_AndTurnsDeepSleepOff()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", DeepSleep = "S4AndS5", WolChoices = ["Disabled", "LanOnly", "LanWlan"] };
        WiredCard();

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default));

        Assert.Equal(["WakeOnLan=LanOnly", "DeepSleepCtrl=Disabled"], _wmi.Calls);
        JsonElement bios = report.GetProperty("bios");
        Assert.Equal("dell", bios.GetProperty("vendor").GetString());
        Assert.Equal("changed", bios.GetProperty("status").GetString());
        Assert.Equal("enabled", bios.GetProperty("wol").GetString());
        Assert.True(bios.GetProperty("interface").GetBoolean());
        Assert.False(bios.GetProperty("password_set").GetBoolean());
        Assert.Equal("ready", report.GetProperty("methods").GetProperty("wol_from_off").GetString());
    }

    [Fact]
    public async Task Dell_WithoutLanOnly_TakesTheFirstValueThatIsNotDisabled()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanWlan"] };

        await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default);

        Assert.Equal(["WakeOnLan=LanWlan"], _wmi.Calls);
    }

    [Fact]
    public async Task Bios_AlreadyEnabled_ChangesNothing()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "LanOnly", DeepSleep = "Disabled", WolChoices = ["Disabled", "LanOnly"] };

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default));

        Assert.Empty(_wmi.Calls);
        Assert.Equal("enabled", report.GetProperty("bios").GetProperty("status").GetString());
    }

    [Fact]
    public async Task Bios_NotRequested_ReadsButNeverChanges()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"] };
        WiredCard();

        var report = Json(await Preparer().RunAsync(Req("apply", bios: false), DeviceId, default));

        Assert.Empty(_wmi.Calls);
        JsonElement bios = report.GetProperty("bios");
        Assert.Equal("not_requested", bios.GetProperty("status").GetString());
        Assert.Equal("disabled", bios.GetProperty("wol").GetString());
        Assert.Equal("needs_bios", report.GetProperty("methods").GetProperty("wol_from_off").GetString());
    }

    [Fact]
    public async Task Bios_WithPassword_AndNoSealedPassword_IsPasswordRequired_AndNothingIsWritten()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"], PasswordSet = true };

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default));

        Assert.Empty(_wmi.Calls);
        Assert.Equal("password_required", report.GetProperty("bios").GetProperty("status").GetString());
        Assert.True(report.GetProperty("bios").GetProperty("password_set").GetBoolean());
    }

    [Theory]
    [InlineData("dell", "Dell Inc.")]
    [InlineData("hp", "HP")]
    [InlineData("lenovo", "LENOVO")]
    public async Task Bios_WithTheSealedPassword_ChangesTheSetting_AndTheSecretNeverLeaks(string vendor, string manufacturer)
    {
        _wmi = new FakeVendorWmi(manufacturer, vendor)
        {
            Wol = vendor == "hp" ? "Disable" : vendor == "lenovo" ? "Disable" : "Disabled",
            WolChoices = vendor switch { "hp" => ["Disable", "Boot to Network", "Boot to Hard Drive"], "lenovo" => ["Disable", "ACOnly", "Primary"], _ => ["Disabled", "LanOnly"] },
            PasswordSet = true,
        };
        WiredCard();

        var result = await Preparer().RunAsync(Req("apply", bios: true, sealedPw: Seal()), DeviceId, default);
        string json = JsonSerializer.Serialize(result);

        Assert.Equal("changed", Json(result).GetProperty("bios").GetProperty("status").GetString());
        Assert.All(_wmi.PasswordsSeen, p => Assert.Equal(Password, p));
        Assert.DoesNotContain(Password, json);
        Assert.DoesNotContain(Password, _log.Text);
        Assert.DoesNotContain(Password, File.ReadAllText(Path.Combine(_root, "power", "prepare-state.json")));
        Assert.DoesNotContain("password_sealed", json);
        if (vendor == "lenovo")
        {
            Assert.Equal(["WakeOnLAN=ACOnly", "save"], _wmi.Calls);
        }

        if (vendor == "hp")
        {
            Assert.Equal(["Wake On LAN=Boot to Hard Drive"], _wmi.Calls);
        }
    }

    [Fact]
    public async Task Bios_HpAlsoTurnsS5MaximumPowerSavingsOff()
    {
        _wmi = new FakeVendorWmi("HP", "hp") { Wol = "Disable", DeepSleep = "Enable", WolChoices = ["Disable", "Boot to Network", "Boot to Hard Drive"] };

        await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default);

        Assert.Equal(["Wake On LAN=Boot to Hard Drive", "S5 Maximum Power Savings=Disable"], _wmi.Calls);
    }

    [Fact]
    public async Task Bios_WrongPassword_FailsWithAPlainMessage_NeverEchoingIt()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"], PasswordSet = true, RequiredPassword = "Another-One-9" };

        var result = await Preparer().RunAsync(Req("apply", bios: true, sealedPw: Seal()), DeviceId, default);
        JsonElement bios = Json(result).GetProperty("bios");

        Assert.Equal("failed", bios.GetProperty("status").GetString());
        Assert.Equal("The BIOS password was refused.", bios.GetProperty("message").GetString());
        Assert.DoesNotContain(Password, JsonSerializer.Serialize(result));
        Assert.DoesNotContain(Password, _log.Text);
    }

    [Fact]
    public async Task Bios_PasswordSealedForAnotherDevice_CannotBeOpened()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", WolChoices = ["Disabled", "LanOnly"], PasswordSet = true };

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true, sealedPw: Seal(deviceId: "another-device")), DeviceId, default));

        Assert.Equal("failed", report.GetProperty("bios").GetProperty("status").GetString());
        Assert.Empty(_wmi.Calls);
    }

    [Fact]
    public async Task Bios_OtherVendor_IsNotSupported_WithAnHonestMessage()
    {
        _wmi = new FakeVendorWmi("Shuttle Inc.", "other");
        WiredCard();
        _registry.Values[PowerPreparer.FastStartupKey + "|HiberbootEnabled"] = 0;

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default));

        JsonElement bios = report.GetProperty("bios");
        Assert.Equal("other", bios.GetProperty("vendor").GetString());
        Assert.Equal("not_supported", bios.GetProperty("status").GetString());
        Assert.False(bios.GetProperty("interface").GetBoolean());
        Assert.Equal("unknown", report.GetProperty("methods").GetProperty("wol_from_off").GetString()); // never "ready" without proof
    }

    [Fact]
    public async Task Bios_VendorWithoutItsWmiNamespace_IsNotSupported()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { NoInterface = true };

        var report = Json(await Preparer().RunAsync(Req("apply", bios: true), DeviceId, default));

        Assert.Equal("not_supported", report.GetProperty("bios").GetProperty("status").GetString());
    }

    [Fact]
    public async Task Bios_Undo_RestoresTheSavedValues_WithThePassword()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "Disabled", DeepSleep = "S4AndS5", WolChoices = ["Disabled", "LanOnly"], PasswordSet = true };
        WiredCard();
        await Preparer().RunAsync(Req("apply", bios: true, sealedPw: Seal()), DeviceId, default);

        var withoutPassword = Json(await Preparer().RunAsync(Req("undo"), DeviceId, default));
        Assert.Equal("password_required", withoutPassword.GetProperty("bios").GetProperty("status").GetString());
        Assert.Equal("LanOnly", _wmi.Wol);
        Assert.True(File.Exists(Path.Combine(_root, "power", "prepare-state.json"))); // the BIOS part is still to be restored

        var withPassword = Json(await Preparer().RunAsync(Req("undo", sealedPw: Seal()), DeviceId, default));

        Assert.Equal("changed", withPassword.GetProperty("bios").GetProperty("status").GetString());
        Assert.Equal("Disabled", _wmi.Wol);
        Assert.Equal("S4AndS5", _wmi.DeepSleep);
        Assert.False(File.Exists(Path.Combine(_root, "power", "prepare-state.json")));
    }

    // ---- readiness ----

    [Fact]
    public async Task WolFromOff_NoWiredCard()
    {
        _nics.Adapters.Add(Wired() with { Name = "Wi-Fi", Description = "Wi-Fi", InterfaceType = 71 });

        var report = Json(await Preparer().RunAsync(Req("check"), DeviceId, default));

        Assert.Equal("no_wired_nic", report.GetProperty("methods").GetProperty("wol_from_off").GetString());
    }

    [Fact]
    public async Task WolFromOff_IsUnknown_UntilTheCardIsFullySet()
    {
        _wmi = new FakeVendorWmi("Dell Inc.", "dell") { Wol = "LanOnly", WolChoices = ["Disabled", "LanOnly"] };
        WiredCard();

        var report = Json(await Preparer().RunAsync(Req("check"), DeviceId, default));

        Assert.Equal("unknown", report.GetProperty("methods").GetProperty("wol_from_off").GetString());
    }

    // ---- sealed password ----

    [Fact]
    public void SealedPassword_RoundTripsWithTheDeviceKey_AndRejectsOtherDevicesAndTampering()
    {
        string sealedValue = Seal();

        using (BiosPassword opened = BiosSealedPassword.Open(sealedValue, _key, DeviceId.ToLowerInvariant()))
        {
            Assert.Equal(Password, opened.AsString());
            Assert.DoesNotContain(Password, opened.ToString());
        }

        Assert.Throws<AuthenticationTagMismatchException>(() => BiosSealedPassword.Open(sealedValue, _key, "someone-else"));
        using ECDiffieHellman other = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        Assert.ThrowsAny<CryptographicException>(() => BiosSealedPassword.Open(sealedValue, other, DeviceId));
        string[] parts = sealedValue.Split('.');
        parts[4] = parts[4][..^2] + (parts[4].EndsWith("AA") ? "BB" : "AA");
        Assert.ThrowsAny<CryptographicException>(() => BiosSealedPassword.Open(string.Join('.', parts), _key, DeviceId));
        Assert.StartsWith("v1.kid1.", sealedValue);
        Assert.Equal("dms-bios-v1|kid1|abc|bios", BiosSealedPassword.Info("kid1", "ABC"));
    }

    [Fact]
    public void SealedPassword_OpensTheServersFixedVector()
    {
        // Sealed by the PHP side (backend PowerWakeReadinessTest::test_a_fixed_dms_bios_v1_vector_opens_with_the_documented_key): proves both
        // implementations of dms-bios-v1 agree byte for byte.
        const string pem = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg8jbM8MWUs3pPJAPA\nyoY25BrIkQ5ErynXqFefZP+5XGehRANCAASzrieohPil2s1ospJinBPDAa//tVPn\nNXH/rbFj80y9SpR9Pja5/TKhUTM3HO2OVEr9/QS/JP1BHdsL50M5OKA+\n-----END PRIVATE KEY-----\n";
        const string wire = "v1.00112233445566778899aabbccddeeff.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEf6Zlvu338Nwyx1hUeGD4cN67sdumFJD-O3TP0yc3pARvD6uj6ILjv2bQNBzUBLLFn1YjqX6EA1UVeLGx3o0k1w.5WkM8lP4OHrWQPnA.KCT6V47JIy2UCu2nZxYK0RXyrg.mg8aij4-BtLcXQZNNaBDew";
        using ECDiffieHellman device = ECDiffieHellman.Create();
        device.ImportFromPem(pem);

        using BiosPassword opened = BiosSealedPassword.Open(wire, device, "11111111-2222-4333-8444-555555555555");

        Assert.Equal("Bios-Test-Pa55 äö", opened.AsString());
    }

    [Fact]
    public void SealedPassword_AcceptsAJsonWrappedPassword()
    {
        byte[] spki = _key.ExportSubjectPublicKeyInfo();
        string wrapped = BiosSealedPassword.Seal("{\"password\":\"Json-Pass-2\"}", spki, "k", DeviceId);

        using BiosPassword opened = BiosSealedPassword.Open(wrapped, _key, DeviceId);

        Assert.Equal("Json-Pass-2", opened.AsString());
    }

    // ---- device key ----

    private static PowerPreparer WithKeyStore(IBackupKeyStore keys, FakeNicApi nics, FakeRegistry registry, FakeVendorWmi wmi, string root) =>
        new(new PowerPlatform { Nics = nics, Registry = registry, Wmi = wmi, Store = new PowerStateStore(Path.Combine(root, "power"), null), LoadKey = keys.LoadPrivate, EnsureKey = keys.EnsureKey });

    [Theory]
    [InlineData("check")]
    [InlineData("apply")]
    [InlineData("undo")]
    public async Task DeviceKey_IsCreatedWhenMissing_InEveryMode_AndCarriesOnlyThePublicPart(string mode)
    {
        string dir = Path.Combine(_root, "keys-" + mode);
        var keys = new FileBackupKeyStore(dir);
        Assert.Null(keys.LoadPrivate());

        var result = await WithKeyStore(keys, _nics, _registry, _wmi, _root).RunAsync(Req(mode), DeviceId, default);
        JsonElement key = Json(result).GetProperty("device_key");

        BackupKeyInfo info = keys.EnsureKey();
        Assert.Equal(info.PublicKeySpkiBase64, key.GetProperty("public_key").GetString());
        Assert.Equal(info.KeyId, key.GetProperty("key_id").GetString());
        Assert.Equal(2, key.EnumerateObject().Count());
        using ECDiffieHellman priv = keys.LoadPrivate()!;
        string privateB64 = Convert.ToBase64String(priv.ExportPkcs8PrivateKey());
        Assert.DoesNotContain(privateB64, JsonSerializer.Serialize(result));
    }

    [Fact]
    public async Task DeviceKey_ExistingKeyIsReusedUnchanged()
    {
        var keys = new FileBackupKeyStore(Path.Combine(_root, "keys-existing"));
        BackupKeyInfo before = keys.EnsureKey();
        byte[] fileBefore = File.ReadAllBytes(Path.Combine(_root, "keys-existing", "backup-key.p8"));

        var first = Json(await WithKeyStore(keys, _nics, _registry, _wmi, _root).RunAsync(Req("check"), DeviceId, default));
        var second = Json(await WithKeyStore(keys, _nics, _registry, _wmi, _root).RunAsync(Req("apply"), DeviceId, default));

        Assert.Equal(before.KeyId, first.GetProperty("device_key").GetProperty("key_id").GetString());
        Assert.Equal(before.KeyId, second.GetProperty("device_key").GetProperty("key_id").GetString());
        Assert.Equal(before.PublicKeySpkiBase64, second.GetProperty("device_key").GetProperty("public_key").GetString());
        Assert.Equal(fileBefore, File.ReadAllBytes(Path.Combine(_root, "keys-existing", "backup-key.p8")));
    }

    [Fact]
    public async Task DeviceKey_WhenTheKeyCannotBeMade_IsNullWithAnError_AndTheJobStillReports()
    {
        var platform = Platform();
        var preparer = new PowerPreparer(new PowerPlatform { Nics = _nics, Registry = _registry, Wmi = _wmi, Store = platform.Store, LoadKey = platform.LoadKey, EnsureKey = () => throw new UnauthorizedAccessException("no") });

        var report = Json(await preparer.RunAsync(Req("check"), DeviceId, default));

        Assert.Equal(JsonValueKind.Null, report.GetProperty("device_key").ValueKind);
        Assert.Contains(report.GetProperty("errors").EnumerateArray(), e => e.GetString()!.Contains("key could not"));
    }

    // ---- the job handler ----

    private static async Task<(string Status, JsonElement Result)> Run(PowerPrepareHandler handler, object payload)
    {
        (string status, _, object? result) = await handler.ExecuteAsync(Envelopes.Make("power_prepare", payload, null), default);
        return (status, JsonSerializer.SerializeToElement(result));
    }

    [Fact]
    public async Task Handler_RunsCheck_IgnoresRetiredAndUnknownFields_AndSucceeds()
    {
        WiredCard();
        var handler = new PowerPrepareHandler(Preparer());

        var run = await Run(handler, new { schema = "dms.power-prepare.v1", mode = "check", nic = true, fast_startup_off = true, wake_timers = true, extra = 5, bios = new { enable = false, password_sealed = (string?)null } });

        Assert.Equal("success", run.Status);
        Assert.Equal("check", run.Result.GetProperty("mode").GetString());
        Assert.Empty(_nics.Writes);
    }

    [Fact]
    public async Task Handler_BadMode_FailsWithInvalidRequest()
    {
        var run = await Run(new PowerPrepareHandler(Preparer()), new { mode = "explode" });

        Assert.Equal("failed", run.Status);
        Assert.Equal("invalid_request", run.Result.GetProperty("error_code").GetString());
    }

    [Fact]
    public async Task Handler_Apply_PassesTheSealedPasswordThrough_AndBoundsTheResult()
    {
        _wmi = new FakeVendorWmi("LENOVO", "lenovo") { Wol = "Disable", WolChoices = ["Disable", "ACOnly"], PasswordSet = true };
        for (int i = 1; i <= 20; i++)
        {
            WiredCard($"AA-BB-CC-DD-EE-{i:X2}");
        }

        string device = Guid.NewGuid().ToString();
        var envelope = Envelopes.Make("power_prepare", new { mode = "apply", bios = new { enable = true, password_sealed = Seal(deviceId: device) } });
        envelope.Payload["bios"] = JsonSerializer.Deserialize<Dictionary<string, object?>>(JsonSerializer.Serialize(new { enable = true, password_sealed = Seal(deviceId: envelope.DeviceId) }));
        (string status, _, object? raw) = await new PowerPrepareHandler(Preparer()).ExecuteAsync(envelope, default);
        var run = (Status: status, Result: JsonSerializer.SerializeToElement(raw));

        Assert.Equal("success", run.Status);
        Assert.Equal("changed", run.Result.GetProperty("bios").GetProperty("status").GetString());
        Assert.True(run.Result.GetProperty("nics").GetArrayLength() <= 16);
        Assert.DoesNotContain(Password, run.Result.GetRawText());
    }

    public void Dispose()
    {
        _key.Dispose();
        try
        {
            if (Directory.Exists(_root))
            {
                Directory.Delete(_root, true);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // temp folder, best effort
        }
    }
}
