using System.Text.Json;
using Dms.Agent.Core.Lockdown;

namespace Dms.Agent.Tests.Lockdown;

/// <summary>A minimal policy with the structure of the inbox samples (EKUs, Signers, both signing scenarios, Settings).</summary>
internal static class SampleXml
{
    public const string AllowMicrosoft = """
<?xml version="1.0" encoding="utf-8"?>
<SiPolicy xmlns="urn:schemas-microsoft-com:sipolicy">
  <VersionEx>10.0.1.0</VersionEx>
  <PolicyID>{A244370E-44C9-4C06-B551-F6016E563076}</PolicyID>
  <BasePolicyID>{A244370E-44C9-4C06-B551-F6016E563076}</BasePolicyID>
  <PlatformID>{2E07F7E4-194C-4D20-B7C9-6F44A6C5A234}</PlatformID>
  <Rules>
    <Rule><Option>Enabled:Unsigned System Integrity Policy</Option></Rule>
    <Rule><Option>Enabled:Audit Mode</Option></Rule>
    <Rule><Option>Enabled:UMCI</Option></Rule>
    <Rule><Option>Enabled:Inherit Default Policy</Option></Rule>
  </Rules>
  <EKUs>
    <EKU ID="ID_EKU_STORE" Value="010a2b0601040182374c0301" />
  </EKUs>
  <Signers>
    <Signer ID="ID_SIGNER_MS" Name="MS"><CertRoot Type="Wellknown" Value="06" /></Signer>
  </Signers>
  <SigningScenarios>
    <SigningScenario Value="131" ID="ID_SIGNINGSCENARIO_KMCI" FriendlyName="Kernel">
      <ProductSigners><AllowedSigners><AllowedSigner SignerId="ID_SIGNER_MS" /></AllowedSigners></ProductSigners>
    </SigningScenario>
    <SigningScenario Value="12" ID="ID_SIGNINGSCENARIO_UMCI" FriendlyName="User">
      <ProductSigners><AllowedSigners><AllowedSigner SignerId="ID_SIGNER_MS" /></AllowedSigners></ProductSigners>
    </SigningScenario>
  </SigningScenarios>
  <UpdatePolicySigners />
  <Settings>
    <Setting Provider="PolicyInfo" Key="Information" ValueName="Name"><Value><String>Sample</String></Value></Setting>
    <Setting Provider="PolicyInfo" Key="Information" ValueName="Id"><Value><String>041317</String></Value></Setting>
  </Settings>
</SiPolicy>
""";

    public const string AllowAll = """
<?xml version="1.0" encoding="utf-8"?>
<SiPolicy xmlns="urn:schemas-microsoft-com:sipolicy">
  <VersionEx>10.0.0.0</VersionEx>
  <PolicyID>{A244370E-44C9-4C06-B551-F6016E563076}</PolicyID>
  <BasePolicyID>{A244370E-44C9-4C06-B551-F6016E563076}</BasePolicyID>
  <PlatformID>{2E07F7E4-194C-4D20-B7C9-6F44A6C5A234}</PlatformID>
  <Rules><Rule><Option>Enabled:Unsigned System Integrity Policy</Option></Rule></Rules>
  <EKUs /><FileRules /><Signers /><SigningScenarios />
  <UpdatePolicySigners />
</SiPolicy>
""";
}

internal sealed class FakeExecutor : IProcessExecutor
{
    public List<(string File, string Args)> Calls { get; } = [];
    public Func<string, string, (int, string, string)> Handler { get; set; } = (_, _) => (0, string.Empty, string.Empty);

    public Task<(int ExitCode, string StdOut, string StdErr)> RunAsync(string fileName, string arguments, CancellationToken cancellationToken)
    {
        Calls.Add((fileName, arguments));
        return Task.FromResult(Handler(fileName, arguments));
    }

    public IEnumerable<string> CiToolCalls => Calls.Where(c => c.File.EndsWith("CiTool.exe", StringComparison.OrdinalIgnoreCase)).Select(c => c.Args);
}

