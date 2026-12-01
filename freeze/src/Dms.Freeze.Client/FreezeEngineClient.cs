using System.Text.Json;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Protocol;

namespace Dms.Freeze.Client;

/// <summary>
/// Client of the DMS Freeze engine's local API. Each call opens its own pipe connection, sends one framed request, reads one framed
/// response and closes, so the client holds no state between calls and is safe to share between threads. The engine verifies the
/// caller's token on every request: run as SYSTEM (the agent) or from an elevated process (the console).
/// <example>
/// <code>
/// var client = new FreezeEngineClient();
/// HelloResult hello = await client.HelloAsync();
/// ProtectionReport report = await client.GetStatusAsync(new StatusRequest { IncludeRecoveryKey = true });
/// SetModeResult result = await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.Frozen, CommandId = Guid.NewGuid().ToString() });
/// </code>
/// </example>
/// </summary>
public sealed class FreezeEngineClient : IFreezeEngineClient
{
    private readonly FreezeClientOptions _options;
    private readonly IFreezeTransport _transport;

    /// <summary>Creates a client for the engine on this computer.</summary>
    /// <param name="options">Optional settings; <c>null</c> uses the defaults (pipe <c>dms-freeze-v1</c>).</param>
    public FreezeEngineClient(FreezeClientOptions? options = null)
        : this(options ?? new FreezeClientOptions(), new NamedPipeTransport((options ?? new FreezeClientOptions()).PipeName))
    {
    }

    internal FreezeEngineClient(FreezeClientOptions options, IFreezeTransport transport)
    {
        _options = options;
        _transport = transport;
    }

    /// <inheritdoc/>
    public Task<HelloResult> HelloAsync(CancellationToken cancellationToken = default) =>
        CallAsync<HelloResult>(EngineOps.Hello, null, cancellationToken);

    /// <inheritdoc/>
    public Task<ProtectionReport> GetStatusAsync(StatusRequest? request = null, CancellationToken cancellationToken = default) =>
        CallAsync<ProtectionReport>(EngineOps.GetStatus, request ?? new StatusRequest(), cancellationToken);

