using System.Text.Json;
using Dms.Agent.Core.Classroom;
using Dms.Agent.Core.Lockdown;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.Classroom;

internal sealed class FakeRegistry : IPolicyRegistry
{
    public Dictionary<string, Dictionary<string, object>> Keys { get; } = new(StringComparer.OrdinalIgnoreCase);

    private Dictionary<string, object> Key(string k) => Keys.TryGetValue(k, out var v) ? v : Keys[k] = new Dictionary<string, object>(StringComparer.OrdinalIgnoreCase);

    public object? GetValue(string subKey, string name) => Keys.TryGetValue(subKey, out var k) && k.TryGetValue(name, out var v) ? v : null;

    public void SetDword(string subKey, string name, int value) => Key(subKey)[name] = value;

    public void SetString(string subKey, string name, string value) => Key(subKey)[name] = value;

    public void DeleteValue(string subKey, string name)
    {
        if (Keys.TryGetValue(subKey, out var k)) { k.Remove(name); }
    }

    public void DeleteSubKeyTree(string subKey) => Keys.Remove(subKey);

    public IReadOnlyDictionary<string, string> GetStringValues(string subKey)
        => Keys.TryGetValue(subKey, out var k) ? k.Where(p => p.Value is string).ToDictionary(p => p.Key, p => (string)p.Value) : new Dictionary<string, string>();
}

internal sealed class FakeHosts : IHostsFile
{
    public string Text { get; set; } = "127.0.0.1 localhost\r\n";

    public string ReadAll() => Text;

    public void WriteAll(string content) => Text = content;
}

internal sealed class FakeProcesses : IProcessCatalog
{
    public List<UserProcess> Running { get; } = [];

    public List<int> Killed { get; } = [];

    public IReadOnlyList<UserProcess> List() => Running.ToList();

    public bool Kill(int pid)
    {
        Killed.Add(pid);
        Running.RemoveAll(p => p.Pid == pid);
        return true;
    }
}

internal sealed class FakeLauncher : ILockHelperLauncher
{
    public string HelperPath => "C:\\fake\\helper.exe";

    public bool Trusted { get; set; } = true;

    public HashSet<int> Running { get; } = [];

    public int Launches { get; set; }

    public bool IsHelperTrusted(out string reason)
    {
        reason = Trusted ? string.Empty : "not installed";
        return Trusted;
    }

    public bool IsRunning(int sessionId) => Running.Contains(sessionId);

    public bool Launch(int sessionId, string lockFilePath)
    {
        Launches++;
        Running.Add(sessionId);
        return true;
    }

    public void Stop(int sessionId) => Running.Remove(sessionId);
}

internal sealed class FakeWts : IWtsApi
{
    public List<WtsSession> Sessions { get; } = [new WtsSession(2, "student1", "LAB", WtsConnectState.Active), new WtsSession(0, null, null, WtsConnectState.Disconnected)];

    public List<int> Disconnected { get; } = [];

    public IReadOnlyList<WtsSession> EnumerateSessions() => Sessions;

    public bool SendMessage(int sessionId, string title, string message, int timeoutSeconds) => true;

    public bool Logoff(int sessionId) => true;

    public bool Disconnect(int sessionId)
    {
        Disconnected.Add(sessionId);
        return true;
    }
}

