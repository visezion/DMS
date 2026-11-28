using Dms.Freeze.Core.Protocol;

namespace Dms.Freeze.Client;

/// <summary>Settings of <see cref="FreezeEngineClient"/>. The defaults suit the DMS agent; every value can be overridden.</summary>
public sealed class FreezeClientOptions
{
    /// <summary>The pipe name without the <c>\\.\pipe\</c> prefix. Always on this computer; the engine refuses remote clients.</summary>
    public string PipeName { get; init; } = ProtocolLimits.PipeName;

    /// <summary>
    /// How long to wait for the engine to accept a connection. A service that is still starting is waited for; a service that is not
    /// running makes the call fail with <see cref="FreezeEngineUnavailableException"/> once this time has passed.
    /// </summary>
    public TimeSpan ConnectTimeout { get; init; } = TimeSpan.FromSeconds(5);

    /// <summary>Total time allowed for a read-only call (connect, send, wait for the answer). The engine's own limit is 90 seconds.</summary>
    public TimeSpan ReadTimeout { get; init; } = TimeSpan.FromSeconds(100);

    /// <summary>Total time allowed for a call that changes state. The engine's own limit is 4 minutes.</summary>
    public TimeSpan MutationTimeout { get; init; } = TimeSpan.FromSeconds(270);

    /// <summary>
    /// The local console password. Only interactive administrators need it (and only when one is configured); a client running as SYSTEM,
    /// like the DMS agent, is trusted by identity and never sends it. Never logged, never part of an exception message.
    /// </summary>
    public string? Password { get; init; }

    /// <summary>A console session token obtained by redeeming an <c>unlock_console_60m</c> recovery code (valid for 60 minutes).</summary>
    public string? RecoveryToken { get; init; }

    /// <summary>Largest response accepted.</summary>
    public int MaxResponseBytes { get; init; } = ProtocolLimits.MaxResponseBytes;

    /// <summary>Largest request the client will send (the engine's limit).</summary>
    public int MaxRequestBytes { get; init; } = ProtocolLimits.MaxRequestBytes;
}
