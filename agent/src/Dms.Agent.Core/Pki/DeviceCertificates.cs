using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Pki;

/// <summary>The server's <c>agent_transport.mtls</c> setting as announced in the check-in bootstrap. Unknown or missing means <see cref="Off"/>.</summary>
public enum MtlsMode
{
    Off,
    Optional,
    Required,
}

public static class MtlsModeParser
{
    public static MtlsMode Parse(string? value) => value?.Trim().ToLowerInvariant() switch
    {
        "optional" => MtlsMode.Optional,
        "required" => MtlsMode.Required,
        _ => MtlsMode.Off,
    };

    public static string ToWire(MtlsMode mode) => mode.ToString().ToLowerInvariant();
}

/// <summary>A freshly generated key (never leaves the store) and the CSR that proves the public half.</summary>
public sealed record PendingKey(string KeyName, string CsrPem);

/// <summary>What <c>POST /api/v1/device/pki/certificate</c> returns.</summary>
public sealed record IssuedCertificate(string CertificatePem, string ChainPem, string Serial, DateTimeOffset? NotAfter, string Fingerprint);

public sealed class CertificateIssueException(string message, int? statusCode = null) : Exception(message)
{
    public int? StatusCode { get; } = statusCode;
}

/// <summary>Where the device key and certificate live. Production: machine CNG key plus <c>LocalMachine\My</c>; tests substitute an in-memory fake (no store writes).</summary>
public interface IDeviceCertificateStore
{
    /// <summary>Generates a new non-exportable EC P-256 key (machine scope, SYSTEM-only) and a CSR with subject exactly <c>CN=&lt;deviceId&gt;</c>.</summary>
    PendingKey CreateKeyAndCsr(string deviceId);

    /// <summary>Verifies the issued certificate against the pending key (public key, subject), stores it with its key association and returns it with the private key.</summary>
    X509Certificate2 Install(PendingKey pending, string certificatePem, string? chainPem, string deviceId);

    /// <summary>Deletes a key that was never turned into a certificate (failed issue, process killed). Missing keys are fine.</summary>
    void DiscardKey(string keyName);

    /// <summary>The newest certificate of this device that has its private key (validity is the caller's decision), or <c>null</c>.</summary>
    X509Certificate2? FindCurrent(string deviceId);

    /// <summary>Removes older certificates (and their keys) of this device after a renewal.</summary>
    void RemoveSuperseded(string deviceId, string keepThumbprint);
}

/// <summary>Submits a CSR to the server (a device-signed request).</summary>
public interface ICertificateIssuer
{
    Task<IssuedCertificate> RequestAsync(string csrPem, CancellationToken cancellationToken);
}

/// <summary>What survives a restart: the last mode, an unfinished key, the retry back-off.</summary>
public sealed class MtlsState
{
    [JsonPropertyName("mode")] public string Mode { get; set; } = "off";
    [JsonPropertyName("pending_key")] public string? PendingKey { get; set; }
    [JsonPropertyName("failures")] public int Failures { get; set; }
    [JsonPropertyName("next_attempt_utc")] public DateTimeOffset? NextAttemptUtc { get; set; }
    [JsonPropertyName("last_error")] public string? LastError { get; set; }
    [JsonPropertyName("last_issued_utc")] public DateTimeOffset? LastIssuedUtc { get; set; }
}

public interface IMtlsStateStore
{
    MtlsState Load();

    void Save(MtlsState state);
}

/// <summary>JSON file in the agent's SYSTEM-only security folder.</summary>
public sealed class FileMtlsStateStore(string path) : IMtlsStateStore
{
    public MtlsState Load()
    {
        try
        {
            return File.Exists(path) ? JsonSerializer.Deserialize<MtlsState>(File.ReadAllText(path)) ?? new MtlsState() : new MtlsState();
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return new MtlsState();
        }
    }

    public void Save(MtlsState state)
    {
        try
        {
            Directory.CreateDirectory(Path.GetDirectoryName(path)!);
            File.WriteAllText(path, JsonSerializer.Serialize(state));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // State is an optimisation (back-off, mode memory); the next cycle works without it.
        }
    }
}

public enum CertificateEnsureOutcome
{
    /// <summary>mtls is off: nothing was done.</summary>
    Off,

    /// <summary>A valid certificate with more than the renewal window left exists.</summary>
    Valid,

    /// <summary>A recent failure: waiting for the back-off.</summary>
    BackingOff,

    /// <summary>First certificate issued.</summary>
    Issued,

    /// <summary>Certificate replaced before it expired (or after it expired).</summary>
    Renewed,

    Failed,
}

public sealed record CertificateEnsureResult(CertificateEnsureOutcome Outcome, string Detail = "");

