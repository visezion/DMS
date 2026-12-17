using System.Net.Http.Json;
using System.Diagnostics;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Net;
using System.Text;
using System.Text.RegularExpressions;
using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Pki;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Telemetry;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Agent.Core.Transport;

/// <summary>Reads and writes environment variables of the process and of the machine (tests substitute a fake: the real machine environment is never touched).</summary>
internal interface IAgentEnvironment
{
    string? Get(string name, EnvironmentVariableTarget target);

    void Set(string name, string? value, EnvironmentVariableTarget target);
}

internal sealed class SystemAgentEnvironment : IAgentEnvironment
{
    public string? Get(string name, EnvironmentVariableTarget target) => Environment.GetEnvironmentVariable(name, target);

    public void Set(string name, string? value, EnvironmentVariableTarget target) => Environment.SetEnvironmentVariable(name, value, target);
}

/// <summary>Wiring of an <see cref="ApiClient"/> beyond its defaults. Production uses the defaults; tests inject fakes.</summary>
internal sealed class ApiClientOptions
{
    public required AgentBootstrapConfiguration Bootstrap { get; init; }

    /// <summary>The HTTP client (its <c>BaseAddress</c> is the API root). Defaults to the production client.</summary>
    public HttpClient? Http { get; init; }

    public IProtectionReporter? Protection { get; init; }

    /// <summary>The device inventory of a check-in (slow: WMI, registry, PowerShell). Defaults to <c>DeviceInventoryCollector</c>.</summary>
    public Func<CancellationToken, Task<Dictionary<string, object?>>>? InventoryCollector { get; init; }

    /// <summary>The runtime diagnostics of a check-in (runs dism and uwfmgr). Defaults to the production collector.</summary>
    public Func<Dictionary<string, object?>>? RuntimeDiagnosticsCollector { get; init; }

    /// <summary>Trust, secrets and policy wiring. Defaults to the production wiring (DPAPI, SYSTEM-only ACLs when no <see cref="Http"/> is injected).</summary>
    public AgentSecurityContext? Security { get; init; }

    /// <summary>The clock of the inventory schedule (tests).</summary>
    public Func<DateTimeOffset>? Clock { get; init; }

    /// <summary>Where the device id and the enrolment token variables live. Defaults to the real environment.</summary>
    public IAgentEnvironment? AgentEnvironment { get; init; }

    /// <summary>Client certificate (mutual TLS) handling. Defaults to the machine-store implementation in production and to none when an HTTP client is injected (tests).</summary>
    public DeviceCertificateManager? DeviceCertificates { get; init; }

    /// <summary>Ordered endpoints (primary server, then relays). Production builds it from the fallback list in the configuration; tests inject one together with a fake <see cref="Http"/>.</summary>
    public FailoverEndpoints? Failover { get; init; }

    /// <summary>The image seal (golden images with a sealed agent). Defaults to this machine's seal.</summary>
    public AgentSeal? Seal { get; init; }
}

public sealed class ApiClient : IDeviceJobApi, Dms.Agent.Core.Imaging.IImagingApi, Dms.Agent.Core.Policies.IPolicyComplianceApi, Dms.Agent.Core.Policies.ISignedInUsersApi, Dms.Agent.Core.Usage.IUsageApi
{
    private readonly HttpClient? _http;
    private readonly string? _transportRefusal;
    private readonly AgentSecurityContext _security;
    private readonly IAgentEnvironment _environment;
    private readonly DeviceKeyStore _deviceKeyStore;
    private readonly InventoryReportPlanner _inventoryPlanner;
    private bool _enrollmentTokenConsumed;
    private bool _serverSupportsInventoryDelta;
    private bool _forceFullInventory;
    private TimeSpan _fullInventoryInterval = InventoryReportPlanner.DefaultFullInterval;
    private TimeSpan _collectInventoryInterval = InventoryReportPlanner.DefaultCollectInterval;
    private Dictionary<string, object?>? _lastFullInventory;
    private string _keysetTrustStatus = "unknown";
    private readonly DeviceCertificateManager? _deviceCertificates;
    private readonly FailoverEndpoints? _failover;
    private readonly AgentSeal _seal;

    /// <summary>The HTTP client; throws when the transport policy refuses the configured server address (plain HTTP without the lab override, or no address).</summary>
    private HttpClient _httpClient => _http ?? throw new InvalidOperationException(_transportRefusal ?? "The HTTP client is not available.");

    private readonly AgentBootstrapConfiguration _bootstrapConfiguration;
    private readonly IProtectionReporter? _protection;
    private readonly Func<CancellationToken, Task<Dictionary<string, object?>>> _inventoryCollector;
    private readonly Func<Dictionary<string, object?>> _runtimeDiagnosticsCollector;
    private readonly string _deviceIdPath;
    private readonly string _enrollmentTokenPath;
    private readonly string _behaviorIngestTokenPath;
    private readonly string _requestSigningPrivateKeyPath;
    private readonly string _requestSigningPublicKeyPath;
    private string? _behaviorIngestToken;
    private string? _lastCheckinId;
    private string? _requestSigningPublicKeyBase64;
    private const string EmptyDeviceId = "00000000-0000-0000-0000-000000000000";
    private static readonly HttpStatusCode[] RetryableStatusCodes =
    [
        HttpStatusCode.RequestTimeout,
        HttpStatusCode.TooManyRequests,
        HttpStatusCode.BadGateway,
        HttpStatusCode.ServiceUnavailable,
        HttpStatusCode.GatewayTimeout,
    ];
    private static readonly JsonSerializerOptions RequestJsonOptions = ApiJson.RequestOptions;

    public ApiClient()
        : this(ProtectionRuntime.Default.Reports)
    {
    }

    /// <summary>Creates the client with the protection integration that builds the check-in <c>protection</c> object and forwards the server's acknowledgements.</summary>
    public ApiClient(IProtectionReporter protectionReporter)
        : this(new ApiClientOptions { Bootstrap = AgentBootstrapConfiguration.Load(), Protection = protectionReporter })
    {
    }

    internal ApiClient(ApiClientOptions options)
    {
        _bootstrapConfiguration = options.Bootstrap;
        _protection = options.Protection;
        _inventoryCollector = options.InventoryCollector ?? DeviceInventoryCollector.CollectAsync;
        _runtimeDiagnosticsCollector = options.RuntimeDiagnosticsCollector ?? CollectRuntimeDiagnostics;
        Directory.CreateDirectory(_bootstrapConfiguration.DmsDirectory);

        _deviceIdPath = _bootstrapConfiguration.DeviceIdPath;
        _enrollmentTokenPath = _bootstrapConfiguration.EnrollmentTokenPath;
        _behaviorIngestTokenPath = Path.Combine(_bootstrapConfiguration.DmsDirectory, "behavior-ingest-token.txt");
        _requestSigningPrivateKeyPath = Path.Combine(_bootstrapConfiguration.DmsDirectory, "device-request-signing.sk.b64");
        _requestSigningPublicKeyPath = Path.Combine(_bootstrapConfiguration.DmsDirectory, "device-request-signing.pk.b64");

        bool production = options.Http is null;
        _security = options.Security ?? AgentSecurityContext.Create(_bootstrapConfiguration, useDefaultHardening: production);
        if (production && options.Security is null)
        {
            AgentSecurityContext.Current = _security;
        }

        _deviceKeyStore = new DeviceKeyStore(
            _security.Secrets,
            Path.Combine(_security.SecurityDirectory, "device-request-signing.sk.dpapi"),
            _requestSigningPrivateKeyPath);
        _inventoryPlanner = new InventoryReportPlanner(options.Clock);
        _environment = options.AgentEnvironment ?? new SystemAgentEnvironment();
        _behaviorIngestToken = ResolveBehaviorIngestToken();
        _requestSigningPublicKeyBase64 = ResolveRequestSigningPublicKeyBase64();

        _deviceCertificates = options.DeviceCertificates ?? (production
            ? new DeviceCertificateManager(
                new WindowsDeviceCertificateStore(),
                new FileMtlsStateStore(Path.Combine(_security.SecurityDirectory, "mtls-state.json")),
                log: (kind, detail) => _security.Events.Record(kind, detail))
            : null);

        _failover = options.Failover ?? (options.Http is null ? BuildFailoverEndpoints() : null);
        _seal = options.Seal ?? AgentSeal.ForMachine(_bootstrapConfiguration);
        if (options.Http is not null)
        {
            _http = options.Http;
        }
        else if (_security.Transport.Allowed)
        {
            _http = CreateHttpClient(_bootstrapConfiguration.ResolvedApiBaseUrl, _security.PinnedCas(), _deviceCertificates is null ? null : _deviceCertificates.ClientCertificate, _failover);
        }
        else
        {
            _transportRefusal = _security.Transport.Reason;
            _bootstrapConfiguration.WriteEnrollmentError(_security.Transport.Reason);
        }

        _bootstrapConfiguration.WriteBootstrapState();
    }

