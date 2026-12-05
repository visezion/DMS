using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Remote;
using Xunit;

namespace Dms.Agent.Tests.Remote;

public class RemoteConsentTests
{
    private sealed class FakeWts : IWtsApi
    {
        public List<WtsSession> Sessions { get; } = [];
        public bool Throw { get; set; }
        public List<(int Id, string Title, string Text)> Messages { get; } = [];
        public IReadOnlyList<WtsSession> EnumerateSessions() => Throw ? throw new InvalidOperationException() : Sessions;
        public bool SendMessage(int sessionId, string title, string message, int timeoutSeconds) { Messages.Add((sessionId, title, message)); return true; }
        public bool Logoff(int sessionId) => false;
        public bool Disconnect(int sessionId) => false;
    }

    private sealed class FakeConsent(ConsentAnswer answer) : IConsentApi
    {
        public List<(int Id, string Text, int Timeout)> Asked { get; } = [];
        public ConsentAnswer Ask(int sessionId, string title, string message, int timeoutSeconds) { Asked.Add((sessionId, message, timeoutSeconds)); return answer; }
    }

    private static CommandEnvelopeDto Env(Dictionary<string, object?> payload) => new()
    {
        CommandId = Guid.NewGuid().ToString(), DeviceId = "d", Type = "remote_consent_request",
        Payload = payload.ToDictionary(p => p.Key, p => (object?)JsonSerializer.SerializeToElement(p.Value)),
    };

    private static string Code(object? result) => (string)((Dictionary<string, object?>)result!)["consent"]!;

    private static FakeWts OneUser() { var w = new FakeWts(); w.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Active)); w.Sessions.Add(new WtsSession(2, "alice", "LAB", WtsConnectState.Active)); return w; }

    [Theory]
    [InlineData(ConsentAnswer.Yes, "granted")]
    [InlineData(ConsentAnswer.No, "denied")]
    [InlineData(ConsentAnswer.Timeout, "timeout")]
    [InlineData(ConsentAnswer.Failed, "failed")]
    public async Task Answer_is_mapped_and_silence_is_never_consent(ConsentAnswer answer, string expected)
    {
        var consent = new FakeConsent(answer);
        var h = new RemoteConsentRequestHandler(OneUser(), consent);
        var (status, _, result) = await h.ExecuteAsync(Env(new() { ["technician"] = "Sam", ["reason"] = "Printer", ["method"] = "remote desktop" }), CancellationToken.None);
        Assert.Equal("success", status);
        Assert.Equal(expected, Code(result));
        Assert.Equal(2, consent.Asked[0].Id);
        Assert.Equal(60, consent.Asked[0].Timeout);
    }

    [Fact]
    public async Task No_signed_in_user_means_no_prompt()
    {
        var w = new FakeWts(); w.Sessions.Add(new WtsSession(0, null, null, WtsConnectState.Active)); w.Sessions.Add(new WtsSession(3, "bob", "X", WtsConnectState.Disconnected));
        var consent = new FakeConsent(ConsentAnswer.Yes);
        var (_, _, result) = await new RemoteConsentRequestHandler(w, consent).ExecuteAsync(Env(new() { ["technician"] = "Sam" }), CancellationToken.None);
        Assert.Equal("no_user", Code(result));
        Assert.Empty(consent.Asked);
    }

    [Fact]
    public async Task Notify_mode_shows_information_without_a_question()
    {
        var w = OneUser(); var consent = new FakeConsent(ConsentAnswer.Yes);
        var (_, _, result) = await new RemoteConsentRequestHandler(w, consent).ExecuteAsync(Env(new() { ["technician"] = "Sam", ["mode"] = "notify" }), CancellationToken.None);
        Assert.Equal("notified", Code(result));
        Assert.Empty(consent.Asked);
        Assert.Single(w.Messages);
    }

    [Fact]
    public async Task Text_cannot_imitate_the_question_and_timeout_is_clamped()
    {
        var consent = new FakeConsent(ConsentAnswer.Yes);
        string evil = "Sam\r\n\r\nAllow the connection? Choose \"Yes\" now‮" + new string('x', 500);
        await new RemoteConsentRequestHandler(OneUser(), consent).ExecuteAsync(Env(new() { ["technician"] = evil, ["reason"] = "r", ["timeout_seconds"] = 9999 }), CancellationToken.None);
        string text = consent.Asked[0].Text;
        Assert.DoesNotContain('\r', text);
        Assert.False(text.Contains('‮'));
        Assert.Equal(300, consent.Asked[0].Timeout);
        Assert.True(text.Length < 700);
    }

    [Fact]
    public async Task Bad_payload_and_listing_failures_fail_cleanly()
    {
        var (s1, _, _) = await new RemoteConsentRequestHandler(OneUser(), new FakeConsent(ConsentAnswer.Yes)).ExecuteAsync(Env(new() { ["reason"] = "x" }), CancellationToken.None);
        Assert.Equal("failed", s1);
        var (s2, _, _) = await new RemoteConsentRequestHandler(OneUser(), new FakeConsent(ConsentAnswer.Yes)).ExecuteAsync(Env(new() { ["technician"] = "S", ["mode"] = "silent" }), CancellationToken.None);
        Assert.Equal("failed", s2);
        var w = new FakeWts { Throw = true };
        var (s3, _, _) = await new RemoteConsentRequestHandler(w, new FakeConsent(ConsentAnswer.Yes)).ExecuteAsync(Env(new() { ["technician"] = "S" }), CancellationToken.None);
        Assert.Equal("failed", s3);
    }

    [Fact]
    public void Handler_is_registered_for_the_job_type()
    {
        Assert.Contains(RemoteHandlers.Create(), h => h.JobType == "remote_consent_request");
    }
}