/// <summary>
/// The agent side of mutual TLS. Called after each successful check-in with the mode from the server bootstrap. <c>off</c> does nothing (and never
/// touches the key store); <c>optional</c>/<c>required</c> issue a certificate when there is none or when 30 days remain, and present it as client
/// certificate (<see cref="ClientCertificate"/>). Failures back off (15 min doubling to 6 h) and never throw: check-in must not depend on this.
/// </summary>
public sealed class DeviceCertificateManager
{
    public static readonly TimeSpan RenewalWindow = TimeSpan.FromDays(30);
    public static readonly TimeSpan FirstBackoff = TimeSpan.FromMinutes(15);
    public static readonly TimeSpan MaxBackoff = TimeSpan.FromHours(6);

    private readonly IDeviceCertificateStore _store;
    private readonly IMtlsStateStore _stateStore;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Action<string, string>? _log;
    private readonly SemaphoreSlim _gate = new(1, 1);
    private readonly object _cacheLock = new();
    private MtlsState _state;
    private X509Certificate2? _cached;
    private string _cachedDeviceId = string.Empty;
    private DateTimeOffset _cachedAt = DateTimeOffset.MinValue;
    private string _deviceId = string.Empty;

    public DeviceCertificateManager(IDeviceCertificateStore store, IMtlsStateStore stateStore, Func<DateTimeOffset>? clock = null, Action<string, string>? log = null)
    {
        _store = store;
        _stateStore = stateStore;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _log = log;
        _state = stateStore.Load();
    }

    /// <summary>The last mode the server announced (remembered across restarts so that a restarted agent presents its certificate on the first check-in).</summary>
    public MtlsMode Mode => MtlsModeParser.Parse(_state.Mode);

    public MtlsState State => _state;

    /// <summary>The certificate for the TLS handshake: <c>null</c> when mtls is off, nothing was issued yet, or the certificate is not within its validity.</summary>
    public X509Certificate2? ClientCertificate()
    {
        if (Mode == MtlsMode.Off || string.IsNullOrEmpty(_deviceId))
        {
            return null;
        }

        lock (_cacheLock)
        {
            DateTimeOffset now = _clock();
            if (_cachedAt == DateTimeOffset.MinValue || now - _cachedAt > TimeSpan.FromMinutes(5) || _cachedDeviceId != _deviceId)
            {
                _cached = SafeFindCurrent(_deviceId);
                _cachedDeviceId = _deviceId;
                _cachedAt = now;
            }

            return _cached is not null && IsWithinValidity(_cached, now) ? _cached : null;
        }
    }

    /// <summary>Tells the manager which device it serves (known after enrolment; needed by <see cref="ClientCertificate"/>).</summary>
    public void SetDevice(string deviceId) => _deviceId = deviceId;

    public async Task<CertificateEnsureResult> EnsureAsync(MtlsMode mode, string deviceId, ICertificateIssuer issuer, CancellationToken cancellationToken)
    {
        _deviceId = deviceId;
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            string wire = MtlsModeParser.ToWire(mode);
            if (_state.Mode != wire)
            {
                _state.Mode = wire;
                _stateStore.Save(_state);
                InvalidateCache();
            }

            if (mode == MtlsMode.Off)
            {
                return new CertificateEnsureResult(CertificateEnsureOutcome.Off);
            }

            DateTimeOffset now = _clock();
            X509Certificate2? current = SafeFindCurrent(deviceId);
            bool hasUsable = current is not null && IsWithinValidity(current, now);
            if (hasUsable && current!.NotAfter.ToUniversalTime() - now.UtcDateTime > RenewalWindow)
            {
                return new CertificateEnsureResult(CertificateEnsureOutcome.Valid);
            }

            if (_state.NextAttemptUtc is { } next && now < next)
            {
                return new CertificateEnsureResult(CertificateEnsureOutcome.BackingOff, $"next attempt {next:O}");
            }

            if (!string.IsNullOrEmpty(_state.PendingKey))
            {
                SafeDiscard(_state.PendingKey);
                _state.PendingKey = null;
            }

            PendingKey? pending = null;
            try
            {
                pending = _store.CreateKeyAndCsr(deviceId);
                _state.PendingKey = pending.KeyName;
                _stateStore.Save(_state);

                IssuedCertificate issued = await issuer.RequestAsync(pending.CsrPem, cancellationToken).ConfigureAwait(false);
                X509Certificate2 installed = _store.Install(pending, issued.CertificatePem, issued.ChainPem, deviceId);
                _store.RemoveSuperseded(deviceId, installed.Thumbprint);

                _state.PendingKey = null;
                _state.Failures = 0;
                _state.NextAttemptUtc = null;
                _state.LastError = null;
                _state.LastIssuedUtc = now;
                _stateStore.Save(_state);
                InvalidateCache();
                _log?.Invoke("mtls_certificate_issued", $"serial {issued.Serial}, expires {installed.NotAfter.ToUniversalTime():O}");
                return new CertificateEnsureResult(hasUsable || current is not null ? CertificateEnsureOutcome.Renewed : CertificateEnsureOutcome.Issued, installed.Thumbprint);
            }
            catch (OperationCanceledException)
            {
                throw;
            }
            catch (Exception ex)
            {
                if (pending is not null)
                {
                    SafeDiscard(pending.KeyName);
                }

                _state.PendingKey = null;
                _state.Failures++;
                _state.NextAttemptUtc = now + Backoff(_state.Failures);
                _state.LastError = ex.Message.Length > 300 ? ex.Message[..300] : ex.Message;
                _stateStore.Save(_state);
                _log?.Invoke("mtls_certificate_failed", $"attempt {_state.Failures}: {_state.LastError}");
                return new CertificateEnsureResult(CertificateEnsureOutcome.Failed, _state.LastError);
            }
        }
        finally
        {
            _gate.Release();
        }
    }

    public static TimeSpan Backoff(int failures)
    {
        double minutes = FirstBackoff.TotalMinutes * Math.Pow(2, Math.Max(0, Math.Min(failures, 10) - 1));
        return TimeSpan.FromMinutes(Math.Min(minutes, MaxBackoff.TotalMinutes));
    }

    public static bool IsWithinValidity(X509Certificate2 certificate, DateTimeOffset now) =>
        certificate.NotBefore.ToUniversalTime() <= now.UtcDateTime.AddMinutes(5) && certificate.NotAfter.ToUniversalTime() > now.UtcDateTime;

    private void InvalidateCache()
    {
        lock (_cacheLock)
        {
            _cachedAt = DateTimeOffset.MinValue;
        }
    }

    private X509Certificate2? SafeFindCurrent(string deviceId)
    {
        try
        {
            return _store.FindCurrent(deviceId);
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            return null;
        }
    }

    private void SafeDiscard(string keyName)
    {
        try
        {
            _store.DiscardKey(keyName);
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            // An orphaned key is harmless (non-exportable, SYSTEM-only); the next attempt uses a new name.
        }
    }
}

