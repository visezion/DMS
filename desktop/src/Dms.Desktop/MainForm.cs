using System.Diagnostics;
using Dms.Desktop.Core;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace Dms.Desktop;

internal sealed class MainForm : Form
{
    // Runs before any page script. Only sets the key when no choice was made yet, so Classic stays if the user picks it.
    private const string ModernDefaultScript =
        "try{if(location.protocol.indexOf('http')===0&&window.localStorage.getItem('dms-ui')===null){window.localStorage.setItem('dms-ui','modern');}}catch(e){}";

    private const string KeyPrefix = "dms-key:";

    private const string KeyScript =
        "document.addEventListener('keydown',function(e){var k=e.key,c=e.ctrlKey,a=e.altKey,s=e.shiftKey,m=null;" +
        "if(k==='F5'&&!c&&!a){m='reload';}else if(a&&!c&&k==='ArrowLeft'){m='back';}else if(a&&!c&&k==='ArrowRight'){m='forward';}" +
        "else if(c&&s&&(k==='S'||k==='s')){m='server';}else if(c&&!a&&k==='0'){m='zoom0';}" +
        "else if(c&&!a&&(k==='+'||k==='=')){m='zoomin';}else if(c&&!a&&(k==='-'||k==='_')){m='zoomout';}" +
        "if(m&&window.chrome&&window.chrome.webview){e.preventDefault();window.chrome.webview.postMessage('dms-key:'+m);}},true);";

    // Context menu entries that make sense in a dashboard window; everything else (Inspect, Save as, Print...) is removed.
    private static readonly HashSet<string> KeptMenuItems = new(StringComparer.OrdinalIgnoreCase)
    {
        "cut", "copy", "paste", "pasteAsPlainText", "selectAll", "undo", "redo", "copyLinkLocation",
    };

    private readonly Strings _strings;
    private readonly SettingsStore _store;
    private readonly AppSettings _settings;
    private readonly string _userDataFolder;
    private readonly SelfTestOptions? _selfTest;
    private readonly WebView2 _web = new() { Dock = DockStyle.Fill };
    private readonly System.Windows.Forms.Timer? _selfTestTimeout;
    private string _origin;
    private string _startUrl;
    private bool _offlineShown;
    private bool _selfTestDone;

    public MainForm(Strings strings, SettingsStore store, AppSettings settings, string userDataFolder, SelfTestOptions? selfTest)
    {
        _strings = strings;
        _store = store;
        _settings = settings;
        _userDataFolder = userDataFolder;
        _selfTest = selfTest;
        _origin = settings.Server;
        _startUrl = selfTest?.Url ?? _origin + "/admin";

        Text = strings["AppTitle"];
        Icon = AppIcon.Load();
        MinimumSize = new Size(640, 400);
        Controls.Add(_web);

        StartPosition = FormStartPosition.Manual;
        ApplySavedBounds();

        Load += async (_, _) => await InitializeWebViewAsync();
        FormClosing += (_, _) => SaveWindowState();

        if (selfTest is not null)
        {
            _selfTestTimeout = new System.Windows.Forms.Timer { Interval = 240_000 };
            _selfTestTimeout.Tick += (_, _) => FinishSelfTest(2, "timeout");
            _selfTestTimeout.Start();
        }
    }

    // ---- Window menu and title bar ----

    // The window has no menu strip: its commands are in the window menu (click the icon, right-click the title bar or
    // press Alt+Space). Ids are multiples of 16 below 0xF000, as WM_SYSCOMMAND requires.
    private const int WmSysCommand = 0x0112;
    private const int WmNcActivate = 0x0086;
    private const int MfString = 0x0000;
    private const int MfSeparator = 0x0800;

    private static readonly (int Id, string Key, string Shortcut)[] WindowMenuItems =
    {
        (0x1000, "MenuServer", "Ctrl+Shift+S"),
        (0, "", ""),
        (0x1010, "MenuReload", "F5"),
        (0x1020, "MenuBack", "Alt+Left"),
        (0x1030, "MenuForward", "Alt+Right"),
        (0, "", ""),
        (0x1040, "MenuZoomIn", "Ctrl++"),
        (0x1050, "MenuZoomOut", "Ctrl+-"),
        (0x1060, "MenuZoomReset", "Ctrl+0"),
    };

    [System.Runtime.InteropServices.DllImport("user32.dll")]
    private static extern IntPtr GetSystemMenu(IntPtr hwnd, bool revert);

