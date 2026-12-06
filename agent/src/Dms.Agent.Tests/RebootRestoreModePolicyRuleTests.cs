using System;
using System.IO;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Xunit;

namespace Dms.Agent.Tests;

[Collection("EnvironmentSerial")]
public class RebootRestoreModePolicyRuleTests
{
    [Fact]
    public async Task ApplyPolicyCanEnableAndDisablePersistentRebootRestoreMode()
    {
        string tempRoot = Path.Combine(Path.GetTempPath(), "dms-reboot-restore-policy-test-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(tempRoot);
        string? oldProgramData = Environment.GetEnvironmentVariable("ProgramData");
        Environment.SetEnvironmentVariable("ProgramData", tempRoot);

        try
        {
            var handler = new PolicyApplyHandler();
            var enableEnvelope = new CommandEnvelopeDto
            {
                CommandId = Guid.NewGuid().ToString(),
                DeviceId = Guid.NewGuid().ToString(),
                Type = "apply_policy",
                Payload = new()
                {
                    ["rules"] = new object[]
                    {
                        new
                        {
                            type = "reboot_restore_mode",
                            config = new
                            {
                                enabled = true,
                                persistent = true,
                                profile = "lab_fast",
                                clean_downloads = true,
                                clean_user_temp = true,
                                clean_windows_temp = true,
                                clean_dms_staging = true,
                                reboot_now = false,
                            },
                            enforce = true,
                        },
                    },
                },
            };

            // Without a server-signed command in context the persistent manifest is refused, not written.
            var unsignedResult = await handler.ExecuteAsync(enableEnvelope, CancellationToken.None);
            string persistentPath = Path.Combine(tempRoot, "DMS", "Restore", "persistent-restore.json");
            Assert.False(File.Exists(persistentPath), JsonSerializer.Serialize(unsignedResult.Result));
            Assert.NotEqual("success", unsignedResult.Status);

            SignedCommandContext.Current = new SignedCommandDto { Envelope = enableEnvelope, Signature = new SignatureDto { Kid = "k", Alg = "Ed25519", Sig = "AA==" } };
            (string Status, int ExitCode, object? Result) enableResult;
            try
            {
                enableResult = await handler.ExecuteAsync(enableEnvelope, CancellationToken.None);
            }
            finally
            {
                SignedCommandContext.Current = null;
            }
            Assert.True(string.Equals(enableResult.Status, "success", StringComparison.OrdinalIgnoreCase), JsonSerializer.Serialize(enableResult.Result));
            Assert.Equal(0, enableResult.ExitCode);

            Assert.True(File.Exists(persistentPath));
            using (var persistentDoc = JsonDocument.Parse(await File.ReadAllTextAsync(persistentPath)))
            {
                // The stored file carries the signed command plus the rule config, never a plain executable manifest.
                Assert.Equal(SignedStateFile.Schema, persistentDoc.RootElement.GetProperty("schema").GetString());
                Assert.True(persistentDoc.RootElement.TryGetProperty("signed_command", out _));
                Assert.Equal("lab_fast", persistentDoc.RootElement.GetProperty("rule_config").GetProperty("profile").GetString());
                Assert.False(persistentDoc.RootElement.TryGetProperty("steps", out _));
            }

            var disableEnvelope = new CommandEnvelopeDto
            {
                CommandId = Guid.NewGuid().ToString(),
                DeviceId = Guid.NewGuid().ToString(),
                Type = "apply_policy",
                Payload = new()
                {
                    ["rules"] = new object[]
                    {
                        new
                        {
                            type = "reboot_restore_mode",
                            config = new
                            {
                                ensure = "absent",
                                enabled = false,
                                persistent = false,
                                remove_pending = true,
                            },
                            enforce = true,
                        },
                    },
                },
            };

            var disableResult = await handler.ExecuteAsync(disableEnvelope, CancellationToken.None);
            Assert.Equal("success", disableResult.Status);
            Assert.Equal(0, disableResult.ExitCode);
            Assert.False(File.Exists(persistentPath), JsonSerializer.Serialize(disableResult.Result));
        }
        finally
        {
            Environment.SetEnvironmentVariable("ProgramData", oldProgramData);
            try
            {
                if (Directory.Exists(tempRoot))
                {
                    Directory.Delete(tempRoot, true);
                }
            }
            catch
            {
                // Cleanup best-effort.
            }
        }
    }
}
