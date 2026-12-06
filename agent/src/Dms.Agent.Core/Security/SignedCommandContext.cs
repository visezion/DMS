using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Security;

/// <summary>
/// Carries the verified, signed command that is currently being executed so a handler that must persist
/// privileged content for later (startup restore manifests) can store the server signature with it.
/// Flows with the async execution context; it is null outside a verified job.
/// </summary>
public static class SignedCommandContext
{
    private static readonly AsyncLocal<SignedCommandDto?> CurrentCommand = new();

    public static SignedCommandDto? Current
    {
        get => CurrentCommand.Value;
        set => CurrentCommand.Value = value;
    }
}
