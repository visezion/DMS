using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Uwf;
using Dms.Freeze.Core.Reporting;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>DPAPI is pure computation (nothing on the machine changes), so this one runs in every test run.</summary>
public class DpapiProtectorTests
{
    [Fact]
    public void The_real_dpapi_wrapper_round_trips_and_does_not_store_plaintext()
    {
        var protector = new DpapiSecretProtector();
        byte[] secret = RandomNumberGenerator.GetBytes(32);

        byte[] protectedData = protector.Protect(secret);

        Assert.NotEqual(secret, protectedData);
        Assert.False(protectedData.AsSpan().IndexOf(secret) >= 0);
        Assert.Equal(secret, protector.Unprotect(protectedData));
    }

    [Fact]
    public void Tampered_dpapi_data_does_not_unprotect()
    {
        var protector = new DpapiSecretProtector();
        byte[] protectedData = protector.Protect(RandomNumberGenerator.GetBytes(32));
        protectedData[protectedData.Length / 2] ^= 0xFF;

        Assert.Throws<CryptographicException>(() => protector.Unprotect(protectedData));
        Assert.Throws<CryptographicException>(() => protector.Unprotect(new byte[] { 1, 2, 3 }));
    }

    [Fact]
    public void Empty_and_large_secrets_work()
    {
        var protector = new DpapiSecretProtector();
        Assert.Empty(protector.Unprotect(protector.Protect(Array.Empty<byte>())));

        byte[] large = RandomNumberGenerator.GetBytes(64 * 1024);
        Assert.Equal(large, protector.Unprotect(protector.Protect(large)));
    }
}

public class SystemInfoFormattingTests
{
    [Theory]
    [InlineData("Windows 10 Pro", "19045", "Microsoft Windows 10 Pro")]
    [InlineData("Windows 10 Enterprise", "22631", "Microsoft Windows 11 Enterprise")]
    [InlineData("Windows 10 Pro", "22000", "Microsoft Windows 11 Pro")]
    [InlineData("Windows 10 IoT Enterprise LTSC 2021", "19044", "Microsoft Windows 10 IoT Enterprise LTSC 2021")]
    [InlineData("Microsoft Windows Server 2022", "20348", "Microsoft Windows Server 2022")]
    [InlineData("Windows 11 Pro", "26100", "Microsoft Windows 11 Pro")]
    public void The_os_caption_is_corrected_for_windows_11(string productName, string build, string expected) =>
        Assert.Equal(expected, WindowsSystemInfo.BuildCaption(productName, build));

    [Fact]
    public void A_missing_product_name_has_no_caption()
    {
        Assert.Null(WindowsSystemInfo.BuildCaption(null, "19045"));
        Assert.Null(WindowsSystemInfo.BuildCaption("  ", "19045"));
    }

    [Fact]
    public async Task Fast_startup_needs_both_the_setting_and_hibernation()
    {
        var registry = new FakeRegistry();
        var info = new WindowsSystemInfo(registry, new FakeProcessRunner(), new FakePlatform());

        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power", "HiberbootEnabled", 1);
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Power", "HibernateEnabled", 1);
        Assert.True((await info.GetFactsAsync(CancellationToken.None)).FastStartupEnabled);
        Assert.True((await info.GetFactsAsync(CancellationToken.None)).HibernationEnabled);

        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Power", "HibernateEnabled", 0);
        SystemFacts noHibernation = await info.GetFactsAsync(CancellationToken.None);
        Assert.False(noHibernation.FastStartupEnabled);
        Assert.False(noHibernation.HibernationEnabled);

        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power", "HiberbootEnabled", 0);
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Power", "HibernateEnabled", 1);
        Assert.False((await info.GetFactsAsync(CancellationToken.None)).FastStartupEnabled);
    }

    [Fact]
    public async Task A_group_policy_overrides_the_fast_startup_setting()
    {
        var registry = new FakeRegistry();
        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power", "HiberbootEnabled", 0);
        registry.Set(@"HKLM\SOFTWARE\Policies\Microsoft\Windows\System", "HiberbootEnabled", 1);
        var info = new WindowsSystemInfo(registry, new FakeProcessRunner(), new FakePlatform());

        Assert.True((await info.GetFactsAsync(CancellationToken.None)).FastStartupEnabled);
    }

    [Fact]
    public async Task Hibernation_falls_back_to_the_default_and_unknown_stays_unknown()
    {
        var registry = new FakeRegistry();
        var info = new WindowsSystemInfo(registry, new FakeProcessRunner(), new FakePlatform());
        SystemFacts none = await info.GetFactsAsync(CancellationToken.None);
        Assert.Null(none.HibernationEnabled);
        Assert.Null(none.FastStartupEnabled);

        registry.Set(@"HKLM\SYSTEM\CurrentControlSet\Control\Power", "HibernateEnabledDefault", 1);
        Assert.True((await info.GetFactsAsync(CancellationToken.None)).HibernationEnabled);
    }

