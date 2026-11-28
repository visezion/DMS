using Dms.Freeze.Core;

namespace Dms.Freeze.Client;

/// <summary>
/// Base of every error the client SDK throws for a failed call. <see cref="Code"/> is one of the contract error codes
/// (<see cref="ErrorCodes"/>), so callers can <c>switch</c> on it without caring which subclass they caught. Cancelling a call through
/// its <see cref="CancellationToken"/> throws <see cref="OperationCanceledException"/>, not one of these.
/// </summary>
public class FreezeClientException : Exception
{
    /// <summary>Creates the exception.</summary>
    /// <param name="code">A contract error code.</param>
    /// <param name="message">What went wrong, written for an operator.</param>
    /// <param name="inner">The underlying exception, if any.</param>
    public FreezeClientException(string code, string message, Exception? inner = null)
        : base(message, inner)
    {
        Code = code;
    }

    /// <summary>A contract error code such as <c>engine_unavailable</c>, <c>unauthorized</c> or <c>state_conflict</c>.</summary>
    public string Code { get; }

    /// <summary>True when trying again later can succeed without any change by the caller (the engine is starting, busy or slow).</summary>
    public virtual bool IsTransient => false;
}

/// <summary>The engine could not be reached: the service is not running, did not accept the connection in time, or dropped it.</summary>
public sealed class FreezeEngineUnavailableException : FreezeClientException
{
    /// <summary>Creates the exception (<c>engine_unavailable</c>).</summary>
    /// <param name="message">What went wrong.</param>
    /// <param name="serviceNotRunning">The pipe does not exist at all.</param>
    /// <param name="inner">The underlying exception, if any.</param>
    public FreezeEngineUnavailableException(string message, bool serviceNotRunning = false, Exception? inner = null)
        : base(ErrorCodes.EngineUnavailable, message, inner)
    {
        ServiceNotRunning = serviceNotRunning;
    }

    /// <summary>True when the pipe does not exist at all (the service is stopped or not installed) rather than busy or broken.</summary>
    public bool ServiceNotRunning { get; }

    /// <inheritdoc/>
    public override bool IsTransient => true;
}

/// <summary>The caller may not use the engine pipe: it needs to run as SYSTEM or from an elevated (Run as administrator) process.</summary>
public sealed class FreezeNotElevatedException : FreezeClientException
{
    /// <summary>Creates the exception (<c>not_elevated</c>).</summary>
    /// <param name="message">What went wrong.</param>
    /// <param name="inner">The underlying exception, if any.</param>
    public FreezeNotElevatedException(string message, Exception? inner = null)
        : base(ErrorCodes.NotElevated, message, inner)
    {
    }
}

/// <summary>A call did not finish in time (<see cref="ReportedByEngine"/> is false) or the engine gave up on it (true).</summary>
public sealed class FreezeTimeoutException : FreezeClientException
{
    /// <summary>Creates the exception (<c>timeout</c>).</summary>
    /// <param name="message">What went wrong.</param>
    /// <param name="reportedByEngine">The engine itself reported the timeout (the work may still complete).</param>
    /// <param name="inner">The underlying exception, if any.</param>
    public FreezeTimeoutException(string message, bool reportedByEngine = false, Exception? inner = null)
        : base(ErrorCodes.Timeout, message, inner)
    {
        ReportedByEngine = reportedByEngine;
    }

    /// <summary>True when the engine reported the timeout; the operation may still complete in the background.</summary>
    public bool ReportedByEngine { get; }

    /// <inheritdoc/>
    public override bool IsTransient => true;
}

/// <summary>The engine answered, but not in a way this client understands (bad JSON, wrong request id, an oversize frame, a result of the wrong shape).</summary>
public sealed class FreezeProtocolException : FreezeClientException
{
    /// <summary>Creates the exception (<c>internal_error</c>).</summary>
    /// <param name="message">What was wrong with the answer.</param>
    /// <param name="inner">The underlying exception, if any.</param>
    public FreezeProtocolException(string message, Exception? inner = null)
        : base(ErrorCodes.InternalError, message, inner)
    {
    }
}

