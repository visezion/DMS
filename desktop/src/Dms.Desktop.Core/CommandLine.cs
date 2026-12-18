namespace Dms.Desktop.Core;

public sealed class CommandLineOptions
{
    /// <summary>Raw value of --server, or null when not given.</summary>
    public string? Server { get; init; }

    public bool SelfTest { get; init; }
    public string? SelfTestUrl { get; init; }
    public string? SelfTestOutput { get; init; }

    /// <summary>True when a --self-test was requested but its two values are missing.</summary>
    public bool SelfTestIncomplete { get; init; }
}

public static class CommandLine
{
    /// <summary>Parses "--server url" and "--self-test url out.png". Unknown arguments are ignored.</summary>
    public static CommandLineOptions Parse(IReadOnlyList<string> args)
    {
        string? server = null;
        var selfTest = false;
        string? selfUrl = null;
        string? selfOut = null;

        for (var i = 0; i < args.Count; i++)
        {
            var arg = args[i];
            if (string.Equals(arg, "--server", StringComparison.OrdinalIgnoreCase) && i + 1 < args.Count)
            {
                server = args[++i];
            }
            else if (arg.StartsWith("--server=", StringComparison.OrdinalIgnoreCase))
            {
                server = arg["--server=".Length..];
            }
            else if (string.Equals(arg, "--self-test", StringComparison.OrdinalIgnoreCase))
            {
                selfTest = true;
                if (i + 2 < args.Count)
                {
                    selfUrl = args[++i];
                    selfOut = args[++i];
                }
            }
        }

        return new CommandLineOptions
        {
            Server = server,
            SelfTest = selfTest,
            SelfTestUrl = selfUrl,
            SelfTestOutput = selfOut,
            SelfTestIncomplete = selfTest && (selfUrl is null || selfOut is null),
        };
    }
}