internal sealed class FakeOs(int build, string edition = "Professional") : IAppControlOsInfo
{
    public int BuildNumber { get; set; } = build;
    public string EditionId { get; set; } = edition;
    public string DisplayVersion => "test";
    public bool? SecureBootEnabled => true;
}

internal sealed class FakeCompiler : IPolicyCompiler
{
    public bool Fail { get; set; }
    public string FailMessage { get; set; } = "compile_failed: boom";
    public Dictionary<string, string> LastXmlByCip { get; } = new(StringComparer.OrdinalIgnoreCase);

    public Task<(bool Ok, string Message)> CompileAsync(string xmlPath, string cipPath, CancellationToken cancellationToken)
    {
        if (Fail)
        {
            return Task.FromResult((false, FailMessage));
        }

        string xml = File.ReadAllText(xmlPath);
        File.WriteAllText(cipPath, xml);
        LastXmlByCip[Path.GetFileName(cipPath)] = xml;
        return Task.FromResult((true, "compiled"));
    }
}

internal sealed class FakeEvents : ICodeIntegrityEventSource
{
    public List<CodeIntegrityEvent> Events { get; } = [];
    public bool Throw { get; set; }

    public (IReadOnlyList<CodeIntegrityEvent> Events, bool Truncated) Read(DateTimeOffset sinceUtc, int maxEvents)
    {
        if (Throw)
        {
            throw new InvalidOperationException("log unreadable");
        }

        return (Events.Where(e => e.TimeUtc >= sinceUtc).Take(maxEvents).ToList(), false);
    }

    public static CodeIntegrityEvent Block(int id, string file, string? sha = null, string policy = "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01", DateTimeOffset? at = null, string process = @"C:\Windows\explorer.exe")
        => new(id, at ?? DateTimeOffset.UtcNow, new Dictionary<string, string>
        {
            ["File Name"] = file,
            ["Process Name"] = process,
            ["SHA256 Hash"] = sha ?? string.Empty,
            ["PolicyGUID"] = "{" + policy + "}",
        });
}

/// <summary>A temp machine layout: Windows folder with the sample policies, System32, Program Files, state folder.</summary>
internal sealed class LockdownLab : IDisposable
{
    public LockdownLab(int build = 22631, string edition = "Professional")
    {
        Root = Path.Combine(Path.GetTempPath(), "dms-lockdown-" + Guid.NewGuid().ToString("N"));
        string windows = Path.Combine(Root, "Windows");
        string examples = Path.Combine(windows, "schemas", "CodeIntegrity", "ExamplePolicies");
        Directory.CreateDirectory(examples);
        File.WriteAllText(Path.Combine(examples, "AllowMicrosoft.xml"), SampleXml.AllowMicrosoft);
        File.WriteAllText(Path.Combine(examples, "DefaultWindows_Audit.xml"), SampleXml.AllowMicrosoft);
        File.WriteAllText(Path.Combine(examples, "AllowAll.xml"), SampleXml.AllowAll);
        Paths = new AppControlPaths(windows, Path.Combine(windows, "System32"), Path.Combine(Root, "Program Files"), Path.Combine(Root, "state"), Path.Combine(Root, "state", "work"));
        Directory.CreateDirectory(Paths.SystemDirectory);
        Os = new FakeOs(build, edition);
        Store = new AppControlStateStore(Paths.StateDirectory);
        Clock = new DateTimeOffset(2026, 12, 1, 8, 0, 0, TimeSpan.Zero);
        BootTime = Clock.AddDays(-30);
        Rule = new AppControlRule(Executor, Os, Compiler, Events, Paths, Store, () => Clock, () => BootTime, (k, d) => SecurityEvents.Add((k, d)));
    }

