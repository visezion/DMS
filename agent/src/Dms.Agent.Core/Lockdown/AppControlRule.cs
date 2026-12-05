using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace Dms.Agent.Core.Lockdown;

public sealed record AppControlRuleResult(bool Compliant, string Message, Dictionary<string, object?>? Extra = null);

/// <summary>The <c>app_control</c> rule of <c>apply_policy</c>. Kept behind an interface so tests (and the policy handler tests) never touch the real machine.</summary>
public interface IAppControlRule
{
    Task<AppControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken);
}

/// <summary>
/// App Control for Business lockdown: deploy (audit first), enforce after an audit period and an approval, kill switch back to audit, removal, report.
/// Contract: docs/strategy/APP_CONTROL_LOCKDOWN.md. Nothing here restarts the machine.
/// </summary>
public sealed class AppControlRule : IAppControlRule
{
    private readonly IProcessExecutor _executor;
    private readonly IAppControlOsInfo _os;
    private readonly IPolicyCompiler _compiler;
    private readonly ICodeIntegrityEventSource _events;
    private readonly AppControlPaths _paths;
    private readonly AppControlStateStore _store;
    private readonly AppControlDeployer _deployer;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Func<DateTimeOffset> _bootTime;
    private readonly Action<string, string>? _securityEvent;
    private readonly SemaphoreSlim _gate = new(1, 1);

    public AppControlRule(
        IProcessExecutor executor,
        IAppControlOsInfo os,
        IPolicyCompiler compiler,
        ICodeIntegrityEventSource events,
        AppControlPaths paths,
        AppControlStateStore store,
        Func<DateTimeOffset>? clock = null,
        Func<DateTimeOffset>? bootTimeUtc = null,
        Action<string, string>? securityEvent = null)
    {
        _executor = executor;
        _os = os;
        _compiler = compiler;
        _events = events;
        _paths = paths;
        _store = store;
        _deployer = new AppControlDeployer(executor, paths, os);
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _bootTime = bootTimeUtc ?? (() => DateTimeOffset.UtcNow - TimeSpan.FromMilliseconds(Environment.TickCount64));
        _securityEvent = securityEvent;
    }

    /// <summary>The production wiring (real PowerShell, CiTool, event log, state folder).</summary>
    public static AppControlRule CreateDefault(Action<string, string>? securityEvent = null)
    {
        AppControlPaths paths = AppControlPaths.Default();
        var executor = new ProcessRunnerExecutor();
        return new AppControlRule(executor, new RegistryAppControlOsInfo(), new PowerShellPolicyCompiler(executor, paths), new EventLogCodeIntegrityEventSource(), paths, new AppControlStateStore(paths.StateDirectory), securityEvent: securityEvent);
    }

    public async Task<AppControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            AppControlConfig? cfg = AppControlConfig.TryParse(config, out string error);
            if (cfg is null)
            {
                return Fail("invalid_config", error);
            }

