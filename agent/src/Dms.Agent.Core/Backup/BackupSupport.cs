using System.Diagnostics;
using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Backup;

/// <summary>This computer's key pair for receiving sealed backup credentials. The private half never leaves the PC.</summary>
public sealed record BackupKeyInfo(string PublicKeySpkiBase64, string KeyId);

public interface IBackupKeyStore
{
    /// <summary>Returns the public key, creating the key pair on first use.</summary>
    BackupKeyInfo EnsureKey();

    /// <summary>The private key, or null when none was created yet.</summary>
    ECDiffieHellman? LoadPrivate();
}

/// <summary>
/// Key pair kept as a PKCS#8 file in the agent's state directory, which the agent restricts to SYSTEM and Administrators (the same place and the same
/// protection as the other agent secrets such as the request-signing key). It protects repository credentials in transit and in the server database;
/// anyone who is already SYSTEM on this PC can of course read what the backup itself can read.
/// </summary>
public sealed class FileBackupKeyStore(string directory, Action<string>? harden = null) : IBackupKeyStore
{
    private readonly object _gate = new();

    private string KeyPath => Path.Combine(directory, "backup-key.p8");

    public BackupKeyInfo EnsureKey()
    {
        lock (_gate)
        {
            if (!File.Exists(KeyPath))
            {
                Directory.CreateDirectory(directory);
                harden?.Invoke(directory);
                using ECDiffieHellman created = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
                string temp = KeyPath + ".tmp";
                File.WriteAllBytes(temp, created.ExportPkcs8PrivateKey());
                File.Move(temp, KeyPath, overwrite: true);
            }

            using ECDiffieHellman key = LoadPrivate()!;
            byte[] spki = key.ExportSubjectPublicKeyInfo();

            return new BackupKeyInfo(Convert.ToBase64String(spki), Convert.ToHexString(SHA256.HashData(spki)).ToLowerInvariant()[..16]);
        }
    }

    public ECDiffieHellman? LoadPrivate()
    {
        lock (_gate)
        {
            if (!File.Exists(KeyPath))
            {
                return null;
            }

            ECDiffieHellman key = ECDiffieHellman.Create();
            key.ImportPkcs8PrivateKey(File.ReadAllBytes(KeyPath), out _);

            return key;
        }
    }
}

public sealed record ResticResult(int ExitCode, string StdOut, string StdErr);

/// <summary>The only way the handler starts restic. Tests substitute a fake: restic is never run by the test suite.</summary>
public interface IResticRunner
{
    Task<ResticResult> RunAsync(string executable, IReadOnlyList<string> arguments, IReadOnlyDictionary<string, string> environment, CancellationToken cancellationToken);
}

/// <summary>Starts restic directly (no shell, arguments as a list, credentials in the environment of that one process only).</summary>
public sealed class ProcessResticRunner : IResticRunner
{
    public async Task<ResticResult> RunAsync(string executable, IReadOnlyList<string> arguments, IReadOnlyDictionary<string, string> environment, CancellationToken cancellationToken)
    {
        var info = new ProcessStartInfo(executable)
        {
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            RedirectStandardInput = true,
            UseShellExecute = false,
            CreateNoWindow = true,
        };
        foreach (string a in arguments)
        {
            info.ArgumentList.Add(a);
        }

        foreach ((string k, string v) in environment)
        {
            info.Environment[k] = v;
        }

        using var process = Process.Start(info) ?? throw new InvalidOperationException("restic could not be started.");
        process.StandardInput.Close();
        using CancellationTokenRegistration kill = cancellationToken.Register(() =>
        {
            try
            {
                process.Kill(entireProcessTree: true);
            }
            catch (Exception)
            {
                // already gone
            }
        });
        Task<string> stdout = process.StandardOutput.ReadToEndAsync(CancellationToken.None);
        Task<string> stderr = process.StandardError.ReadToEndAsync(CancellationToken.None);
        await process.WaitForExitAsync(CancellationToken.None).ConfigureAwait(false);

        return new ResticResult(process.ExitCode, await stdout.ConfigureAwait(false), await stderr.ConfigureAwait(false));
    }
}

/// <summary>
/// Which folders the agent will read for a backup or write to for a restore. User data only: Windows, Program Files, DMS's own folders and whole drives are refused here
/// on the PC as well, whatever the server asked (the server checks the same rules; the agent does not rely on it).
/// </summary>
public static class BackupPathGuard
{
    private static readonly string[] Denied =
    [
        @"c:\windows", @"c:\program files", @"c:\program files (x86)", @"c:\programdata\dms", @"c:\$recycle.bin",
        @"c:\system volume information", @"c:\dmsrecovery", @"c:\dmsnative",
    ];

    /// <returns>null when the folder is acceptable, otherwise the reason.</returns>
    public static string? Problem(string? path)
    {
        if (string.IsNullOrWhiteSpace(path))
        {
            return "empty path";
        }

        string p = path.Trim().Replace('/', '\\');
        if (p.Length < 4 || !char.IsAsciiLetter(p[0]) || p[1] != ':' || p[2] != '\\')
        {
            return "must be an absolute path on a drive (for example D:\\Data)";
        }

        if (p.Contains("..", StringComparison.Ordinal) || p.IndexOfAny(['*', '?', '"', '<', '>', '|', '\0']) >= 0)
        {
            return "contains characters that are not allowed";
        }

        string n = p.TrimEnd('\\').ToLowerInvariant();
        foreach (string deny in Denied)
        {
            if (n == deny || n.StartsWith(deny + "\\", StringComparison.Ordinal))
            {
                return "is a system or DMS folder";
            }
        }

        return null;
    }
}

internal static class Scrubber
{
    public static string Scrub(string text, IEnumerable<string> secrets)
    {
        foreach (string s in secrets)
        {
            if (!string.IsNullOrEmpty(s) && s.Length >= 4)
            {
                text = text.Replace(s, "[hidden]", StringComparison.Ordinal);
            }
        }

        return text.Length > 600 ? text[..600] : text;
    }
}