/// <summary>The pure parts of certificate handling (unit-tested with in-memory keys).</summary>
public static class DeviceCsr
{
    public static string SubjectFor(string deviceId) => "CN=" + deviceId;

    /// <summary>A CSR with subject exactly <c>CN=&lt;deviceId&gt;</c> and no extensions, signed with ECDSA/SHA-256.</summary>
    public static string Build(ECDsa key, string deviceId)
    {
        if (string.IsNullOrWhiteSpace(deviceId) || deviceId.Any(c => c is ',' or '+' or '"' or '\\' or '<' or '>' or ';' or '=' or '#'))
        {
            throw new ArgumentException("the device id is not a valid common name", nameof(deviceId));
        }

        var request = new CertificateRequest(SubjectFor(deviceId), key, HashAlgorithmName.SHA256);
        return request.CreateSigningRequestPem();
    }

    /// <summary>Throws unless the certificate has the pending key's public key, the device's subject and is not already expired.</summary>
    public static void VerifyIssued(X509Certificate2 certificate, ECDsa pendingKey, string deviceId, DateTimeOffset now)
    {
        if (!string.Equals(certificate.GetNameInfo(X509NameType.SimpleName, false), deviceId, StringComparison.OrdinalIgnoreCase))
        {
            throw new CryptographicException("the issued certificate is for a different subject");
        }

        if (!certificate.PublicKey.ExportSubjectPublicKeyInfo().AsSpan().SequenceEqual(pendingKey.ExportSubjectPublicKeyInfo()))
        {
            throw new CryptographicException("the issued certificate does not carry the key that signed the request");
        }

        if (certificate.NotAfter.ToUniversalTime() <= now.UtcDateTime)
        {
            throw new CryptographicException("the issued certificate is already expired");
        }
    }
}

/// <summary>Parses the body of <c>POST /api/v1/device/pki/certificate</c> (with or without a <c>data</c> envelope).</summary>
public static class CertificateResponse
{
    public static IssuedCertificate Parse(string body)
    {
        try
        {
            using JsonDocument document = JsonDocument.Parse(body);
            JsonElement root = document.RootElement;
            if (root.ValueKind == JsonValueKind.Object && root.TryGetProperty("data", out JsonElement data) && data.ValueKind == JsonValueKind.Object)
            {
                root = data;
            }

            string certificate = Text(root, "certificate_pem");
            if (string.IsNullOrWhiteSpace(certificate))
            {
                throw new CertificateIssueException("the server response has no certificate_pem");
            }

            DateTimeOffset? notAfter = DateTimeOffset.TryParse(Text(root, "not_after"), System.Globalization.CultureInfo.InvariantCulture, System.Globalization.DateTimeStyles.AssumeUniversal, out DateTimeOffset parsed) ? parsed : null;
            return new IssuedCertificate(certificate, Text(root, "chain_pem"), Text(root, "serial"), notAfter, Text(root, "fingerprint_sha256"));
        }
        catch (JsonException)
        {
            throw new CertificateIssueException("the server response is not valid JSON");
        }
    }

    private static string Text(JsonElement element, string name) =>
        element.ValueKind == JsonValueKind.Object && element.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() ?? string.Empty : string.Empty;
}
