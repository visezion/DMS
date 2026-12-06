using System.Security.AccessControl;
using System.Security.Principal;
using Dms.Agent.Core.Protection;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>The owner-only permissions the agent puts on the folders it keeps in the excluded state area, on a real (temporary) folder.</summary>
public sealed class DirectoryAclTests : IDisposable
{
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-acl-tests", Guid.NewGuid().ToString("N"));

    [Fact]
    public void TheFolder_IsRestrictedToSystemAndAdministrators_WithoutInheritance()
    {
        Directory.CreateDirectory(_root);

        DirectoryAcl.RestrictToSystemAndAdministrators(_root);

        DirectorySecurity security = new DirectoryInfo(_root).GetAccessControl();
        Assert.True(security.AreAccessRulesProtected, "the folder must not inherit the permissions of its parent");
        FileSystemAccessRule[] rules = security
            .GetAccessRules(includeExplicit: true, includeInherited: true, typeof(SecurityIdentifier))
            .Cast<FileSystemAccessRule>()
            .ToArray();
        Assert.All(rules, rule => Assert.Equal(AccessControlType.Allow, rule.AccessControlType));
        Assert.Equal(
            new[] { "S-1-5-18", "S-1-5-32-544" }, // LocalSystem and BUILTIN\Administrators, and nobody else
            rules.Select(r => r.IdentityReference.Value).Distinct().OrderBy(s => s, StringComparer.Ordinal).ToArray());
        Assert.All(rules, rule => Assert.True(rule.FileSystemRights.HasFlag(FileSystemRights.FullControl)));
    }

    public void Dispose()
    {
        try
        {
            if (Directory.Exists(_root))
            {
                var info = new DirectoryInfo(_root);
                DirectorySecurity security = info.GetAccessControl();
                security.SetAccessRuleProtection(isProtected: false, preserveInheritance: false); // inherit from the temp folder again, so that it can be deleted
                info.SetAccessControl(security);
                Directory.Delete(_root, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}
