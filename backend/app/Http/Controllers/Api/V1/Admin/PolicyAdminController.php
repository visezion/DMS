<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ProtectionException;
use App\Http\Controllers\Controller;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\AuditLogger;
use App\Services\Policies\PrivilegedExecutionService;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PolicyAdminController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Policy::query()->paginate(25));
    }

    public function store(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'name' => ['required', 'string'],
            'slug' => ['required', 'string', 'max:255', new \App\Rules\FreeSlug(Policy::class)],
            'category' => ['required', 'string'],
        ]);

        $policy = Policy::query()->create(['id' => (string) Str::uuid(), ...$payload]);
        $auditLogger->log('policy.create', 'policy', $policy->id, null, $policy->toArray(), $request->user()?->id);

        return response()->json($policy, 201);
    }

    public function createVersion(Request $request, string $policyId, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'version_number' => ['required', 'integer'],
            'rules' => ['required', 'array'],
        ]);

        // workstation_protection rules are validated strictly (including the exclusion deny-list) so an unsafe
        // rule can never be versioned or assigned; other rule types keep their existing behaviour.
        $protectionValidator = app(WorkstationProtectionRuleValidator::class);
        $protectionErrors = [];
        foreach ($payload['rules'] as $idx => $rule) {
            if (is_array($rule) && ($rule['type'] ?? null) === WorkstationProtectionRuleValidator::RULE_TYPE) {
                $result = $protectionValidator->validate($rule['config'] ?? []);
                foreach ($result['errors'] as $error) {
                    $protectionErrors["rules.$idx.config.".$error['path']][] = $error['message'];
                }
            }
        }
        if ($protectionErrors !== []) {
            throw ProtectionException::validation($protectionErrors, 'The workstation_protection rule is invalid.');
        }

        // app_control / device_control rules: validated like the agent does; an enforce rule needs an approval recorded by the Lockdown pages.
        $lockdownErrors = [];
        foreach ($payload['rules'] as $idx => $rule) {
            if (is_array($rule) && \App\Services\Lockdown\LockdownRules::isLockdownRule($rule['type'] ?? null)) {
                $message = \App\Services\Lockdown\LockdownRules::firstError((string) $rule['type'], $rule['config'] ?? []);
                if ($message !== null) {
                    $lockdownErrors["rules.$idx.config"][] = $message;
                }
            }
        }
        if ($lockdownErrors !== []) {
            throw ProtectionException::validation($lockdownErrors, 'The application control or device control rule is invalid.');
        }

        // Every rule type goes through the same validator as the web console (this includes the Point and Print guard).
        $ruleValidator = app(\App\Services\Policies\PolicyRuleValidator::class);
        $ruleErrors = [];
        foreach ($payload['rules'] as $idx => $rule) {
            if (is_array($rule)) {
                $message = $ruleValidator->validateRuleConfig((string) ($rule['type'] ?? ''), is_array($rule['config'] ?? null) ? $rule['config'] : []);
                if ($message !== null) {
                    $ruleErrors["rules.$idx.config"][] = $message;
                }
            }
        }
        if ($ruleErrors !== []) {
            throw ProtectionException::validation($ruleErrors, 'A rule is invalid.');
        }

        // Rules that run commands as SYSTEM need policies.privileged_execute; the new version is sent only after an admin confirms it with their password.
        $privileged = app(PrivilegedExecutionService::class);
        $applyRules = array_map(
            fn ($rule) => ['type' => (string) ($rule['type'] ?? ''), 'config' => is_array($rule['config'] ?? null) ? $rule['config'] : [], 'enforce' => ($rule['mode'] ?? 'enforce') !== 'audit'],
            array_values(array_filter($payload['rules'], 'is_array'))
        );
        $privileged->assertMayAuthor($request->user(), $applyRules, []);

        $version = PolicyVersion::query()->create([
            'id' => (string) Str::uuid(),
            'policy_id' => $policyId,
            'version_number' => $payload['version_number'],
            'status' => 'active',
            'created_by' => $request->user()?->id,
            'published_at' => now(),
        ]);

        foreach ($payload['rules'] as $idx => $rule) {
            PolicyRule::query()->create([
                'id' => (string) Str::uuid(),
                'policy_version_id' => $version->id,
                'order_index' => $idx,
                'rule_type' => $rule['type'],
                'rule_config' => $rule['config'] ?? [],
                'enforce' => $rule['mode'] !== 'audit',
            ]);
        }

        $analysis = $privileged->noteEdited($version, $request->user()?->id);
        if ($analysis['class'] === 'privileged') {
            $privileged->requestApproval($version, $request->user(), 'Opened automatically when the version was created through the API.');
        }

        $auditLogger->log('policy.version.create', 'policy_version', $version->id, null, [...$version->toArray(), 'commands' => $privileged->summaries($analysis['commands'])], $request->user()?->id);
        return response()->json($version->refresh(), 201);
    }
}
