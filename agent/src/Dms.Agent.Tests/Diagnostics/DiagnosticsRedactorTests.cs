using System.Text.Json;
using Dms.Agent.Core.Diagnostics;
using Xunit;

namespace Dms.Agent.Tests.Diagnostics;

public sealed class DiagnosticsRedactorTests
{
    [Theory]
    [InlineData("login failed password=Hunter2!x for user", "Hunter2!x")]
    [InlineData("pwd=abc123 next", "abc123")]
    [InlineData("Password: s3cr3t value", "s3cr3t")]
    [InlineData("db_password=\"has spaces and ;semi\" end", "has spaces")]
    [InlineData("token=abcDEF123 more", "abcDEF123")]
    [InlineData("api_key=KEY-1234567 x", "KEY-1234567")]
    [InlineData("apikey: Zz9 trailing", "Zz9")]
    [InlineData("client_secret='top secret'", "top secret")]
    [InlineData("{\"password\":\"p@ss w0rd\",\"user\":\"bob\"}", "p@ss")]
    [InlineData("access_token=eyx1", "eyx1")]
    [InlineData("LicenseKey=ABCD-EFGH", "ABCD-EFGH")]
    public void Secret_assignments_lose_their_value(string text, string secret)
    {
        string result = DiagnosticsRedactor.Redact(text);
        Assert.DoesNotContain(secret, result);
        Assert.Contains(DiagnosticsRedactor.Mask, result);
    }

    [Theory]
    [InlineData(@"open C:\Users\jsmith\Documents\a.txt", @"open C:\Users\<user>\Documents\a.txt")]
    [InlineData(@"open d:\users\JSmith\x", @"open d:\users\<user>\x")]
    [InlineData(@"open \\?\C:\Users\jsmith\x", @"open \\?\C:\Users\<user>\x")]
    [InlineData("open C:/Users/jsmith/x", "open C:/Users/<user>/x")]
    [InlineData(@"open C:\Users\Ayse Kaya\x", @"open C:\Users\<user>\x")]
    [InlineData(@"open C:\Users\jsmith", @"open C:\Users\<user>")]
    [InlineData(@"open C:\Users\Public\x", @"open C:\Users\Public\x")]
    public void Profile_folder_names_are_masked(string text, string expected)
    {
        Assert.Equal(expected, DiagnosticsRedactor.Redact(text));
    }

    [Fact]
    public void Sids_are_masked_but_well_known_ones_stay()
    {
        string result = DiagnosticsRedactor.Redact("user S-1-5-21-3623811015-3361044348-30300820-1013 and S-1-5-18 and S-1-12-1-111-222-333-444");
        Assert.Equal("user <sid> and S-1-5-18 and <sid>", result);
    }

    [Theory]
    [InlineData("Account Name:\t\tjsmith\nAccount Domain: CORP", "Account Name: <account> Account Domain: <account>")]
    [InlineData("User: jsmith failed", "User: <account> failed")]
    [InlineData("logon by CORP\\jsmith denied", "logon by <account> denied")]
    [InlineData("mail to ayse.kaya@contoso.com failed", "mail to <account> failed")]
    public void Account_names_are_masked(string text, string expected)
    {
        Assert.Equal(expected, DiagnosticsRedactor.Redact(text));
    }

    [Fact]
    public void Plain_paths_and_text_are_not_destroyed_by_the_account_rules()
    {
        const string Text = @"The service C:\Windows\System32\drivers\x.sys stopped, code 0x80070005";
        Assert.Equal(Text, DiagnosticsRedactor.Redact(Text));
    }

    [Fact]
    public void The_name_stays_so_the_message_still_reads()
    {
        Assert.Equal("password=" + DiagnosticsRedactor.Mask + " rejected", DiagnosticsRedactor.Redact("password=abc rejected"));
    }

    [Theory]
    [InlineData("Authorization: Bearer abcdef0123456789abcdef", "abcdef0123456789abcdef")]
    [InlineData("header Bearer Zm9vYmFyYmF6 sent", "Zm9vYmFyYmF6")]
    [InlineData("Authorization: Basic dXNlcjpwYXNz", "dXNlcjpwYXNz")]
    [InlineData("authorization=token AbCdEf1234", "AbCdEf1234")]
    public void Authorization_values_are_removed(string text, string secret)
    {
        Assert.DoesNotContain(secret, DiagnosticsRedactor.Redact(text));
    }