    [Fact]
    public async Task BitLocker_status_is_parsed_from_the_cim_result_and_limited_to_the_asked_volumes()
    {
        var runner = new FakeProcessRunner();
        runner.When(FakeProcessRunner.IsPowerShell, FakeProcessRunner.PowerShellOutput(
            """{"volumes":[{"drive":"C:","status":1},{"drive":"D:","status":0},{"drive":"E:","status":2}]}"""));
        var info = new WindowsSystemInfo(new FakeRegistry(), runner, new FakePlatform());

        IReadOnlyDictionary<string, string>? result = await info.GetBitLockerAsync(["C:", "D:", "F:"], CancellationToken.None);

        Assert.Equal("on", result!["C:"]);
        Assert.Equal("off", result["D:"]);
        Assert.Equal("unknown", result["F:"]);
        Assert.False(result.ContainsKey("E:"));
    }

    [Fact]
    public async Task BitLocker_status_is_null_when_it_cannot_be_read()
    {
        var runner = new FakeProcessRunner();
        runner.When(FakeProcessRunner.IsPowerShell, FakeProcessRunner.PowerShellFatal("CimException", "Access denied"));
        var info = new WindowsSystemInfo(new FakeRegistry(), runner, new FakePlatform());

        Assert.Null(await info.GetBitLockerAsync(["C:"], CancellationToken.None));
    }

    [Fact]
    public void The_powershell_wrapper_parses_results_and_failures()
    {
        PowerShellResult ok = PowerShellRunner.Parse(FakeProcessRunner.PowerShellOutput("""{"a":1}"""));
        Assert.True(ok.Ok);
        Assert.Equal(1, ok.Json!.Value.GetProperty("a").GetInt32());

        PowerShellResult fatal = PowerShellRunner.Parse(FakeProcessRunner.PowerShellFatal("RuntimeException", "bad"));
        Assert.False(fatal.Ok);
        Assert.Equal("bad", fatal.FatalMessage);
        Assert.Contains("RuntimeException", fatal.Describe());

        PowerShellResult nothing = PowerShellRunner.Parse(new Dms.Freeze.Core.Abstractions.ProcessResult(1, "only noise", "oops"));
        Assert.False(nothing.Ok);
        Assert.Contains("no data", nothing.Describe());

        PowerShellResult timeout = PowerShellRunner.Parse(new Dms.Freeze.Core.Abstractions.ProcessResult(-1, "", "", TimedOut: true));
        Assert.True(timeout.TimedOut);
        Assert.Contains("timed out", timeout.Describe());

        PowerShellResult notStarted = PowerShellRunner.Parse(new Dms.Freeze.Core.Abstractions.ProcessResult(-1, "", "", StartError: "missing"));
        Assert.False(notStarted.Started);
        Assert.Contains("did not start", notStarted.Describe());

        PowerShellResult garbage = PowerShellRunner.Parse(new Dms.Freeze.Core.Abstractions.ProcessResult(0, "DMSFREEZE_JSON:@@@not-base64@@@", ""));
        Assert.False(garbage.Ok);
        Assert.Contains("not valid JSON", garbage.FatalMessage);
    }
}

/// <summary>
/// Read-only probes of the REAL host. Opt-in (<c>DMS_FREEZE_VM_TESTS=1</c>); none of them changes anything: they read the registry,
/// run a read-only CIM query, parse scripts without executing them and run the default read-only probe.
/// </summary>
public class RealHostReadOnlyTests
{
    private readonly Xunit.Abstractions.ITestOutputHelper _output;

    public RealHostReadOnlyTests(Xunit.Abstractions.ITestOutputHelper output) => _output = output;