    /// <summary>The extra endpoints (relays) from the configuration that pass the transport policy; <c>null</c> when none are configured (the usual case: nothing changes).</summary>
    private FailoverEndpoints? BuildFailoverEndpoints()
    {
        if (!_security.Transport.Allowed || !Uri.TryCreate(_bootstrapConfiguration.ResolvedApiBaseUrl, UriKind.Absolute, out Uri? primary))
        {
            return null;
        }

        IReadOnlyList<string> raw = EndpointListReader.ReadRaw(
            Environment.GetEnvironmentVariable, Path.Combine(_bootstrapConfiguration.DmsDirectory, "api-fallback-urls.txt"), _bootstrapConfiguration.AppSettings);
        if (raw.Count == 0)
        {
            return null;
        }

        IReadOnlyList<Uri> extras = EndpointListReader.Filter(
            raw, primary, _bootstrapConfiguration.AllowInsecureHttp, _security.Validator.Bundle.CaCertificatesPem.Count > 0,
            refused => _security.Events.Record("fallback_endpoint_refused", refused));
        return extras.Count == 0 ? null : new FailoverEndpoints([primary, .. extras]);
    }

    /// <summary>The security wiring (trust root, secrets, signed policy, events) of this client.</summary>
    internal AgentSecurityContext SecurityContext => _security;

    /// <inheritdoc/>
    public string? CurrentDeviceId
    {
        get
        {
            string id = ResolveDeviceId();
            return string.Equals(id, EmptyDeviceId, StringComparison.Ordinal) ? null : id;
        }
    }

    public async Task<CheckinResponseDto> CheckinAsync(CancellationToken cancellationToken)
    {
        string deviceId = await EnsureEnrolledAsync(cancellationToken);
        string checkinId = Guid.NewGuid().ToString("D");
        _lastCheckinId = checkinId;
        string agentVersion = ResolveAgentVersion();
        string agentBuild = ResolveAgentBuild();
        ApplyInventoryPolicy();
        InventoryPlan inventoryPlan = _inventoryPlanner.Plan(_serverSupportsInventoryDelta, _fullInventoryInterval, _collectInventoryInterval, _forceFullInventory);
        Dictionary<string, object?>? collectedInventory = inventoryPlan.Collect ? await _inventoryCollector(cancellationToken) : null;
        if (collectedInventory is not null && inventoryPlan.Mode == InventoryMode.Full)
        {
            _lastFullInventory = collectedInventory;
        }

        InventoryReport inventoryReport = _inventoryPlanner.Build(inventoryPlan, collectedInventory, _serverSupportsInventoryDelta);
        string? serialNumber = ResolveSerialNumber(collectedInventory ?? _lastFullInventory ?? []);
        var runtimeDiagnostics = _runtimeDiagnosticsCollector();
        IReadOnlyList<SecurityEvent> securityEvents = _security.Events.Pending();

        // The protection report is optional and must never break a check-in: the reporter swallows probe and engine failures.
        JsonElement? protection = await CollectProtectionReportAsync(cancellationToken);

        Dictionary<string, object?> BuildPayload(string currentDeviceId, Dictionary<string, object?> diagnostics)
        {
            var payload = new Dictionary<string, object?>
            {
                ["device_id"] = currentDeviceId,
                ["agent_version"] = agentVersion,
                ["agent_build"] = agentBuild,
                ["hostname"] = Environment.MachineName,
                ["os_name"] = RuntimeInformation.OSDescription,
                ["os_version"] = Environment.OSVersion.VersionString,
                ["serial_number"] = serialNumber,
                ["checkin_id"] = checkinId,
                ["runtime_diagnostics"] = diagnostics,
                ["uwf_status"] = BuildUwfStatus(diagnostics),
                ["agent_security"] = BuildAgentSecurityReport(securityEvents),
            };
            if (inventoryReport.Sections is not null)
            {
                payload["inventory"] = inventoryReport.Sections;
            }

            if (_serverSupportsInventoryDelta)
            {
                // Only for servers that announced delta support: the mode and the section hashes of the last inventory.
                payload["inventory_mode"] = inventoryReport.Mode.ToString().ToLowerInvariant();
                payload["inventory_hashes"] = inventoryReport.Hashes;
            }
            if (protection is not null)
            {
                payload["protection"] = protection.Value;
            }

            return payload;
        }

        HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/checkin", deviceId, BuildPayload(deviceId, runtimeDiagnostics), cancellationToken);

        // The server does not know this device (404 from older servers, 401 "unknown_device" from current ones). Only with a fresh enrolment
        // token on this PC: then the saved identity is a leftover (e.g. from an install against another server) and the PC enrols again. Without
        // a token nothing is dropped, so a server-side mistake can never erase a working identity.
        if ((response.StatusCode == System.Net.HttpStatusCode.NotFound || await IsUnknownDeviceAsync(response, cancellationToken))
            && !string.IsNullOrWhiteSpace(ResolveEnrollmentToken()))
        {
            response.Dispose();
            ClearPersistedDeviceId();
            _inventoryPlanner.Reset();
            deviceId = await EnsureEnrolledAsync(cancellationToken);
            runtimeDiagnostics = _runtimeDiagnosticsCollector();
            response = await SendDeviceJsonAsync(HttpMethod.Post, "device/checkin", deviceId, BuildPayload(deviceId, runtimeDiagnostics), cancellationToken);
        }

        if (response.StatusCode == HttpStatusCode.Unauthorized)
        {
            // A server that enforces mutual TLS answers 401 with a client_certificate_* reason; get the certificate now so the next check-in works.
            await TryRecoverFromMissingClientCertificateAsync(response, deviceId, cancellationToken);
        }

        response.EnsureSuccessStatusCode();

        CheckinResponseDto? responsePayload = await response.Content.ReadFromJsonAsync<CheckinResponseDto>(cancellationToken: cancellationToken);
        if (responsePayload is not null && AnsweredByRelay(response))
        {
            // A relay is only a transport: it must not choose the time against which command expiry is judged. The agent's own clock is used.
            responsePayload = new CheckinResponseDto { Commands = responsePayload.Commands, Bootstrap = responsePayload.Bootstrap, ProtectionAck = responsePayload.ProtectionAck };
        }

        await ApplyMtlsBootstrapAsync(responsePayload?.Bootstrap?.Mtls, deviceId, cancellationToken);
        _bootstrapConfiguration.PersistCheckinInterval(responsePayload?.Bootstrap?.CheckinIntervalSeconds);
        PersistBehaviorIngestToken(responsePayload?.Bootstrap?.BehaviorIngestToken);
        _inventoryPlanner.Commit(inventoryReport);
        _forceFullInventory = false;
        _security.Events.Acknowledge(securityEvents.Count);
        ApplyServerInventoryBootstrap(responsePayload?.Bootstrap);

        // Tell the engine what the server stored (the recovery key and the events of the report above), so that it stops repeating them.
        await ForwardProtectionAckAsync(responsePayload?.ProtectionAck, cancellationToken);
        return responsePayload ?? new CheckinResponseDto();
    }

    /// <summary>
    /// A lightweight report sent right after the service starts, BEFORE the first check-in (whose inventory and telemetry take minutes the first time): only the
    /// identity and the protection report go to <c>device/heartbeat</c>, so the dashboard shows the session the device is in now (not the one before the restart).
    /// Best effort and never throws: a device that is not enrolled yet, a missing report or a server error just skip it; the normal check-in follows.
    /// Returns true when the server accepted it.
    /// </summary>
    public async Task<bool> SendStartupProtectionReportAsync(CancellationToken cancellationToken)
    {
        try
        {
            string? deviceId = CurrentDeviceId;
            if (deviceId is null || _protection is null)
            {
                return false;
            }

            JsonElement? protection = await CollectProtectionReportAsync(cancellationToken);
            if (protection is null)
            {
                return false;
            }

            var payload = new Dictionary<string, object?>
            {
                ["device_id"] = deviceId,
                ["agent_version"] = ResolveAgentVersion(),
                ["agent_build"] = ResolveAgentBuild(),
                ["hostname"] = Environment.MachineName,
                ["protection"] = protection.Value,
            };
            using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/heartbeat", deviceId, payload, cancellationToken);
            if (!response.IsSuccessStatusCode)
            {
                return false;
            }

            CheckinResponseDto? body = await response.Content.ReadFromJsonAsync<CheckinResponseDto>(cancellationToken: cancellationToken);
            await ForwardProtectionAckAsync(body?.ProtectionAck, cancellationToken);
            return true;
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception)
        {
            return false; // never break the start of the agent over this
        }
    }

    private async Task<JsonElement?> CollectProtectionReportAsync(CancellationToken cancellationToken)
    {
        if (_protection is null)
        {
            return null;
        }

        try
        {
            JsonElement? report = await _protection.CollectForCheckinAsync(cancellationToken);

            // The recovery key does not travel in clear text (https, or this computer itself, or an explicit opt-in).
            return report is null ? null : RecoveryKeyGuard.Apply(report.Value, _httpClient.BaseAddress);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception)
        {
            return null; // Never break a check-in over the protection report.
        }
    }

