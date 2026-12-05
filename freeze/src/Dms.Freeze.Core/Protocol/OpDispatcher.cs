using System.Diagnostics;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Engine;

namespace Dms.Freeze.Core.Protocol;

/// <summary>Tunables of <see cref="OpDispatcher"/>. The defaults are the production values.</summary>
public sealed class OpDispatcherOptions
{
    /// <summary>Longest a read-only operation may run before the caller gets <c>timeout</c>.</summary>
    public TimeSpan ReadTimeout { get; init; } = TimeSpan.FromSeconds(90);

    /// <summary>Longest a state changing operation may run before the caller gets <c>timeout</c>.</summary>
    public TimeSpan MutationTimeout { get; init; } = TimeSpan.FromMinutes(4);

    /// <summary>Longest <c>hello</c> may run.</summary>
    public TimeSpan HelloTimeout { get; init; } = TimeSpan.FromSeconds(10);

    /// <summary>Reported to clients by <c>hello</c>: the largest request frame the server accepts.</summary>
    public int MaxRequestBytes { get; init; } = ProtocolLimits.MaxRequestBytes;
}

/// <summary>One handled request, for the service log. Never carries arguments or credentials.</summary>
public sealed record RequestLogEntry(string? Id, string? Op, string Caller, CallerKind CallerKind, bool Ok, string? ErrorCode, TimeSpan Duration);

/// <summary>
/// Turns one request frame into one response frame: validates the envelope, checks who is calling, runs the engine operation under a
/// time limit and maps every failure to a contract error code. It never throws for a bad request, never echoes arguments or
/// credentials and never leaks the text of an unexpected exception (the caller gets <c>internal_error</c> with an incident id that
/// is also written to the service log).
/// <para>
/// Authorisation per request (the pipe ACL already limits who can connect): the caller must be SYSTEM or an elevated Administrator.
/// SYSTEM (the DMS agent) is trusted by identity. An interactive Administrator must additionally present the local console password,
/// or a console session token from an <c>unlock_console_60m</c> recovery code, for every state changing operation when a password
/// is configured. Asking for the recovery key counts as state changing.
/// </para>
/// </summary>
public sealed class OpDispatcher
{
    private const int MaxOpLength = 64;

    private static readonly JsonDocumentOptions DocumentOptions = new()
    {
        MaxDepth = 32,
        AllowTrailingCommas = false,
        CommentHandling = JsonCommentHandling.Disallow,
    };

    // Arguments an operation cannot do without (the engine validates their values).
    private static readonly IReadOnlyDictionary<string, string[]> RequiredArguments = new Dictionary<string, string[]>(StringComparer.Ordinal)
    {
        [EngineOps.SetMode] = ["mode"],
        [EngineOps.RecoveryChallenge] = ["purpose"],
        [EngineOps.RecoveryRedeem] = ["challenge", "code"],
        [EngineOps.AckEvents] = ["ids"],
        [EngineOps.AckRecoveryKey] = ["key_id"],
        [EngineOps.SetLocalPassword] = ["password_hash"],
        [EngineOps.CommitFile] = ["path"],
        [EngineOps.CommitRegistry] = ["key"],
    };

    private readonly FreezeEngine _engine;
    private readonly OpDispatcherOptions _options;
    private readonly Action<RequestLogEntry>? _requestLog;
    private readonly Action<string, Exception>? _unexpectedError;

    public OpDispatcher(
        FreezeEngine engine,
        OpDispatcherOptions? options = null,
        Action<RequestLogEntry>? requestLog = null,
        Action<string, Exception>? unexpectedError = null)
    {
        _engine = engine;
        _options = options ?? new OpDispatcherOptions();
        _requestLog = requestLog;
        _unexpectedError = unexpectedError;
    }

    /// <summary>What is known about the request so far (so a failure can still name the request id and operation).</summary>
    private sealed class RequestContext
    {
        public string? Id { get; set; }

        public string? Op { get; set; }
    }

    /// <summary>The wire form of <see cref="HandleAsync"/>.</summary>
    public async Task<byte[]> HandleRawAsync(ReadOnlyMemory<byte> payload, CallerInfo caller, CancellationToken cancellationToken)
    {
        EngineResponse response = await HandleAsync(payload, caller, cancellationToken).ConfigureAwait(false);
        byte[] bytes = FreezeJson.SerializeToUtf8(response);
        if (bytes.Length > ProtocolLimits.MaxResponseBytes)
        {
            bytes = FreezeJson.SerializeToUtf8(EngineResponse.Failure(
                response.Id, ErrorCodes.InternalError, "The result is too large to return over the local API."));
        }

        return bytes;
    }