/// <summary>The request is larger than the engine accepts. Nothing was sent.</summary>
public sealed class FreezeRequestTooLargeException : FreezeClientException
{
    /// <summary>Creates the exception (<c>invalid_request</c>).</summary>
    /// <param name="size">Size of the request in bytes.</param>
    /// <param name="limit">The engine's limit in bytes.</param>
    public FreezeRequestTooLargeException(int size, int limit)
        : base(ErrorCodes.InvalidRequest, $"The request is {size} bytes; the engine accepts at most {limit} bytes.")
    {
        Size = size;
        Limit = limit;
    }

    /// <summary>Size of the request in bytes.</summary>
    public int Size { get; }

    /// <summary>The engine's limit in bytes.</summary>
    public int Limit { get; }
}

/// <summary>The engine understood the request and refused it or failed it. <see cref="FreezeClientException.Code"/> says why and <see cref="Details"/> may carry more.</summary>
public class FreezeApiException : FreezeClientException
{
    /// <summary>Creates the exception.</summary>
    /// <param name="code">The contract error code the engine returned.</param>
    /// <param name="message">The engine's message.</param>
    /// <param name="details">The <c>error.details</c> object, if any.</param>
    public FreezeApiException(string code, string message, IReadOnlyDictionary<string, object?>? details = null)
        : base(code, message)
    {
        Details = details ?? new Dictionary<string, object?>();
    }

    /// <summary>The <c>error.details</c> object of the response (never contains secrets); empty when there is none.</summary>
    public IReadOnlyDictionary<string, object?> Details { get; }

    /// <summary>The engine reports a restart is needed before the change takes effect (<c>restart_required</c>).</summary>
    public bool IsRestartRequired => Code == ErrorCodes.RestartRequired;

    /// <summary>True when the detail <paramref name="key"/> is the boolean <c>true</c>.</summary>
    /// <param name="key">The detail name.</param>
    protected bool DetailIsTrue(string key) => Details.TryGetValue(key, out object? value) && value is true;

    /// <summary>The detail <paramref name="key"/> as an integer, or <c>null</c> when absent or not an integer.</summary>
    /// <param name="key">The detail name.</param>
    protected long? DetailAsLong(string key) => Details.TryGetValue(key, out object? value) && value is long number ? number : null;
}

/// <summary>
/// <c>unauthorized</c>: an interactive administrator did not present the right local console password (or a valid console session
/// token), or the console is locked after too many wrong passwords. Callers running as SYSTEM never get this.
/// </summary>
public sealed class FreezeUnauthorizedException : FreezeApiException
{
    /// <summary>Creates the exception.</summary>
    /// <param name="message">The engine's message.</param>
    /// <param name="details">The <c>error.details</c> object, if any.</param>
    public FreezeUnauthorizedException(string message, IReadOnlyDictionary<string, object?>? details = null)
        : base(ErrorCodes.Unauthorized, message, details)
    {
    }

    /// <summary>A password is configured and none (or a wrong one) was supplied.</summary>
    public bool PasswordRequired => DetailIsTrue("password_required");

    /// <summary>Too many wrong passwords: the console refuses every attempt for a while.</summary>
    public bool LockedOut => DetailIsTrue("locked_out");

    /// <summary>When <see cref="LockedOut"/>: how long until another attempt is accepted.</summary>
    public TimeSpan? RetryAfter => DetailAsLong("retry_after_seconds") is { } seconds ? TimeSpan.FromSeconds(seconds) : null;
}

/// <summary><c>unsupported_api_version</c>: the engine does not speak the API version this client uses (or the other way round).</summary>
public sealed class FreezeUnsupportedApiVersionException : FreezeApiException
{
    /// <summary>Creates the exception.</summary>
    /// <param name="message">The engine's message.</param>
    /// <param name="details">The <c>error.details</c> object, if any.</param>
    public FreezeUnsupportedApiVersionException(string message, IReadOnlyDictionary<string, object?>? details = null)
        : base(ErrorCodes.UnsupportedApiVersion, message, details)
    {
    }
}
