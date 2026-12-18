using System.Globalization;
using Dms.Desktop.Core;

namespace Dms.Desktop;

internal static class Program
{
    [STAThread]
    private static int Main(string[] args)
    {
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        Application.SetHighDpiMode(HighDpiMode.PerMonitorV2);

        var strings = new Strings(CultureInfo.CurrentUICulture);
        var options = CommandLine.Parse(args);

        if (options.SelfTest)
        {
            return RunSelfTest(options, strings);
        }

        var store = new SettingsStore(AppPaths.SettingsFile);
        var settings = store.Load();

        if (options.Server is not null)
        {
            if (ServerAddress.TryNormalize(options.Server, out var fromArg, out _))
            {
                settings.Server = fromArg;
                TrySave(store, settings);
            }
            else
            {
                MessageBox.Show(strings["BadServerArg"], strings["AppTitle"], MessageBoxButtons.OK, MessageBoxIcon.Warning);
            }
        }

        if (settings.Server.Length == 0)
        {
            using var dialog = new ServerDialog(strings, string.Empty);
            if (dialog.ShowDialog() != DialogResult.OK)
            {
                return 1;
            }

            settings.Server = dialog.Origin;
            TrySave(store, settings);
        }

        Application.Run(new MainForm(strings, store, settings, AppPaths.WebView2Folder, selfTest: null));
        return 0;
    }

    private static int RunSelfTest(CommandLineOptions options, Strings strings)
    {
        if (options.SelfTestIncomplete
            || !ServerAddress.TryNormalize(options.SelfTestUrl, out var origin, out _)
            || !Uri.TryCreate(options.SelfTestUrl, UriKind.Absolute, out var target))
        {
            Console.Error.WriteLine("Usage: --self-test <http(s) url> <out.png>");
            return 64;
        }

        var userData = Path.Combine(Path.GetTempPath(), "dms-desktop-selftest-" + Guid.NewGuid().ToString("N"));
        var settings = new AppSettings { Server = origin };
        var test = new SelfTestOptions(target.AbsoluteUri, Path.GetFullPath(options.SelfTestOutput!));

        // A settings store that points into the temp folder, so the self-test never touches the real settings.
        var store = new SettingsStore(Path.Combine(userData, "settings.json"));
        using (var form = new MainForm(strings, store, settings, Path.Combine(userData, "WebView2"), test))
        {
            Application.Run(form);
        }

        // WebView2 helper processes release the folder a moment after the window closes.
        for (var i = 0; i < 20; i++)
        {
            try
            {
                if (Directory.Exists(userData))
                {
                    Directory.Delete(userData, recursive: true);
                }

                break;
            }
            catch (IOException)
            {
                Thread.Sleep(500);
            }
            catch (UnauthorizedAccessException)
            {
                Thread.Sleep(500);
            }
        }

        return Environment.ExitCode;
    }

    private static void TrySave(SettingsStore store, AppSettings settings)
    {
        try
        {
            store.Save(settings);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Settings are a convenience; the app still works for this session.
        }
    }
}

internal sealed record SelfTestOptions(string Url, string OutputPath);
