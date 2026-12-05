using System.Text.Json;

namespace Dms.Agent.SessionHelper;

/// <summary>The lock file written by the agent service (see ClassroomRuntime.LockFileContent).</summary>
internal sealed class LockContent
{
    public string Title { get; set; } = "This computer is locked";

    public string Message { get; set; } = string.Empty;

    public DateTimeOffset ExpiresAt { get; set; }
}

internal static class Program
{
    private static readonly JsonSerializerOptions Json = new() { PropertyNameCaseInsensitive = true };

    [STAThread]
    private static int Main(string[] args)
    {
        string? lockFile = null;
        for (int i = 0; i < args.Length - 1; i++)
        {
            if (args[i] == "--lock-file")
            {
                lockFile = args[i + 1];
            }
        }

        // Only the machine-wide lock directory (writable by administrators only) is trusted. A path anywhere else is refused.
        string trusted = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "ClassroomLock") + Path.DirectorySeparatorChar;
        if (lockFile is null || !Path.GetFullPath(lockFile).StartsWith(trusted, StringComparison.OrdinalIgnoreCase))
        {
            return 2;
        }

        using var single = new Mutex(true, @"Local\DmsClassroomLockHelper", out bool first);
        if (!first)
        {
            return 0;
        }

        LockContent? content = Read(lockFile);
        if (content is null)
        {
            return 0;
        }

        ApplicationConfiguration.Initialize();
        Application.Run(new LockContext(lockFile, content));
        return 0;
    }

    internal static LockContent? Read(string path)
    {
        try
        {
            LockContent? c = JsonSerializer.Deserialize<LockContent>(File.ReadAllText(path), Json);
            return c is not null && c.ExpiresAt > DateTimeOffset.UtcNow ? c : null;
        }
        catch (Exception)
        {
            return null;
        }
    }
}

/// <summary>One topmost, borderless window per monitor; polls the lock file twice a second and exits when it is gone or expired.</summary>
internal sealed class LockContext : ApplicationContext
{
    private readonly string _lockFile;
    private readonly List<Form> _forms = [];
    private readonly System.Windows.Forms.Timer _timer = new() { Interval = 500 };
    private bool _closing;

    public LockContext(string lockFile, LockContent content)
    {
        _lockFile = lockFile;
        foreach (Screen screen in Screen.AllScreens)
        {
            var form = new Form
            {
                FormBorderStyle = FormBorderStyle.None,
                StartPosition = FormStartPosition.Manual,
                Bounds = screen.Bounds,
                TopMost = true,
                ShowInTaskbar = false,
                BackColor = Color.FromArgb(15, 23, 42),
                ControlBox = false,
            };
            form.Controls.Add(new Label
            {
                Dock = DockStyle.Fill,
                TextAlign = ContentAlignment.MiddleCenter,
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 28f, FontStyle.Regular),
                Text = content.Title + Environment.NewLine + Environment.NewLine + content.Message,
            });
            form.FormClosing += (_, e) => e.Cancel = !_closing; // Alt+F4 does nothing while the lock is on
            form.Show();
            _forms.Add(form);
        }

        _timer.Tick += (_, _) => Poll();
        _timer.Start();
    }

    private void Poll()
    {
        LockContent? c = Program.Read(_lockFile);
        if (c is null)
        {
            _closing = true;
            _timer.Stop();
            foreach (Form f in _forms)
            {
                f.Close();
            }

            ExitThread();
            return;
        }

        foreach (Form f in _forms)
        {
            f.TopMost = true;
            f.Activate();
        }
    }
}
