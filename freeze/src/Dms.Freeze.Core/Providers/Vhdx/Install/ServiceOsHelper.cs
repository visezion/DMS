using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Vhdx.Install;

/// <summary>What one run of the helper did.</summary>
public sealed record ServiceOpOutcome(bool Handled, bool Ok, string Message, bool Restarting);

/// <summary>
/// The service-OS helper (<c>dmsfreeze vhdx service-op</c>), run by the startup task (SYSTEM) that <c>convert</c> installs in the physical Windows. With
/// <c>\DMSNative\pending-service-op.json</c> present it performs the operation (<c>undo</c>: <c>provision --undo</c>, re-enable the DMS agent and engine services,
/// remove the helper task), records the outcome in <c>\DMSNative\persist\service-op-result.json</c> (read and reported by the engine) and deletes the request,
/// then restarts into the original Windows. With no request it does nothing, so a manual boot into the service OS stays an ordinary recovery boot. It never runs
/// inside a protected (VHDX) session: it leaves the request for the next service-OS boot.
/// </summary>
public sealed class ServiceOsHelper
{
    public const string RequestFileName = "pending-service-op.json";
    public const string ResultFileName = "service-op-result.json";

    private static readonly JsonSerializerOptions Json = new() { WriteIndented = true };

    private readonly IVhdxHost _host;
    private readonly VhdxProvisioner _provisioner;
    private readonly IServiceOsHost _serviceOs;
    private readonly ISystemInfo _systemInfo;
    private readonly IClock _clock;
    private readonly IReadOnlyList<string> _candidateLetters;

    public ServiceOsHelper(IVhdxHost host, VhdxProvisioner provisioner, IServiceOsHost serviceOs, ISystemInfo systemInfo, IClock clock, IReadOnlyList<string>? candidateLetters = null)
    {
        _host = host;
        _provisioner = provisioner;
        _serviceOs = serviceOs;
        _systemInfo = systemInfo;
        _clock = clock;
        _candidateLetters = candidateLetters ?? Enumerable.Range('C', 'Z' - 'C' + 1).Select(c => (char)c + ":").ToArray();
    }

    public async Task<ServiceOpOutcome> RunAsync(CancellationToken cancellationToken)
    {
        string? letter = FindRequest();
        if (letter is null)
        {
            return new ServiceOpOutcome(false, true, "no service operation is pending", false);
        }

        VhdxBootFacts boot = await _host.ReadBootFactsAsync(cancellationToken).ConfigureAwait(false);
        if (boot.Readable && VhdxPaths.Classify(boot.RunningDiskLocation) != VhdxSlot.Other)
        {
            return new ServiceOpOutcome(false, true, "this Windows runs from a VHDX: the request stays for the next boot of the service OS", false);
        }

        var paths = new VhdxPaths(letter + @"\");
        string requestPath = Path.Combine(paths.Root, RequestFileName);
        DateTimeOffset started = _clock.UtcNow;
        var result = new ServiceOpResult { StartedAt = started };
        ServiceOpRequest? request = null;
        try
        {
            request = JsonSerializer.Deserialize<ServiceOpRequest>(Encoding.UTF8.GetString(_host.ReadAllBytes(requestPath) ?? []));
        }
        catch (JsonException)
        {
            // handled below as an unreadable request
        }

        bool restart = false;
        if (request is null)
        {
            result.Op = "unknown";
            result.Message = "the request file is unreadable; it was removed";
        }
        else
        {
            result.Op = request.Op;
            result.RequestedAt = request.RequestedAt;
            result.RequestedBy = request.RequestedBy;
            if (!string.Equals(request.Op, ServiceOpRequest.OpUndo, StringComparison.Ordinal))
            {
                result.Message = $"the operation '{request.Op}' is not supported by this version";
            }
            else if (!_systemInfo.IsProcessElevated())
            {
                return new ServiceOpOutcome(false, false, "the helper needs an elevated process", false);
            }
            else
            {
                (result.Ok, result.Message) = await UndoAsync(letter, result.Steps, cancellationToken).ConfigureAwait(false);
                restart = true;
            }
        }

        // The result first, then the request is removed: an interrupted run repeats the (idempotent) undo and writes the result again.
        result.FinishedAt = _clock.UtcNow;
        _host.EnsureDirectory(paths.PersistDirectory);
        if (_host.WriteAllBytes(Path.Combine(paths.PersistDirectory, ResultFileName), Encoding.UTF8.GetBytes(JsonSerializer.Serialize(result, Json))) is { } writeError)
        {
            return new ServiceOpOutcome(true, false, "the result could not be written: " + writeError, false);
        }

        _host.DeleteFile(requestPath);
        if (restart)
        {
            string? restartError = await _serviceOs.RestartAsync(15, result.Ok ? "DMS: native protection was removed; restarting into the original Windows." : "DMS: the removal of native protection failed; restarting.", cancellationToken).ConfigureAwait(false);
            if (restartError is not null)
            {
                result.Steps.Add("restart failed: " + restartError);
                restart = false;
            }
        }

        return new ServiceOpOutcome(true, result.Ok, result.Message, restart);
    }

    private async Task<(bool Ok, string Message)> UndoAsync(string letter, List<string> steps, CancellationToken cancellationToken)
    {
        ProvisionResult undo = await _provisioner.UndoAsync(letter, false, cancellationToken).ConfigureAwait(false);
        steps.AddRange(undo.Steps.Select(s => $"undo.{s.Name}: {s.Status} {s.Detail}"));
        if (!undo.Ok)
        {
            // The boot configuration may still point at the protected entries: the services stay disabled so that only one Windows has the identity.
            return (false, "the removal failed: " + undo.Error);
        }

        var problems = new List<string>();
        foreach (string service in NativeInstaller.IdentityServices)
        {
            if (await _serviceOs.SetServiceEnabledAsync(service, true, cancellationToken).ConfigureAwait(false) is { } error)
            {
                problems.Add($"{service}: {error}");
            }
            else
            {
                steps.Add($"service {service}: enabled");
            }
        }

        if (await _serviceOs.RemoveHelperTaskAsync(cancellationToken).ConfigureAwait(false) is { } taskError)
        {
            steps.Add("helper task: " + taskError);
        }
        else
        {
            steps.Add("helper task: removed");
        }

        return problems.Count == 0
            ? (true, "DMS Native Protection was removed; the boot default and the DMS services are back to the original Windows. The baseline files stay in \\DMSNative (delete them to get the space back).")
            : (false, "the layout was removed but a service could not be re-enabled: " + string.Join("; ", problems));
    }

    private string? FindRequest()
    {
        foreach (string letter in _candidateLetters)
        {
            VolumeFacts facts = _systemInfo.GetVolumeFacts(letter);
            if (facts.Exists && _host.FileExists(Path.Combine(letter + @"\", VhdxPaths.RootName, RequestFileName)))
            {
                return letter;
            }
        }

        return null;
    }
}
