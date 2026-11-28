using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Platform;

/// <summary>Host facts and the <c>%NAME%</c> variables exclusion paths may use.</summary>
public sealed class WindowsPlatform : IPlatform
{
    public bool IsWindows => OperatingSystem.IsWindows();

    public string WindowsDirectory { get; } = ResolveWindowsDirectory();

    public string SystemDirectory => Environment.SystemDirectory;

    public string SystemDrive
    {
        get
        {
            string root = Path.GetPathRoot(WindowsDirectory) ?? "C:\\";
            return root.TrimEnd('\\');
        }
    }

    public string ProgramDataDirectory { get; } = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);

    public string? GetKnownVariable(string name) => name.ToUpperInvariant() switch
    {
        "SYSTEMROOT" or "WINDIR" => WindowsDirectory,
        "SYSTEMDRIVE" => SystemDrive,
        "PROGRAMDATA" or "ALLUSERSPROFILE" => ProgramDataDirectory,
        "PROGRAMFILES" => Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
        "PROGRAMFILES(X86)" => Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86),
        "COMMONPROGRAMFILES" => Environment.GetFolderPath(Environment.SpecialFolder.CommonProgramFiles),
        "PUBLIC" => Path.Combine(SystemDrive + "\\", "Users", "Public"),
        _ => null,
    };

    private static string ResolveWindowsDirectory()
    {
        string? fromEnvironment = Environment.GetEnvironmentVariable("SystemRoot");
        if (!string.IsNullOrWhiteSpace(fromEnvironment))
        {
            return fromEnvironment.TrimEnd('\\');
        }

        return Path.GetDirectoryName(Environment.SystemDirectory) ?? @"C:\Windows";
    }
}

/// <summary>Real file system facts (existence, creation, short-name resolution, reparse points).</summary>
public sealed class WindowsFileSystem : IFileSystem
{
    public bool FileExists(string path) => File.Exists(path);

    public bool DirectoryExists(string path) => Directory.Exists(path);

    public void CreateDirectory(string path) => Directory.CreateDirectory(path);

    public string? ResolveLongPath(string path)
    {
        if (!OperatingSystem.IsWindows() || string.IsNullOrWhiteSpace(path))
        {
            return null;
        }

        // Resolve the longest existing prefix, then re-append the remainder untouched.
        string current = path;
        var remainder = new Stack<string>();
        while (!string.IsNullOrEmpty(current) && !File.Exists(current) && !Directory.Exists(current))
        {
            string? parent = Path.GetDirectoryName(current);
            string leaf = Path.GetFileName(current);
            if (string.IsNullOrEmpty(parent) || string.IsNullOrEmpty(leaf))
            {
                return null;
            }

            remainder.Push(leaf);
            current = parent;
        }

        if (string.IsNullOrEmpty(current))
        {
            return null;
        }

        var buffer = new StringBuilder(1024);
        uint length = NativeMethods.GetLongPathNameW(current, buffer, (uint)buffer.Capacity);
        if (length == 0)
        {
            return null;
        }

        if (length > buffer.Capacity)
        {
            buffer.EnsureCapacity((int)length + 1);
            length = NativeMethods.GetLongPathNameW(current, buffer, (uint)buffer.Capacity);
            if (length == 0)
            {
                return null;
            }
        }

        string resolved = buffer.ToString();
        while (remainder.Count > 0)
        {
            resolved = Path.Combine(resolved, remainder.Pop());
        }

        return resolved;
    }

    public bool HasReparsePoint(string path)
    {
        try
        {
            string? current = path;
            while (!string.IsNullOrEmpty(current))
            {
                if (File.Exists(current) || Directory.Exists(current))
                {
                    if ((File.GetAttributes(current) & FileAttributes.ReparsePoint) != 0)
                    {
                        return true;
                    }
                }

                current = Path.GetDirectoryName(current);
            }

            return false;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Cannot prove the path is free of reparse points: treat as unsafe.
            return true;
        }
    }
}

/// <summary>DPAPI (LocalMachine scope) protection for the recovery secret.</summary>
public sealed class DpapiSecretProtector : ISecretProtector
{
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("dmsfz-secret-v1");

