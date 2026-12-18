using System.Globalization;
using Dms.Desktop.Core;
using Xunit;

namespace Dms.Desktop.Tests;

public class ServerAddressTests
{
    [Theory]
    [InlineData("http://server", "http://server")]
    [InlineData("https://dms.example", "https://dms.example")]
    [InlineData("  HTTPS://DMS.Example/  ", "https://dms.example")]
    [InlineData("https://dms.example/admin/login?x=1#top", "https://dms.example")]
    [InlineData("http://10.1.2.3:8080/some/path", "http://10.1.2.3:8080")]
    [InlineData("http://server:80/", "http://server")]
    [InlineData("https://server:443", "https://server")]
    [InlineData("http://[::1]:9000/x", "http://[::1]:9000")]
    public void Valid_addresses_reduce_to_origin(string input, string expected)
    {
        Assert.True(ServerAddress.TryNormalize(input, out var origin, out var error));
        Assert.Equal(expected, origin);
        Assert.Equal(ServerAddressError.None, error);
    }

    [Theory]
    [InlineData("", ServerAddressError.Empty)]
    [InlineData("   ", ServerAddressError.Empty)]
    [InlineData(null, ServerAddressError.Empty)]
    [InlineData("javascript:alert(1)", ServerAddressError.NotHttp)]
    [InlineData("JaVaScRiPt://x", ServerAddressError.NotHttp)]
    [InlineData("file:///C:/Windows", ServerAddressError.NotHttp)]
    [InlineData("ftp://server", ServerAddressError.NotHttp)]
    [InlineData("data:text/html,hi", ServerAddressError.NotHttp)]
    [InlineData("server", ServerAddressError.NotHttp)]
    [InlineData("http:/server", ServerAddressError.NotHttp)]
    [InlineData("http://user@server", ServerAddressError.HasCredentials)]
    [InlineData("http://user:pass@server", ServerAddressError.HasCredentials)]
    [InlineData("https://server@evil.example/", ServerAddressError.HasCredentials)]
    [InlineData("http://", ServerAddressError.Malformed)]
    [InlineData("http://ser ver", ServerAddressError.Malformed)]
    public void Invalid_addresses_are_rejected(string? input, ServerAddressError expected)
    {
        Assert.False(ServerAddress.TryNormalize(input, out var origin, out var error));
        Assert.Equal(string.Empty, origin);
        Assert.Equal(expected, error);
    }

    [Fact]
    public void NormalizeOrNull_returns_null_for_bad_input()
    {
        Assert.Null(ServerAddress.NormalizeOrNull("javascript:1"));
        Assert.Equal("http://a", ServerAddress.NormalizeOrNull("http://a/b"));
    }
}

public class OriginPolicyTests
{
    private const string Server = "https://dms.example";

    [Theory]
    [InlineData("https://dms.example/admin", true)]
    [InlineData("https://DMS.example/x?y=1", true)]
    [InlineData("https://dms.example:443/", true)]
    [InlineData("http://dms.example/admin", false)]
    [InlineData("https://dms.example:8443/", false)]
    [InlineData("https://other.example/", false)]
    [InlineData("https://dms.example.evil.test/", false)]
    [InlineData("https://sub.dms.example/", false)]
    [InlineData("javascript:alert(1)", false)]
    [InlineData("", false)]
    public void Same_origin_check(string url, bool expected)
    {
        Assert.Equal(expected, OriginPolicy.IsSameOrigin(Server, url));
    }

    [Fact]
    public void Port_is_part_of_the_origin()
    {
        Assert.True(OriginPolicy.IsSameOrigin("http://10.0.0.5:9410", "http://10.0.0.5:9410/admin"));
        Assert.False(OriginPolicy.IsSameOrigin("http://10.0.0.5:9410", "http://10.0.0.5:9411/admin"));
        Assert.False(OriginPolicy.IsSameOrigin("http://10.0.0.5:9410", "http://10.0.0.5/admin"));
    }

    [Theory]
    [InlineData("https://dms.example/admin", NavigationDecision.InApp)]
    [InlineData("https://other.example/", NavigationDecision.ExternalBrowser)]
    [InlineData("http://dms.example/", NavigationDecision.ExternalBrowser)]
    [InlineData("mailto:a@b.test", NavigationDecision.Block)]
    [InlineData("javascript:alert(1)", NavigationDecision.Block)]
    [InlineData("file:///C:/Windows/notepad.exe", NavigationDecision.Block)]
    [InlineData("ms-msdt:/id", NavigationDecision.Block)]
    [InlineData("data:text/html;charset=utf-8,<p>x</p>", NavigationDecision.InApp)]
    [InlineData("about:blank", NavigationDecision.InApp)]
    [InlineData("data:application/octet-stream;base64,AAAA", NavigationDecision.Block)]
    [InlineData("", NavigationDecision.Block)]
    [InlineData(null, NavigationDecision.Block)]
    public void Navigation_decision(string? url, NavigationDecision expected)
    {
        Assert.Equal(expected, OriginPolicy.Decide(Server, url));
    }
}