    [Fact]
    public void Jwt_is_removed()
    {
        string jwt = "eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r";
        Assert.DoesNotContain("eyJhbGci", DiagnosticsRedactor.Redact("got " + jwt + " from server"));
    }

    [Fact]
    public void Connection_string_passwords_are_removed()
    {
        string result = DiagnosticsRedactor.Redact("Server=db01;Database=x;User Id=sa;Password=P@ssw0rd!;Encrypt=true");
        Assert.DoesNotContain("P@ssw0rd", result);
        Assert.Contains("Server=db01", result);
        Assert.Contains("Database=x", result);
    }

    [Fact]
    public void Url_credentials_are_removed()
    {
        string result = DiagnosticsRedactor.Redact("connect to https://admin:hunter2@files.example.org/path failed");
        Assert.DoesNotContain("hunter2", result);
        Assert.DoesNotContain("admin:", result);
        Assert.Contains("files.example.org", result);
    }

    [Fact]
    public void Long_hex_runs_are_removed()
    {
        string hex = new string('a', 16) + "0123456789abcdef";
        Assert.Equal(32, hex.Length);
        Assert.DoesNotContain(hex, DiagnosticsRedactor.Redact("key " + hex + " end"));
        string sha256 = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855";
        Assert.DoesNotContain(sha256, DiagnosticsRedactor.Redact("hash=" + sha256));
    }

    [Fact]
    public void Short_hex_and_guids_are_kept()
    {
        Assert.Equal("code 0x80070005 id 1a2b3c4d", DiagnosticsRedactor.Redact("code 0x80070005 id 1a2b3c4d"));
        string guid = "{3F2504E0-4F89-11D3-9A0C-0305E82C3301}";
        Assert.Contains(guid, DiagnosticsRedactor.Redact("class " + guid + " failed"));
    }

    [Fact]
    public void Long_base64_runs_are_removed()
    {
        string b64 = Convert.ToBase64String(Enumerable.Range(1, 48).Select(i => (byte)(i * 7)).ToArray());
        Assert.True(b64.Length >= 32);
        Assert.DoesNotContain(b64[..32], DiagnosticsRedactor.Redact("blob " + b64 + " done"));
    }

    [Fact]
    public void A_base64_run_of_31_characters_stays()
    {
        string run = "AbCdEfGhIjKlMnOpQrStUvWxYz01234";
        Assert.Equal(31, run.Length);
        Assert.Equal(run, DiagnosticsRedactor.Redact(run));
    }

    [Fact]
    public void A_long_plain_word_is_not_mistaken_for_a_secret()
    {
        string word = "SystemRuntimeInteropServicesMarshalDirectiveException";
        Assert.Equal(word, DiagnosticsRedactor.Redact(word, 400));
    }

    [Fact]
    public void Windows_paths_are_kept()
    {
        string path = @"C:\Program Files\Common Files\Microsoft Shared\VS7Debug\vs7jit.exe";
        Assert.Equal(path, DiagnosticsRedactor.Redact(path, 400));
    }

    [Fact]
    public void Text_is_truncated_after_redaction_to_the_limit()
    {
        string text = "token=SECRETSECRET " + new string('x', 500);
        string result = DiagnosticsRedactor.Redact(text, 100);
        Assert.Equal(100, result.Length);
        Assert.EndsWith("...", result);
        Assert.DoesNotContain("SECRETSECRET", result);
    }

    [Fact]
    public void A_secret_that_straddles_the_limit_is_not_cut_into_a_leak()
    {
        // Redaction happens before the cut, so a half secret can never remain.
        string text = new string('a', 90) + " password=VeryLongSecretValue123";
        string result = DiagnosticsRedactor.Redact(text, 100);
        Assert.DoesNotContain("VeryLong", result);
    }

    [Fact]
    public void Short_text_is_not_changed_and_whitespace_is_folded()
    {
        Assert.Equal("a b c", DiagnosticsRedactor.Redact("a\r\n  b\tc  "));
    }

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    public void Empty_gives_empty(string? text)
    {
        Assert.Equal(string.Empty, DiagnosticsRedactor.Redact(text));
    }