    [System.Runtime.InteropServices.DllImport("user32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode)]
    private static extern bool AppendMenu(IntPtr menu, int flags, IntPtr id, string? text);

    [System.Runtime.InteropServices.DllImport("user32.dll")]
    private static extern IntPtr SendMessage(IntPtr hwnd, int message, IntPtr wParam, IntPtr lParam);

    protected override void OnHandleCreated(EventArgs e)
    {
        base.OnHandleCreated(e);
        var menu = GetSystemMenu(Handle, false);
        if (menu != IntPtr.Zero)
        {
            AppendMenu(menu, MfSeparator, IntPtr.Zero, null);
            foreach (var (id, key, shortcut) in WindowMenuItems)
            {
                if (id == 0) { AppendMenu(menu, MfSeparator, IntPtr.Zero, null); }
                else { AppendMenu(menu, MfString, (IntPtr)id, _strings[key] + "\t" + shortcut); }
            }
        }

        ApplyWindowsTheme(repaint: false);
        Microsoft.Win32.SystemEvents.UserPreferenceChanged += OnUserPreferenceChanged;
    }

    protected override void OnHandleDestroyed(EventArgs e)
    {
        Microsoft.Win32.SystemEvents.UserPreferenceChanged -= OnUserPreferenceChanged;
        base.OnHandleDestroyed(e);
    }

    protected override void WndProc(ref Message m)
    {
        if (m.Msg == WmSysCommand)
        {
            switch ((int)((long)m.WParam & 0xFFF0))
            {
                case 0x1000: ChangeServer(); return;
                case 0x1010: HandleKeyCommand("reload"); return;
                case 0x1020: GoBack(); return;
                case 0x1030: GoForward(); return;
                case 0x1040: Zoom(+0.1); return;
                case 0x1050: Zoom(-0.1); return;
                case 0x1060: Zoom(0); return;
            }
        }

        base.WndProc(ref m);
    }

    // Switching Windows between dark and light mode updates the open window at once.
    private void OnUserPreferenceChanged(object? sender, Microsoft.Win32.UserPreferenceChangedEventArgs e)
    {
        if (e.Category is Microsoft.Win32.UserPreferenceCategory.General or Microsoft.Win32.UserPreferenceCategory.Color && IsHandleCreated)
        {
            BeginInvoke(() => ApplyWindowsTheme(repaint: true));
        }
    }

    private void ApplyWindowsTheme(bool repaint)
    {
        var dark = TitleBar.WindowsIsDark();
        BackColor = dark ? Color.FromArgb(32, 32, 32) : Color.FromArgb(243, 243, 243);
        _web.DefaultBackgroundColor = BackColor;
        if (TitleBar.Apply(Handle, dark) && repaint)
        {
            // Windows 10 repaints the title bar only when the window's active state is sent again.
            SendMessage(Handle, WmNcActivate, IntPtr.Zero, IntPtr.Zero);
            SendMessage(Handle, WmNcActivate, (IntPtr)(ContainsFocus ? 1 : 0), IntPtr.Zero);
        }
    }

    // ---- WebView2 setup ----

    private async Task InitializeWebViewAsync()
    {
        try
        {
            Directory.CreateDirectory(_userDataFolder);
            var env = await CoreWebView2Environment.CreateAsync(browserExecutableFolder: null, userDataFolder: _userDataFolder);
            await _web.EnsureCoreWebView2Async(env);
        }
        catch (WebView2RuntimeNotFoundException)
        {
            ShowRuntimeMissing();
            return;
        }
        catch (Exception ex) when (ex is System.Runtime.InteropServices.COMException or InvalidOperationException or IOException or UnauthorizedAccessException or ArgumentException)
        {
            // CreateAsync reports a missing or broken runtime as a COM error; the runtime message is the useful hint.
            ShowRuntimeMissing();
            return;
        }

        var core = _web.CoreWebView2;
        core.Settings.AreDevToolsEnabled = false;
        core.Settings.AreBrowserAcceleratorKeysEnabled = false; // we handle the keys we want in AcceleratorKeyPressed
        core.Settings.IsStatusBarEnabled = true;
        core.Settings.IsZoomControlEnabled = true;

        await core.AddScriptToExecuteOnDocumentCreatedAsync(ModernDefaultScript + KeyScript);

        core.DocumentTitleChanged += (_, _) => UpdateTitle();
        core.NavigationStarting += OnNavigationStarting;
        core.NewWindowRequested += OnNewWindowRequested;
        core.NavigationCompleted += OnNavigationCompleted;
        core.ContextMenuRequested += OnContextMenuRequested;
        core.WebMessageReceived += OnWebMessageReceived;

        if (_settings.ZoomFactor != 1.0)
        {
            _web.ZoomFactor = _settings.ZoomFactor;
        }

        core.Navigate(_startUrl);
    }

    private void ShowRuntimeMissing()
    {
        MessageBox.Show(
            this,
            _strings["RuntimeMissingBody"] + "\n\n" + _strings["RuntimeMissingName"],
            _strings["RuntimeMissingTitle"],
            MessageBoxButtons.OK,
            MessageBoxIcon.Warning);
        if (_selfTest is not null)
        {
            Environment.ExitCode = 3;
        }

        Close();
    }

    // ---- Navigation safety ----

    private void OnNavigationStarting(object? sender, CoreWebView2NavigationStartingEventArgs e)
    {
        switch (OriginPolicy.Decide(_origin, e.Uri))
        {
            case NavigationDecision.InApp:
                _offlineShown = e.Uri.StartsWith("data:", StringComparison.OrdinalIgnoreCase);
                break;
            case NavigationDecision.ExternalBrowser:
                e.Cancel = true;
                OpenInDefaultBrowser(e.Uri);
                break;
            default:
                e.Cancel = true;
                break;
        }
    }

    private void OnNewWindowRequested(object? sender, CoreWebView2NewWindowRequestedEventArgs e)
    {
        e.Handled = true; // never open a second WebView2 window
        switch (OriginPolicy.Decide(_origin, e.Uri))
        {
            case NavigationDecision.InApp:
                if (!e.Uri.StartsWith("data:", StringComparison.OrdinalIgnoreCase))
                {
                    _web.CoreWebView2.Navigate(e.Uri);
                }

                break;
            case NavigationDecision.ExternalBrowser:
                OpenInDefaultBrowser(e.Uri);
                break;
        }
    }

    private static void OpenInDefaultBrowser(string url)
    {
        if (!OriginPolicy.IsHttpUrl(url, out var uri))
        {
            return;
        }

        try
        {
            Process.Start(new ProcessStartInfo(uri.AbsoluteUri) { UseShellExecute = true });
        }
        catch (Exception ex) when (ex is System.ComponentModel.Win32Exception or InvalidOperationException)
        {
            // No default browser registered: nothing sensible to do.
        }
    }

    private void OnNavigationCompleted(object? sender, CoreWebView2NavigationCompletedEventArgs e)
    {
        if (_offlineShown)
        {
            return;
        }

        if (!e.IsSuccess && e.WebErrorStatus != CoreWebView2WebErrorStatus.OperationCanceled)
        {
            ShowOffline();
            return;
        }

        if (_selfTest is not null && e.IsSuccess)
        {
            _ = CaptureAndExitAsync(0);
        }
    }

    private void ShowOffline()
    {
        _offlineShown = true;
        _web.CoreWebView2.NavigateToString(OfflinePage.Build(_strings, _origin));
        Text = _strings["AppTitle"];
        if (_selfTest is not null)
        {
            _ = CaptureAndExitAsync(4);
        }
    }

    private void OnWebMessageReceived(object? sender, CoreWebView2WebMessageReceivedEventArgs e)
    {
        string message;
        try
        {
            message = e.TryGetWebMessageAsString();
        }
        catch (ArgumentException)
        {
            return;
        }

        if (message.StartsWith(KeyPrefix, StringComparison.Ordinal))
        {
            HandleKeyCommand(message[KeyPrefix.Length..]);
        }
        else if (!_offlineShown)
        {
            return;
        }
        else if (message == OfflinePage.RetryMessage)
        {
            _web.CoreWebView2.Navigate(_origin + "/admin");
        }
        else if (message == OfflinePage.ChangeServerMessage)
        {
            ChangeServer();
        }
    }

    private void OnContextMenuRequested(object? sender, CoreWebView2ContextMenuRequestedEventArgs e)
    {
        var items = e.MenuItems;
        for (var i = items.Count - 1; i >= 0; i--)
        {
            var item = items[i];
            if (item.Kind == CoreWebView2ContextMenuItemKind.Separator)
            {
                continue;
            }

            // Items injected by the page itself (custom commands) have no known name in our list but are not browser entries.
            if (!KeptMenuItems.Contains(item.Name))
            {
                items.RemoveAt(i);
            }
        }

        // Tidy separators left at the edges or doubled up.
        for (var i = items.Count - 1; i >= 0; i--)
        {
            var isSep = items[i].Kind == CoreWebView2ContextMenuItemKind.Separator;
            var atEdge = i == 0 || i == items.Count - 1;
            var doubled = i > 0 && items[i - 1].Kind == CoreWebView2ContextMenuItemKind.Separator;
            if (isSep && (atEdge || doubled))
            {
                items.RemoveAt(i);
            }
        }
    }

    // ---- Keyboard ----

    // WebView2 swallows key presses, so the page script reports the few shortcuts we own; browser accelerators stay off.
    private void HandleKeyCommand(string command)
    {
        switch (command)
        {
            case "reload":
                if (_offlineShown) { _web.CoreWebView2.Navigate(_origin + "/admin"); } else { _web.CoreWebView2.Reload(); }
                break;
            case "back": GoBack(); break;
            case "forward": GoForward(); break;
            case "server": ChangeServer(); break;
            case "zoom0": Zoom(0); break;
            case "zoomin": Zoom(+0.1); break;
            case "zoomout": Zoom(-0.1); break;
        }
    }

    private void GoBack()
    {
        if (_web.CoreWebView2?.CanGoBack == true) { _web.CoreWebView2.GoBack(); }
    }

    private void GoForward()
    {
        if (_web.CoreWebView2?.CanGoForward == true) { _web.CoreWebView2.GoForward(); }
    }

    private void Zoom(double delta)
    {
        if (_web.CoreWebView2 is null)
        {
            return;
        }

        var next = delta == 0 ? 1.0 : Math.Round(Math.Clamp(_web.ZoomFactor + delta, 0.25, 5.0), 2);
        _web.ZoomFactor = next;
        _settings.ZoomFactor = next;
    }

    // ---- Server address ----

    private void ChangeServer()
    {
        using var dialog = new ServerDialog(_strings, _origin);
        if (dialog.ShowDialog(this) != DialogResult.OK)
        {
            return;
        }

        _origin = dialog.Origin;
        _settings.Server = _origin;
        if (_selfTest is null)
        {
            try { _store.Save(_settings); }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException) { }
        }

        _offlineShown = false;
        _web.CoreWebView2?.Navigate(_origin + "/admin");
    }

    // ---- Title and window state ----

    private void UpdateTitle()
    {
        if (_offlineShown)
        {
            return;
        }

        var title = _web.CoreWebView2?.DocumentTitle;
        Text = string.IsNullOrWhiteSpace(title) || title.StartsWith("data:", StringComparison.OrdinalIgnoreCase)
            ? _strings["AppTitle"]
            : title;
    }

    private void ApplySavedBounds()
    {
        Size = new Size(1280, 800);
        Location = new Point(
            Math.Max(0, (Screen.PrimaryScreen?.WorkingArea.Width ?? 1280) / 2 - 640),
            Math.Max(0, (Screen.PrimaryScreen?.WorkingArea.Height ?? 800) / 2 - 400));

        if (_selfTest is not null || _settings.WindowWidth is not { } w || _settings.WindowHeight is not { } h
            || _settings.WindowLeft is not { } x || _settings.WindowTop is not { } y)
        {
            return;
        }

        var bounds = new Rectangle(x, y, Math.Max(w, MinimumSize.Width), Math.Max(h, MinimumSize.Height));
        // Ignore saved bounds from a monitor that is no longer connected.
        if (Screen.AllScreens.Any(s => s.WorkingArea.IntersectsWith(bounds)))
        {
            Bounds = bounds;
            if (_settings.Maximized)
            {
                WindowState = FormWindowState.Maximized;
            }
        }
    }

    private void SaveWindowState()
    {
        if (_selfTest is not null)
        {
            return;
        }

        var bounds = WindowState == FormWindowState.Normal ? Bounds : RestoreBounds;
        _settings.WindowLeft = bounds.Left;
        _settings.WindowTop = bounds.Top;
        _settings.WindowWidth = bounds.Width;
        _settings.WindowHeight = bounds.Height;
        _settings.Maximized = WindowState == FormWindowState.Maximized;
        try { _store.Save(_settings); }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException) { }
    }

    // ---- Self-test ----

    private async Task CaptureAndExitAsync(int exitCode)
    {
        if (_selfTestDone || _selfTest is null)
        {
            return;
        }

        _selfTestDone = true;
        try
        {
            await Task.Delay(2500); // let the page script finish drawing
            var directory = Path.GetDirectoryName(_selfTest.OutputPath);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            await using var stream = File.Create(_selfTest.OutputPath);
            await _web.CoreWebView2.CapturePreviewAsync(CoreWebView2CapturePreviewImageFormat.Png, stream);
            FinishSelfTest(exitCode, null);
        }
        catch (Exception ex)
        {
            FinishSelfTest(5, ex.GetType().Name);
        }
    }

    private void FinishSelfTest(int exitCode, string? note)
    {
        _selfTestTimeout?.Stop();
        Environment.ExitCode = exitCode;
        if (note is not null)
        {
            Console.Error.WriteLine("self-test: " + note);
        }

        Close();
    }
}