    [VmFact]
    public async Task Every_script_the_engine_sends_to_powershell_is_syntactically_valid()
    {
        var scripts = new Dictionary<string, string>
        {
            ["read"] = UwfScripts.Read,
            ["feature"] = UwfScripts.FeatureState,
            ["configure_next_session"] = UwfScripts.ConfigureNextSession,
            ["file_exclusions"] = UwfScripts.FileExclusions,
            ["registry_exclusions"] = UwfScripts.RegistryExclusions,
            ["overlay"] = UwfScripts.Overlay,
            ["servicing"] = UwfScripts.Servicing,
            ["commit_file"] = UwfScripts.CommitFile,
            ["commit_registry"] = UwfScripts.CommitRegistry,
            ["safe_restart"] = UwfScripts.SafeRestart,
        };

        // Parse only (nothing is executed): the body travels in an environment variable, exactly like engine input does.
        const string checker =
            "$b = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($env:DMSFZ_BODY)); $t = $null; $e = $null; "
            + "[void][System.Management.Automation.Language.Parser]::ParseInput($b, [ref]$t, [ref]$e); "
            + "if ($e.Count -eq 0) { 'OK' } else { 'SYNTAX ERROR: ' + (($e | ForEach-Object { $_.Message }) -join '; ') }";

        foreach ((string name, string body) in scripts)
        {
            var runner = new SystemProcessRunner();
            ProcessResult result = await runner.RunAsync(
                new ProcessRequest(
                    Path.Combine(Environment.SystemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe"),
                    ["-NoProfile", "-NonInteractive", "-EncodedCommand", Convert.ToBase64String(Encoding.Unicode.GetBytes(checker))],
                    TimeSpan.FromSeconds(60))
                {
                    Environment = new Dictionary<string, string> { ["DMSFZ_BODY"] = Convert.ToBase64String(Encoding.UTF8.GetBytes(body)) },
                },
                CancellationToken.None);

            Assert.True(result.StandardOutput.Trim() == "OK",
                $"script '{name}': exit={result.ExitCode} start={result.StartError} out={result.StandardOutput} err={result.StandardError}");
        }
    }

    [VmFact]
    public async Task The_real_read_script_returns_well_formed_json_even_where_uwf_does_not_exist()
    {
        var runner = new SystemProcessRunner();
        var powerShell = new PowerShellRunner(runner, new WindowsPlatform());

        PowerShellResult result = await powerShell.RunAsync(UwfScripts.Read, null, TimeSpan.FromSeconds(60), CancellationToken.None);

        Assert.True(result.Ok, result.Describe());
        UwfReadResult parsed = UwfCimParser.Parse(result.Json!.Value, ["C:"]);
        // Either the machine has UWF (state is readable) or the classes are absent; it must never be a silent "all false" success.
        Assert.True(parsed.State.Outcome != ProbeOutcome.Ok || parsed.State.FilterCurrent is not null);
        if (parsed.State.Outcome == ProbeOutcome.Failed)
        {
            Assert.Null(parsed.State.FilterCurrent);
            Assert.Null(parsed.State.FilterNext);
        }
    }

    [VmFact]
    public async Task The_default_read_only_probe_reports_this_host_without_changing_it()
    {
        ProtectionProbe probe = ProtectionProbe.CreateDefault();

        ProtectionReport report = await probe.CollectAsync(new ProbeOptions { Timeout = TimeSpan.FromSeconds(60) });

        Assert.Equal(ReportSource.AgentProbe, report.Source);
        Assert.Equal(2, report.Providers.Count);
        Assert.NotNull(report.Compatibility.EditionId);
        Assert.NotNull(report.Compatibility.Build);
        Assert.Null(report.RequestedMode);
        string json = FreezeJson.Serialize(report);
        Assert.Contains("\"schema\":\"dms.protection-report.v1\"", json);
        _output.WriteLine(JsonSerializer.Serialize(report, FreezeJson.Indented));
    }

    [VmFact]
    public async Task Real_system_facts_are_readable()
    {
        var runner = new SystemProcessRunner();
        var info = new WindowsSystemInfo(new WindowsRegistryAccess(), runner, new WindowsPlatform());

        SystemFacts facts = await info.GetFactsAsync(CancellationToken.None);
        VolumeFacts system = info.GetVolumeFacts(new WindowsPlatform().SystemDrive);
        BootInfo boot = info.GetBootInfo();

        Assert.False(string.IsNullOrEmpty(facts.EditionId));
        Assert.Equal("x64", facts.Architecture);
        Assert.True(system.Exists);
        Assert.Equal("NTFS", system.FileSystem);
        Assert.True(boot.Uptime > TimeSpan.Zero);
        Assert.True(boot.BootTime < DateTimeOffset.UtcNow);
    }

    [VmFact]
    public void The_real_file_system_helpers_resolve_short_names_and_spot_reparse_points()
    {
        var fs = new WindowsFileSystem();

        string? resolved = fs.ResolveLongPath(@"C:\PROGRA~1");
        Assert.Equal(@"C:\Program Files", resolved, ignoreCase: true);
        Assert.False(fs.HasReparsePoint(@"C:\Windows\System32"));
        Assert.True(fs.HasReparsePoint(@"C:\Users\All Users") || !Directory.Exists(@"C:\Users\All Users"));
    }
}
