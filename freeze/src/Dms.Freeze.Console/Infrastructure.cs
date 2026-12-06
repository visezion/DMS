using System.Text;

namespace Dms.Freeze.Console;

/// <summary>Process exit codes of <c>dmsfreeze.exe</c>. Scripts can rely on them.</summary>
internal static class ExitCodes
{
    /// <summary>The command did what was asked.</summary>
    public const int Success = 0;

    /// <summary>The engine refused or failed the request (for example a state conflict, a denied exclusion, a wrong recovery code).</summary>
    public const int Refused = 1;

    /// <summary>The command line was wrong.</summary>
    public const int Usage = 2;

    /// <summary>A local console password is required or was wrong, or the console is locked.</summary>
    public const int Unauthorized = 3;

    /// <summary>The engine could not be reached (the service is not running, or it is busy).</summary>
    public const int EngineUnavailable = 4;

    /// <summary>The command must be run from an elevated prompt.</summary>
    public const int NotElevated = 5;

    /// <summary>The engine did not answer in time. A change may still have been applied.</summary>
    public const int Timeout = 6;

    /// <summary>The engine's answer could not be understood.</summary>
    public const int Protocol = 7;

    /// <summary>An unexpected failure inside the console itself.</summary>
    public const int Unexpected = 70;
}

/// <summary>The command line is wrong. The message is shown to the user, followed by the usage of the command.</summary>
internal sealed class UsageException : Exception
{
    public UsageException(string message, string? topic = null)
        : base(message)
    {
        Topic = topic;
    }

    /// <summary>The command whose usage should be shown, or <c>null</c> for the general usage.</summary>
    public string? Topic { get; }
}

/// <summary>The console's view of the terminal. A fake replaces it in tests.</summary>
internal interface IConsoleIo
{
    TextWriter Out { get; }

    TextWriter Error { get; }

    /// <summary>True when standard input is a pipe or a file (nobody can be prompted).</summary>
    bool IsInputRedirected { get; }

    /// <summary>Reads one line from standard input, or <c>null</c> at the end.</summary>
    string? ReadLine();

    /// <summary>Prompts and reads a line without echoing it. Only called when <see cref="IsInputRedirected"/> is false.</summary>
    string? ReadSecret(string prompt);
}

/// <summary>The real terminal.</summary>
internal sealed class SystemConsoleIo : IConsoleIo
{
    public TextWriter Out => System.Console.Out;

    public TextWriter Error => System.Console.Error;

    public bool IsInputRedirected => System.Console.IsInputRedirected;

    public string? ReadLine() => System.Console.In.ReadLine();

    public string? ReadSecret(string prompt)
    {
        System.Console.Error.Write(prompt);
        var builder = new StringBuilder();
        while (true)
        {
            ConsoleKeyInfo key = System.Console.ReadKey(intercept: true);
            if (key.Key == ConsoleKey.Enter)
            {
                System.Console.Error.WriteLine();
                return builder.ToString();
            }

            if (key.Key == ConsoleKey.Backspace)
            {
                if (builder.Length > 0)
                {
                    builder.Length--;
                }
            }
            else if (key.Key == ConsoleKey.Escape)
            {
                System.Console.Error.WriteLine();
                return null;
            }
            else if (!char.IsControl(key.KeyChar))
            {
                builder.Append(key.KeyChar);
            }
        }
    }
}

/// <summary>A command line split into positional arguments, flags and options with values. Unknown options are an error.</summary>
internal sealed class ParsedArgs
{
    private readonly Dictionary<string, string> _options;
    private readonly HashSet<string> _flags;

    private ParsedArgs(List<string> positionals, Dictionary<string, string> options, HashSet<string> flags)
    {
        Positionals = positionals;
        _options = options;
        _flags = flags;
    }

    public IReadOnlyList<string> Positionals { get; }

    public bool Flag(string name) => _flags.Contains(name);

    public string? Option(string name) => _options.TryGetValue(name, out string? value) ? value : null;

    /// <summary>
    /// Splits <paramref name="args"/>. <c>--name value</c> and <c>--name=value</c> are accepted for options, <c>--name</c> for flags.
    /// Anything starting with <c>--</c> that is not declared is an error, so a typo never silently does something else.
    /// </summary>
    public static ParsedArgs Parse(IEnumerable<string> args, IReadOnlySet<string> flagNames, IReadOnlySet<string> optionNames, string topic)
    {
        var positionals = new List<string>();
        var options = new Dictionary<string, string>(StringComparer.Ordinal);
        var flags = new HashSet<string>(StringComparer.Ordinal);
        string[] list = args.ToArray();

        for (int i = 0; i < list.Length; i++)
        {
            string token = list[i];
            if (!token.StartsWith("--", StringComparison.Ordinal) || token == "--")
            {
                positionals.Add(token);
                continue;
            }

            string name = token[2..];
            string? inline = null;
            int equals = name.IndexOf('=', StringComparison.Ordinal);
            if (equals >= 0)
            {
                inline = name[(equals + 1)..];
                name = name[..equals];
            }

            if (flagNames.Contains(name))
            {
                if (inline is not null)
                {
                    throw new UsageException($"--{name} does not take a value.", topic);
                }

                flags.Add(name);
            }
            else if (optionNames.Contains(name))
            {
                if (inline is null)
                {
                    if (i + 1 >= list.Length)
                    {
                        throw new UsageException($"--{name} needs a value.", topic);
                    }

                    inline = list[++i];
                }

                if (!options.TryAdd(name, inline))
                {
                    throw new UsageException($"--{name} was given more than once.", topic);
                }
            }
            else
            {
                throw new UsageException($"Unknown option --{name}.", topic);
            }
        }

        return new ParsedArgs(positionals, options, flags);
    }

    /// <summary>Parses an integer option within a range, or returns <paramref name="fallback"/> when absent.</summary>
    public int Int(string name, int min, int max, int fallback, string topic)
    {
        string? text = Option(name);
        if (text is null)
        {
            return fallback;
        }

        return ParseInt(text, min, max, $"--{name}", topic);
    }

    public static int ParseInt(string text, int min, int max, string what, string topic)
    {
        if (!int.TryParse(text, System.Globalization.NumberStyles.None, System.Globalization.CultureInfo.InvariantCulture, out int value) || value < min || value > max)
        {
            throw new UsageException($"{what} must be a whole number from {min} to {max}.", topic);
        }

        return value;
    }
}
