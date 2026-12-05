using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text.Json;
using System.Text.Json.Serialization;
using Microsoft.Win32;

namespace Dms.Agent.Core.Runtime;

/// <summary>What the seal needs from Windows. Production: <see cref="WindowsMachineSealFacts"/>; tests use a fake.</summary>
public interface IMachineSealFacts
{
    /// <summary>The machine (account domain) SID; sysprep /generalize gives Windows a new one. Null when it cannot be read.</summary>
    string? MachineSid();

    /// <summary><c>HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Setup\State\ImageState</c>, or null when the value does not exist.</summary>
    string? ImageState();

    bool IsSystem();
}

/// <summary>The machine SID from the local security authority (account domain information) and setup's image state from the registry.</summary>
public sealed class WindowsMachineSealFacts : IMachineSealFacts
{
    private const uint PolicyViewLocalInformation = 0x1;
    private const int PolicyAccountDomainInformation = 5;

    public string? MachineSid()
    {
        var attributes = new LsaObjectAttributes { Length = Marshal.SizeOf<LsaObjectAttributes>() };
        if (LsaOpenPolicy(IntPtr.Zero, ref attributes, PolicyViewLocalInformation, out IntPtr policy) != 0)
        {
            return null;
        }

        try
        {
            if (LsaQueryInformationPolicy(policy, PolicyAccountDomainInformation, out IntPtr buffer) != 0)
            {
                return null;
            }

            try
            {
                PolicyAccountDomainInfo info = Marshal.PtrToStructure<PolicyAccountDomainInfo>(buffer);
                return info.DomainSid == IntPtr.Zero ? null : new SecurityIdentifier(info.DomainSid).Value;
            }
            finally
            {
                LsaFreeMemory(buffer);
            }
        }
        finally
        {
            LsaClose(policy);
        }
    }

