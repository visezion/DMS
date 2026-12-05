namespace Dms.Freeze.Console;

/// <summary>Entry point of <c>dmsfreeze.exe</c>.</summary>
internal static class Program
{
    public static async Task<int> Main(string[] args)
    {
        using var cancellation = new CancellationTokenSource();
        System.Console.CancelKeyPress += (_, e) =>
        {
            e.Cancel = true;
            cancellation.Cancel();
        };

        return await new ConsoleApp(new SystemConsoleIo()).RunAsync(args, cancellation.Token).ConfigureAwait(false);
    }
}