    [Fact]
    public void Control_characters_are_removed()
    {
        Assert.Equal("a b", DiagnosticsRedactor.Redact("a\u0001b".Replace('\u0001', ' ')));
        Assert.DoesNotContain('\u0007', DiagnosticsRedactor.Redact("bell\u0007 here"));
    }

    [Fact]
    public void Truncation_does_not_split_a_surrogate_pair()
    {
        string text = new string('a', 8) + "\U0001F600\U0001F600\U0001F600";
        string result = DiagnosticsRedactor.Truncate(text, 10);
        Assert.True(result.Length <= 10);
        Assert.False(char.IsHighSurrogate(result[^4]));
        Assert.EndsWith("...", result);
    }

    [Fact]
    public void A_huge_input_is_handled_quickly_and_bounded()
    {
        string text = string.Concat(Enumerable.Repeat("password=abc token=def ", 20000));
        var watch = System.Diagnostics.Stopwatch.StartNew();
        string result = DiagnosticsRedactor.Redact(text, 300);
        Assert.True(watch.ElapsedMilliseconds < 5000);
        Assert.True(result.Length <= 300);
        Assert.DoesNotContain("abc", result.Replace("password=" + DiagnosticsRedactor.Mask, string.Empty));
    }

    [Fact]
    public void SanitizeJson_drops_secret_named_properties_and_redacts_strings()
    {
        using JsonDocument document = JsonDocument.Parse("""
            {"state":"protected","recovery_key":"AAAA-BBBB","local_password":"x","api_token":"t",
             "nested":{"message":"failed password=zzz","count":3,"ok":true,"none":null},"list":["a","token=q"]}
            """);
        var result = Assert.IsType<Dictionary<string, object?>>(DiagnosticsRedactor.SanitizeJson(document.RootElement));
        Assert.Equal("protected", result["state"]);
        Assert.False(result.ContainsKey("recovery_key"));
        Assert.False(result.ContainsKey("local_password"));
        Assert.False(result.ContainsKey("api_token"));
        var nested = Assert.IsType<Dictionary<string, object?>>(result["nested"]);
        Assert.DoesNotContain("zzz", (string)nested["message"]!);
        Assert.Equal(3L, nested["count"]);
        Assert.Equal(true, nested["ok"]);
        var list = Assert.IsType<List<object?>>(result["list"]);
        Assert.Equal("a", list[0]);
        Assert.DoesNotContain("q", ((string)list[1]!).Replace("token=" + DiagnosticsRedactor.Mask, string.Empty));
    }

    [Theory]
    [InlineData("Password", true)]
    [InlineData("db_passwd", true)]
    [InlineData("PWD", true)]
    [InlineData("clientSecret", true)]
    [InlineData("api_token", true)]
    [InlineData("credentials", true)]
    [InlineData("private_key", true)]
    [InlineData("recovery_key", true)]
    [InlineData("ApiKey", true)]
    [InlineData("key", true)]
    [InlineData("bitlocker_key", true)]
    [InlineData("key_id", true)]
    [InlineData("state", false)]
    [InlineData("keyboard", false)]
    [InlineData("monkey", false)]
    [InlineData("protection_status", false)]
    public void Secret_property_names_are_recognised_without_a_timeout(string name, bool secret)
    {
        // A plain check, so a busy machine can never turn a harmless name into a dropped one.
        Assert.Equal(secret, DiagnosticsRedactor.IsSecretName(name));
    }

    [Fact]
    public void SanitizeJson_bounds_depth()
    {
        string json = string.Concat(Enumerable.Repeat("{\"a\":", 30)) + "1" + new string('}', 30);
        using JsonDocument document = JsonDocument.Parse(json, new JsonDocumentOptions { MaxDepth = 64 });
        object? result = DiagnosticsRedactor.SanitizeJson(document.RootElement);
        int depth = 0;
        while (result is Dictionary<string, object?> map && map.TryGetValue("a", out object? next))
        {
            depth++;
            result = next;
        }

        Assert.True(depth is > 0 and <= 10);
    }
}