    public string? ImageState()
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Setup\State");
        return key?.GetValue("ImageState") as string;
    }

    public bool IsSystem()
    {
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        return identity.IsSystem;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct LsaObjectAttributes
    {
        public int Length;
        public IntPtr RootDirectory;
        public IntPtr ObjectName;
        public uint Attributes;
        public IntPtr SecurityDescriptor;
        public IntPtr SecurityQualityOfService;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct LsaUnicodeString
    {
        public ushort Length;
        public ushort MaximumLength;
        public IntPtr Buffer;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct PolicyAccountDomainInfo
    {
        public LsaUnicodeString DomainName;
        public IntPtr DomainSid;
    }

    [DllImport("advapi32.dll")]
    private static extern uint LsaOpenPolicy(IntPtr systemName, ref LsaObjectAttributes objectAttributes, uint desiredAccess, out IntPtr policyHandle);

    [DllImport("advapi32.dll")]
    private static extern uint LsaQueryInformationPolicy(IntPtr policyHandle, int informationClass, out IntPtr buffer);

    [DllImport("advapi32.dll")]
    private static extern uint LsaFreeMemory(IntPtr buffer);

    [DllImport("advapi32.dll")]
    private static extern uint LsaClose(IntPtr policyHandle);
}

/// <summary>Where a sealed agent stands: not sealed, sealed and waiting (still the reference PC, or Windows setup not finished), or ready to enrol.</summary>
public sealed record SealStatus(bool Sealed, bool GateOpen, string Detail);

/// <summary>The outcome of sealing: what was removed and what (if anything) could not be.</summary>
public sealed record SealOutcome(bool Ok, string Detail, int Removed, IReadOnlyList<string> Failed);

/// <summary>
/// A sealed agent for golden images: the agent is installed in a reference PC but carries no identity, only the server address, the server
/// trust and a multi-use, group-scoped enrolment token. It does not talk to the server while it is still on the reference PC. After sysprep
/// /generalize (Windows gets a new machine SID) and once Windows setup finished, every PC made from the image creates its own keys and
/// enrols on its own; the seal is then removed and the agent is an ordinary agent.
/// <para>
/// Sealing removes everything under <c>%ProgramData%\DMS</c> except the server address and relays, the trust bundle, the pinned trust store,
/// the keyset cache, the program integrity manifest and the protection engine's folder (a keep-list, so new agent state is removed by
/// default). The device certificate and its key are SYSTEM-only, so an enrolled agent is sealed only as SYSTEM (the <c>agent_seal</c> job or
/// the DMS capture); an administrator can seal a fresh, never enrolled installation (the installer's <c>-Sealed</c>).
/// </para>
/// </summary>
public sealed class AgentSeal
{
    public const string FileName = "seal.json";
    public const string PendingFileName = "seal-pending.json";
    public const string ImageStateComplete = "IMAGE_STATE_COMPLETE";

    private static readonly HashSet<string> KeptFiles = new(StringComparer.OrdinalIgnoreCase)
    {
        "api-base-url.txt", "api-fallback-urls.txt", "trust-bundle.json", FileName, "enrollment-token.txt",
    };

    private static readonly HashSet<string> KeptDirectories = new(StringComparer.OrdinalIgnoreCase) { "Freeze", "Security" };

    private static readonly HashSet<string> KeptSecurityFiles = new(StringComparer.OrdinalIgnoreCase)
    {
        "trust-store.json", "keyset-last-good.json", "integrity-manifest.json",
    };

    /// <summary>Files that hold the identity of an enrolled agent: none of them may survive a seal.</summary>
    internal static readonly string[] IdentityFiles =
    [
        "device-id.txt", "device-request-signing.sk.b64", "device-request-signing.pk.b64", "behavior-ingest-token.txt", "device-hmac-secret.txt",
        Path.Combine("Security", "device-request-signing.sk.dpapi"), Path.Combine("Security", "behavior-ingest-token.dpapi"), Path.Combine("Security", "mtls-state.json"),
    ];

    private static readonly JsonSerializerOptions Json = new() { PropertyNamingPolicy = JsonNamingPolicy.SnakeCaseLower, WriteIndented = true };

    private readonly string _dmsDirectory;
    private readonly IMachineSealFacts _facts;
    private readonly Action<string>? _removeDeviceCertificates;
    private readonly Action<string, string?>? _setMachineVariable;

    public AgentSeal(string dmsDirectory, IMachineSealFacts facts, Action<string>? removeDeviceCertificates = null, Action<string, string?>? setMachineVariable = null)
    {
        _dmsDirectory = dmsDirectory;
        _facts = facts;
        _removeDeviceCertificates = removeDeviceCertificates;
        _setMachineVariable = setMachineVariable;
    }

    /// <summary>The production seal of this machine: real machine facts, the machine certificate store and the machine environment.</summary>
    public static AgentSeal ForMachine(AgentBootstrapConfiguration configuration) => new(
        configuration.DmsDirectory,
        new WindowsMachineSealFacts(),
        deviceId => new Pki.WindowsDeviceCertificateStore().RemoveSuperseded(deviceId, keepThumbprint: string.Empty),
        (name, value) => Environment.SetEnvironmentVariable(name, value, EnvironmentVariableTarget.Machine));

    private string SealPath => Path.Combine(_dmsDirectory, FileName);

    private string PendingPath => Path.Combine(_dmsDirectory, PendingFileName);

    private string TokenPath => Path.Combine(_dmsDirectory, "enrollment-token.txt");

    public bool PendingExists => File.Exists(PendingPath);

    public SealStatus Status()
    {
        SealRecord? record = Read();
        if (record is null)
        {
            return File.Exists(SealPath)
                ? new SealStatus(true, false, "The seal file cannot be read; run \"Dms.Agent.Service.exe seal\" again or \"unseal\".")
                : new SealStatus(false, false, "Not sealed.");
        }

        string? sid = _facts.MachineSid();
        if (sid is null)
        {
            return new SealStatus(true, false, "Sealed; the machine SID cannot be read, so the agent waits.");
        }

        if (string.Equals(sid, record.MachineSid, StringComparison.OrdinalIgnoreCase))
        {
            return new SealStatus(true, false, "Sealed on this reference PC: the agent stays silent until sysprep /generalize has run (a PC made from the image enrols on its own).");
        }

        string? state = _facts.ImageState();
        if (state is not null && !string.Equals(state, ImageStateComplete, StringComparison.OrdinalIgnoreCase))
        {
            return new SealStatus(true, false, $"Sealed; Windows setup is not finished yet ({state}).");
        }

        return new SealStatus(true, true, "Sealed image on a new PC: the agent enrols with its own identity.");
    }

    public bool IsEnrolled() => IdentityFiles.Any(f => File.Exists(Path.Combine(_dmsDirectory, f)));

    /// <summary>
    /// Seals now: closes the gate first (seal file with this machine's SID, so a running service cannot enrol meanwhile), then removes the
    /// identity and device state, then writes the token. Refused for an enrolled agent unless running as SYSTEM.
    /// </summary>
    public SealOutcome Seal(string token, string? apiBaseUrl, string source)
    {
        token = token.Trim();
        if (token.Length < 16 || token.Any(char.IsWhiteSpace))
        {
            return new SealOutcome(false, "The enrolment token is missing or malformed.", 0, []);
        }

        if (IsEnrolled() && !_facts.IsSystem())
        {
            return new SealOutcome(false, "This agent is enrolled: its certificate and keys belong to SYSTEM. Seal it from the DMS dashboard (Windows images > Sealed agent > Seal a reference PC) or uninstall and install it again with -Sealed.", 0, []);
        }

        string? sid = _facts.MachineSid();
        if (sid is null)
        {
            return new SealOutcome(false, "The machine SID cannot be read: run as administrator.", 0, []);
        }

        Directory.CreateDirectory(_dmsDirectory);
        WriteAtomically(SealPath, JsonSerializer.Serialize(new SealRecord
        {
            Version = 1,
            SealedAtUtc = DateTimeOffset.UtcNow.ToString("O"),
            MachineSid = sid,
            AgentVersion = typeof(AgentSeal).Assembly.GetName().Version?.ToString(),
            Source = source,
        }, Json));

        try
        {
            string? oldDeviceId = ReadTrimmed(Path.Combine(_dmsDirectory, "device-id.txt"));
            var failed = new List<string>();
            int removed = Wipe(failed);

            if (oldDeviceId is not null && _removeDeviceCertificates is not null)
            {
                try
                {
                    _removeDeviceCertificates(oldDeviceId);
                }
                catch (Exception ex)
                {
                    failed.Add("device certificate: " + ex.Message);
                }
            }

            foreach (string name in new[] { "DMS_DEVICE_ID", "DMS_ENROLLMENT_TOKEN" })
            {
                try
                {
                    Environment.SetEnvironmentVariable(name, null, EnvironmentVariableTarget.Process);
                    _setMachineVariable?.Invoke(name, null);
                }
                catch (Exception ex)
                {
                    failed.Add(name + ": " + ex.Message);
                }
            }

            WriteAtomically(TokenPath, token);
            if (!string.IsNullOrWhiteSpace(apiBaseUrl))
            {
                WriteAtomically(Path.Combine(_dmsDirectory, "api-base-url.txt"), apiBaseUrl.Trim());
            }

            string[] left = IdentityFiles.Where(f => File.Exists(Path.Combine(_dmsDirectory, f))).ToArray();
            if (left.Length > 0)
            {
                return new SealOutcome(false, "Sealed, but these identity files could not be removed: " + string.Join(", ", left) + ". Do not capture this PC; run the seal again as SYSTEM.", removed, failed);
            }

            return new SealOutcome(true, "Sealed: the agent has no identity and stays silent until sysprep /generalize has run. Run sysprep now and capture the image.", removed, failed);
        }
        catch (Exception ex) when (ex is not OutOfMemoryException)
        {
            // The seal file is already written (the agent stays silent), but the wipe or the token file did not complete.
            return new SealOutcome(false, "Sealing stopped unexpectedly (" + ex.GetType().Name + ": " + ex.Message + "). Do not capture this PC; run the seal again as SYSTEM.", 0, [ex.Message]);
        }
    }

    /// <summary>The <c>agent_seal</c> job: the token is kept until the job's result was sent, then <see cref="ApplyPending"/> seals.</summary>
    public void RequestPending(string token)
    {
        Directory.CreateDirectory(_dmsDirectory);
        WriteAtomically(PendingPath, JsonSerializer.Serialize(new PendingSeal { Token = token.Trim(), RequestedAtUtc = DateTimeOffset.UtcNow.ToString("O") }, Json));
    }

    public SealOutcome ApplyPending()
    {
        PendingSeal? pending;
        try
        {
            pending = JsonSerializer.Deserialize<PendingSeal>(File.ReadAllText(PendingPath), Json);
        }
        catch (Exception ex) when (ex is IOException or JsonException or UnauthorizedAccessException)
        {
            pending = null;
        }

        if (pending?.Token is not { Length: > 0 } token)
        {
            TryDelete(PendingPath); // unreadable: a retry would read the same
            return new SealOutcome(false, "The pending seal could not be read; nothing was changed.", 0, []);
        }

        SealOutcome outcome = Seal(token, null, "dashboard");
        if (outcome.Ok)
        {
            TryDelete(PendingPath); // Seal's wipe normally removed it already
            return outcome;
        }

        // Not sealed: keep the token for one retry at the next cycle (the wipe may have removed the file), then give up and remove it.
        // A half-sealed agent (seal file written) waits for the operator instead: the service does not run this again for it.
        if (pending.Attempts >= 1 || File.Exists(SealPath))
        {
            TryDelete(PendingPath);
        }
        else
        {
            try
            {
                Directory.CreateDirectory(_dmsDirectory);
                WriteAtomically(PendingPath, JsonSerializer.Serialize(new PendingSeal { Token = pending.Token, RequestedAtUtc = pending.RequestedAtUtc, Attempts = pending.Attempts + 1 }, Json));
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                // No retry then; the failure is reported to the caller.
            }
        }

        return outcome;
    }

    private string EnrolledMarkerPath => Path.Combine(_dmsDirectory, "seal-enrolled.txt");

    /// <summary>
    /// Written before the new identity of a PC made from the image is saved: it names the device id this PC created itself. If the agent
    /// stops before the seal is opened, the next start sees that the identity is its own (<see cref="OwnsIdentity"/>) and keeps it, instead of
    /// treating it as a leftover of the image (the enrolment token is already consumed then, the PC would be locked out).
    /// </summary>
    public void RecordEnrollment(string deviceId) => WriteAtomically(EnrolledMarkerPath, deviceId.Trim());

    /// <summary>True when <paramref name="deviceId"/> is the identity this PC enrolled with after the image was applied.</summary>
    public bool OwnsIdentity(string? deviceId) =>
        !string.IsNullOrWhiteSpace(deviceId) && string.Equals(ReadTrimmed(EnrolledMarkerPath), deviceId.Trim(), StringComparison.OrdinalIgnoreCase);

    /// <summary>Opens the seal for good after the first enrolment of a PC made from the image.</summary>
    public void CompleteAfterEnrollment()
    {
        TryDelete(SealPath);
        if (!File.Exists(SealPath))
        {
            TryDelete(EnrolledMarkerPath); // while the seal file is still there, the marker is what protects the new identity
        }
    }

    /// <summary>Removes the seal on the reference PC: the agent enrols with the token it holds (a new device record).</summary>
    public bool Unseal()
    {
        bool had = File.Exists(SealPath);
        TryDelete(SealPath);
        TryDelete(PendingPath);
        return had;
    }

    /// <summary>A sealed image copy that still carries identity files (it should not): they are removed before the PC enrols.</summary>
    public void RemoveLeftoverIdentity()
    {
        foreach (string file in IdentityFiles)
        {
            TryDelete(Path.Combine(_dmsDirectory, file));
        }
    }

    private int Wipe(List<string> failed)
    {
        int removed = 0;
        if (!Directory.Exists(_dmsDirectory))
        {
            return 0;
        }

        foreach (string path in Directory.EnumerateFileSystemEntries(_dmsDirectory))
        {
            string name = Path.GetFileName(path);
            bool isDirectory = Directory.Exists(path);
            if ((!isDirectory && KeptFiles.Contains(name)) || (isDirectory && KeptDirectories.Contains(name)))
            {
                continue;
            }

            removed += Remove(path, isDirectory, failed);
        }

        string security = Path.Combine(_dmsDirectory, "Security");
        if (Directory.Exists(security))
        {
            foreach (string path in Directory.EnumerateFileSystemEntries(security))
            {
                bool isDirectory = Directory.Exists(path);
                if (!isDirectory && KeptSecurityFiles.Contains(Path.GetFileName(path)))
                {
                    continue;
                }

                removed += Remove(path, isDirectory, failed);
            }
        }

        return removed;
    }

    private static int Remove(string path, bool isDirectory, List<string> failed)
    {
        try
        {
            if (isDirectory)
            {
                // A junction or link is removed as a link, never followed.
                if ((File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0)
                {
                    Directory.Delete(path, recursive: false);
                }
                else
                {
                    Directory.Delete(path, recursive: true);
                }
            }
            else
            {
                File.SetAttributes(path, FileAttributes.Normal);
                File.Delete(path);
            }

            return 1;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            failed.Add(path + ": " + ex.Message);
            return 0;
        }
    }

    private SealRecord? Read()
    {
        try
        {
            return File.Exists(SealPath) ? JsonSerializer.Deserialize<SealRecord>(File.ReadAllText(SealPath), Json) is { MachineSid.Length: > 0 } r ? r : null : null;
        }
        catch (Exception ex) when (ex is IOException or JsonException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    private static string? ReadTrimmed(string path)
    {
        try
        {
            return File.Exists(path) && File.ReadAllText(path).Trim() is { Length: > 0 } value ? value : null;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    private static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.SetAttributes(path, FileAttributes.Normal);
                File.Delete(path);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Reported by the status (the file is still there).
        }
    }

    private static void WriteAtomically(string path, string contents)
    {
        string temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        File.WriteAllText(temp, contents);
        File.Move(temp, path, overwrite: true);
    }

    private sealed class SealRecord
    {
        public int Version { get; init; }

        public string SealedAtUtc { get; init; } = string.Empty;

        public string MachineSid { get; init; } = string.Empty;

        public string? AgentVersion { get; init; }

        public string Source { get; init; } = string.Empty;
    }

    private sealed class PendingSeal
    {
        public string Token { get; init; } = string.Empty;

        public string RequestedAtUtc { get; init; } = string.Empty;

        public int Attempts { get; init; }
    }
}

/// <summary>A sealed agent refused to enrol (still on the reference PC, or Windows setup not finished).</summary>
public sealed class AgentSealedException(string message) : InvalidOperationException(message);

/// <summary>
/// <c>Dms.Agent.Service.exe seal --token-file &lt;file&gt; [--api-base-url &lt;url&gt;]</c>, <c>unseal</c> and <c>seal-status</c>. Output is JSON; the
/// token is never printed. Exit codes: 0 done, 1 refused or failed, 2 usage.
/// </summary>
public static class AgentSealCli
{
    public static int TryRun(string[] args, TextWriter output, Func<AgentSeal>? factory = null)
    {
        if (args.Length == 0)
        {
            return int.MinValue;
        }

        string verb = args[0].Trim().ToLowerInvariant();
        if (verb is not ("seal" or "unseal" or "seal-status"))
        {
            return int.MinValue;
        }

        AgentSeal seal = (factory ?? (() => AgentSeal.ForMachine(AgentBootstrapConfiguration.Load())))();
        switch (verb)
        {
            case "seal-status":
                SealStatus status = seal.Status();
                Write(output, new { sealed_agent = status.Sealed, will_enrol = status.GateOpen, enrolled = seal.IsEnrolled(), detail = status.Detail });
                return 0;
            case "unseal":
                bool had = seal.Unseal();
                Write(output, new { unsealed = had, detail = had ? "The seal was removed: the agent enrols with the token it holds (as a new device record)." : "The agent was not sealed." });
                return 0;
        }

        string? tokenFile = Option(args, "--token-file");
        string? token = Option(args, "--token");
        if (tokenFile is not null)
        {
            try
            {
                token = File.ReadAllText(tokenFile).Trim();
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                Write(output, new { @sealed = false, detail = "The token file cannot be read: " + ex.Message });
                return 2;
            }
        }

        if (string.IsNullOrWhiteSpace(token))
        {
            Write(output, new { @sealed = false, detail = "Usage: seal --token-file <file> [--api-base-url <url>] (the image enrolment token from Windows images > Sealed agent)." });
            return 2;
        }

        SealOutcome outcome = seal.Seal(token, Option(args, "--api-base-url"), "command_line");
        Write(output, new { @sealed = outcome.Ok, detail = outcome.Detail, removed = outcome.Removed, not_removed = outcome.Failed });
        return outcome.Ok ? 0 : 1;
    }

    private static string? Option(string[] args, string name)
    {
        for (int i = 1; i < args.Length - 1; i++)
        {
            if (string.Equals(args[i], name, StringComparison.OrdinalIgnoreCase))
            {
                return args[i + 1];
            }
        }

        return null;
    }

    private static void Write(TextWriter output, object value) => output.WriteLine(JsonSerializer.Serialize(value, new JsonSerializerOptions { WriteIndented = true }));
}