    private async Task ForwardProtectionAckAsync(ProtectionAckDto? acknowledgement, CancellationToken cancellationToken)
    {
        if (_protection is null || acknowledgement is null)
        {
            return;
        }

        try
        {
            await _protection.AcknowledgeAsync(acknowledgement, cancellationToken);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception)
        {
            // The engine keeps the key and events and the server acknowledges them again with the next report.
        }
    }

    public async Task<List<KeysetKeyDto>> GetKeysetAsync(CancellationToken cancellationToken)
    {
        HttpResponseMessage response = await SendWithRetryAsync(ct => _httpClient.GetAsync("device/keyset", ct), cancellationToken);
        response.EnsureSuccessStatusCode();

        KeysetResponseDto? keyset = await response.Content.ReadFromJsonAsync<KeysetResponseDto>(cancellationToken: cancellationToken);
        if (keyset is null)
        {
            return [.. _security.Validator.LastGoodKeys];
        }

        // The keys that verify commands only change when the keyset is signed by the pinned root (see KeysetTrustValidator). A refused
        // keyset leaves the last good one in force and is reported as a security event.
        KeysetDecision decision = _security.Validator.Validate(keyset);
        _keysetTrustStatus = decision.Status;
        return decision.Keys;
    }

    public async Task AckAsync(string jobRunId, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(
            HttpMethod.Post,
            "device/job-ack",
            deviceId,
            new { job_run_id = jobRunId, device_id = deviceId },
            cancellationToken);
        response.EnsureSuccessStatusCode();
    }

    public async Task ResultAsync(
        string jobRunId,
        string status,
        int? exitCode,
        object? resultPayload,
        Dictionary<string, object?>? resultMeta,
        CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        object? sendable = RecoveryKeyGuard.ApplyToResult(resultPayload, _httpClient.BaseAddress); // the key is withheld on an unsafe transport
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/job-result", deviceId, new
        {
            job_run_id = jobRunId,
            device_id = deviceId,
            status,
            exit_code = exitCode,
            result_payload = sendable,
            execution_duration_ms = resultMeta?.GetValueOrDefault("execution_duration_ms"),
            stdout_sha256 = resultMeta?.GetValueOrDefault("stdout_sha256"),
            stderr_sha256 = resultMeta?.GetValueOrDefault("stderr_sha256"),
            rollback_hint = resultMeta?.GetValueOrDefault("rollback_hint"),
            artifacts = resultMeta?.GetValueOrDefault("artifacts"),
            action_token = resultMeta?.GetValueOrDefault("action_token"),
            idempotency_key = resultMeta?.GetValueOrDefault("idempotency_key"),
            checkin_id = _lastCheckinId,
        }, cancellationToken);
        response.EnsureSuccessStatusCode();