    public byte[] Protect(byte[] plaintext) => Transform(plaintext, protect: true);

    public byte[] Unprotect(byte[] protectedData) => Transform(protectedData, protect: false);

    private static byte[] Transform(byte[] input, bool protect)
    {
        if (!OperatingSystem.IsWindows())
        {
            throw new PlatformNotSupportedException("DPAPI is only available on Windows.");
        }

        IntPtr inputPtr = IntPtr.Zero;
        IntPtr entropyPtr = IntPtr.Zero;
        var output = default(NativeMethods.DataBlob);
        try
        {
            inputPtr = System.Runtime.InteropServices.Marshal.AllocHGlobal(Math.Max(1, input.Length));
            System.Runtime.InteropServices.Marshal.Copy(input, 0, inputPtr, input.Length);
            entropyPtr = System.Runtime.InteropServices.Marshal.AllocHGlobal(Entropy.Length);
            System.Runtime.InteropServices.Marshal.Copy(Entropy, 0, entropyPtr, Entropy.Length);

            var inBlob = new NativeMethods.DataBlob { cbData = input.Length, pbData = inputPtr };
            var entropyBlob = new NativeMethods.DataBlob { cbData = Entropy.Length, pbData = entropyPtr };

            bool ok = protect
                ? NativeMethods.CryptProtectData(ref inBlob, "dms-freeze", ref entropyBlob, IntPtr.Zero, IntPtr.Zero,
                    NativeMethods.CryptProtectLocalMachine | NativeMethods.CryptProtectUiForbidden, out output)
                : NativeMethods.CryptUnprotectData(ref inBlob, IntPtr.Zero, ref entropyBlob, IntPtr.Zero, IntPtr.Zero,
                    NativeMethods.CryptProtectLocalMachine | NativeMethods.CryptProtectUiForbidden, out output);
            if (!ok)
            {
                int error = System.Runtime.InteropServices.Marshal.GetLastWin32Error();
                throw new CryptographicException($"DPAPI {(protect ? "protect" : "unprotect")} failed (Win32 error {error}).");
            }

            byte[] result = new byte[output.cbData];
            System.Runtime.InteropServices.Marshal.Copy(output.pbData, result, 0, output.cbData);
            return result;
        }
        finally
        {
            if (output.pbData != IntPtr.Zero)
            {
                NativeMethods.LocalFree(output.pbData);
            }

            if (inputPtr != IntPtr.Zero)
            {
                // Best effort wipe of the plaintext copy.
                byte[] zeros = new byte[Math.Max(1, input.Length)];
                System.Runtime.InteropServices.Marshal.Copy(zeros, 0, inputPtr, zeros.Length);
                System.Runtime.InteropServices.Marshal.FreeHGlobal(inputPtr);
            }

            if (entropyPtr != IntPtr.Zero)
            {
                System.Runtime.InteropServices.Marshal.FreeHGlobal(entropyPtr);
            }
        }
    }
}

/// <summary>Applies an ACL that grants full control to SYSTEM and Administrators only (inheritance removed).</summary>
public sealed class WindowsFileSecurity : IFileSecurity
{
    public void RestrictToSystemAndAdministrators(string path, bool isDirectory)
    {
        if (!OperatingSystem.IsWindows())
        {
            return;
        }

        var system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        var administrators = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);

        if (isDirectory)
        {
            var security = new DirectorySecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            const InheritanceFlags inherit = InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit;
            security.AddAccessRule(new FileSystemAccessRule(system, FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
            security.AddAccessRule(new FileSystemAccessRule(administrators, FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
            new DirectoryInfo(path).SetAccessControl(security);
        }
        else
        {
            var security = new FileSecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            security.AddAccessRule(new FileSystemAccessRule(system, FileSystemRights.FullControl, AccessControlType.Allow));
            security.AddAccessRule(new FileSystemAccessRule(administrators, FileSystemRights.FullControl, AccessControlType.Allow));
            new FileInfo(path).SetAccessControl(security);
        }
    }
}

/// <summary>No-op file security used where ACLs must not be touched (unit tests, probes).</summary>
public sealed class NullFileSecurity : IFileSecurity
{
    public void RestrictToSystemAndAdministrators(string path, bool isDirectory)
    {
    }
}
