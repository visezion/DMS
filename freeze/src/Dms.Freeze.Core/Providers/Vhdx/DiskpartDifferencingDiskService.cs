using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// Differencing child creation through <c>diskpart</c> (<c>create vdisk file="child" parent="parent"</c>), the path the lab proved (about 2 seconds,
/// also while the parent chain is open read-only). The script goes to diskpart's standard input, so no script file is written. Reads are not
/// supported (<see cref="GetParentInfo"/> and <see cref="GetIdentifiers"/> report unknown); use <see cref="FallbackDifferencingDiskService"/>.
/// </summary>
public sealed class DiskpartDifferencingDiskService : IDifferencingDiskService
{
    private static readonly TimeSpan Timeout = TimeSpan.FromSeconds(120);

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public DiskpartDifferencingDiskService(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    public string? CreateDifferencing(string childPath, string parentPath)
    {
        if (childPath.Contains('"') || parentPath.Contains('"') || childPath.Contains('\n') || parentPath.Contains('\n'))
        {
            return "a path with a quote or a line break cannot be passed to diskpart";
        }

        var request = new ProcessRequest(Path.Combine(_platform.SystemDirectory, "diskpart.exe"), Array.Empty<string>(), Timeout)
        {
            StandardInput = $"create vdisk file=\"{childPath}\" parent=\"{parentPath}\"\r\nexit\r\n",
        };
        ProcessResult result = _runner.RunAsync(request, CancellationToken.None).GetAwaiter().GetResult();
        return Interpret(result, childPath);
    }

    internal static string? Interpret(ProcessResult result, string childPath)
    {
        if (!result.Started)
        {
            return $"diskpart.exe could not be started: {result.StartError}";
        }

        if (result.TimedOut)
        {
            return "diskpart.exe timed out";
        }

        // diskpart prints localized text and does not always set a failing exit code: the exit code is checked, and the output is only quoted.
        // The caller verifies by reading the child back (the file exists and names the parent), which is the real test.
        if (result.ExitCode != 0)
        {
            string text = (result.StandardOutput + " " + result.StandardError).Trim();
            return $"diskpart failed to create {childPath} (exit {result.ExitCode}): {(text.Length > 300 ? text[..300] : text)}";
        }

        return null;
    }

    public VirtualDiskParentInfo GetParentInfo(string path) => VirtualDiskParentInfo.Unknown("diskpart cannot read parent information");

    public VirtualDiskIdentifiers GetIdentifiers(string path) => VirtualDiskIdentifiers.Unknown("diskpart cannot read identifiers");
}

/// <summary>
/// Creation through the VirtDisk path first and diskpart when it fails (the VirtDisk differencing path is unproven on a real machine; the lab
/// proved diskpart). Reads always use the primary (VirtDisk). <see cref="LastCreateMethod"/> says which one worked, for the report.
/// </summary>
public sealed class FallbackDifferencingDiskService : IDifferencingDiskService
{
    private readonly IDifferencingDiskService _primary;
    private readonly IDifferencingDiskService _fallback;

    public FallbackDifferencingDiskService(IDifferencingDiskService primary, IDifferencingDiskService fallback)
    {
        _primary = primary;
        _fallback = fallback;
    }

    /// <summary><c>virtdisk</c>, <c>diskpart</c> or <c>null</c> (nothing created yet / both failed).</summary>
    public string? LastCreateMethod { get; private set; }

    public string? CreateDifferencing(string childPath, string parentPath)
    {
        string? first = _primary.CreateDifferencing(childPath, parentPath);
        if (first is null)
        {
            LastCreateMethod = "virtdisk";
            return null;
        }

        string? second = _fallback.CreateDifferencing(childPath, parentPath);
        if (second is null)
        {
            LastCreateMethod = "diskpart";
            return null;
        }

        LastCreateMethod = null;
        return $"{first}; fallback: {second}";
    }

    public VirtualDiskParentInfo GetParentInfo(string path) => _primary.GetParentInfo(path);

    public VirtualDiskIdentifiers GetIdentifiers(string path) => _primary.GetIdentifiers(path);
}