    /// <summary>Handles one request. Throws only <see cref="OperationCanceledException"/> when <paramref name="cancellationToken"/> is cancelled.</summary>
    public async Task<EngineResponse> HandleAsync(ReadOnlyMemory<byte> payload, CallerInfo caller, CancellationToken cancellationToken)
    {
        var watch = Stopwatch.StartNew();
        var context = new RequestContext();
        EngineResponse response;
        try
        {
            response = await DispatchAsync(payload, caller, context, cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (FreezeException ex)
        {
            response = EngineResponse.Failure(context.Id, ex.Code, ex.Message, ex.Details);
        }
        catch (Exception ex)
        {
            response = UnexpectedFailure(context, ex);
        }

        _requestLog?.Invoke(new RequestLogEntry(context.Id, context.Op, caller.Name, caller.Kind, response.Ok, response.Error?.Code, watch.Elapsed));
        return response;
    }

    private async Task<EngineResponse> DispatchAsync(
        ReadOnlyMemory<byte> payload, CallerInfo caller, RequestContext context, CancellationToken cancellationToken)
    {
        JsonDocument document;
        try
        {
            document = JsonDocument.Parse(payload, DocumentOptions);
        }
        catch (JsonException)
        {
            return EngineResponse.Failure(null, ErrorCodes.InvalidRequest, "The request is not valid JSON.");
        }

        using (document)
        {
            JsonElement root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object)
            {
                return EngineResponse.Failure(null, ErrorCodes.InvalidRequest, "The request must be a JSON object.");
            }

            // id: echoed in every later response, so it is validated first.
            string? id = ReadString(root, "id", ProtocolLimits.MaxIdLength);
            if (id is null)
            {
                return EngineResponse.Failure(null, ErrorCodes.InvalidRequest,
                    $"'id' is required and must be a string of 1 to {ProtocolLimits.MaxIdLength} characters.");
            }

            context.Id = id;

            if (!root.TryGetProperty("api_version", out JsonElement versionElement)
                || versionElement.ValueKind != JsonValueKind.Number || !versionElement.TryGetInt32(out int version))
            {
                return EngineResponse.Failure(id, ErrorCodes.InvalidRequest, "'api_version' is required and must be an integer.");
            }

            if (version != ProtocolLimits.ApiVersion)
            {
                return EngineResponse.Failure(id, ErrorCodes.UnsupportedApiVersion,
                    $"API version {version} is not supported; this engine speaks version {ProtocolLimits.ApiVersion}.",
                    new Dictionary<string, object?> { ["requested"] = version, ["supported"] = new[] { ProtocolLimits.ApiVersion } });
            }

            string? op = ReadString(root, "op", MaxOpLength);
            if (op is null)
            {
                return EngineResponse.Failure(id, ErrorCodes.InvalidRequest, $"'op' is required and must be a string of 1 to {MaxOpLength} characters.");
            }

            context.Op = Sanitize(op);
            if (!EngineOps.Access.TryGetValue(op, out OpAccess access))
            {
                return EngineResponse.Failure(id, ErrorCodes.InvalidRequest, $"Unknown operation '{context.Op}'.",
                    new Dictionary<string, object?> { ["operations"] = EngineOps.All });
            }

            JsonElement? args = null;
            if (root.TryGetProperty("args", out JsonElement argsElement) && argsElement.ValueKind != JsonValueKind.Null)
            {
                if (argsElement.ValueKind != JsonValueKind.Object)
                {
                    return EngineResponse.Failure(id, ErrorCodes.InvalidRequest, "'args' must be a JSON object.");
                }

                args = argsElement;
            }

            AuthEnvelope? auth = ReadAuth(root);

            // Who is calling.
            if (!caller.IsAuthorised)
            {
                return CallerDenied(id, caller);
            }

            using IDisposable actor = FreezeEngine.BeginActorScope($"{caller.Name} ({caller.Kind})");

            if (access == OpAccess.Privileged)
            {
                await RequirePrivilegeAsync(caller, auth, cancellationToken).ConfigureAwait(false);
            }

            if (RequiredArguments.TryGetValue(op, out string[]? required))
            {
                RequireArguments(args, op, required);
            }

            bool mutating = access is OpAccess.Privileged or OpAccess.SelfAuthenticating;
            TimeSpan timeout = op == EngineOps.Hello ? _options.HelloTimeout : mutating ? _options.MutationTimeout : _options.ReadTimeout;

            object? result = await RunWithTimeoutAsync(op, timeout, mutating,
                token => ExecuteAsync(op, args, caller, auth, token), cancellationToken).ConfigureAwait(false);
            return EngineResponse.Success(id, result);
        }
    }

    private async Task<object?> ExecuteAsync(string op, JsonElement? args, CallerInfo caller, AuthEnvelope? auth, CancellationToken token)
    {
        switch (op)
        {
            case EngineOps.Hello:
                return _engine.Hello(_options.MaxRequestBytes, EngineOps.All);

            case EngineOps.GetStatus:
                {
                    StatusRequest request = Bind<StatusRequest>(args, op);
                    if (request.IncludeRecoveryKey)
                    {
                        // The recovery key can mint recovery codes, so an interactive administrator needs the same proof as for a change.
                        await RequirePrivilegeAsync(caller, auth, token).ConfigureAwait(false);
                    }

                    return await _engine.GetStatusAsync(request, token).ConfigureAwait(false);
                }

            case EngineOps.GetEvents:
                {
                    GetEventsRequest request = Bind<GetEventsRequest>(args, op);
                    return new GetEventsResult { Events = _engine.GetEvents(request).ToList(), UnackedCount = _engine.UnackedEventCount };
                }

            case EngineOps.Diagnostics:
                return await _engine.DiagnosticsAsync(Bind<DiagnosticsRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.RecoveryChallenge:
                return _engine.RecoveryChallenge(Bind<RecoveryChallengeRequest>(args, op));

            case EngineOps.RecoveryRedeem:
                return await _engine.RecoveryRedeemAsync(Bind<RecoveryRedeemRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.SetMode:
                return await _engine.SetModeAsync(Bind<SetModeRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.Configure:
                return await _engine.ConfigureAsync(Bind<ConfigureRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.BeginMaintenance:
                return await _engine.BeginMaintenanceAsync(Bind<BeginMaintenanceRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.UpdateMaintenance:
                return await _engine.UpdateMaintenanceAsync(Bind<UpdateMaintenanceRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.EndMaintenance:
                return await _engine.EndMaintenanceAsync(Bind<EndMaintenanceRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.DiscardMaintenance:
                return await _engine.DiscardMaintenanceAsync(Bind<DiscardMaintenanceRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.AckEvents:
                return await _engine.AckEventsAsync(Bind<AckEventsRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.AckRecoveryKey:
                return await _engine.AckRecoveryKeyAsync(Bind<AckRecoveryKeyRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.SetLocalPassword:
                return await _engine.SetLocalPasswordAsync(Bind<SetLocalPasswordRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.ScheduleRestart:
                return await _engine.ScheduleRestartAsync(Bind<ScheduleRestartRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.CancelRestart:
                return await _engine.CancelRestartAsync(token).ConfigureAwait(false);

            case EngineOps.CommitFile:
                return await _engine.CommitFileAsync(Bind<CommitFileRequest>(args, op), token).ConfigureAwait(false);

            case EngineOps.CommitRegistry:
                return await _engine.CommitRegistryAsync(Bind<CommitRegistryRequest>(args, op), token).ConfigureAwait(false);

            default:
                // Unreachable: the operation table and this switch are kept in step by a test.
                throw new FreezeException(ErrorCodes.InvalidRequest, $"Unknown operation '{Sanitize(op)}'.");
        }
    }

    private async Task RequirePrivilegeAsync(CallerInfo caller, AuthEnvelope? auth, CancellationToken cancellationToken)
    {
        if (caller.Kind == CallerKind.System)
        {
            return;
        }

        await _engine.AuthorizeInteractiveAsync(auth?.Password, auth?.RecoveryToken, cancellationToken).ConfigureAwait(false);
    }

    private static EngineResponse CallerDenied(string id, CallerInfo caller) => caller.Kind switch
    {
        CallerKind.NotElevated => EngineResponse.Failure(id, ErrorCodes.NotElevated,
            "This command needs an elevated administrator. Run it from a prompt started with 'Run as administrator'."),
        CallerKind.Network => EngineResponse.Failure(id, ErrorCodes.Unauthorized, "Remote callers are not allowed."),
        _ => EngineResponse.Failure(id, ErrorCodes.Unauthorized, "Only SYSTEM and elevated administrators may call the DMS Freeze engine."),
    };

    /// <summary>Runs the work under a time limit that holds even if the work ignores cancellation.</summary>
    private static async Task<object?> RunWithTimeoutAsync(
        string op, TimeSpan timeout, bool mutating, Func<CancellationToken, Task<object?>> work, CancellationToken cancellationToken)
    {
        using var workCancellation = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        using var delayCancellation = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);

        // Task.Run: a first, synchronous stretch of the work must not be able to block this method past the time limit.
        Task<object?> task = Task.Run(() => work(workCancellation.Token), CancellationToken.None);
        Task delay = Task.Delay(timeout, delayCancellation.Token);

        Task finished = await Task.WhenAny(task, delay).ConfigureAwait(false);
        if (finished == task)
        {
            await delayCancellation.CancelAsync().ConfigureAwait(false);
            return await task.ConfigureAwait(false);
        }

        // Either the caller went away or the time limit passed. Ask the work to stop and make sure nothing is left unobserved.
        await workCancellation.CancelAsync().ConfigureAwait(false);
        _ = task.ContinueWith(
            static t => _ = t.Exception,
            CancellationToken.None,
            TaskContinuationOptions.OnlyOnFaulted | TaskContinuationOptions.ExecuteSynchronously,
            TaskScheduler.Default);

        cancellationToken.ThrowIfCancellationRequested();
        int seconds = (int)Math.Ceiling(timeout.TotalSeconds);
        string hint = mutating
            ? " It may still complete; read the status before repeating it, or repeat it with the same command_id."
            : string.Empty;
        throw new FreezeException(ErrorCodes.Timeout,
            $"'{op}' did not finish within {seconds} seconds and was cancelled.{hint}",
            new Dictionary<string, object?> { ["op"] = op, ["timeout_seconds"] = seconds });
    }

    private EngineResponse UnexpectedFailure(RequestContext context, Exception exception)
    {
        string incident = Guid.NewGuid().ToString("N")[..8];
        try
        {
            _unexpectedError?.Invoke($"incident {incident}: unexpected error while handling '{context.Op}'", exception);
        }
        catch (Exception)
        {
            // Logging must never turn a failed request into a crashed connection.
        }

        return EngineResponse.Failure(context.Id, ErrorCodes.InternalError,
            $"The engine hit an unexpected error (incident {incident}). See the DMS Freeze engine log.",
            new Dictionary<string, object?> { ["incident"] = incident });
    }

    private static string? ReadString(JsonElement root, string name, int maxLength)
    {
        if (!root.TryGetProperty(name, out JsonElement element) || element.ValueKind != JsonValueKind.String)
        {
            return null;
        }

        string? text = element.GetString();
        return text is { Length: > 0 } && text.Length <= maxLength ? text : null;
    }

    private static AuthEnvelope? ReadAuth(JsonElement root)
    {
        if (!root.TryGetProperty("auth", out JsonElement element) || element.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (element.ValueKind != JsonValueKind.Object)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, "'auth' must be a JSON object.");
        }

        return new AuthEnvelope
        {
            Password = ReadSecret(element, "password"),
            RecoveryToken = ReadSecret(element, "recovery_token"),
        };
    }

    private static string? ReadSecret(JsonElement auth, string name)
    {
        if (!auth.TryGetProperty(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (value.ValueKind != JsonValueKind.String)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"'auth.{name}' must be a string.");
        }

        string text = value.GetString()!;
        if (text.Length > ProtocolLimits.MaxSecretLength)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"'auth.{name}' is too long.");
        }

        return text;
    }

    private static void RequireArguments(JsonElement? args, string op, string[] names)
    {
        foreach (string name in names)
        {
            if (args is not { ValueKind: JsonValueKind.Object } arguments
                || !arguments.TryGetProperty(name, out JsonElement value)
                || value.ValueKind is JsonValueKind.Null or JsonValueKind.Undefined)
            {
                throw new FreezeException(ErrorCodes.InvalidRequest, $"'{name}' is required for {op}.");
            }
        }
    }

    private static T Bind<T>(JsonElement? args, string op)
        where T : new()
    {
        if (args is null)
        {
            return new T();
        }

        try
        {
            return args.Value.Deserialize<T>(FreezeJson.Options) ?? new T();
        }
        catch (JsonException ex)
        {
            // The path names the offending argument; the exception text could echo values, so it is not forwarded.
            string path = string.IsNullOrEmpty(ex.Path) ? string.Empty : $" (at {Sanitize(ex.Path)})";
            throw new FreezeException(ErrorCodes.InvalidRequest, $"The arguments of '{op}' are not valid{path}.");
        }
        catch (NotSupportedException)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"The arguments of '{op}' are not valid.");
        }
    }

    /// <summary>Makes untrusted text safe to put in a message: printable characters only, bounded length.</summary>
    internal static string Sanitize(string? text)
    {
        if (string.IsNullOrEmpty(text))
        {
            return string.Empty;
        }

        var builder = new StringBuilder(Math.Min(text.Length, MaxOpLength));
        foreach (char c in text)
        {
            if (builder.Length >= MaxOpLength)
            {
                break;
            }

            builder.Append(char.IsControl(c) ? '?' : c);
        }

        return builder.ToString();
    }
}
