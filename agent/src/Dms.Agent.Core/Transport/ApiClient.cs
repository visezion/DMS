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
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Telemetry;
using Org.BouncyCastle.Crypto.Parameters;
using Org.BouncyCastle.Crypto.Signers;

namespace Dms.Agent.Core.Transport;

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
}

public sealed class ApiClient : IDeviceJobApi
{
    private readonly HttpClient _httpClient;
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
        _behaviorIngestToken = ResolveBehaviorIngestToken();
        _requestSigningPublicKeyBase64 = ResolveRequestSigningPublicKeyBase64();

        _httpClient = options.Http ?? CreateHttpClient(_bootstrapConfiguration.ResolvedApiBaseUrl);
        _bootstrapConfiguration.WriteBootstrapState();
    }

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
        var inventory = await _inventoryCollector(cancellationToken);
        string? serialNumber = ResolveSerialNumber(inventory);
        var runtimeDiagnostics = _runtimeDiagnosticsCollector();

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
                ["inventory"] = inventory,
                ["runtime_diagnostics"] = diagnostics,
                ["uwf_status"] = BuildUwfStatus(diagnostics),
            };
            if (protection is not null)
            {
                payload["protection"] = protection.Value;
            }

            return payload;
        }

        HttpResponseMessage response = await SendDeviceJsonAsync(HttpMethod.Post, "device/checkin", deviceId, BuildPayload(deviceId, runtimeDiagnostics), cancellationToken);

        if (response.StatusCode == System.Net.HttpStatusCode.NotFound && !string.IsNullOrWhiteSpace(ResolveEnrollmentToken()))
        {
            response.Dispose();
            ClearPersistedDeviceId();
            deviceId = await EnsureEnrolledAsync(cancellationToken);
            runtimeDiagnostics = _runtimeDiagnosticsCollector();
            response = await SendDeviceJsonAsync(HttpMethod.Post, "device/checkin", deviceId, BuildPayload(deviceId, runtimeDiagnostics), cancellationToken);
        }

        response.EnsureSuccessStatusCode();

        CheckinResponseDto? responsePayload = await response.Content.ReadFromJsonAsync<CheckinResponseDto>(cancellationToken: cancellationToken);
        _bootstrapConfiguration.PersistCheckinInterval(responsePayload?.Bootstrap?.CheckinIntervalSeconds);
        PersistBehaviorIngestToken(responsePayload?.Bootstrap?.BehaviorIngestToken);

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
        return keyset?.Keys ?? [];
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

        PersistDeviceId(enrolled.DeviceId);
        _bootstrapConfiguration.PersistCheckinInterval(enrolled.Bootstrap?.CheckinIntervalSeconds);
        PersistBehaviorIngestToken(enrolled.Bootstrap?.BehaviorIngestToken);
        return enrolled.DeviceId;
    }

    private string ResolveDeviceId()
    {
        string? envDeviceId = Environment.GetEnvironmentVariable("DMS_DEVICE_ID");
        if (IsValidNonEmptyGuid(envDeviceId))
        {
            return envDeviceId!;
        }

        if (File.Exists(_deviceIdPath))
        {
            string fileId = File.ReadAllText(_deviceIdPath).Trim();
            if (IsValidNonEmptyGuid(fileId))
            {
                return fileId;
            }
        }

        return EmptyDeviceId;
    }

    private void PersistDeviceId(string deviceId)
    {
        File.WriteAllText(_deviceIdPath, deviceId);
        Environment.SetEnvironmentVariable("DMS_DEVICE_ID", deviceId, EnvironmentVariableTarget.Process);
        try
        {
            Environment.SetEnvironmentVariable("DMS_DEVICE_ID", deviceId, EnvironmentVariableTarget.Machine);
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

    private string? ResolveEnrollmentToken()
    {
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

        if (File.Exists(_behaviorIngestTokenPath))
        {
            string fileToken = File.ReadAllText(_behaviorIngestTokenPath).Trim();
            if (!string.IsNullOrWhiteSpace(fileToken))
            {
                _behaviorIngestToken = fileToken;
                return _behaviorIngestToken;
            }
        }

        return string.Empty;
    }

    private void PersistBehaviorIngestToken(string? token)
    {
        if (string.IsNullOrWhiteSpace(token))
        {
            return;
        }

        string normalized = token.Trim();
        _behaviorIngestToken = normalized;
        Directory.CreateDirectory(_bootstrapConfiguration.DmsDirectory);
        File.WriteAllText(_behaviorIngestTokenPath, normalized);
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
        if (File.Exists(_requestSigningPrivateKeyPath))
        {
            string encoded = File.ReadAllText(_requestSigningPrivateKeyPath).Trim();
            byte[]? existing = DecodeBase64OrNull(encoded);
            if (existing is { Length: 32 })
            {
                return existing;
            }
        }

        byte[] privateKeyBytes = RandomNumberGenerator.GetBytes(32);
        Directory.CreateDirectory(_bootstrapConfiguration.DmsDirectory);
        File.WriteAllText(_requestSigningPrivateKeyPath, Convert.ToBase64String(privateKeyBytes));

        return privateKeyBytes;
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

    private static HttpClient CreateHttpClient(string baseAddress)
    {
        SocketsHttpHandler handler = new()
        {
            AutomaticDecompression = DecompressionMethods.GZip | DecompressionMethods.Deflate,
            ConnectTimeout = TimeSpan.FromSeconds(10),
            PooledConnectionLifetime = TimeSpan.FromMinutes(10),
            PooledConnectionIdleTimeout = TimeSpan.FromMinutes(2),
            UseCookies = false,
        };

        return new HttpClient(handler)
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
            ["process_id"] = Environment.ProcessId,
            ["process_path"] = Environment.ProcessPath,
            ["machine_name"] = Environment.MachineName,
        };
        foreach (var item in ReadRestoreDiagnostics())
        {
            diagnostics[item.Key] = item.Value;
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
