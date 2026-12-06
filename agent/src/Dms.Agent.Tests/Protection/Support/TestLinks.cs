using System.Diagnostics;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>Directory junctions for tests (<c>mklink /J</c> needs no elevation). They only ever link folders inside the test's own temp folder.</summary>
internal static class TestLinks
{
    public static void MakeJunction(string link, string target)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(link)!);
        Directory.CreateDirectory(target);
        using var process = Process.Start(new ProcessStartInfo("cmd.exe", $"/c mklink /J \"{link}\" \"{target}\"")
        {
            CreateNoWindow = true,
            UseShellExecute = false,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
        })!;
        process.StandardOutput.ReadToEnd();
        process.StandardError.ReadToEnd();
        Assert.True(process.WaitForExit(30_000) && process.ExitCode == 0, "mklink /J did not create the junction");
    }

    /// <summary>Removes the link itself, never what it points to.</summary>
    public static void RemoveJunction(string link)
    {
        if (Directory.Exists(link))
        {
            Directory.Delete(link, recursive: false);
        }
    }
}
