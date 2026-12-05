using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Xunit;

namespace Dms.Agent.Tests.Hardening;

/// <summary>
/// Cross-language contract (finding E-lab-4). <c>backend/tests/Fixtures/command_envelope_contract.json</c> is produced by PHP
/// (<c>CommandEnvelopeContractFixtureTest</c>) with a fixed command key and a payload full of characters PHP and .NET escape differently
/// (a dash, CRLF, quotes, <c>&amp;&lt;&gt;'+</c>, accents, CJK, an emoji, control characters). Before the fix a notify_users job titled
/// "CIU IT Department – Notification" failed with <c>E_SIG_INVALID</c> on the lab PC: the agent rebuilt the signed JSON with .NET
/// escaping and no candidate matched PHP's bytes.
/// </summary>
public sealed class CommandEnvelopeContractFixtureTests
{
    private static JsonElement Fixture()
    {
        for (DirectoryInfo? dir = new(AppContext.BaseDirectory); dir is not null; dir = dir.Parent)
        {
            string candidate = Path.Combine(dir.FullName, "backend", "tests", "Fixtures", "command_envelope_contract.json");
            if (File.Exists(candidate))
            {
                using JsonDocument doc = JsonDocument.Parse(File.ReadAllText(candidate));
                return doc.RootElement.Clone();
            }
        }

        throw new FileNotFoundException("backend/tests/Fixtures/command_envelope_contract.json not found above " + AppContext.BaseDirectory);
    }

    public static TheoryData<string> Modes()
    {
        TheoryData<string> modes = [];
        foreach (JsonElement c in Fixture().GetProperty("cases").EnumerateArray())
        {
            modes.Add(c.GetProperty("mode").GetString()!);
        }

        return modes;
    }

    /// <summary>Deserialised the way ApiClient reads the check-in response (ReadFromJsonAsync, web defaults).</summary>
    private static SignedCommandDto Delivered(string mode)
    {
        JsonElement c = Fixture().GetProperty("cases").EnumerateArray().Single(x => x.GetProperty("mode").GetString() == mode);
        return JsonSerializer.Deserialize<SignedCommandDto>(c.GetProperty("delivered_json").GetString()!, new JsonSerializerOptions(JsonSerializerDefaults.Web))!;
    }

    private static CommandEnvelopeVerifier Verifier()
    {
        JsonElement key = Fixture().GetProperty("key");
        CommandEnvelopeVerifier verifier = new(new ReplayProtector());
        verifier.UpdateKeys([new KeysetKeyDto { Kid = key.GetProperty("kid").GetString()!, Alg = "Ed25519", PublicKeyBase64 = key.GetProperty("public_key_base64").GetString()! }]);
        return verifier;
    }

    [Theory]
    [MemberData(nameof(Modes))]
    public void ThePhpSignatureVerifies_ForEveryMode(string mode)
    {
        SignedCommandDto command = Delivered(mode);
        Assert.Equal("CIU IT Department – Notification", command.Envelope.Payload["title"]?.ToString());

        Verifier().VerifySignatureOnly(command);
    }

    [Theory]
    [MemberData(nameof(Modes))]
    public void ThePhpPayloadHashIsAmongTheAgentCandidates(string mode)
    {
        SignedCommandDto command = Delivered(mode);
        var candidates = (string[])Verifier().BuildPayloadHashDiagnostics(command)["candidate_payload_sha256"]!;

        Assert.Contains(command.Envelope.PayloadSha256, candidates, StringComparer.OrdinalIgnoreCase);
    }

    [Fact]
    public void AChangedCharacter_StillFails()
    {
        SignedCommandDto command = Delivered("wire_digest");
        command.Envelope.Payload["title"] = "CIU IT Department - Notification";

        InvalidOperationException error = Assert.Throws<InvalidOperationException>(() => Verifier().VerifySignatureOnly(command));
        Assert.Equal(ErrorCodes.SigInvalid, error.Message);
    }
}
