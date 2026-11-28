using Dms.Agent.Core.Protection;
using Microsoft.Extensions.Logging;

namespace Dms.Agent.Service;

/// <summary>Adapts the host's <see cref="ILogger"/> (Windows Event Log) to the protection integration's logger.</summary>
internal sealed class LoggerProtectionLogger(ILogger logger) : IProtectionLogger
{
    public void Info(string message) => logger.LogInformation("{Message}", message);

    public void Warning(string message, Exception? exception = null) => logger.LogWarning(exception, "{Message}", message);

    public void Error(string message, Exception? exception = null) => logger.LogError(exception, "{Message}", message);
}