            return await ApplyCoreAsync(cfg, apply, forceGateBypass: false, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    private async Task<AppControlRuleResult> ApplyCoreAsync(AppControlConfig cfg, bool apply, bool forceGateBypass, CancellationToken ct)
    {
        if (_deployer.Method == AppControlDeployMethod.Unsupported)
        {
            return Fail("unsupported_os", $"build {_os.BuildNumber} is older than Windows 10 1903: App Control multiple-policy format is not available");
        }

        AppControlState state = _store.Load();
        DateTimeOffset now = _clock();
        ClearPendingRestartIfRebooted(state);

        if (state.PolicyId is not null && Guid.TryParse(state.PolicyId, out var known) && known == cfg.PolicyId && cfg.Revision < state.Revision)
        {
            return Fail("revision_rollback", $"revision {cfg.Revision} is older than the deployed revision {state.Revision}");
        }

        CodeIntegritySummary? summary = null;
        if (cfg.Mode == AppControlMode.Enforce && state.AuditStartedUtc is not null)
        {
            summary = ReadSummary(state.AuditStartedUtc.Value, now, cfg.PolicyId);
        }

        GateDecision decision = forceGateBypass ? new GateDecision(AppControlMode.Audit, null, null) : AppControlSafetyGate.Evaluate(cfg, state, summary, now);
        AppControlMode effective = decision.EffectiveMode;
        if (decision.Refused)
        {
            _securityEvent?.Invoke("app_control_enforce_refused", decision.RefusalCode + ": " + decision.Message);
        }

        IReadOnlyList<ActivePolicyInfo> listed = await _deployer.ListAsync(ct).ConfigureAwait(false);
        bool current = IsCurrent(cfg, state, effective, listed);

        if (!apply || current)
        {
            return await ComposeAsync(cfg, state, effective, decision, deployed: current, changed: false, message: current ? null : "policy not deployed or out of date (check only)", rebootRequired: state.RebootRequired, ct).ConfigureAwait(false);
        }

        // Deploy.
        int counter = cfg.Revision > state.Revision || state.PolicyId is null ? 1 : state.Counter + 1;
        if (counter > 65535)
        {
            return Fail("version_counter_exhausted", "raise the revision of the rule");
        }

        string version = AppControlPolicyBuilder.FormatVersion(cfg.Revision, counter);
        Directory.CreateDirectory(_paths.WorkDirectory);
        bool baseChanged = state.BaseFingerprint != cfg.BaseFingerprint() || state.PolicyId != cfg.PolicyId.ToString();

        string baseXml;
        try
        {
            baseXml = AppControlPolicyBuilder.BuildBase(LoadBaseTemplate(cfg), cfg, effective, version, MergeDmsPaths(cfg));
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.Xml.XmlException or IOException or FormatException)
        {
            return Fail("template_error", ex.Message);
        }

        (bool ok, string compileMessage, string? baseCip) = await CompileAsync(cfg.PolicyId, baseXml, ct).ConfigureAwait(false);
        if (!ok)
        {
            return Fail(compileMessage.StartsWith("compiler_unavailable", StringComparison.Ordinal) ? "compiler_unavailable" : "compile_failed", compileMessage);
        }

        string? suppCip = null;
        if (cfg.HasSupplemental)
        {
            string suppXml = cfg.SupplementalXmlBase64 is not null
                ? AppControlPolicyBuilder.NormalizeSupplemental(Encoding.UTF8.GetString(Convert.FromBase64String(cfg.SupplementalXmlBase64)), cfg, version)
                : AppControlPolicyBuilder.BuildSupplemental(cfg, version);
            (ok, compileMessage, suppCip) = await CompileAsync(cfg.SupplementalPolicyId, suppXml, ct).ConfigureAwait(false);
            if (!ok)
            {
                return Fail("compile_failed", "supplemental policy: " + compileMessage);
            }
        }

        DeployOutcome deployed = await _deployer.DeployAsync(cfg.PolicyId, baseCip!, ct).ConfigureAwait(false);
        bool reboot = deployed.RebootRequired;
        if (deployed.Ok && suppCip is not null)
        {
            DeployOutcome supp = await _deployer.DeployAsync(cfg.SupplementalPolicyId, suppCip, ct).ConfigureAwait(false);
            deployed = supp.Ok ? deployed : supp;
            reboot |= supp.RebootRequired;
        }
        else if (deployed.Ok && !cfg.HasSupplemental && state.SupplementalPolicyId is not null && Guid.TryParse(state.SupplementalPolicyId, out var oldSupp))
        {
            await _deployer.RemoveAsync(oldSupp, null, ct).ConfigureAwait(false);
        }

        if (!deployed.Ok)
        {
            state.LastMessage = deployed.Message;
            _store.Save(state);
            return Fail("deploy_failed", deployed.Message);
        }

        state.PolicyId = cfg.PolicyId.ToString();
        state.SupplementalPolicyId = cfg.HasSupplemental ? cfg.SupplementalPolicyId.ToString() : null;
        state.Mode = effective == AppControlMode.Enforce ? "enforce" : "audit";
        state.BaseFingerprint = cfg.BaseFingerprint();
        state.SupplementalFingerprint = cfg.SupplementalFingerprint();
        state.Revision = cfg.Revision;
        state.Counter = counter;
        state.DeployedAtUtc = now;
        state.CipSha256 = HashFile(baseCip!);
        state.SupplementalCipSha256 = suppCip is null ? null : HashFile(suppCip);
        state.Method = _deployer.Method.ToString();
        state.RebootRequired = reboot;
        state.LastConfigJson = cfg.RawJson;
        state.LastMessage = deployed.Message;
        if (effective == AppControlMode.Audit)
        {
            if (baseChanged || state.AuditedBaseFingerprint != state.BaseFingerprint || state.AuditStartedUtc is null)
            {
                state.AuditStartedUtc = now;
                state.AuditedBaseFingerprint = state.BaseFingerprint;
            }

            state.EnforcedSinceUtc = null;
        }
        else
        {
            state.EnforcedSinceUtc ??= now;
            state.ApprovalId = cfg.Approval?.ApprovalId;
            state.KillSwitchAtUtc = null;
            _securityEvent?.Invoke("app_control_enforced", $"policy {cfg.PolicyId} approval {cfg.Approval?.ApprovalId}");
        }

        _store.Save(state);
        IReadOnlyList<ActivePolicyInfo> after = await _deployer.ListAsync(ct).ConfigureAwait(false);
        bool present = IsPresent(after, cfg.PolicyId) && (!cfg.HasSupplemental || IsPresent(after, cfg.SupplementalPolicyId));
        return await ComposeAsync(cfg, state, effective, decision, deployed: present, changed: true, message: deployed.Message, rebootRequired: reboot, ct).ConfigureAwait(false);
    }

    /// <summary>Kill switch: put the deployed policy back to audit mode (never needs an approval). If that fails, the policy is removed instead.</summary>
    public async Task<AppControlRuleResult> RevertToAuditAsync(string? reason, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            AppControlState state = _store.Load();
            DateTimeOffset now = _clock();
            if (state.PolicyId is null)
            {
                return new AppControlRuleResult(true, "no App Control policy is deployed", new Dictionary<string, object?> { ["mode"] = "none" });
            }

            AppControlConfig? cfg = null;
            if (state.LastConfigJson is not null)
            {
                JsonNode? node = JsonNode.Parse(state.LastConfigJson);
                if (node is JsonObject obj)
                {
                    obj["mode"] = "audit";
                    obj.Remove("approval");
                    using JsonDocument doc = JsonDocument.Parse(obj.ToJsonString());
                    cfg = AppControlConfig.TryParse(doc.RootElement.Clone(), out _);
                }
            }

            _securityEvent?.Invoke("app_control_kill_switch", Clip(reason ?? "no reason given"));
            AppControlRuleResult result;
            if (cfg is not null)
            {
                result = await ApplyCoreAsync(cfg, apply: true, forceGateBypass: true, cancellationToken).ConfigureAwait(false);
                if (result.Compliant || result.Extra?.GetValueOrDefault("mode") as string == "audit")
                {
                    state = _store.Load();
                    state.KillSwitchAtUtc = now;
                    state.EnforcedSinceUtc = null;
                    _store.Save(state);
                    Dictionary<string, object?> killExtra = result.Extra ?? [];
                    killExtra["kill_switch_at_utc"] = now.ToString("O");
                    return result with { Message = "reverted to audit: " + result.Message, Extra = killExtra };
                }
            }

            AppControlRuleResult removed = await RemoveCoreAsync(cancellationToken).ConfigureAwait(false);
            state = _store.Load();
            state.KillSwitchAtUtc = now;
            _store.Save(state);
            return removed with { Message = "audit revert failed, policy removed instead: " + removed.Message };
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>Removes the DMS policies (supplemental first). With CiTool no restart is needed; on Windows 10 an allow-all swap avoids a restart when WMI accepts it.</summary>
    public async Task<AppControlRuleResult> RemoveAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            return await RemoveCoreAsync(cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    private async Task<AppControlRuleResult> RemoveCoreAsync(CancellationToken ct)
    {
        AppControlState state = _store.Load();
        var ids = new List<Guid>();
        if (state.SupplementalPolicyId is not null && Guid.TryParse(state.SupplementalPolicyId, out var s)) ids.Add(s);
        if (state.PolicyId is not null && Guid.TryParse(state.PolicyId, out var b)) ids.Add(b);
        if (ids.Count == 0)
        {
            return new AppControlRuleResult(true, "no DMS App Control policy to remove", new Dictionary<string, object?> { ["mode"] = "none" });
        }

        bool reboot = false;
        var messages = new List<string>();
        bool allOk = true;
        int version = state.Counter + 1;
        foreach (Guid id in ids)
        {
            string? neutral = null;
            if (_deployer.Method == AppControlDeployMethod.FilePlacement && _deployer.IsFilePresent(id) && id.ToString() == state.PolicyId)
            {
                neutral = await TryBuildNeutralAsync(id, AppControlPolicyBuilder.FormatVersion(state.Revision, version), ct).ConfigureAwait(false);
            }

            DeployOutcome outcome = await _deployer.RemoveAsync(id, neutral, ct).ConfigureAwait(false);
            allOk &= outcome.Ok;
            reboot |= outcome.RebootRequired;
            messages.Add(outcome.Message);
        }

        if (allOk)
        {
            _securityEvent?.Invoke("app_control_removed", "DMS App Control policies removed");
            _store.Clear();
        }

        return new AppControlRuleResult(allOk, string.Join("; ", messages), new Dictionary<string, object?>
        {
            ["mode"] = allOk ? "none" : state.Mode,
            ["reboot_required"] = reboot,
            ["removed"] = allOk,
        });
    }

    private async Task<string?> TryBuildNeutralAsync(Guid id, string version, CancellationToken ct)
    {
        try
        {
            string path = Path.Combine(_paths.ExamplePoliciesDirectory, "AllowAll.xml");
            if (!File.Exists(path))
            {
                return null;
            }

            string xml = AppControlPolicyBuilder.BuildAllowAll(File.ReadAllText(path), id, version);
            (bool ok, _, string? cip) = await CompileAsync(id, xml, ct, suffix: "neutral").ConfigureAwait(false);
            return ok ? cip : null;
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.Xml.XmlException or IOException)
        {
            return null;
        }
    }

    /// <summary>The report of the lockdown state (also attached to every rule result).</summary>
    public async Task<Dictionary<string, object?>> BuildReportAsync(int top, int windowHours, CancellationToken cancellationToken)
    {
        AppControlState state = _store.Load();
        DateTimeOffset now = _clock();
        ClearPendingRestartIfRebooted(state);
        var report = new Dictionary<string, object?>
        {
            ["collected_at"] = now.ToString("O"),
            ["os_build"] = _os.BuildNumber,
            ["edition"] = _os.EditionId,
            ["display_version"] = _os.DisplayVersion,
            ["secure_boot"] = _os.SecureBootEnabled,
            ["deploy_method"] = _deployer.Method.ToString(),
            ["compiler_expected"] = AppControlPlatformRules.CompilerExpected(_os.EditionId),
            ["mode"] = state.PolicyId is null ? "none" : state.Mode,
            ["policy_id"] = state.PolicyId,
            ["supplemental_policy_id"] = state.SupplementalPolicyId,
            ["revision"] = state.Revision,
            ["policy_version"] = state.PolicyId is null ? null : AppControlPolicyBuilder.FormatVersion(state.Revision, state.Counter),
            ["deployed_at_utc"] = state.DeployedAtUtc?.ToString("O"),
            ["audit_started_utc"] = state.AuditStartedUtc?.ToString("O"),
            ["audit_hours"] = state.AuditStartedUtc is null ? null : (int)(now - state.AuditStartedUtc.Value).TotalHours,
            ["enforced_since_utc"] = state.EnforcedSinceUtc?.ToString("O"),
            ["kill_switch_at_utc"] = state.KillSwitchAtUtc?.ToString("O"),
            ["reboot_required"] = state.RebootRequired,
            ["signed"] = false,
            ["tamper_boundary"] = "unsigned policy: a local administrator can remove it; DMS re-asserts it and reports drift",
        };

        IReadOnlyList<ActivePolicyInfo> listed = await _deployer.ListAsync(cancellationToken).ConfigureAwait(false);
        report["active_policies"] = listed.Take(64).Select(p => new Dictionary<string, object?>
        {
            ["policy_id"] = p.PolicyId,
            ["base_policy_id"] = p.BasePolicyId,
            ["name"] = p.Name,
            ["version"] = p.Version,
            ["system_policy"] = p.IsSystemPolicy,
            ["signed"] = p.IsSigned,
            ["enforced"] = p.Source == "citool" ? p.IsEnforced : (bool?)null,
            ["source"] = p.Source,
        }).ToList();
        report["dms_policy_present"] = state.PolicyId is not null && Guid.TryParse(state.PolicyId, out var id) && IsPresent(listed, id);

        DateTimeOffset since = now - TimeSpan.FromHours(Math.Clamp(windowHours, 1, CodeIntegrityEventSummarizer.MaxWindowHours));
        CodeIntegritySummary? summary = ReadSummary(since, now, null, top);
        report["events"] = summary?.ToReport();
        return report;
    }

    // ---------------------------------------------------------------- helpers

    private async Task<AppControlRuleResult> ComposeAsync(AppControlConfig cfg, AppControlState state, AppControlMode effective, GateDecision decision, bool deployed, bool changed, string? message, bool rebootRequired, CancellationToken ct)
    {
        Dictionary<string, object?> report = await BuildReportAsync(CodeIntegrityEventSummarizer.DefaultTop, 24, ct).ConfigureAwait(false);
        var extra = new Dictionary<string, object?>
        {
            ["mode"] = state.PolicyId is null ? "none" : state.Mode,
            ["requested_mode"] = cfg.Mode == AppControlMode.Enforce ? "enforce" : "audit",
            ["effective_mode"] = effective == AppControlMode.Enforce ? "enforce" : "audit",
            ["changed"] = changed,
            ["reboot_required"] = rebootRequired,
            ["app_control_report"] = report,
        };
        if (decision.Refused)
        {
            extra["error_code"] = "enforce_refused";
            extra["refusal"] = decision.RefusalCode;
        }

        if (rebootRequired)
        {
            return new AppControlRuleResult(false, "pending_restart: the policy is placed and becomes active after the next restart", extra);
        }

        if (decision.Refused)
        {
            return new AppControlRuleResult(false, $"enforce_refused ({decision.RefusalCode}): {decision.Message}; running in audit mode", extra);
        }

        if (!deployed)
        {
            return new AppControlRuleResult(false, message ?? "policy not present after deployment", extra);
        }

        return new AppControlRuleResult(true, message ?? $"App Control policy active in {extra["mode"]} mode", extra);
    }

    private bool IsCurrent(AppControlConfig cfg, AppControlState state, AppControlMode effective, IReadOnlyList<ActivePolicyInfo> listed)
    {
        if (state.PolicyId is null || !Guid.TryParse(state.PolicyId, out var id) || id != cfg.PolicyId
            || state.BaseFingerprint != cfg.BaseFingerprint() || state.SupplementalFingerprint != cfg.SupplementalFingerprint()
            || state.Revision != cfg.Revision || state.Mode != (effective == AppControlMode.Enforce ? "enforce" : "audit"))
        {
            return false;
        }

        if (state.RebootRequired)
        {
            // Placed but not yet loaded: nothing to redeploy, the restart is what is missing.
            return _deployer.IsFilePresent(cfg.PolicyId) || IsPresent(listed, cfg.PolicyId);
        }

        if (!IsPresent(listed, cfg.PolicyId) || cfg.HasSupplemental != (state.SupplementalPolicyId is not null) || (cfg.HasSupplemental && !IsPresent(listed, cfg.SupplementalPolicyId)))
        {
            return false;
        }

        if (_deployer.Method == AppControlDeployMethod.FilePlacement)
        {
            // Without CiTool the file is the evidence: a deleted or replaced file is drift and is re-asserted.
            return FileHashIs(_deployer.ActiveFilePath(cfg.PolicyId), state.CipSha256)
                && (!cfg.HasSupplemental || FileHashIs(_deployer.ActiveFilePath(cfg.SupplementalPolicyId), state.SupplementalCipSha256));
        }

        return true;
    }

    private static bool IsPresent(IReadOnlyList<ActivePolicyInfo> listed, Guid id)
        => listed.Any(p => p.PolicyId == CiToolOutputParser.NormalizeId(id.ToString()));

    private static bool FileHashIs(string path, string? expected)
        => expected is not null && File.Exists(path) && string.Equals(HashFile(path), expected, StringComparison.OrdinalIgnoreCase);

    private static string HashFile(string path) => Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(path))).ToLowerInvariant();

    private void ClearPendingRestartIfRebooted(AppControlState state)
    {
        if (state.RebootRequired && state.DeployedAtUtc is { } deployedAt && deployedAt < _bootTime())
        {
            state.RebootRequired = false;
            _store.Save(state);
        }
    }

    private string LoadBaseTemplate(AppControlConfig cfg)
    {
        if (cfg.IsCustom)
        {
            return Encoding.UTF8.GetString(Convert.FromBase64String(cfg.CustomXmlBase64!));
        }

        string file = cfg.BaseTemplate == "default_windows" ? "DefaultWindows_Audit.xml" : "AllowMicrosoft.xml";
        string path = Path.Combine(_paths.ExamplePoliciesDirectory, file);
        if (!File.Exists(path))
        {
            throw new InvalidOperationException($"the inbox sample policy {file} was not found in {_paths.ExamplePoliciesDirectory}");
        }

        return File.ReadAllText(path);
    }

    private IReadOnlyList<string> MergeDmsPaths(AppControlConfig cfg)
        => _paths.DefaultDmsPaths.Concat(cfg.DmsPaths).Distinct(StringComparer.OrdinalIgnoreCase).ToList();

    private async Task<(bool Ok, string Message, string? CipPath)> CompileAsync(Guid id, string xml, CancellationToken ct, string suffix = "")
    {
        Directory.CreateDirectory(_paths.WorkDirectory);
        string xmlPath = Path.Combine(_paths.WorkDirectory, id.ToString().ToUpperInvariant() + suffix + ".xml");
        string cipPath = Path.Combine(_paths.WorkDirectory, suffix.Length == 0 ? AppControlDeployer.CipFileName(id) : "{" + id.ToString().ToUpperInvariant() + "}." + suffix + ".cip");
        await File.WriteAllTextAsync(xmlPath, xml, new UTF8Encoding(false), ct).ConfigureAwait(false);
        (bool ok, string message) = await _compiler.CompileAsync(xmlPath, cipPath, ct).ConfigureAwait(false);
        return (ok, message, ok ? cipPath : null);
    }

    private CodeIntegritySummary? ReadSummary(DateTimeOffset since, DateTimeOffset now, Guid? policyId, int top = CodeIntegrityEventSummarizer.DefaultTop)
    {
        try
        {
            DateTimeOffset floor = now - TimeSpan.FromHours(CodeIntegrityEventSummarizer.MaxWindowHours);
            DateTimeOffset start = since < floor ? floor : since;
            (IReadOnlyList<CodeIntegrityEvent> events, bool truncated) = _events.Read(start, CodeIntegrityEventSummarizer.MaxEventsScanned + 1);
            int hours = (int)Math.Ceiling((now - start).TotalHours);
            return CodeIntegrityEventSummarizer.Summarize(events, truncated, hours, top, _paths.DefaultDmsPaths, policyId?.ToString());
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.Diagnostics.Eventing.Reader.EventLogException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    private static AppControlRuleResult Fail(string code, string message)
        => new(false, $"{code}: {Clip(message)}", new Dictionary<string, object?> { ["error_code"] = code });

    private static string Clip(string text) => text.Length <= 300 ? text : text[..300];
}