    public string Root { get; }
    public AppControlPaths Paths { get; }
    public FakeExecutor Executor { get; } = new();
    public FakeOs Os { get; }
    public FakeCompiler Compiler { get; } = new();
    public FakeEvents Events { get; } = new();
    public AppControlStateStore Store { get; }
    public AppControlRule Rule { get; }
    public DateTimeOffset Clock { get; set; }
    public DateTimeOffset BootTime { get; set; }
    public List<(string Kind, string Detail)> SecurityEvents { get; } = [];

    /// <summary>When true, <c>CiTool --list-policies</c> answers with the policies placed so far (simulating Windows 11 22H2+).</summary>
    public void SimulateCiTool()
    {
        var placed = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        Executor.Handler = (file, args) =>
        {
            if (file.EndsWith("CiTool.exe", StringComparison.OrdinalIgnoreCase))
            {
                // Real CiTool ends with "Press Enter to Continue" and waits on stdin unless --json is given (seen on the lab VM, build 26300).
                if (args.StartsWith("--update-policy", StringComparison.Ordinal) || args.StartsWith("--remove-policy", StringComparison.Ordinal))
                {
                    if (!args.EndsWith(" --json", StringComparison.Ordinal))
                    {
                        return (1, string.Empty, "test fake: CiTool policy changes must pass --json (it would wait for Enter otherwise)");
                    }

                    args = args[..^" --json".Length];
                }

                if (args.StartsWith("--update-policy", StringComparison.Ordinal))
                {
                    string path = args["--update-policy ".Length..].Trim('"');
                    string id = Path.GetFileNameWithoutExtension(path).Trim('{', '}').ToLowerInvariant();
                    placed[id] = File.ReadAllText(path);
                    return (0, "ok", string.Empty);
                }

                if (args.StartsWith("--remove-policy", StringComparison.Ordinal))
                {
                    placed.Remove(args["--remove-policy ".Length..].Trim('{', '}').ToLowerInvariant());
                    return (0, "ok", string.Empty);
                }

                if (args.StartsWith("--list-policies -json", StringComparison.Ordinal))
                {
                    var items = placed.Keys.Select(k => new { PolicyID = k, BasePolicyID = k, FriendlyName = "DMS", Version = "1", IsSystemPolicy = false, IsEnforced = "True", IsAuthorized = "True", IsOnDisk = "False" });
                    return (0, JsonSerializer.Serialize(new { Policies = items }), string.Empty);
                }
            }

            return (0, string.Empty, string.Empty);
        };
    }

    public static JsonElement Config(object value)
    {
        using JsonDocument doc = JsonDocument.Parse(JsonSerializer.Serialize(value));
        return doc.RootElement.Clone();
    }

    public void Dispose()
    {
        try
        {
            Directory.Delete(Root, true);
        }
        catch (IOException)
        {
        }
    }
}

internal sealed class FakeRegistry : IPolicyRegistry
{
    public Dictionary<(string Key, string Name), object> Values { get; } = [];

    public object? GetValue(string subKey, string name) => Values.GetValueOrDefault((subKey.ToLowerInvariant(), name));
    public void SetDword(string subKey, string name, int value) => Values[(subKey.ToLowerInvariant(), name)] = value;
    public void SetString(string subKey, string name, string value) => Values[(subKey.ToLowerInvariant(), name)] = value;
    public void DeleteValue(string subKey, string name) => Values.Remove((subKey.ToLowerInvariant(), name));
    public void DeleteSubKeyTree(string subKey)
    {
        string prefix = subKey.ToLowerInvariant();
        foreach (var key in Values.Keys.Where(k => k.Key == prefix || k.Key.StartsWith(prefix + "\\", StringComparison.Ordinal)).ToList())
        {
            Values.Remove(key);
        }
    }

    public IReadOnlyDictionary<string, string> GetStringValues(string subKey)
        => Values.Where(v => v.Key.Key == subKey.ToLowerInvariant() && v.Value is string).ToDictionary(v => v.Key.Name, v => (string)v.Value);
}