public sealed class ClassroomTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-classroom-" + Guid.NewGuid().ToString("N"));
    private readonly FakeRegistry _reg = new();
    private readonly FakeHosts _hosts = new();
    private readonly FakeProcesses _procs = new();
    private readonly FakeLauncher _launcher = new();
    private readonly FakeWts _wts = new();
    private DateTimeOffset _now = new(2026, 12, 7, 9, 0, 0, TimeSpan.Zero);

    public void Dispose()
    {
        try { Directory.Delete(_dir, true); } catch (Exception) { /* ignore */ }
    }

    private ClassroomRuntime Runtime() => new(new ClassroomPaths(Path.Combine(_dir, "state"), Path.Combine(_dir, "lock")), _reg, _hosts, _procs, _launcher, _wts, () => _now, timerEnabled: false);

    private static CommandEnvelopeDto Envelope(string type, Dictionary<string, object?> payload) => new()
    {
        CommandId = Guid.NewGuid().ToString(),
        DeviceId = "d",
        Type = type,
        Payload = payload.ToDictionary(p => p.Key, p => (object?)JsonSerializer.SerializeToElement(p.Value)),
    };

    private static (string Status, int Exit, Dictionary<string, object?> Result) Run(ClassroomRuntime rt, string type, Dictionary<string, object?> payload)
    {
        var (s, e, r) = rt.Handlers.Single(h => h.JobType == type).ExecuteAsync(Envelope(type, payload), CancellationToken.None).GetAwaiter().GetResult();
        return (s, e, JsonSerializer.Deserialize<Dictionary<string, object?>>(JsonSerializer.Serialize(r))!);
    }

    private static Dictionary<string, object?> Apply(object profile, string run = "run-1", DateTimeOffset? ends = null) => new()
    {
        ["run_id"] = run, ["ends_at"] = (ends ?? new DateTimeOffset(2026, 12, 7, 11, 0, 0, TimeSpan.Zero)).ToString("O"), ["profile"] = profile,
    };

    [Fact]
    public void Allow_list_writes_browser_policies_and_revert_restores_prior_values()
    {
        _reg.SetString(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist", "1", "prior.example");
        _reg.SetDword(@"SOFTWARE\Policies\Microsoft\Edge", "PrintingEnabled", 1);
        using ClassroomRuntime rt = Runtime();

        var applied = Run(rt, "classroom_apply_profile", Apply(new { web_mode = "allow", web_domains = new[] { "Exam.Example.com", "*.school.org" }, exam_mode = true }));
        Assert.Equal("success", applied.Status);

        Assert.Equal("*", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist", "1")!);
        Assert.Equal("exam.example.com", (string)_reg.GetValue(@"SOFTWARE\Policies\Google\Chrome\URLAllowlist", "1")!);
        Assert.Equal("school.org", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLAllowlist", "2")!);
        Assert.Equal("off", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge", "DnsOverHttpsMode")!);
        Assert.Equal(0, (int)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge", "PrintingEnabled")!);
        Assert.Equal(1, (int)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices", "Deny_All")!); // exam mode implies USB block

        var reverted = Run(rt, "classroom_revert_profile", new() { ["run_id"] = "run-1" });
        Assert.Equal("success", reverted.Status);
        Assert.Equal("prior.example", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist", "1")!);
        Assert.Null(_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLAllowlist", "1"));
        Assert.Equal(1, (int)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge", "PrintingEnabled")!);
        Assert.Null(_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices", "Deny_All"));
        Assert.Null(_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge", "DnsOverHttpsMode"));
        Assert.Null(rt.Active());
    }

    [Fact]
    public void Deny_list_writes_and_removes_the_hosts_section()
    {
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { web_mode = "deny", web_domains = new[] { "games.example" } }));
        Assert.Contains("0.0.0.0 games.example", _hosts.Text);
        Assert.Contains("0.0.0.0 www.games.example", _hosts.Text);
        Assert.Contains("127.0.0.1 localhost", _hosts.Text);
        Assert.Equal("games.example", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist", "1")!);

        Run(rt, "classroom_revert_profile", new());
        Assert.Equal("127.0.0.1 localhost\r\n", _hosts.Text);
    }

    [Theory]
    [InlineData("http://evil.example/x")]
    [InlineData("evil.example\r\n127.0.0.1 bank.example")]
    [InlineData("10.0.0.1")]
    [InlineData("a b.example")]
    public void Domains_that_could_inject_into_hosts_or_policy_are_refused(string domain)
    {
        using ClassroomRuntime rt = Runtime();
        var r = Run(rt, "classroom_apply_profile", Apply(new { web_mode = "deny", web_domains = new[] { domain } }));
        Assert.Equal("failed", r.Status);
        Assert.Equal("invalid_payload", r.Result["error_code"]?.ToString());
        Assert.Equal("127.0.0.1 localhost\r\n", _hosts.Text);
        Assert.Empty(_reg.Keys);
    }

    [Fact]
    public void Kill_list_closes_blocked_and_messaging_apps_only()
    {
        _procs.Running.AddRange([
            new UserProcess(1, "notepad", 2, @"C:\Windows\notepad.exe", true),
            new UserProcess(2, "Discord", 2, @"C:\Users\s\Discord.exe", true),
            new UserProcess(3, "games", 2, @"C:\Games\games.exe", true),
        ]);
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { app_mode = "block", blocked_apps = new[] { "games.exe" }, block_messaging = true }));
        Assert.Equal(new List<int> { 2, 3 }, _procs.Killed.Order().ToList());
        Assert.Equal(2, rt.Active()!.KilledCount);
    }

    [Fact]
    public void Allow_mode_closes_visible_programs_outside_the_list_but_keeps_windows_and_listed_apps()
    {
        string windows = Environment.GetFolderPath(Environment.SpecialFolder.Windows);
        _procs.Running.AddRange([
            new UserProcess(1, "msedge", 2, @"C:\Program Files\Edge\msedge.exe", true),
            new UserProcess(2, "calc2", 2, @"C:\Users\s\calc2.exe", true),
            new UserProcess(3, "svc", 2, Path.Combine(windows, "svc.exe"), true),
            new UserProcess(4, "background", 2, @"C:\Users\s\bg.exe", false),
            new UserProcess(5, "explorer", 2, @"C:\Users\s\explorer.exe", true),
        ]);
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { app_mode = "allow", allowed_apps = new[] { "msedge" } }));
        Assert.Equal(new List<int> { 2 }, _procs.Killed);
    }

    [Fact]
    public void Tick_enforces_again_and_reverts_when_the_end_time_has_passed()
    {
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { app_mode = "block", blocked_apps = new[] { "games" }, web_mode = "deny", web_domains = new[] { "x.example" } }));
        _procs.Running.Add(new UserProcess(9, "games", 2, null, true));
        _now = _now.AddSeconds(10);
        rt.Tick();
        Assert.Contains(9, _procs.Killed);

        _now = new DateTimeOffset(2026, 12, 7, 11, 0, 1, TimeSpan.Zero); // the server never sent the revert
        rt.Tick();
        Assert.Null(rt.Active());
        Assert.DoesNotContain("0.0.0.0", _hosts.Text);
        Assert.Empty(_reg.GetStringValues(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist"));
    }

    [Fact]
    public void A_restart_resumes_an_active_profile_and_reverts_an_expired_one()
    {
        using (ClassroomRuntime first = Runtime())
        {
            Run(first, "classroom_apply_profile", Apply(new { web_mode = "deny", web_domains = new[] { "x.example" } }));
        }

        _reg.Keys.Clear(); // a protected PC discards policy on restart
        using (ClassroomRuntime second = Runtime())
        {
            second.Start();
            Assert.Equal("x.example", (string)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Edge\URLBlocklist", "1")!);
        }

        _now = _now.AddHours(5);
        using ClassroomRuntime third = Runtime();
        third.Start();
        Assert.Null(third.Active());
        Assert.DoesNotContain("0.0.0.0", _hosts.Text);
    }

    [Fact]
    public void A_late_revert_for_an_older_class_does_not_undo_the_running_class()
    {
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { usb_block = true }, "run-2"));
        var r = Run(rt, "classroom_revert_profile", new() { ["run_id"] = "run-1" });
        Assert.Equal("success", r.Status);
        Assert.NotNull(rt.Active());
        Assert.Equal(1, (int)_reg.GetValue(@"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices", "Deny_All")!);
    }

    [Fact]
    public void Lock_starts_the_helper_in_the_signed_in_session_and_the_watchdog_relaunches_it()
    {
        using ClassroomRuntime rt = Runtime();
        var r = Run(rt, "classroom_lock", new() { ["run_id"] = "r", ["message"] = "Eyes up", ["minutes"] = 20 });
        Assert.Equal("helper", r.Result["method"]?.ToString());
        Assert.True(_launcher.Running.Contains(2));
        Assert.NotNull(rt.CurrentLock());
        Assert.Contains("Eyes up", File.ReadAllText(Path.Combine(_dir, "lock", "lock.json")));

        _launcher.Running.Clear(); // the student closed it
        rt.Tick();
        Assert.True(_launcher.Running.Contains(2));

        Run(rt, "classroom_unlock", new());
        Assert.Empty(_launcher.Running);
        Assert.Null(rt.CurrentLock());
        Assert.False(File.Exists(Path.Combine(_dir, "lock", "lock.json")));
    }

    [Fact]
    public void Lock_without_a_trusted_helper_falls_back_to_the_sign_in_screen()
    {
        _launcher.Trusted = false;
        using ClassroomRuntime rt = Runtime();
        var r = Run(rt, "classroom_lock", new() { ["message"] = "x" });
        Assert.Equal("disconnect", r.Result["method"]?.ToString());
        Assert.Equal(new List<int> { 2 }, _wts.Disconnected);
        Assert.Null(rt.CurrentLock());
    }

    [Fact]
    public void An_expired_lock_is_not_enforced_and_its_file_is_removed()
    {
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_lock", new() { ["message"] = "x", ["minutes"] = 1 });
        _launcher.Running.Clear();
        _now = _now.AddMinutes(5); // CurrentLock compares with the injected clock
        rt.Tick();
        Assert.False(File.Exists(Path.Combine(_dir, "lock", "lock.json")));
    }

    [Fact]
    public void Report_lists_signed_in_users_and_state_without_screen_content()
    {
        using ClassroomRuntime rt = Runtime();
        Run(rt, "classroom_apply_profile", Apply(new { usb_block = true }));
        var r = Run(rt, "classroom_report", new());
        Assert.Equal("success", r.Status);
        Assert.Equal(true, ((JsonElement)r.Result["profile_active"]!).GetBoolean());
        JsonElement users = (JsonElement)r.Result["users"]!;
        Assert.Equal(1, users.GetArrayLength());
        Assert.Equal("student1", users[0].GetProperty("user").GetString());
        Assert.DoesNotContain(r.Result.Keys, k => k.Contains("screen") || k.Contains("key"));
    }
}
