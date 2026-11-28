using Dms.Freeze.Core;
using Dms.Freeze.Core.Providers.Uwf;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// The scripts the UWF provider sends to PowerShell only run on a real device, and the test that hands them to the real PowerShell
/// parser is opt-in (<c>DMS_FREEZE_VM_TESTS=1</c>). These tests run in every build instead: they pin the overlay decision of finding S-7
/// in the script text, and a cheap stand-in for the parser (balanced delimiters) guards against a typo. Neither is a substitute for
/// the real parse test or for a run on a device.
/// </summary>
public class UwfScriptTests
{
    [Fact]
    public void The_overlay_script_accepts_an_unchanged_type_and_size_while_the_filter_is_on_and_still_refuses_a_different_one()
    {
        string script = UwfScripts.Overlay;
        int whileEnabled = script.IndexOf("$f.CurrentEnabled -eq $true", StringComparison.Ordinal);
        int whileDisabled = script.IndexOf("$cfg = Get-CimInstance", StringComparison.Ordinal);
        Assert.True(whileEnabled > 0 && whileDisabled > whileEnabled, "the overlay script no longer has the expected two branches");

        string enabledBranch = script[whileEnabled..whileDisabled];

        // It compares with the NEXT session's UWF_OverlayConfig, and an unreadable value is never "equal" ...
        Assert.Contains("UWF_OverlayConfig -Filter 'CurrentSession = False'", enabledBranch, StringComparison.Ordinal);
        Assert.Contains("$null -ne $next.Type -and [uint32]$next.Type -eq [uint32]$in.type", enabledBranch, StringComparison.Ordinal);
        Assert.Contains("$null -ne $next.MaximumSize -and [uint32]$next.MaximumSize -eq [uint32]$in.max_size_mb", enabledBranch, StringComparison.Ordinal);

        // ... records a success when nothing differs, refuses (state_conflict) otherwise ...
        Assert.Contains("Add-Step 'overlay.config' $true 'unchanged", enabledBranch, StringComparison.Ordinal);
        Assert.Contains("Add-Step 'overlay.config' $false 'filter_enabled_in_current_session", enabledBranch, StringComparison.Ordinal);
        Assert.Equal(ErrorCodes.StateConflict, UwfProtectionProvider.MapFailureCode("filter_enabled_in_current_session: UWF is enabled in the current session"));

        // ... and never sets anything while the filter is on.
        Assert.DoesNotContain("Invoke-Uwf", enabledBranch, StringComparison.Ordinal);
        Assert.DoesNotContain("SetType", enabledBranch, StringComparison.Ordinal);
        Assert.DoesNotContain("SetMaximumSize", enabledBranch, StringComparison.Ordinal);

        // While the filter is off nothing changes: the settings are written and every result is a step.
        string disabledBranch = script[whileDisabled..];
        Assert.Contains("Invoke-Uwf $cfg 'SetMaximumSize'", disabledBranch, StringComparison.Ordinal);
        Assert.Contains("Invoke-Uwf $cfg 'SetType'", disabledBranch, StringComparison.Ordinal);
    }

    [Fact]
    public void Every_script_has_balanced_delimiters()
    {
        var scripts = new Dictionary<string, string>
        {
            ["read"] = UwfScripts.Read,
            ["feature"] = UwfScripts.FeatureState,
            ["configure_next_session"] = UwfScripts.ConfigureNextSession,
            ["file_exclusions"] = UwfScripts.FileExclusions,
            ["registry_exclusions"] = UwfScripts.RegistryExclusions,
            ["overlay"] = UwfScripts.Overlay,
            ["servicing"] = UwfScripts.Servicing,
            ["commit_file"] = UwfScripts.CommitFile,
            ["commit_registry"] = UwfScripts.CommitRegistry,
            ["safe_restart"] = UwfScripts.SafeRestart,
        };

        foreach ((string name, string body) in scripts)
        {
            string? problem = FindUnbalancedDelimiter(body);
            Assert.True(problem is null, $"script '{name}': {problem}");
        }
    }

    [Theory]
    [InlineData("if ($a) { Write-Output 'x' }", true)]
    [InlineData("$x = 'a } b ( c [ d'", true)]                                          // delimiters inside a single quoted string do not count
    [InlineData("$x = \"a } $($y) { b\"", true)]                                        // nor inside a double quoted one
    [InlineData("$x = 'it''s }'", true)]                                                // a doubled quote stays inside the string
    [InlineData("$x = \"CurrentSession = False AND DriveLetter = '$drive'\"", true)]    // a single quote inside a double quoted string
    [InlineData("$x = 1 # a comment with a } and an apostrophe '\n$y = 2", true)]
    [InlineData("if ($a) { Write-Output 1 ", false)]                                    // never closed
    [InlineData("if ($a) { Write-Output 1 } }", false)]                                 // closed twice
    [InlineData("foo(1]", false)]                                                       // the wrong closing delimiter
    [InlineData("$x = 'never closed", false)]
    public void The_delimiter_check_finds_what_it_is_meant_to_find(string script, bool balanced) =>
        Assert.Equal(balanced, FindUnbalancedDelimiter(script) is null);

    /// <summary>
    /// Braces, parentheses and brackets outside string literals and comments must pair up. Returns what is wrong, or <c>null</c>.
    /// Only the syntax the scripts use is understood: quoted strings (with <c>''</c> and the backtick escape) and <c>#</c> comments.
    /// </summary>
    private static string? FindUnbalancedDelimiter(string script)
    {
        var open = new Stack<(char Delimiter, int Line)>();
        int line = 1;
        for (int i = 0; i < script.Length; i++)
        {
            char c = script[i];
            switch (c)
            {
                case '\n':
                    line++;
                    break;

                case '#':
                    while (i + 1 < script.Length && script[i + 1] != '\n')
                    {
                        i++;
                    }

                    break;

                case '\'':
                case '"':
                    int startedOn = line;
                    i++;
                    while (i < script.Length && script[i] != c)
                    {
                        if (script[i] == '\n')
                        {
                            line++;
                        }
                        else if (c == '"' && script[i] == '`')
                        {
                            i++;
                        }

                        i++;
                    }

                    if (i >= script.Length)
                    {
                        return $"the string that starts on line {startedOn} is never closed";
                    }

                    break;

                case '{':
                case '(':
                case '[':
                    open.Push((c, line));
                    break;

                case '}':
                case ')':
                case ']':
                    if (open.Count == 0 || !Pairs(open.Pop().Delimiter, c))
                    {
                        return $"'{c}' on line {line} has no matching opening delimiter";
                    }

                    break;
            }
        }

        return open.Count == 0 ? null : $"'{open.Peek().Delimiter}' on line {open.Peek().Line} is never closed";
    }

    private static bool Pairs(char opening, char closing) => (opening, closing) is ('{', '}') or ('(', ')') or ('[', ']');
}