        // A result that carried a protection report is acknowledged like a check-in (recovery key, events).
        if (_protection is not null && ResultCarriesProtectionReport(resultPayload))
        {
            try
            {
                JobResultResponseDto? body = await response.Content.ReadFromJsonAsync<JobResultResponseDto>(cancellationToken: cancellationToken);
                await ForwardProtectionAckAsync(body?.ProtectionAck, cancellationToken);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception)
            {
                // An unreadable body never fails a result that was accepted.
            }
        }
    }

    private static bool ResultCarriesProtectionReport(object? resultPayload) => resultPayload switch
    {
        IDictionary<string, object?> map => map.TryGetValue("protection", out object? report) && report is not null,
        JsonElement { ValueKind: JsonValueKind.Object } element => element.TryGetProperty("protection", out JsonElement report) && report.ValueKind == JsonValueKind.Object,
        System.Text.Json.Nodes.JsonObject node => node.TryGetPropertyValue("protection", out var report) && report is not null,
        _ => false,
    };

    public async Task PostBehaviorEventsAsync(IReadOnlyList<BehaviorEventDto> events, CancellationToken cancellationToken)
    {
        if (events.Count == 0)
        {
            return;
        }

        string deviceId = await EnsureEnrolledAsync(cancellationToken);
        string? checkinId = _lastCheckinId;
        var payload = new
        {
            device_id = deviceId,
            checkin_id = checkinId,
            events = events.Select(e => new
            {
                event_type = e.EventType,
                occurred_at = e.OccurredAt.ToUniversalTime().ToString("O"),
                user_name = e.UserName,
                process_name = e.ProcessName,
                file_path = e.FilePath,
                event_uid = e.EventUid,
                session_uid = e.SessionUid,
                process_uid = e.ProcessUid,
                parent_process_uid = e.ParentProcessUid,
                checkin_id = e.CheckinId ?? checkinId,
                metadata = e.Metadata,
            }),
        };

        string token = ResolveBehaviorIngestToken();
        HttpResponseMessage response = await SendDeviceJsonAsync(
            HttpMethod.Post,
            "device/behavior-log",
            deviceId,
            payload,
            cancellationToken,
            request =>
            {
                if (!string.IsNullOrWhiteSpace(token))
                {
                    request.Headers.TryAddWithoutValidation("X-DMS-Behavior-Token", token);
                }
            });

        response.EnsureSuccessStatusCode();
    }

    private async Task<string> EnsureEnrolledAsync(CancellationToken cancellationToken)
    {
        // A sealed agent (golden image) stays silent on the reference PC and until Windows setup finished on a new PC; there it enrols with its
        // own new keys. Identity files that should not be in an image copy are removed first, so no two PCs can share them.
        SealStatus seal = _seal.Status();
        if (seal.Sealed && !seal.GateOpen)
        {
            throw new AgentSealedException(seal.Detail);
        }

        if (seal.Sealed)
        {
            // The identity may be this PC's own: it enrolled, saved its device id and stopped (or could not delete seal.json) before the seal was
            // opened. The marker written before the save tells it apart from an image leftover; erasing it would lock the PC out, as the
            // enrolment token is already used.
            string ownId = ResolveDeviceId();
            if (ownId != EmptyDeviceId && (_seal.OwnsIdentity(ownId) || _seal.OwnsIdentity(ReadPersistedDeviceId())))
            {
                _seal.CompleteAfterEnrollment();
                ConsumeEnrollmentToken();
                return ownId;
            }

            _seal.RemoveLeftoverIdentity();
            ClearPersistedDeviceId();
            _requestSigningPublicKeyBase64 = null;
        }

        string current = ResolveDeviceId();
        if (current != EmptyDeviceId)
        {
            return current;
        }

        string? token = ResolveEnrollmentToken();
        if (string.IsNullOrWhiteSpace(token))
        {
            throw new InvalidOperationException("DMS_ENROLLMENT_TOKEN is missing. Agent cannot enroll. Set env var or C:\\ProgramData\\DMS\\enrollment-token.txt");
        }

        var runtimeDiagnostics = _runtimeDiagnosticsCollector();
        var inventory = await _inventoryCollector(cancellationToken);
        string? serialNumber = ResolveSerialNumber(inventory);
        var enrollPayload = new
        {
            enrollment_token = token,
            csr_pem = (string?)null,
            request_signing_public_key = ResolveOrCreateRequestSigningPublicKeyBase64(),
            device_facts = new
            {
                hostname = Environment.MachineName,
                os_name = RuntimeInformation.OSDescription,
                os_version = Environment.OSVersion.VersionString,
                serial_number = serialNumber,
                agent_version = ResolveAgentVersion(),
                agent_build = ResolveAgentBuild(),
                inventory,
                runtime_diagnostics = runtimeDiagnostics,
                uwf_status = BuildUwfStatus(runtimeDiagnostics),
            }
        };

        HttpResponseMessage enrollResponse = await SendWithRetryAsync(
            ct =>
            {
                string json = JsonSerializer.Serialize(enrollPayload, RequestJsonOptions);
                return _httpClient.PostAsync("device/enroll", new StringContent(json, Encoding.UTF8, "application/json"), ct);
            },
            cancellationToken);
        if (!enrollResponse.IsSuccessStatusCode)
        {
            string responseBody = await SafeReadResponseContentAsync(enrollResponse, cancellationToken);
            _bootstrapConfiguration.WriteEnrollmentError(string.Join(Environment.NewLine, new[]
            {
                $"utc={DateTimeOffset.UtcNow:O}",
                $"api_base_url={_bootstrapConfiguration.ResolvedApiBaseUrl}",
                $"api_base_url_source={_bootstrapConfiguration.ApiBaseUrlSource}",
                $"enrollment_token_source={_bootstrapConfiguration.EnrollmentTokenSource}",
                $"status_code={(int) enrollResponse.StatusCode} {enrollResponse.StatusCode}",
                $"response_body={responseBody}",
            }));
            enrollResponse.EnsureSuccessStatusCode();
        }

        EnrollmentResponseDto? enrolled = await enrollResponse.Content.ReadFromJsonAsync<EnrollmentResponseDto>(cancellationToken: cancellationToken);
        if (enrolled is null || string.IsNullOrWhiteSpace(enrolled.DeviceId))
        {
            throw new InvalidOperationException("Enrollment succeeded but device_id was not returned.");
        }

        if (seal.Sealed)
        {
            _seal.RecordEnrollment(enrolled.DeviceId); // before the save: see the check at the top
        }

        PersistDeviceId(enrolled.DeviceId);
        if (seal.Sealed)
        {
            _seal.CompleteAfterEnrollment(); // right after the identity exists, before anything else can stop the agent
        }

        ConsumeEnrollmentToken();

        _bootstrapConfiguration.PersistCheckinInterval(enrolled.Bootstrap?.CheckinIntervalSeconds);
        PersistBehaviorIngestToken(enrolled.Bootstrap?.BehaviorIngestToken);
        return enrolled.DeviceId;
    }

    private string ResolveDeviceId()
    {
        // The file is the identity; the variable is only a fallback. A Windows service keeps the environment it got at boot, so after an
        // identity change the variable can still name the old device until the next restart of Windows.
        if (File.Exists(_deviceIdPath))
        {
            string fileId = File.ReadAllText(_deviceIdPath).Trim();
            if (IsValidNonEmptyGuid(fileId))
            {
                return fileId;
            }
        }

        string? envDeviceId = Environment.GetEnvironmentVariable("DMS_DEVICE_ID");
        if (IsValidNonEmptyGuid(envDeviceId))
        {
            return envDeviceId!;
        }

        return EmptyDeviceId;
    }

    private string? ReadPersistedDeviceId()
    {
        try
        {
            return File.Exists(_deviceIdPath) ? File.ReadAllText(_deviceIdPath).Trim() : null;
        }
        catch (IOException)
        {
            return null;
        }
    }

    private void PersistDeviceId(string deviceId)
    {
        File.WriteAllText(_deviceIdPath, deviceId);
        _environment.Set("DMS_DEVICE_ID", deviceId, EnvironmentVariableTarget.Process);
        try
        {
            _environment.Set("DMS_DEVICE_ID", deviceId, EnvironmentVariableTarget.Machine);
        }
        catch
        {
            // Non-admin context may fail machine env set; file persistence still works.
        }
    }

    private void ClearPersistedDeviceId()
    {
        if (File.Exists(_deviceIdPath))
        {
            File.Delete(_deviceIdPath);
        }

        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", EmptyDeviceId, EnvironmentVariableTarget.Process);
        try
        {
            // The machine-wide copy too: the service process inherits it at the next start and would bring the old identity back.
            _environment.Set("DMS_DEVICE_ID", null, EnvironmentVariableTarget.Machine);
        }
        catch
        {
            // Non-admin context: the file is gone and the next enrolment overwrites the machine value.
        }
    }

    private static async Task<bool> IsUnknownDeviceAsync(HttpResponseMessage response, CancellationToken cancellationToken)
    {
        if (response.StatusCode != HttpStatusCode.Unauthorized)
        {
            return false;
        }

        try
        {
            string body = await response.Content.ReadAsStringAsync(cancellationToken);
            using JsonDocument document = JsonDocument.Parse(body);
            return document.RootElement.ValueKind == JsonValueKind.Object
                && document.RootElement.TryGetProperty("reason", out JsonElement reason)
                && reason.ValueKind == JsonValueKind.String
                && string.Equals(reason.GetString(), "unknown_device", StringComparison.Ordinal);
        }
        catch (Exception ex) when (ex is JsonException or HttpRequestException or InvalidOperationException)
        {
            return false;
        }
    }

    private static bool IsValidNonEmptyGuid(string? value)
    {
        return Guid.TryParse(value, out Guid parsed) && parsed != Guid.Empty;
    }

    private static string? ResolveSerialNumber(IReadOnlyDictionary<string, object?> inventory)
    {
        if (TryReadNestedString(inventory, out string? serial, "windows_telemetry", "basic_device_identity", "serial_number")
            && !string.IsNullOrWhiteSpace(serial))
        {
            return serial;
        }

        if (TryReadNestedString(inventory, out serial, "basic_device_identity", "serial_number")
            && !string.IsNullOrWhiteSpace(serial))
        {
            return serial;
        }

        return null;
    }

    private static bool TryReadNestedString(
        IReadOnlyDictionary<string, object?> root,
        out string? value,
        params string[] path)
    {
        value = null;
        if (path.Length == 0)
        {
            return false;
        }

        object? current = root;
        foreach (string segment in path)
        {
            if (current is not IReadOnlyDictionary<string, object?> readOnlyNode)
            {
                if (current is Dictionary<string, object?> mutableNode)
                {
                    if (!mutableNode.TryGetValue(segment, out current))
                    {
                        return false;
                    }
                    continue;
                }

                return false;
            }

            if (!readOnlyNode.TryGetValue(segment, out current))
            {
                return false;
            }
        }

        if (current is string s)
        {
            value = s.Trim();
            return true;
        }

        return false;
    }

    /// <summary>
    /// The enrolment token is a one-time credential: after a successful enrolment it is removed from the file, from the process and from
    /// the machine environment (a value that came from appsettings cannot be edited here and is only ignored from now on).
    /// </summary>
    private void ConsumeEnrollmentToken()
    {
        _enrollmentTokenConsumed = true;
        SecretFileStore.ShredFile(_enrollmentTokenPath);
        foreach (EnvironmentVariableTarget target in new[] { EnvironmentVariableTarget.Process, EnvironmentVariableTarget.Machine })
        {
            try
            {
                if (!string.IsNullOrEmpty(_environment.Get("DMS_ENROLLMENT_TOKEN", target)))
                {
                    _environment.Set("DMS_ENROLLMENT_TOKEN", null, target);
                }
            }
            catch (Exception)
            {
                // Not permitted (not elevated): the token file and the in-memory copy are gone; the variable is reported by the diagnostics.
            }
        }

        if (File.Exists(_enrollmentTokenPath))
        {
            _security.Events.Record("enrollment_token_not_removed", "The enrolment token file could not be deleted after enrolment.");
        }
    }

    private void ApplyInventoryPolicy()
    {
        InventoryPolicy policy = _security.Policy.Current.Inventory;
        if (policy.FullIntervalMinutes is { } full)
        {
            _fullInventoryInterval = TimeSpan.FromMinutes(Math.Clamp(full, 15, 1440));
        }

        if (policy.CollectIntervalSeconds is { } collect)
        {
            _collectInventoryInterval = TimeSpan.FromSeconds(Math.Clamp(collect, 60, 3600));
        }
    }

    private void ApplyServerInventoryBootstrap(BootstrapDto? bootstrap)
    {
        if (bootstrap is null)
        {
            return;
        }

        if (bootstrap.InventoryDeltaSupported is { } delta)
        {
            _serverSupportsInventoryDelta = delta;
        }

        if (bootstrap.InventoryFullIntervalMinutes is { } full)
        {
            _fullInventoryInterval = TimeSpan.FromMinutes(Math.Clamp(full, 15, 1440));
        }

        if (bootstrap.InventoryCollectIntervalSeconds is { } collect)
        {
            _collectInventoryInterval = TimeSpan.FromSeconds(Math.Clamp(collect, 60, 3600));
        }

        if (bootstrap.InventoryFullRequested == true)
        {
            _forceFullInventory = true;
        }
    }

    private Dictionary<string, object?> BuildAgentSecurityReport(IReadOnlyList<SecurityEvent> events)
    {
        AgentPolicy policy = _security.Policy.Current;
        return new Dictionary<string, object?>
        {
            ["transport"] = _security.Transport.Label,
            ["trust_status"] = _keysetTrustStatus,
            ["trust_root_kids"] = _security.Validator.Bundle.RootKeys.Select(k => k.Kid).ToArray(),
            ["trust_pin_source"] = _security.Validator.Bundle.PinSource,
            ["device_key_storage"] = "dpapi_machine",
            ["policy_version"] = policy.Version,
            ["run_command_enabled"] = policy.RunCommand.Enabled,
            ["code_signing"] = Dms.Agent.Core.CodeSigning.CodeSigningReport.Current(),
            ["events"] = events.Take(20).Select(e => new { at = e.At.ToString("O"), kind = e.Kind, detail = e.Detail }).ToArray(),
        };
    }

    private string? ResolveEnrollmentToken()
    {
        if (_enrollmentTokenConsumed)
        {
            return null;
        }

        if (!string.IsNullOrWhiteSpace(_bootstrapConfiguration.EnrollmentToken))
        {
            return _bootstrapConfiguration.EnrollmentToken;
        }

        if (File.Exists(_enrollmentTokenPath))
        {
            string fileToken = File.ReadAllText(_enrollmentTokenPath).Trim();
            if (!string.IsNullOrWhiteSpace(fileToken))
            {
                return fileToken;
            }
        }

        return null;
    }

    private string ResolveBehaviorIngestToken()
    {
        if (!string.IsNullOrWhiteSpace(_behaviorIngestToken))
        {
            return _behaviorIngestToken;
        }

        string? envToken = Environment.GetEnvironmentVariable("DMS_BEHAVIOR_INGEST_TOKEN");
        if (!string.IsNullOrWhiteSpace(envToken))
        {
            _behaviorIngestToken = envToken.Trim();
            return _behaviorIngestToken;
        }

        string protectedPath = Path.Combine(_security.SecurityDirectory, "behavior-ingest-token.dpapi");
        try
        {
            byte[]? stored = _security.Secrets.Read(protectedPath);
            if (stored is not null && Encoding.UTF8.GetString(stored).Trim() is { Length: > 0 } protectedToken)
            {
                _behaviorIngestToken = protectedToken;
                return _behaviorIngestToken;
            }

            if (File.Exists(_behaviorIngestTokenPath))
            {
                string fileToken = File.ReadAllText(_behaviorIngestTokenPath).Trim();
                if (!string.IsNullOrWhiteSpace(fileToken))
                {
                    // Migration: the legacy plain-text token moves into the protected store.
                    _security.Secrets.Write(protectedPath, Encoding.UTF8.GetBytes(fileToken));
                    SecretFileStore.ShredFile(_behaviorIngestTokenPath);
                    _behaviorIngestToken = fileToken;
                    return _behaviorIngestToken;
                }
            }
        }
        catch (System.Security.Cryptography.CryptographicException)
        {
            // Unreadable token: the next check-in delivers a new one.
        }

        return string.Empty;
    }

    /// <summary>Mutual TLS after a successful check-in. Never throws (check-in must not depend on it); with mtls off nothing happens.</summary>
    private async Task ApplyMtlsBootstrapAsync(string? announcedMode, string deviceId, CancellationToken cancellationToken)
    {
        if (_deviceCertificates is null)
        {
            return;
        }

        try
        {
            await _deviceCertificates.EnsureAsync(MtlsModeParser.Parse(announcedMode), deviceId, new DeviceSignedCertificateIssuer(this, deviceId), cancellationToken);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            // Swallowed on purpose: the manager already records failures and backs off.
        }
    }

    private async Task TryRecoverFromMissingClientCertificateAsync(HttpResponseMessage response, string deviceId, CancellationToken cancellationToken)
    {
        if (_deviceCertificates is null)
        {
            return;
        }

        try
        {
            string body = await response.Content.ReadAsStringAsync(cancellationToken);
            if (body.Contains("client_certificate_required", StringComparison.Ordinal) || body.Contains("client_certificate_invalid", StringComparison.Ordinal))
            {
                await _deviceCertificates.EnsureAsync(MtlsMode.Required, deviceId, new DeviceSignedCertificateIssuer(this, deviceId), cancellationToken);
            }
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            // The 401 is reported by EnsureSuccessStatusCode as before.
        }
    }

    /// <summary><c>POST device/pki/certificate</c> with the normal device-signed request (the endpoint is exempt from the client-certificate check).</summary>
    private sealed class DeviceSignedCertificateIssuer(ApiClient owner, string deviceId) : ICertificateIssuer
    {
        public async Task<IssuedCertificate> RequestAsync(string csrPem, CancellationToken cancellationToken)
        {
            using HttpResponseMessage response = await owner.SendDeviceJsonAsync(HttpMethod.Post, "device/pki/certificate", deviceId, new Dictionary<string, object?> { ["csr_pem"] = csrPem }, cancellationToken);
            string body = await response.Content.ReadAsStringAsync(cancellationToken);
            if (!response.IsSuccessStatusCode)
            {
                throw new CertificateIssueException($"the server refused the certificate request ({(int)response.StatusCode}): {(body.Length > 200 ? body[..200] : body)}", (int)response.StatusCode);
            }

            return CertificateResponse.Parse(body);
        }
    }

    private void PersistBehaviorIngestToken(string? token)
    {
        if (string.IsNullOrWhiteSpace(token))
        {
            return;
        }

        string normalized = token.Trim();
        _behaviorIngestToken = normalized;
        _security.Secrets.Write(Path.Combine(_security.SecurityDirectory, "behavior-ingest-token.dpapi"), Encoding.UTF8.GetBytes(normalized));
        SecretFileStore.ShredFile(_behaviorIngestTokenPath);
    }

    // ---- Policy drift checks (IPolicyComplianceApi) -------------------------------------------------------------------------

    public async Task<IReadOnlyCollection<string>?> GetAssignedPolicyVersionIdsAsync(CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Get, $"device/policies?device_id={Uri.EscapeDataString(deviceId)}", deviceId, new { }, cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            return null;
        }

        using JsonDocument document = JsonDocument.Parse(await response.Content.ReadAsStringAsync(cancellationToken));
        if (!document.RootElement.TryGetProperty("policies", out JsonElement policies) || policies.ValueKind != JsonValueKind.Array)
        {
            return null;
        }

        var ids = new List<string>();
        foreach (JsonElement policy in policies.EnumerateArray())
        {
            if (policy.TryGetProperty("policy_version_id", out JsonElement id) && id.ValueKind == JsonValueKind.String && Guid.TryParse(id.GetString(), out Guid guid))
            {
                ids.Add(guid.ToString("D"));
            }
        }

        return ids;
    }

    public async Task<bool> PostComplianceAsync(IReadOnlyList<Dms.Agent.Core.Policies.PolicyComplianceResult> results, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        var payload = new
        {
            device_id = deviceId,
            results = results.Select(r => new
            {
                policy_version_id = r.PolicyVersionId,
                status = r.Status,
                details = r.Details,
                checked_at = r.CheckedAt.ToUniversalTime().ToString("O"),
            }).ToList(),
        };
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/compliance-report", deviceId, payload, cancellationToken);
        return response.IsSuccessStatusCode;
    }

    /// <summary>The server URL this agent is configured with (diagnostics probe its host and port; nothing is hard-coded).</summary>
    public string ConfiguredServerUrl => _bootstrapConfiguration.ResolvedApiBaseUrl;

    /// <summary>The version this agent reports at check-in.</summary>
    public static string AgentVersion => ResolveAgentVersion();

    /// <summary>
    /// POST /device/usage-report (program usage per day). Returns the HTTP status code, or 0 when the server could not be reached.
    /// The caller decides what each status means (backoff rules in <c>UsageReporter</c>).
    /// </summary>
    public async Task<int> PostUsageReportAsync(object body, CancellationToken cancellationToken)
    {
        try
        {
            string deviceId = ResolveDeviceId();
            using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/usage-report", deviceId, body, cancellationToken);
            return (int)response.StatusCode;
        }
        catch (Exception ex) when (ex is not OperationCanceledException || !cancellationToken.IsCancellationRequested)
        {
            return 0;
        }
    }

    public async Task<bool> PostSignedInUsersAsync(IReadOnlyList<string> accounts, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/signed-in-users", deviceId, new { device_id = deviceId, accounts }, cancellationToken);
        return response.IsSuccessStatusCode;
    }

    // ---- Imaging (IImagingApi) -----------------------------------------------------------------------------------------------

    public async Task<JsonDocument> GetImagingPersonalizeAsync(string deploymentId, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Get, $"device/imaging/deployments/{Uri.EscapeDataString(deploymentId)}/personalize", deviceId, new { }, cancellationToken);
        string body = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            throw new HttpRequestException($"personalization refused ({(int)response.StatusCode}): {Imaging.ImagingText.Message(body)}");
        }

        return JsonDocument.Parse(body);
    }

    public async Task<bool> PostImagingReportAsync(JsonElement result, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/imaging/report", deviceId, new { result, device_id = deviceId }, cancellationToken);
        return response.IsSuccessStatusCode;
    }

    public async Task<(long ReceivedBytes, int ChunkBytes)> StartImagingCaptureUploadAsync(string deploymentId, long sizeBytes, string sha256, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, $"device/imaging/deployments/{Uri.EscapeDataString(deploymentId)}/capture", deviceId, new { size_bytes = sizeBytes, sha256 }, cancellationToken);
        string body = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            throw new HttpRequestException($"capture upload refused ({(int)response.StatusCode}): {Imaging.ImagingText.Message(body)}");
        }

        using JsonDocument doc = ParseImagingAnswer(body, response.StatusCode, "capture upload");
        if (!doc.RootElement.TryGetProperty("received_bytes", out JsonElement received) || received.ValueKind != JsonValueKind.Number
            || !doc.RootElement.TryGetProperty("chunk_bytes", out JsonElement chunkBytes) || chunkBytes.ValueKind != JsonValueKind.Number)
        {
            throw new HttpRequestException("capture upload: the server's answer has no received_bytes and chunk_bytes.");
        }

        return (received.GetInt64(), chunkBytes.GetInt32());
    }

    /// <summary>Parses a JSON answer of the imaging API; an empty body is <c>{}</c>, a body that is not JSON (a proxy's HTML page) a clear error.</summary>
    private static JsonDocument ParseImagingAnswer(string body, HttpStatusCode status, string what)
    {
        try
        {
            return JsonDocument.Parse(string.IsNullOrWhiteSpace(body) ? "{}" : body);
        }
        catch (JsonException)
        {
            throw new HttpRequestException($"{what}: the server answered {(int)status} with something that is not JSON ({Imaging.ImagingText.Message(body)}).");
        }
    }

    /// <summary>One capture chunk (raw bytes; the request signature covers their SHA-256). Returns the bytes the server holds after it.</summary>
    public async Task<long> PutImagingCaptureChunkAsync(string deploymentId, long start, byte[] chunk, int length, long total, CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        string relative = $"device/imaging/deployments/{Uri.EscapeDataString(deploymentId)}/capture";
        using HttpResponseMessage response = await SendWithRetryAsync(ct =>
        {
            Uri requestUri = _httpClient.BaseAddress is null ? new Uri("/" + relative, UriKind.Relative) : new Uri(_httpClient.BaseAddress, relative);
            var request = new HttpRequestMessage(HttpMethod.Put, requestUri) { Content = new ByteArrayContent(chunk, 0, length) };
            request.Content.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/octet-stream");
            request.Content.Headers.TryAddWithoutValidation("Content-Range", $"bytes {start}-{start + length - 1}/{total}");
            string timestamp = DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString();
            string nonce = Convert.ToBase64String(RandomNumberGenerator.GetBytes(16));
            string bodyHash = Convert.ToHexString(SHA256.HashData(chunk.AsSpan(0, length))).ToLowerInvariant();
            string message = string.Join("\n", ["PUT", request.RequestUri?.PathAndQuery ?? "/" + relative, timestamp, nonce, deviceId, bodyHash]);
            request.Headers.TryAddWithoutValidation("X-DMS-Device-Id", deviceId);
            request.Headers.TryAddWithoutValidation("X-DMS-Timestamp", timestamp);
            request.Headers.TryAddWithoutValidation("X-DMS-Nonce", nonce);
            request.Headers.TryAddWithoutValidation("X-DMS-Signature", Convert.ToBase64String(SignDeviceRequest(Encoding.UTF8.GetBytes(message))));
            return _httpClient.SendAsync(request, ct);
        }, cancellationToken);
        string body = await response.Content.ReadAsStringAsync(cancellationToken);
        // The status comes first: an error page (HTML, empty) is reported as what it is, not as a JSON failure.
        if (response.StatusCode == System.Net.HttpStatusCode.Conflict)
        {
            try
            {
                using JsonDocument conflict = JsonDocument.Parse(body);
                if (conflict.RootElement.ValueKind == JsonValueKind.Object && conflict.RootElement.TryGetProperty("offset", out JsonElement offset) && offset.ValueKind == JsonValueKind.Number)
                {
                    return offset.GetInt64();
                }
            }
            catch (JsonException)
            {
                // Reported below as a refusal.
            }
        }

        if (!response.IsSuccessStatusCode)
        {
            throw new HttpRequestException($"capture chunk refused ({(int)response.StatusCode}): {Imaging.ImagingText.Message(body)}");
        }

        using JsonDocument doc = ParseImagingAnswer(body, response.StatusCode, "capture chunk");
        if (!doc.RootElement.TryGetProperty("received_bytes", out JsonElement received) || received.ValueKind != JsonValueKind.Number)
        {
            throw new HttpRequestException("capture chunk: the server's answer has no received_bytes.");
        }

        return received.GetInt64();
    }

    public async Task<string> GetImagingDomainJoinBlobAsync(CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        // A one-time key for this request: the server seals the blob to it, so the join secret is ciphertext on the wire.
        using var ephemeral = System.Security.Cryptography.ECDiffieHellman.Create(System.Security.Cryptography.ECCurve.NamedCurves.nistP256);
        var request = new { device_id = deviceId, seal_key = Convert.ToBase64String(ephemeral.ExportSubjectPublicKeyInfo()), seal_kid = "odj" };
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/imaging/domain-join", deviceId, request, cancellationToken);
        string body = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            throw new HttpRequestException($"domain join refused ({(int)response.StatusCode}): {Imaging.ImagingText.Message(body)}");
        }

        using JsonDocument doc = JsonDocument.Parse(body);
        if (doc.RootElement.TryGetProperty("sealed_blob", out JsonElement sealedBlob) && sealedBlob.ValueKind == JsonValueKind.String)
        {
            return Imaging.DomainJoinSeal.Open(sealedBlob.GetString() ?? string.Empty, ephemeral, deviceId);
        }

        // An older server answers with the plain blob (only over HTTPS).
        return doc.RootElement.GetProperty("blob").GetString() ?? string.Empty;
    }

    public async Task<string> GetAgentSealTokenAsync(CancellationToken cancellationToken)
    {
        string deviceId = ResolveDeviceId();
        using HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/imaging/seal", deviceId, new { device_id = deviceId }, cancellationToken);
        string body = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            throw new HttpRequestException($"seal refused ({(int)response.StatusCode}): {Imaging.ImagingText.Message(body)}");
        }

        using JsonDocument doc = JsonDocument.Parse(body);
        return doc.RootElement.GetProperty("token").GetString() ?? string.Empty;
    }

    private async Task<HttpResponseMessage> SendDeviceJsonAsync(
        HttpMethod method,
        string relativePath,
        string deviceId,
        object payload,
        CancellationToken cancellationToken,
        Action<HttpRequestMessage>? customize = null)
    {
        string json = JsonSerializer.Serialize(payload, RequestJsonOptions);
        return await SendWithRetryAsync(ct =>
        {
            HttpRequestMessage request = BuildSignedDeviceRequest(method, relativePath, deviceId, json);
            customize?.Invoke(request);
            return _httpClient.SendAsync(request, ct);
        }, cancellationToken);
    }

    private HttpRequestMessage BuildSignedDeviceRequest(HttpMethod method, string relativePath, string deviceId, string json)
    {
        Uri requestUri = _httpClient.BaseAddress is null
            ? new Uri($"/{relativePath.TrimStart('/')}", UriKind.Relative)
            : new Uri(_httpClient.BaseAddress, relativePath);
        HttpRequestMessage request = new(method, requestUri)
        {
            Content = new StringContent(json, Encoding.UTF8, "application/json"),
        };
        string timestamp = DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString();
        string nonce = Convert.ToBase64String(RandomNumberGenerator.GetBytes(16));
        string bodyHash = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(json))).ToLowerInvariant();
        string message = string.Join("\n", [
            method.Method.ToUpperInvariant(),
            request.RequestUri?.PathAndQuery ?? $"/{relativePath.TrimStart('/')}",
            timestamp,
            nonce,
            deviceId,
            bodyHash,
        ]);
        string signature = Convert.ToBase64String(SignDeviceRequest(Encoding.UTF8.GetBytes(message)));

        request.Headers.TryAddWithoutValidation("X-DMS-Device-Id", deviceId);
        request.Headers.TryAddWithoutValidation("X-DMS-Timestamp", timestamp);
        request.Headers.TryAddWithoutValidation("X-DMS-Nonce", nonce);
        request.Headers.TryAddWithoutValidation("X-DMS-Signature", signature);

        return request;
    }

    private byte[] SignDeviceRequest(byte[] message)
    {
        byte[] privateKeyBytes = ResolveOrCreateRequestSigningPrivateKeyBytes();
        var signer = new Ed25519Signer();
        signer.Init(true, new Ed25519PrivateKeyParameters(privateKeyBytes, 0));
        signer.BlockUpdate(message, 0, message.Length);
        return signer.GenerateSignature();
    }

    private string ResolveOrCreateRequestSigningPublicKeyBase64()
    {
        if (!string.IsNullOrWhiteSpace(_requestSigningPublicKeyBase64))
        {
            return _requestSigningPublicKeyBase64!;
        }

        byte[] privateKeyBytes = ResolveOrCreateRequestSigningPrivateKeyBytes();
        var publicKey = new Ed25519PrivateKeyParameters(privateKeyBytes, 0).GeneratePublicKey().GetEncoded();
        _requestSigningPublicKeyBase64 = Convert.ToBase64String(publicKey);
        Directory.CreateDirectory(_bootstrapConfiguration.DmsDirectory);
        File.WriteAllText(_requestSigningPublicKeyPath, _requestSigningPublicKeyBase64);
        return _requestSigningPublicKeyBase64;
    }

    private string ResolveRequestSigningPublicKeyBase64()
    {
        if (File.Exists(_requestSigningPublicKeyPath))
        {
            string fileValue = File.ReadAllText(_requestSigningPublicKeyPath).Trim();
            if (!string.IsNullOrWhiteSpace(fileValue))
            {
                return fileValue;
            }
        }

        return string.Empty;
    }

    private byte[] ResolveOrCreateRequestSigningPrivateKeyBytes()
    {
        // The key lives DPAPI-protected in the SYSTEM-only Security folder; a legacy plain-text key is migrated (same key, same identity).
        return _deviceKeyStore.GetOrCreate();
    }

    private static byte[]? DecodeBase64OrNull(string? value)
    {
        if (string.IsNullOrWhiteSpace(value))
        {
            return null;
        }

        try
        {
            return Convert.FromBase64String(value.Trim());
        }
        catch
        {
            return null;
        }
    }

    private bool AnsweredByRelay(HttpResponseMessage response) =>
        _failover is not null
        && response.RequestMessage is { } message
        && message.Options.TryGetValue(FailoverHandler.UsedEndpointKey, out Uri? used)
        && !_failover.IsPrimary(used);

    private static HttpClient CreateHttpClient(string baseAddress, IReadOnlyList<System.Security.Cryptography.X509Certificates.X509Certificate2> pinnedCas, Func<System.Security.Cryptography.X509Certificates.X509Certificate2?>? clientCertificate = null, FailoverEndpoints? failover = null)
    {
        // TLS 1.2+, no redirects, and, when an internal CA is pinned, only certificates that chain to it (relays hold certificates of the same CA).
        SocketsHttpHandler handler = MtlsHttpClientFactory.CreateHandler(pinnedCas, clientCertificate);
        HttpMessageHandler pipeline = failover is null ? handler : new FailoverHandler(failover, handler);

        return new HttpClient(pipeline)
        {
            BaseAddress = new Uri(baseAddress),
            Timeout = TimeSpan.FromSeconds(30),
        };
    }

    private static async Task<HttpResponseMessage> SendWithRetryAsync(
        Func<CancellationToken, Task<HttpResponseMessage>> send,
        CancellationToken cancellationToken,
        int maxAttempts = 3)
    {
        HttpResponseMessage? lastResponse = null;
        Exception? lastException = null;

        for (int attempt = 1; attempt <= Math.Max(1, maxAttempts); attempt++)
        {
            cancellationToken.ThrowIfCancellationRequested();

            try
            {
                HttpResponseMessage response = await send(cancellationToken);
                if (!ShouldRetry(response.StatusCode) || attempt >= maxAttempts)
                {
                    return response;
                }

                lastResponse?.Dispose();
                lastResponse = response;
            }
            catch (Exception ex) when (IsTransientException(ex, cancellationToken) && attempt < maxAttempts)
            {
                lastException = ex;
            }

            if (attempt < maxAttempts)
            {
                await Task.Delay(ResolveRetryDelay(attempt), cancellationToken);
            }
        }

        if (lastResponse is not null)
        {
            return lastResponse;
        }

        throw lastException ?? new HttpRequestException("HTTP operation failed after retries.");
    }

    private static bool ShouldRetry(HttpStatusCode statusCode)
    {
        if ((int)statusCode >= 500)
        {
            return true;
        }

        return RetryableStatusCodes.Contains(statusCode);
    }

    private static bool IsTransientException(Exception exception, CancellationToken cancellationToken)
    {
        return exception switch
        {
            HttpRequestException => true,
            TaskCanceledException when !cancellationToken.IsCancellationRequested => true,
            OperationCanceledException when !cancellationToken.IsCancellationRequested => true,
            _ => false,
        };
    }

    private static TimeSpan ResolveRetryDelay(int attempt)
    {
        int seconds = Math.Min(8, 1 << Math.Max(0, attempt - 1));
        return TimeSpan.FromSeconds(seconds);
    }

    private static async Task<string> SafeReadResponseContentAsync(HttpResponseMessage response, CancellationToken cancellationToken)
    {
        try
        {
            string body = await response.Content.ReadAsStringAsync(cancellationToken);
            if (string.IsNullOrWhiteSpace(body))
            {
                return "<empty>";
            }

            string singleLine = body.Replace(Environment.NewLine, " ").Replace('\n', ' ').Replace('\r', ' ').Trim();
            return singleLine.Length <= 1000 ? singleLine : singleLine[..1000];
        }
        catch (Exception ex)
        {
            return $"<unavailable: {ex.Message}>";
        }
    }

    private static string ResolveAgentVersion()
    {
        var entry = Assembly.GetEntryAssembly();
        var informational = entry?
            .GetCustomAttributes<AssemblyInformationalVersionAttribute>()
            .FirstOrDefault()?
            .InformationalVersion;
        if (!string.IsNullOrWhiteSpace(informational))
        {
            string normalized = informational.Split('+', 2)[0].Trim();
            if (!string.IsNullOrWhiteSpace(normalized))
            {
                return normalized;
            }
        }

        try
        {
            string? processPath = Environment.ProcessPath;
            if (!string.IsNullOrWhiteSpace(processPath) && File.Exists(processPath))
            {
                var fvi = FileVersionInfo.GetVersionInfo(processPath);
                if (!string.IsNullOrWhiteSpace(fvi.ProductVersion))
                {
                    return fvi.ProductVersion;
                }
                if (!string.IsNullOrWhiteSpace(fvi.FileVersion))
                {
                    return fvi.FileVersion;
                }
            }
        }
        catch
        {
            // Fall back to assembly metadata below.
        }

        return entry?.GetName().Version?.ToString() ?? "1.0.0";
    }

    private static string ResolveAgentBuild()
    {
        var entry = Assembly.GetEntryAssembly();
        var informational = entry?
            .GetCustomAttributes<AssemblyInformationalVersionAttribute>()
            .FirstOrDefault()?
            .InformationalVersion;
        if (!string.IsNullOrWhiteSpace(informational) && informational.Contains('+'))
        {
            string buildPart = informational.Split('+', 2)[1].Trim();
            if (!string.IsNullOrWhiteSpace(buildPart))
            {
                return buildPart;
            }
        }

        try
        {
            string? processPath = Environment.ProcessPath;
            if (string.IsNullOrWhiteSpace(processPath) || !File.Exists(processPath))
            {
                processPath = Assembly.GetEntryAssembly()?.Location;
            }
            if (string.IsNullOrWhiteSpace(processPath) || !File.Exists(processPath))
            {
                return "unknown";
            }

            byte[] hash = SHA256.HashData(File.ReadAllBytes(processPath));
            return Convert.ToHexString(hash).ToLowerInvariant()[..16];
        }
        catch
        {
            return "unknown";
        }
    }

    private static Dictionary<string, object?> CollectRuntimeDiagnostics()
    {
        static bool ReadBool(string name)
        {
            return string.Equals(Environment.GetEnvironmentVariable(name), "true", StringComparison.OrdinalIgnoreCase);
        }
        static (int ExitCode, string StdOut, string StdErr) RunProcess(string fileName, string arguments, int timeoutMs = 12000)
        {
            try
            {
                using var process = new Process
                {
                    StartInfo = new ProcessStartInfo
                    {
                        FileName = fileName,
                        Arguments = arguments,
                        RedirectStandardOutput = true,
                        RedirectStandardError = true,
                        UseShellExecute = false,
                        CreateNoWindow = true,
                    }
                };

                if (!process.Start())
                {
                    return (-1, string.Empty, "failed to start process");
                }

                if (!process.WaitForExit(timeoutMs))
                {
                    try
                    {
                        process.Kill(entireProcessTree: true);
                    }
                    catch
                    {
                        // Ignore kill failures.
                    }

                    string timeoutStdOut = process.StandardOutput.ReadToEnd();
                    string timeoutStdErr = process.StandardError.ReadToEnd();
                    return (-1, timeoutStdOut, string.IsNullOrWhiteSpace(timeoutStdErr) ? "timeout" : timeoutStdErr);
                }

                string stdOut = process.StandardOutput.ReadToEnd();
                string stdErr = process.StandardError.ReadToEnd();
                return (process.ExitCode, stdOut, stdErr);
            }
            catch (Exception ex)
            {
                return (-1, string.Empty, ex.Message);
            }
        }
        static Dictionary<string, object?> ReadUwfDiagnostics()
        {
            // uwf_supported is the engine's exact EditionID allowlist (Enterprise, Education, IoT Enterprise and their N / LTSC variants),
            // not "this is Windows": Pro and Pro Education cannot use the Unified Write Filter.
            var result = UwfSupport.NewDiagnostics(UwfSupport.ReadEditionId(), RuntimeInformation.IsOSPlatform(OSPlatform.Windows));

            if (!RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
            {
                return result;
            }

            string windowsDir = Environment.GetEnvironmentVariable("WINDIR") ?? @"C:\Windows";
            string uwfPath = Path.Combine(windowsDir, "System32", "uwfmgr.exe");
            bool toolAvailable = File.Exists(uwfPath);
            result["uwf_tool_available"] = toolAvailable;
            var feature = RunProcess("dism.exe", "/online /Get-FeatureInfo /FeatureName:Client-UnifiedWriteFilter");
            string featureText = (feature.StdOut + Environment.NewLine + feature.StdErr).Trim();
            bool featureEnabled = featureText.IndexOf("State : Enabled", StringComparison.OrdinalIgnoreCase) >= 0;
            result["uwf_feature_enabled"] = featureEnabled;
            result["uwf_feature_state"] = featureEnabled
                ? "enabled"
                : (featureText.IndexOf("State : Disabled", StringComparison.OrdinalIgnoreCase) >= 0 ? "disabled" : "unknown");

            if (!toolAvailable)
            {
                result["uwf_last_check_error"] = "uwfmgr.exe not found";
                return result;
            }

            // Prefer scoped commands. On some builds `get-config` can intermittently time out.
            // We probe multiple filter commands and parse the first trustworthy state.
            var filterCfg = RunProcess(uwfPath, "filter get-config", 12000);
            if (filterCfg.ExitCode != 0)
            {
                var legacyCfg = RunProcess(uwfPath, "get-config", 12000);
                if (legacyCfg.ExitCode == 0 || !string.IsNullOrWhiteSpace(legacyCfg.StdOut))
                {
                    filterCfg = legacyCfg;
                }
            }
            var filterCurrentProbe = RunProcess(uwfPath, "filter get-current-session", 8000);
            var filterNextProbe = RunProcess(uwfPath, "filter get-next-session", 8000);
            var vol = RunProcess(uwfPath, "volume get-config C:", 25000);
            string cfgText = (filterCfg.StdOut + Environment.NewLine + filterCfg.StdErr).Trim();
            string filterCurrentText = (filterCurrentProbe.StdOut + Environment.NewLine + filterCurrentProbe.StdErr).Trim();
            string filterNextText = (filterNextProbe.StdOut + Environment.NewLine + filterNextProbe.StdErr).Trim();
            string volText = (vol.StdOut + Environment.NewLine + vol.StdErr).Trim();

            static bool? ParseSessionState(string source, string sessionKind, bool? fallback = null)
            {
                if (string.IsNullOrWhiteSpace(source))
                {
                    return fallback;
                }

                string pattern = sessionKind.Equals("next", StringComparison.OrdinalIgnoreCase)
                    ? @"next\s*session\s*[:=]\s*(on|off|enabled|disabled|protected|unprotected)"
                    : @"current\s*session\s*[:=]\s*(on|off|enabled|disabled|protected|unprotected)";
                var match = Regex.Match(source, pattern, RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);
                if (!match.Success)
                {
                    return fallback;
                }

                string token = match.Groups[1].Value.Trim().ToLowerInvariant();
                return token is "on" or "enabled" or "protected";
            }

            static bool? ParseNamedState(string source, params string[] labels)
            {
                if (string.IsNullOrWhiteSpace(source))
                {
                    return null;
                }

                foreach (string label in labels)
                {
                    string pattern = Regex.Escape(label) + @"\s*[:=]\s*(on|off|enabled|disabled|true|false|protected|unprotected)";
                    var match = Regex.Match(source, pattern, RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);
                    if (!match.Success)
                    {
                        continue;
                    }

                    string token = match.Groups[1].Value.Trim().ToLowerInvariant();
                    return token is "on" or "enabled" or "true" or "protected";
                }

                return null;
            }

            static bool? ParseAnyBooleanToken(string source)
            {
                if (string.IsNullOrWhiteSpace(source))
                {
                    return null;
                }

                var direct = Regex.Match(source, @"\b(on|off|enabled|disabled|true|false|protected|unprotected)\b", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);
                if (!direct.Success)
                {
                    return null;
                }

                string token = direct.Groups[1].Value.Trim().ToLowerInvariant();
                return token is "on" or "enabled" or "true" or "protected";
            }

            bool? filterCurrent = ParseNamedState(cfgText, "Filter state", "Filter", "Filter Enabled")
                ?? ParseSessionState(cfgText, "current", null)
                ?? ParseNamedState(filterCurrentText, "Current Session", "Current state", "Filter state")
                ?? ParseAnyBooleanToken(filterCurrentText);
            bool? filterNext = ParseNamedState(cfgText, "Next Session", "Next Filter state", "Filter state next")
                ?? ParseSessionState(cfgText, "next", null)
                ?? ParseNamedState(filterNextText, "Next Session", "Next state", "Filter state")
                ?? ParseAnyBooleanToken(filterNextText);

            bool? volumeCurrent = ParseNamedState(volText, "Current Session", "Current state", "Current")
                ?? ParseSessionState(volText, "current", null);
            bool? volumeNext = ParseNamedState(volText, "Next Session", "Next state", "Next")
                ?? ParseSessionState(volText, "next", null);

            result["uwf_filter_enabled"] = filterCurrent;
            result["uwf_filter_next_enabled"] = filterNext;
            result["uwf_volume_c_protected"] = volumeCurrent;
            result["uwf_volume_c_next_protected"] = volumeNext;
            int cfgExitCode = filterCfg.ExitCode == 0
                ? 0
                : (filterCurrentProbe.ExitCode == 0 || filterNextProbe.ExitCode == 0 ? 0 : filterCfg.ExitCode);
            result["uwf_get_config_exit_code"] = cfgExitCode;
            result["uwf_volume_c_exit_code"] = vol.ExitCode;

            if (cfgExitCode != 0 || vol.ExitCode != 0)
            {
                string error = string.Join(" | ", new[]
                {
                    (cfgExitCode != 0 && string.IsNullOrWhiteSpace(filterCfg.StdErr))
                        ? "cfg: unknown error"
                        : (cfgExitCode != 0 && !string.IsNullOrWhiteSpace(filterCfg.StdErr) ? $"cfg: {filterCfg.StdErr.Trim()}" : null),
                    string.IsNullOrWhiteSpace(vol.StdErr) ? null : $"vol: {vol.StdErr.Trim()}",
                }.Where(x => !string.IsNullOrWhiteSpace(x)));
                if (!string.IsNullOrWhiteSpace(error))
                {
                    result["uwf_last_check_error"] = error;
                }
            }

            // If we resolved filter state through probe commands, don't retain cfg timeout noise.
            if (result.ContainsKey("uwf_last_check_error")
                && filterCurrent is not null
                && filterNext is not null
                && vol.ExitCode == 0
                && ((string?)result["uwf_last_check_error"])?.Contains("cfg: timeout", StringComparison.OrdinalIgnoreCase) == true)
            {
                result.Remove("uwf_last_check_error");
            }

            return result;
        }
        static Dictionary<string, object?> ReadRestoreDiagnostics()
        {
            string programData = Environment.GetEnvironmentVariable("ProgramData")
                ?? Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData)
                ?? @"C:\ProgramData";
            string restoreRoot = Path.Combine(programData, "DMS", "Restore");
            string pendingPath = Path.Combine(restoreRoot, "pending-restore.json");
            string lastApplyPath = Path.Combine(restoreRoot, "last-apply.json");

            string? status = null;
            string? updatedAt = null;
            try
            {
                if (File.Exists(lastApplyPath))
                {
                    using var doc = JsonDocument.Parse(File.ReadAllText(lastApplyPath));
                    if (doc.RootElement.TryGetProperty("status", out var statusNode))
                    {
                        status = statusNode.GetString();
                    }
                    if (doc.RootElement.TryGetProperty("updated_at", out var updatedAtNode))
                    {
                        updatedAt = updatedAtNode.GetString();
                    }
                }
            }
            catch
            {
                status = "invalid";
            }

            return new Dictionary<string, object?>
            {
                ["restore_startup_apply_enabled"] = !string.Equals(Environment.GetEnvironmentVariable("DMS_RESTORE_STARTUP_APPLY"), "false", StringComparison.OrdinalIgnoreCase),
                ["restore_manifest_pending"] = File.Exists(pendingPath),
                ["restore_last_apply_status"] = status,
                ["restore_last_apply_updated_at"] = updatedAt,
            };
        }

        var diagnostics = new Dictionary<string, object?>
        {
            ["collected_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["signature_bypass_enabled"] = ReadBool("DMS_SIGNATURE_BYPASS"),
            ["signature_debug_enabled"] = ReadBool("DMS_SIGNATURE_DEBUG"),
            ["payload_hash_enforced"] = CommandEnvelopeVerifier.PayloadHashEnforced,
            ["process_id"] = Environment.ProcessId,
            ["process_path"] = Environment.ProcessPath,
            ["machine_name"] = Environment.MachineName,
        };
        foreach (var item in ReadRestoreDiagnostics())
        {
            diagnostics[item.Key] = item.Value;
        }
        try
        {
            OutboxStats outbox = ResultOutbox.ReadStats(ResultOutbox.DirectoryUnder(AgentSecurityContext.Current.SecurityDirectory));
            diagnostics["result_outbox_pending"] = outbox.Pending;
            diagnostics["result_outbox_dropped_total"] = outbox.DroppedTotal;
        }
        catch
        {
            // Diagnostics only.
        }
        foreach (var item in ReadUwfDiagnostics())
        {
            diagnostics[item.Key] = item.Value;
        }

        return diagnostics;
    }

    private static Dictionary<string, object?> BuildUwfStatus(IReadOnlyDictionary<string, object?> runtimeDiagnostics)
    {
        object? Get(string key) => runtimeDiagnostics.TryGetValue(key, out var value) ? value : null;

        return new Dictionary<string, object?>
        {
            ["feature_enabled"] = Get("uwf_feature_enabled"),
            ["feature_state"] = Get("uwf_feature_state"),
            ["filter_enabled"] = Get("uwf_filter_enabled"),
            ["filter_next_enabled"] = Get("uwf_filter_next_enabled"),
            ["volume_c_protected"] = Get("uwf_volume_c_protected"),
            ["volume_c_next_protected"] = Get("uwf_volume_c_next_protected"),
            ["supported"] = Get("uwf_supported"),
            ["tool_available"] = Get("uwf_tool_available"),
            ["last_check_error"] = Get("uwf_last_check_error"),
            ["get_config_exit_code"] = Get("uwf_get_config_exit_code"),
            ["volume_c_exit_code"] = Get("uwf_volume_c_exit_code"),
            ["collected_at"] = Get("collected_at"),
        };
    }
}
