using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.Json;

namespace Dms.Agent.Core.Printing;

public static class DefaultPrinterStatuses
{
    public const string Set = "set";
    public const string Unchanged = "unchanged";
    public const string Removed = "removed";
    public const string NotManaged = "not_managed";
    public const string Failed = "failed";
}

public sealed record DefaultPrinterOutcome(string Status, string Message);

/// <summary>
/// The default printer for the people of this PC (contract <c>default_printer</c>). Windows keeps the default printer per person, so the agent
/// (SYSTEM) only writes <c>ProgramData\DMS\Printing\default-printer.json</c> and registers the at-logon task <c>\DMS\Default printer</c> that runs
/// the shipped <c>dms-default-printer.ps1</c> as the signed-in person. Removal deletes both; people keep the default they have.
/// </summary>
public sealed class DefaultPrinterTask
{
    public const string FileName = "default-printer.json";

    private readonly IPrintPlatform _platform;
    private readonly PrintLedger _ledger;
    private readonly string _directory;
    private readonly Action<string>? _secureDirectory;

    public DefaultPrinterTask(IPrintPlatform platform, PrintLedger ledger, string directory, Action<string>? secureDirectory = null)
    {
        _platform = platform;
        _ledger = ledger;
        _directory = directory;
        _secureDirectory = secureDirectory;
    }

    /// <summary><c>ProgramData\DMS\Printing</c> (readable by Users; the user script reads the file from there).</summary>
    public static string DefaultDirectory() => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Printing");

    public string FilePath => Path.Combine(_directory, FileName);

    public async Task<DefaultPrinterOutcome> ApplyAsync(DefaultPrinterDesired? desired, CancellationToken ct)
    {
        try
        {
            LedgerDefaultPrinter? current = _ledger.DefaultPrinter;
            if (desired is null)
            {
                if (current is null)
                {
                    return new DefaultPrinterOutcome(DefaultPrinterStatuses.NotManaged, string.Empty);
                }

                PlatformResult removed = await _platform.RemoveDefaultPrinterTaskAsync(ct).ConfigureAwait(false);
                if (!removed.Ok)
                {
                    return new DefaultPrinterOutcome(DefaultPrinterStatuses.Failed, Trim(removed.Message));
                }

                if (File.Exists(FilePath))
                {
                    File.Delete(FilePath);
                }

                _ledger.SetDefaultPrinter(null);
                return new DefaultPrinterOutcome(DefaultPrinterStatuses.Removed, "People keep the default printer they have now.");
            }

            string content = FileContent(desired);
            bool same = current is not null && current.Name == desired.Name && current.Mode == desired.Mode && current.Stamp == desired.Stamp;
            if (same && FileMatches(content) && await _platform.DefaultPrinterTaskPresentAsync(ct).ConfigureAwait(false))
            {
                return new DefaultPrinterOutcome(DefaultPrinterStatuses.Unchanged, string.Empty);
            }

            WriteFile(content);
            // Start the task once after a change, so people who are already signed in get it too (set_once: once per stamp).
            PlatformResult registered = await _platform.RegisterDefaultPrinterTaskAsync(start: !same, ct).ConfigureAwait(false);
            if (!registered.Ok)
            {
                return new DefaultPrinterOutcome(DefaultPrinterStatuses.Failed, Trim(registered.Message));
            }

            _ledger.SetDefaultPrinter(new LedgerDefaultPrinter { Name = desired.Name, Mode = desired.Mode, Stamp = desired.Stamp });
            return new DefaultPrinterOutcome(DefaultPrinterStatuses.Set, desired.Mode == DefaultPrinterDesired.Always
                ? "Set at every sign-in."
                : "Set once for each person; they can change it afterwards.");
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or InvalidOperationException or ArgumentException)
        {
            return new DefaultPrinterOutcome(DefaultPrinterStatuses.Failed, Trim(ex.Message));
        }
    }

    /// <summary>The file the user script reads: <c>{printer, mode, stamp}</c>.</summary>
    public static string FileContent(DefaultPrinterDesired desired) =>
        JsonSerializer.Serialize(new Dictionary<string, string> { ["printer"] = desired.Name, ["mode"] = desired.Mode, ["stamp"] = desired.Stamp });

    /// <summary>
    /// Production ACL of <c>ProgramData\DMS\Printing</c>: no inheritance; SYSTEM and Administrators full control, Users read (the person's task
    /// reads the file; nobody but administrators can change which printer it sets).
    /// </summary>
    public static void SecureDirectory(string directory)
    {
        if (!OperatingSystem.IsWindows())
        {
            return;
        }

        var security = new DirectorySecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        const InheritanceFlags inherit = InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit;
        security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
        security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null), FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
        security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null), FileSystemRights.ReadAndExecute, inherit, PropagationFlags.None, AccessControlType.Allow));
        new DirectoryInfo(directory).SetAccessControl(security);
    }

    private bool FileMatches(string content)
    {
        try
        {
            return File.Exists(FilePath) && File.ReadAllText(FilePath, Encoding.UTF8) == content;
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return false;
        }
    }

    private void WriteFile(string content)
    {
        Directory.CreateDirectory(_directory);
        _secureDirectory?.Invoke(_directory);
        string temp = FilePath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        File.WriteAllText(temp, content, new UTF8Encoding(false));
        File.Move(temp, FilePath, true);
    }

    private static string Trim(string message) => message.Length <= 500 ? message : message[..500];
}