    /// <inheritdoc/>
    public Task<SetModeResult> SetModeAsync(SetModeRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<SetModeResult>(EngineOps.SetMode, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<ConfigureResult> ConfigureAsync(ConfigureRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<ConfigureResult>(EngineOps.Configure, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<BeginMaintenanceResult> BeginMaintenanceAsync(BeginMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<BeginMaintenanceResult>(EngineOps.BeginMaintenance, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<UpdateMaintenanceResult> UpdateMaintenanceAsync(UpdateMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<UpdateMaintenanceResult>(EngineOps.UpdateMaintenance, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<EndMaintenanceResult> EndMaintenanceAsync(EndMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<EndMaintenanceResult>(EngineOps.EndMaintenance, Require(request), cancellationToken);

    /// <inheritdoc />
    public Task<DiscardMaintenanceResult> DiscardMaintenanceAsync(DiscardMaintenanceRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<DiscardMaintenanceResult>(EngineOps.DiscardMaintenance, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<GetEventsResult> GetEventsAsync(GetEventsRequest? request = null, CancellationToken cancellationToken = default) =>
        CallAsync<GetEventsResult>(EngineOps.GetEvents, request ?? new GetEventsRequest(), cancellationToken);

    /// <inheritdoc/>
    public Task<AckEventsResult> AckEventsAsync(IEnumerable<string> eventIds, CancellationToken cancellationToken = default) =>
        CallAsync<AckEventsResult>(EngineOps.AckEvents, new AckEventsRequest { Ids = Require(eventIds).ToList() }, cancellationToken);

    /// <inheritdoc/>
    public Task<AckRecoveryKeyResult> AckRecoveryKeyAsync(string keyId, CancellationToken cancellationToken = default) =>
        CallAsync<AckRecoveryKeyResult>(EngineOps.AckRecoveryKey, new AckRecoveryKeyRequest { KeyId = Require(keyId) }, cancellationToken);

    /// <inheritdoc/>
    public Task<RecoveryChallengeResult> RecoveryChallengeAsync(string purpose, CancellationToken cancellationToken = default) =>
        CallAsync<RecoveryChallengeResult>(EngineOps.RecoveryChallenge, new RecoveryChallengeRequest { Purpose = Require(purpose) }, cancellationToken);

    /// <inheritdoc/>
    public Task<RecoveryRedeemResult> RecoveryRedeemAsync(RecoveryRedeemRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<RecoveryRedeemResult>(EngineOps.RecoveryRedeem, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<SetLocalPasswordResult> SetLocalPasswordAsync(string passwordHash, string? commandId = null, CancellationToken cancellationToken = default) =>
        CallAsync<SetLocalPasswordResult>(EngineOps.SetLocalPassword, new SetLocalPasswordRequest { PasswordHash = Require(passwordHash), CommandId = commandId }, cancellationToken);

    /// <inheritdoc/>
    public Task<DiagnosticsResult> DiagnosticsAsync(DiagnosticsRequest? request = null, CancellationToken cancellationToken = default) =>
        CallAsync<DiagnosticsResult>(EngineOps.Diagnostics, request ?? new DiagnosticsRequest(), cancellationToken);

    /// <inheritdoc/>
    public Task<ScheduleRestartResult> ScheduleRestartAsync(ScheduleRestartRequest request, CancellationToken cancellationToken = default) =>
        CallAsync<ScheduleRestartResult>(EngineOps.ScheduleRestart, Require(request), cancellationToken);

    /// <inheritdoc/>
    public Task<CancelRestartResult> CancelRestartAsync(CancellationToken cancellationToken = default) =>
        CallAsync<CancelRestartResult>(EngineOps.CancelRestart, null, cancellationToken);

    /// <inheritdoc/>
    public Task<CommitResult> CommitFileAsync(string path, CancellationToken cancellationToken = default) =>
        CallAsync<CommitResult>(EngineOps.CommitFile, new CommitFileRequest { Path = Require(path) }, cancellationToken);

    /// <inheritdoc/>
    public Task<CommitResult> CommitRegistryAsync(string key, string? value = null, CancellationToken cancellationToken = default) =>
        CallAsync<CommitResult>(EngineOps.CommitRegistry, new CommitRegistryRequest { Key = Require(key), Value = value }, cancellationToken);

    private static T Require<T>(T value)
        where T : class
    {
        ArgumentNullException.ThrowIfNull(value);
        if (value is string text && string.IsNullOrWhiteSpace(text))
        {
            throw new ArgumentException("A value is required.", nameof(value));
        }

        return value;
    }

    private TimeSpan TimeoutFor(string op)
    {
        if (op == EngineOps.Hello)
        {
            return TimeSpan.FromSeconds(Math.Min(_options.ReadTimeout.TotalSeconds, 15));
        }

        return EngineOps.Access.TryGetValue(op, out OpAccess access) && access is OpAccess.Privileged or OpAccess.SelfAuthenticating
            ? _options.MutationTimeout
            : _options.ReadTimeout;
    }

    private async Task<T> CallAsync<T>(string op, object? args, CancellationToken cancellationToken)
        where T : class
    {
        string id = Guid.NewGuid().ToString();
        byte[] request = BuildRequest(id, op, args);
        if (request.Length > _options.MaxRequestBytes)
        {
            throw new FreezeRequestTooLargeException(request.Length, _options.MaxRequestBytes);
        }

        TimeSpan timeout = TimeoutFor(op);
        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        deadline.CancelAfter(timeout);

        FrameReadResult frame;
        try
        {
            await using Stream stream = await _transport.ConnectAsync(_options.ConnectTimeout, deadline.Token).ConfigureAwait(false);
            await FrameCodec.WriteAsync(stream, request, deadline.Token).ConfigureAwait(false);

            // The first byte of the answer may take as long as the engine needs; once it starts, the rest must follow promptly.
            frame = await FrameCodec.ReadAsync(
                stream, _options.MaxResponseBytes, timeout, TimeSpan.FromSeconds(Math.Min(60, timeout.TotalSeconds)), deadline.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
        {
            throw new FreezeTimeoutException($"'{op}' did not finish within {(int)Math.Ceiling(timeout.TotalSeconds)} seconds.");
        }
        catch (IOException ex)
        {
            throw new FreezeEngineUnavailableException($"The connection to the DMS Freeze engine was lost during '{op}': {ex.Message}", inner: ex);
        }

        switch (frame.Status)
        {
            case FrameStatus.Ok:
                return ParseResponse<T>(id, op, frame.Payload!);

            case FrameStatus.Closed:
            case FrameStatus.Truncated:
                throw new FreezeEngineUnavailableException($"The DMS Freeze engine closed the connection without answering '{op}'.");

            case FrameStatus.IdleTimeout:
            case FrameStatus.ReadTimeout:
                throw new FreezeTimeoutException($"The DMS Freeze engine did not answer '{op}' in time.");

            case FrameStatus.TooLarge:
                throw new FreezeProtocolException($"The engine's answer to '{op}' is larger than the {_options.MaxResponseBytes} byte limit.");

            default:
                throw new FreezeProtocolException($"The engine sent an empty answer to '{op}'.");
        }
    }

    private byte[] BuildRequest(string id, string op, object? args)
    {
        var envelope = new EngineRequest { Id = id, Op = op };
        if (args is not null)
        {
            envelope.Args = JsonSerializer.SerializeToElement(args, args.GetType(), FreezeJson.Options);
        }

        if (!string.IsNullOrEmpty(_options.Password) || !string.IsNullOrEmpty(_options.RecoveryToken))
        {
            envelope.Auth = new AuthEnvelope
            {
                Password = string.IsNullOrEmpty(_options.Password) ? null : _options.Password,
                RecoveryToken = string.IsNullOrEmpty(_options.RecoveryToken) ? null : _options.RecoveryToken,
            };
        }

        return JsonSerializer.SerializeToUtf8Bytes(envelope, FreezeJson.Options);
    }

    private static T ParseResponse<T>(string requestId, string op, byte[] payload)
        where T : class
    {
        JsonDocument document;
        try
        {
            document = JsonDocument.Parse(payload);
        }
        catch (JsonException ex)
        {
            throw new FreezeProtocolException($"The engine's answer to '{op}' is not valid JSON.", ex);
        }

        using (document)
        {
            JsonElement root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object || !root.TryGetProperty("ok", out JsonElement okElement)
                || okElement.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
            {
                throw new FreezeProtocolException($"The engine's answer to '{op}' is not a response envelope.");
            }

            bool ok = okElement.GetBoolean();
            if (!ok)
            {
                // An envelope the engine could not parse comes back without our id; everything else must carry it.
                throw ReadError(root);
            }

            if (!root.TryGetProperty("api_version", out JsonElement version) || version.ValueKind != JsonValueKind.Number || version.GetInt32() != ProtocolLimits.ApiVersion)
            {
                throw new FreezeUnsupportedApiVersionException($"The engine answered '{op}' with an API version this client does not understand (it speaks {ProtocolLimits.ApiVersion}).");
            }

            if (!root.TryGetProperty("id", out JsonElement id) || id.ValueKind != JsonValueKind.String || id.GetString() != requestId)
            {
                throw new FreezeProtocolException($"The engine's answer to '{op}' belongs to a different request.");
            }

            if (!root.TryGetProperty("result", out JsonElement result))
            {
                throw new FreezeProtocolException($"The engine's answer to '{op}' has no result.");
            }

            try
            {
                return result.Deserialize<T>(FreezeJson.Options)
                    ?? throw new FreezeProtocolException($"The engine's answer to '{op}' has an empty result.");
            }
            catch (JsonException ex)
            {
                throw new FreezeProtocolException($"The result of '{op}' does not have the expected shape.", ex);
            }
        }
    }

    private static FreezeClientException ReadError(JsonElement root)
    {
        if (!root.TryGetProperty("error", out JsonElement error) || error.ValueKind != JsonValueKind.Object)
        {
            return new FreezeProtocolException("The engine reported a failure without saying why.");
        }

        string code = error.TryGetProperty("code", out JsonElement c) && c.ValueKind == JsonValueKind.String ? c.GetString()! : ErrorCodes.InternalError;
        string message = error.TryGetProperty("message", out JsonElement m) && m.ValueKind == JsonValueKind.String ? m.GetString()! : "The engine reported an error.";
        IReadOnlyDictionary<string, object?> details = error.TryGetProperty("details", out JsonElement d) && d.ValueKind == JsonValueKind.Object
            ? (IReadOnlyDictionary<string, object?>)ToObject(d)!
            : new Dictionary<string, object?>();

        return code switch
        {
            ErrorCodes.Unauthorized => new FreezeUnauthorizedException(message, details),
            ErrorCodes.UnsupportedApiVersion => new FreezeUnsupportedApiVersionException(message, details),
            ErrorCodes.Timeout => new FreezeTimeoutException(message, reportedByEngine: true),
            ErrorCodes.NotElevated => new FreezeNotElevatedException(message),
            _ => new FreezeApiException(code, message, details),
        };
    }

    /// <summary>Converts parsed JSON to plain .NET values (string, long, double, bool, null, List, Dictionary).</summary>
    internal static object? ToObject(JsonElement element) => element.ValueKind switch
    {
        JsonValueKind.String => element.GetString(),
        JsonValueKind.True => true,
        JsonValueKind.False => false,
        JsonValueKind.Number => element.TryGetInt64(out long whole) ? (object)whole : element.GetDouble(),
        JsonValueKind.Array => element.EnumerateArray().Select(ToObject).ToList(),
        JsonValueKind.Object => element.EnumerateObject().ToDictionary(p => p.Name, p => ToObject(p.Value)),
        _ => null,
    };
}
