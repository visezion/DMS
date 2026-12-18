using Dms.Desktop.Core;

namespace Dms.Desktop;

/// <summary>Small dialog that asks for the DMS server address and validates it.</summary>
internal sealed class ServerDialog : Form
{
    private readonly Strings _strings;
    private readonly TextBox _input = new();
    private readonly Label _error = new();

    public ServerDialog(Strings strings, string currentValue)
    {
        _strings = strings;

        Text = strings["ServerDialogTitle"];
        FormBorderStyle = FormBorderStyle.FixedDialog;
        StartPosition = FormStartPosition.CenterScreen;
        MaximizeBox = false;
        MinimizeBox = false;
        ShowInTaskbar = true;
        Icon = AppIcon.Load();
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(480, 170);
        Font = SystemFonts.MessageBoxFont ?? Font;

        var prompt = new Label
        {
            Text = strings["ServerDialogPrompt"],
            Left = 16, Top = 14, Width = 448, Height = 44,
        };

        _input.Left = 16;
        _input.Top = 64;
        _input.Width = 448;
        _input.Text = currentValue;
        _input.PlaceholderText = "https://dms.example";

        _error.Left = 16;
        _error.Top = 92;
        _error.Width = 448;
        _error.Height = 36;
        _error.ForeColor = Color.Firebrick;

        var ok = new Button { Text = strings["Ok"], Left = 292, Top = 132, Width = 84, DialogResult = DialogResult.None };
        var cancel = new Button { Text = strings["Cancel"], Left = 384, Top = 132, Width = 84, DialogResult = DialogResult.Cancel };
        ok.Click += (_, _) => TryAccept();

        AcceptButton = ok;
        CancelButton = cancel;
        Controls.AddRange(new Control[] { prompt, _input, _error, ok, cancel });

        Shown += (_, _) =>
        {
            _input.Focus();
            _input.SelectAll();
        };
    }

    /// <summary>The validated origin after the dialog returned OK.</summary>
    public string Origin { get; private set; } = string.Empty;

    private void TryAccept()
    {
        if (ServerAddress.TryNormalize(_input.Text, out var origin, out var error))
        {
            Origin = origin;
            DialogResult = DialogResult.OK;
            Close();
            return;
        }

        _error.Text = _strings.ForError(error);
        _input.Focus();
    }
}
