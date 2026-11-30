using System.Text;
using System.Text.Json;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary><c>\DMSNative\install-state.json</c>: written with write-through through the host, read back tolerantly (a torn file counts as "no state").</summary>
public sealed class InstallStateStore
{
    public const string FileName = "install-state.json";
    private static readonly JsonSerializerOptions Json = new() { WriteIndented = true };

    private readonly IVhdxHost _host;
    private readonly VhdxPaths _paths;

    public InstallStateStore(IVhdxHost host, VhdxPaths paths)
    {
        _host = host;
        _paths = paths;
    }

    public string Path => System.IO.Path.Combine(_paths.Root, FileName);

    public (InstallState? State, string? Problem) Load()
    {
        byte[]? bytes = _host.ReadAllBytes(Path);
        if (bytes is null)
        {
            return (null, null);
        }

        try
        {
            InstallState? state = JsonSerializer.Deserialize<InstallState>(Encoding.UTF8.GetString(bytes));
            return state is null ? (null, "the install state is empty") : (state, null);
        }
        catch (JsonException ex)
        {
            return (null, "the install state is unreadable: " + ex.Message);
        }
    }

    public string? Save(InstallState state, DateTimeOffset now)
    {
        state.UpdatedAt = now;
        _host.EnsureDirectory(_paths.Root);
        return _host.WriteAllBytes(Path, Encoding.UTF8.GetBytes(JsonSerializer.Serialize(state, Json)));
    }

    public string? Delete() => _host.DeleteFile(Path);
}
