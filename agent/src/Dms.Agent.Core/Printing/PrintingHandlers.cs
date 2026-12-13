using Dms.Agent.Core.Jobs;

namespace Dms.Agent.Core.Printing;

/// <summary>The agent's printing jobs (<c>print_sync</c>, <c>print_capture</c>); the factory pattern of GroupPolicy/GroupPolicyHandlers.cs.</summary>
public static class PrintingHandlers
{
    public static IEnumerable<IJobHandler> Create(PrintRuntime runtime)
    {
        yield return new PrintSyncHandler(runtime.Reconciler, runtime.Ledger);
        yield return new PrintCaptureHandler(runtime.Reconciler.Platform);
    }
}