public sealed class SettingsStoreTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-desktop-tests-" + Guid.NewGuid().ToString("N"));

    public void Dispose()
    {
        if (Directory.Exists(_dir))
        {
            Directory.Delete(_dir, recursive: true);
        }
    }

    private SettingsStore Store() => new(Path.Combine(_dir, "sub", "settings.json"));

    [Fact]
    public void Missing_file_gives_defaults()
    {
        var s = Store().Load();
        Assert.Equal(string.Empty, s.Server);
        Assert.Equal(1.0, s.ZoomFactor);
        Assert.False(s.Maximized);
        Assert.Null(s.WindowWidth);
    }

    [Fact]
    public void Save_then_load_round_trips_and_creates_the_folder()
    {
        var store = Store();
        store.Save(new AppSettings
        {
            Server = "https://dms.example",
            WindowLeft = 10, WindowTop = 20, WindowWidth = 1200, WindowHeight = 800,
            Maximized = true, ZoomFactor = 1.25,
        });

        var s = store.Load();
        Assert.Equal("https://dms.example", s.Server);
        Assert.Equal(10, s.WindowLeft);
        Assert.Equal(20, s.WindowTop);
        Assert.Equal(1200, s.WindowWidth);
        Assert.Equal(800, s.WindowHeight);
        Assert.True(s.Maximized);
        Assert.Equal(1.25, s.ZoomFactor);
        Assert.False(File.Exists(store.Path + ".tmp"));
    }

    [Theory]
    [InlineData("{ not json")]
    [InlineData("")]
    [InlineData("null")]
    [InlineData("[1,2,3]")]
    [InlineData("{\"Server\": 5}")]
    public void Corrupt_json_falls_back_to_defaults(string content)
    {
        var store = Store();
        Directory.CreateDirectory(Path.GetDirectoryName(store.Path)!);
        File.WriteAllText(store.Path, content);

        var s = store.Load();
        Assert.Equal(string.Empty, s.Server);
        Assert.Equal(1.0, s.ZoomFactor);
    }

    [Fact]
    public void Unsafe_saved_server_and_wild_zoom_are_dropped()
    {
        var store = Store();
        Directory.CreateDirectory(Path.GetDirectoryName(store.Path)!);
        File.WriteAllText(store.Path, "{\"Server\":\"javascript:alert(1)\",\"ZoomFactor\":99}");

        var s = store.Load();
        Assert.Equal(string.Empty, s.Server);
        Assert.Equal(1.0, s.ZoomFactor);
    }
}

public class StringsTests
{
    [Fact]
    public void Turkish_culture_gives_turkish_text()
    {
        var tr = new Strings(new CultureInfo("tr-TR"));
        Assert.True(tr.IsTurkish);
        Assert.Equal("Yeniden dene", tr["Retry"]);
        Assert.Equal("Tamam", tr["Ok"]);
    }

    [Theory]
    [InlineData("en-US")]
    [InlineData("de-DE")]
    [InlineData("")]
    public void Other_cultures_give_english(string name)
    {
        var s = new Strings(CultureInfo.GetCultureInfo(name));
        Assert.False(s.IsTurkish);
        Assert.Equal("Retry", s["Retry"]);
    }

    [Fact]
    public void Every_key_has_both_languages_and_no_hash_sign()
    {
        foreach (var key in Strings.Keys)
        {
            var (en, tr) = Strings.Both(key);
            Assert.False(string.IsNullOrWhiteSpace(en), key);
            Assert.False(string.IsNullOrWhiteSpace(tr), key);
            Assert.DoesNotContain('#', en);
            Assert.DoesNotContain('#', tr);
        }
    }

    [Fact]
    public void Unknown_key_returns_the_key_and_errors_map_to_text()
    {
        var s = new Strings(new CultureInfo("en-US"));
        Assert.Equal("Nope", s["Nope"]);
        foreach (var e in Enum.GetValues<ServerAddressError>().Where(e => e != ServerAddressError.None))
        {
            Assert.False(string.IsNullOrEmpty(s.ForError(e)));
        }
    }

    [Fact]
    public void Offline_page_is_translated_and_encodes_the_server()
    {
        var html = OfflinePage.Build(new Strings(new CultureInfo("tr-TR")), "http://a<b>&c");
        Assert.Contains("lang=\"tr\"", html);
        Assert.Contains("Yeniden dene", html);
        Assert.Contains("http://a&lt;b&gt;&amp;c", html);
        Assert.Contains(OfflinePage.RetryMessage, html);
        Assert.Contains(OfflinePage.ChangeServerMessage, html);

        var en = OfflinePage.Build(new Strings(new CultureInfo("en-US")), "http://x");
        Assert.Contains("lang=\"en\"", en);
        Assert.Contains("Change server", en);
    }
}

public class CommandLineTests
{
    [Fact]
    public void Parses_server_and_self_test()
    {
        var o = CommandLine.Parse(new[] { "--server", "http://a", "--self-test", "http://b/admin", "out.png" });
        Assert.Equal("http://a", o.Server);
        Assert.True(o.SelfTest);
        Assert.Equal("http://b/admin", o.SelfTestUrl);
        Assert.Equal("out.png", o.SelfTestOutput);
        Assert.False(o.SelfTestIncomplete);
    }

    [Fact]
    public void Equals_form_and_incomplete_self_test()
    {
        Assert.Equal("http://a", CommandLine.Parse(new[] { "--server=http://a" }).Server);
        Assert.True(CommandLine.Parse(new[] { "--self-test", "http://b" }).SelfTestIncomplete);
        Assert.Null(CommandLine.Parse(Array.Empty<string>()).Server);
    }
}

public class WindowThemeTests
{
    [Fact]
    public void Dark_only_when_windows_apps_are_set_to_dark()
    {
        Assert.True(WindowTheme.IsDark(0));
        Assert.False(WindowTheme.IsDark(1));
        Assert.True(WindowTheme.IsDark(0L));
        // Missing or odd values mean light, the Windows default.
        Assert.False(WindowTheme.IsDark(null));
        Assert.False(WindowTheme.IsDark("0"));
    }
}
