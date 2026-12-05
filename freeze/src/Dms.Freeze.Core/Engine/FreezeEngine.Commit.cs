using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

public sealed partial class FreezeEngine
{
    // ------------------------------------------------------------------------------------------------------------
    // File and registry commit: make one change from the overlay permanent without thawing the device.
    // The same deny-list as for exclusions applies: committing into protected system locations is a maintenance session's job.
    // ------------------------------------------------------------------------------------------------------------

    public Task<CommitResult> CommitFileAsync(CommitFileRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        ExclusionEntry entry = ValidateCommitTarget(() => _policy.ValidateFile(request.Path, "commit"));

        return ExecuteAsync("commit_file", null, false, async _ =>
        {
            IProtectionProvider provider = await RequireCommitProviderAsync(ProviderFeatures.CommitFile, cancellationToken).ConfigureAwait(false);
            ProviderOpResult result = await provider.CommitFileAsync(entry.Path, cancellationToken).ConfigureAwait(false);
            if (!result.Success)
            {
                throw ProviderFailure(result);
            }

            Emit("file_committed", EventSeverity.Warning, new Dictionary<string, object?> { ["path"] = entry.Path });
            return new CommitResult { Target = entry.Path };
        }, cancellationToken);
    }

    public Task<CommitResult> CommitRegistryAsync(CommitRegistryRequest request, CancellationToken cancellationToken)
    {
        EnsureInitialised();
        ExclusionEntry entry = ValidateCommitTarget(() => _policy.ValidateRegistry(request.Key, "commit"));

        return ExecuteAsync("commit_registry", null, false, async _ =>
        {
            IProtectionProvider provider = await RequireCommitProviderAsync(ProviderFeatures.CommitRegistry, cancellationToken).ConfigureAwait(false);
            ProviderOpResult result = await provider.CommitRegistryAsync(entry.Path, request.Value, cancellationToken).ConfigureAwait(false);
            if (!result.Success)
            {
                throw ProviderFailure(result);
            }

            Emit("registry_committed", EventSeverity.Warning, new Dictionary<string, object?> { ["key"] = entry.Path, ["value"] = request.Value });
            return new CommitResult { Target = request.Value is { Length: > 0 } ? $"{entry.Path}\\{request.Value}" : entry.Path };
        }, cancellationToken);
    }

    private static ExclusionEntry ValidateCommitTarget(Func<ExclusionEntry> validate)
    {
        try
        {
            return validate();
        }
        catch (FreezeException ex) when (ex.Code == ErrorCodes.ExclusionDenied)
        {
            throw new FreezeException(ErrorCodes.ExclusionDenied,
                ex.Message + " Changes to protected system locations are made through a maintenance session, not through a commit.", ex.Details);
        }
    }

    private async Task<IProtectionProvider> RequireCommitProviderAsync(ProviderFeatures feature, CancellationToken cancellationToken)
    {
        ProviderSelection selection = await _selector.SelectAsync(PreferredProvider(_state), cancellationToken).ConfigureAwait(false);
        IProtectionProvider provider = selection.RequireProvider();
        if (selection.ActiveCapability is null || !selection.ActiveCapability.Features.HasFlag(feature))
        {
            throw new FreezeException(ErrorCodes.ProviderUnavailable, $"The {provider.Id} provider does not support {feature}.");
        }

        return provider;
    }
}
