<?php

namespace App\Http\Controllers\Web\Policies;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Models\Policy;
use App\Services\AuditLogger;
use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyCommandRedactor;
use App\Services\Policies\PrivilegedExecutionService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PolicyRuleValidator;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PolicyCatalogController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function createPolicyCatalogPreset(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:100'],
            'rule_type' => ['required', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'rule_json' => ['required', 'json'],
            'description' => ['nullable', 'string', 'max:240'],
            'applies_to' => ['nullable', 'in:device,group,both'],
            'remove_mode' => ['nullable', 'in:auto,json,command'],
            'remove_rule_type' => ['nullable', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'remove_rule_json' => ['nullable', 'json'],
            'remove_command' => ['nullable', 'string', 'max:15000'],
        ]);

        try {
            $ruleJson = json_decode($data['rule_json'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return back()->withErrors(['policy_catalog' => 'Rule JSON is invalid.'])->withInput();
        }
        if (! is_array($ruleJson)) {
            return back()->withErrors(['policy_catalog' => 'Rule JSON must be a JSON object.'])->withInput();
        }
        $ruleValidationError = app(PolicyRuleValidator::class)->validateRuleConfig((string) $data['rule_type'], $ruleJson);
        if ($ruleValidationError !== null) {
            return back()->withErrors(['policy_catalog' => $ruleValidationError])->withInput();
        }
        [$removeMode, $removeRules, $removeError] = $this->resolveCatalogRemoveRules($data, (string) $data['rule_type'], $ruleJson);
        if ($removeError !== null) {
            return back()->withErrors(['policy_catalog' => $removeError])->withInput();
        }

        // A preset with command text that is not shipped text is privileged: only people with policies.privileged_execute may save it.
        app(PrivilegedExecutionService::class)->assertMayAuthor($request->user(), [['type' => (string) $data['rule_type'], 'config' => $ruleJson, 'enforce' => true]], $removeRules);

        $custom = collect($this->settingArray('policies.catalog_custom', []))
            ->filter(fn ($row) => is_array($row))
            ->values();

        $key = Str::slug($data['label']).'-'.Str::lower(Str::random(6));
        $custom->push([
            'key' => $key,
            'label' => $data['label'],
            'name' => $data['name'],
            'slug' => $data['slug'],
            'category' => $data['category'],
            'rule_type' => $data['rule_type'],
            'rule_json' => $ruleJson,
            'remove_mode' => $removeMode,
            'remove_rules' => $removeRules,
            'description' => trim((string) ($data['description'] ?? '')),
            'applies_to' => (string) ($data['applies_to'] ?? 'both'),
            'source' => 'custom',
        ]);

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'policies.catalog_custom'],
            ['value' => ['value' => $custom->values()->all()], 'updated_by' => $request->user()?->id]
        );

        $auditLogger->log('policy.catalog.create.web', 'control_plane_settings', 'policies.catalog_custom', null, [
            'key' => $key,
            'label' => $data['label'],
            'rule_type' => $data['rule_type'],
        ], $request->user()?->id);

        return back()->with('status', 'Policy catalog preset added.');
    }

    public function deletePolicyCatalogPreset(Request $request, string $catalogKey, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $custom = collect($this->settingArray('policies.catalog_custom', []))
            ->filter(fn ($row) => is_array($row))
            ->values();
        $beforeCount = $custom->count();
        $updated = $custom->reject(fn ($row) => (string) ($row['key'] ?? '') === $catalogKey)->values();

        if ($updated->count() === $beforeCount) {
            return back()->withErrors(['policy_catalog' => 'Catalog preset not found.']);
        }

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'policies.catalog_custom'],
            ['value' => ['value' => $updated->all()], 'updated_by' => $request->user()?->id]
        );

        $auditLogger->log('policy.catalog.delete.web', 'control_plane_settings', 'policies.catalog_custom', [
            'key' => $catalogKey,
            'count' => $beforeCount,
        ], [
            'key' => $catalogKey,
            'count' => $updated->count(),
        ], $request->user()?->id);

        return back()->with('status', 'Policy catalog preset removed.');
    }

    public function updatePolicyCatalogPreset(Request $request, string $catalogKey, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:100'],
            'rule_type' => ['required', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'rule_json' => ['required', 'json'],
            'description' => ['nullable', 'string', 'max:240'],
            'applies_to' => ['nullable', 'in:device,group,both'],
            'remove_mode' => ['nullable', 'in:auto,json,command'],
            'remove_rule_type' => ['nullable', 'in:firewall,remote_desktop,dns,network_adapter,time,registry,bitlocker,local_group,windows_update,scheduled_task,command,baseline_profile,reboot_restore_mode,uwf,workstation_protection,app_control,device_control'],
            'remove_rule_json' => ['nullable', 'json'],
            'remove_command' => ['nullable', 'string', 'max:15000'],
        ]);

        try {
            $ruleJson = json_decode($data['rule_json'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return back()->withErrors(['policy_catalog' => 'Rule JSON is invalid.']);
        }
        if (! is_array($ruleJson)) {
            return back()->withErrors(['policy_catalog' => 'Rule JSON must be a JSON object.']);
        }
        // The page shows commands with secrets masked: an unchanged masked value keeps the stored text.
        $existingItem = collect(app(PolicyCatalogService::class)->policyCatalog())->first(fn ($row) => is_array($row) && (string) ($row['key'] ?? '') === $catalogKey);
        $ruleJson = PolicyCommandRedactor::restoreMasked($ruleJson, is_array($existingItem['rule_json'] ?? null) ? $existingItem['rule_json'] : []);
        $ruleValidationError = app(PolicyRuleValidator::class)->validateRuleConfig((string) $data['rule_type'], $ruleJson);
        if ($ruleValidationError !== null) {
            return back()->withErrors(['policy_catalog' => $ruleValidationError]);
        }
        [$removeMode, $removeRules, $removeError] = $this->resolveCatalogRemoveRules($data, (string) $data['rule_type'], $ruleJson);
        if ($removeError !== null) {
            return back()->withErrors(['policy_catalog' => $removeError]);
        }
        $removeRules = PolicyCommandRedactor::restoreMasked($removeRules, is_array($existingItem['remove_rules'] ?? null) ? $existingItem['remove_rules'] : []);

        // A preset with command text that is not shipped text is privileged: only people with policies.privileged_execute may save it.
        app(PrivilegedExecutionService::class)->assertMayAuthor($request->user(), [['type' => (string) $data['rule_type'], 'config' => $ruleJson, 'enforce' => true]], $removeRules);

        $updatedRow = [
            'key' => $catalogKey,
            'label' => $data['label'],
            'name' => $data['name'],
            'slug' => $data['slug'],
            'category' => $data['category'],
            'rule_type' => $data['rule_type'],
            'rule_json' => $ruleJson,
            'remove_mode' => $removeMode,
            'remove_rules' => $removeRules,
            'description' => trim((string) ($data['description'] ?? '')),
            'applies_to' => (string) ($data['applies_to'] ?? 'both'),
        ];

        $catalogItem = collect(app(PolicyCatalogService::class)->policyCatalog())
            ->filter(fn ($row) => is_array($row))
            ->first(fn ($row) => (string) ($row['key'] ?? '') === $catalogKey);
        if (! is_array($catalogItem)) {
            return back()->withErrors(['policy_catalog' => 'Catalog preset not found.']);
        }

        $source = (string) ($catalogItem['source'] ?? 'default');
        if ($source === 'custom') {
            $custom = collect($this->settingArray('policies.catalog_custom', []))
                ->filter(fn ($row) => is_array($row))
                ->values();
            $index = $custom->search(fn ($row) => (string) ($row['key'] ?? '') === $catalogKey);
            if ($index === false) {
                return back()->withErrors(['policy_catalog' => 'Custom preset not found.']);
            }

            $before = $custom->get($index);
            $custom->put($index, $updatedRow + ['source' => 'custom']);
            ControlPlaneSetting::query()->updateOrCreate(
                ['key' => 'policies.catalog_custom'],
                ['value' => ['value' => $custom->values()->all()], 'updated_by' => $request->user()?->id]
            );

            $auditLogger->log(
                'policy.catalog.update.web',
                'control_plane_settings',
                'policies.catalog_custom',
                is_array($before) ? PolicyCommandRedactor::redactDeep($before) : null,
                PolicyCommandRedactor::redactDeep($updatedRow + ['source' => 'custom']),
                $request->user()?->id
            );
        } else {
            $defaultOverrides = collect($this->settingArray('policies.catalog_default_overrides', []))
                ->filter(fn ($row) => is_array($row))
                ->values();
            $index = $defaultOverrides->search(fn ($row) => (string) ($row['key'] ?? '') === $catalogKey);
            $before = $catalogItem;
            if ($index === false) {
                $defaultOverrides->push($updatedRow + ['source' => 'default']);
            } else {
                $defaultOverrides->put($index, $updatedRow + ['source' => 'default']);
            }
            ControlPlaneSetting::query()->updateOrCreate(
                ['key' => 'policies.catalog_default_overrides'],
                ['value' => ['value' => $defaultOverrides->values()->all()], 'updated_by' => $request->user()?->id]
            );

            $auditLogger->log(
                'policy.catalog.update.default.web',
                'control_plane_settings',
                'policies.catalog_default_overrides',
                PolicyCommandRedactor::redactDeep($before),
                PolicyCommandRedactor::redactDeep($updatedRow + ['source' => 'default']),
                $request->user()?->id
            );
        }

        return back()->with('status', 'Policy catalog preset updated.');
    }

    public function createPolicyCategory(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            // The "area/topic" form the hint shows (security/device_control); "BAD CAT!!" was accepted (GUI test).
            'category' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*(?:\/[a-z0-9]+(?:[_-][a-z0-9]+)*)*$/'],
        ], ['category.regex' => 'Use lower case and the form area/topic, for example security/device_control.']);

        $category = trim((string) $data['category']);
        if ($category === '') {
            return back()->withErrors(['policy_category' => 'Category cannot be empty.']);
        }

        $categories = collect(app(PolicyCatalogService::class)->policyCategories())->values();
        if ($categories->contains(fn ($item) => strcasecmp((string) $item, $category) === 0)) {
            return back()->withErrors(['policy_category' => 'Category already exists.']);
        }

        $categories->push($category);
        $this->saveSettingArray('policies.categories', $categories->values()->all(), $request->user()?->id);

        $auditLogger->log('policy.category.create.web', 'control_plane_settings', 'policies.categories', null, [
            'category' => $category,
            'count' => $categories->count(),
        ], $request->user()?->id);

        return back()->with('status', 'Policy category added.');
    }

    public function updatePolicyCategory(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'current_category' => ['required', 'string', 'max:100'],
            'new_category' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*(?:\/[a-z0-9]+(?:[_-][a-z0-9]+)*)*$/'],
        ], ['new_category.regex' => 'Use lower case and the form area/topic, for example security/device_control.']);

        $current = trim((string) $data['current_category']);
        $new = trim((string) $data['new_category']);
        if ($current === '' || $new === '') {
            return back()->withErrors(['policy_category' => 'Category values cannot be empty.']);
        }
        if (strcasecmp($current, $new) === 0) {
            return back()->with('status', 'Category unchanged.');
        }

        $categories = collect(app(PolicyCatalogService::class)->policyCategories())->values();
        $currentIdx = $categories->search(fn ($item) => strcasecmp((string) $item, $current) === 0);
        if ($currentIdx === false) {
            return back()->withErrors(['policy_category' => 'Category not found.']);
        }
        $existsNew = $categories->contains(fn ($item) => strcasecmp((string) $item, $new) === 0);
        if ($existsNew) {
            return back()->withErrors(['policy_category' => 'New category already exists.']);
        }

        $categories[$currentIdx] = $new;
        $updatedPolicies = Policy::query()->where('category', $current)->update(['category' => $new]);
        $updatedCatalog = $this->replaceCustomCatalogCategory($current, $new, $request->user()?->id);

        $this->saveSettingArray('policies.categories', $categories->values()->all(), $request->user()?->id);

        $auditLogger->log('policy.category.update.web', 'control_plane_settings', 'policies.categories', [
            'current_category' => $current,
        ], [
            'new_category' => $new,
            'updated_policies' => $updatedPolicies,
            'updated_catalog_items' => $updatedCatalog,
        ], $request->user()?->id);

        return back()->with('status', 'Policy category updated.');
    }

    public function deletePolicyCategory(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'category' => ['required', 'string', 'max:100'],
            'replace_with' => ['nullable', 'string', 'max:100'],
        ]);

        $category = trim((string) $data['category']);
        $replaceWith = trim((string) ($data['replace_with'] ?? ''));
        if ($category === '') {
            return back()->withErrors(['policy_category' => 'Category cannot be empty.']);
        }
        if ($replaceWith !== '' && strcasecmp($category, $replaceWith) === 0) {
            return back()->withErrors(['policy_category' => 'Replacement category must be different.']);
        }

        $categories = collect(app(PolicyCatalogService::class)->policyCategories())->values();
        $exists = $categories->contains(fn ($item) => strcasecmp((string) $item, $category) === 0);
        if (! $exists) {
            return back()->withErrors(['policy_category' => 'Category not found.']);
        }

        $policyUsage = Policy::query()->where('category', $category)->count();
        $catalogUsage = collect($this->settingArray('policies.catalog_custom', []))
            ->filter(fn ($item) => is_array($item) && strcasecmp((string) ($item['category'] ?? ''), $category) === 0)
            ->count();

        if (($policyUsage > 0 || $catalogUsage > 0) && $replaceWith === '') {
            return back()->withErrors([
                'policy_category' => 'Category is in use. Provide replacement category to migrate policies/catalog first.',
            ]);
        }

        if ($replaceWith !== '') {
            if (! $categories->contains(fn ($item) => strcasecmp((string) $item, $replaceWith) === 0)) {
                $categories->push($replaceWith);
            }
            Policy::query()->where('category', $category)->update(['category' => $replaceWith]);
            $this->replaceCustomCatalogCategory($category, $replaceWith, $request->user()?->id);
        }

        $categories = $categories
            ->reject(fn ($item) => strcasecmp((string) $item, $category) === 0)
            ->values();
        $this->saveSettingArray('policies.categories', $categories->all(), $request->user()?->id);

        $auditLogger->log('policy.category.delete.web', 'control_plane_settings', 'policies.categories', [
            'category' => $category,
        ], [
            'replace_with' => $replaceWith !== '' ? $replaceWith : null,
            'policy_usage' => $policyUsage,
            'catalog_usage' => $catalogUsage,
            'remaining_count' => $categories->count(),
        ], $request->user()?->id);

        return back()->with('status', $replaceWith !== '' && ($policyUsage > 0 || $catalogUsage > 0)
            ? 'Policy category deleted. Its policies and presets moved to the replacement category.'
            : 'Policy category deleted.');
    }

    public function policyCategoriesPage(): View
    {
        $this->ensureSuperAdminAccess();

        $policyCatalog = app(PolicyCatalogService::class)->policyCatalog();
        $policyCategories = app(PolicyCatalogService::class)->policyCategories();

        return view('admin.policy-categories', [
            'policyCategories' => $policyCategories,
            'categoryStats' => $this->buildPolicyCategoryStats($policyCatalog, $policyCategories),
        ]);
    }

    public function catalog(): View
    {
        $this->ensureSuperAdminAccess();

        $policyCatalog = PolicyCommandRedactor::redactDeep(app(PolicyCatalogService::class)->policyCatalog());

        return view('admin.catalog', [
            'policyCatalog' => $policyCatalog,
            'customCatalog' => $this->settingArray('policies.catalog_custom', []),
            'policyCategories' => app(PolicyCatalogService::class)->policyCategories(),
            'rulePresetJson' => collect($policyCatalog)->mapWithKeys(fn ($item) => [$item['rule_type'] => $item['rule_json']])->all(),
        ]);
    }

    private function resolveCatalogRemoveRules(array $data, string $applyRuleType, array $applyRuleConfig): array
    {
        $removeMode = strtolower(trim((string) ($data['remove_mode'] ?? 'auto')));
        if ($removeMode === '') {
            $removeMode = 'auto';
        }

        if ($removeMode === 'auto') {
            return ['auto', app(PolicyRemovalRuleBuilder::class)->buildRemovalRulesForPolicyRule($applyRuleType, $applyRuleConfig), null];
        }

        if ($removeMode === 'command') {
            $command = trim((string) ($data['remove_command'] ?? ''));
            if ($command === '') {
                return ['command', [], 'Remove command is required when remove mode is command.'];
            }

            return ['command', [[
                'type' => 'command',
                'config' => ['command' => $command],
                'enforce' => true,
            ]], null];
        }

        $removeRuleType = strtolower(trim((string) ($data['remove_rule_type'] ?? $applyRuleType)));
        if ($removeRuleType === '') {
            return ['json', [], 'Remove rule type is required when remove mode is json.'];
        }

        $removeRuleJson = (string) ($data['remove_rule_json'] ?? '');
        if (trim($removeRuleJson) === '') {
            return ['json', [], 'Remove rule JSON is required when remove mode is json.'];
        }

        try {
            $removeRuleConfig = json_decode($removeRuleJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['json', [], 'Remove rule JSON is invalid.'];
        }

        if (! is_array($removeRuleConfig)) {
            return ['json', [], 'Remove rule JSON must be a JSON object.'];
        }

        $removeValidationError = app(PolicyRuleValidator::class)->validateRuleConfig($removeRuleType, $removeRuleConfig);
        if ($removeValidationError !== null) {
            return ['json', [], 'Remove rule invalid: '.$removeValidationError];
        }

        return ['json', [[
            'type' => $removeRuleType,
            'config' => $removeRuleConfig,
            'enforce' => true,
        ]], null];
    }

    private function replaceCustomCatalogCategory(string $from, string $to, ?int $updatedBy): int
    {
        $custom = collect($this->settingArray('policies.catalog_custom', []))
            ->filter(fn ($item) => is_array($item))
            ->values();
        $changed = 0;
        $updated = $custom->map(function ($item) use ($from, $to, &$changed) {
            $current = (string) ($item['category'] ?? '');
            if (strcasecmp($current, $from) === 0) {
                $item['category'] = $to;
                $changed++;
            }
            return $item;
        })->values();

        if ($changed > 0) {
            $this->saveSettingArray('policies.catalog_custom', $updated->all(), $updatedBy);
        }

        return $changed;
    }

    private function buildPolicyCategoryStats(array $policyCatalog, array $policyCategories): \Illuminate\Support\Collection
    {
        $policyUsage = Policy::query()
            ->selectRaw('category, count(*) as total')
            ->whereNotNull('category')
            ->groupBy('category')
            ->pluck('total', 'category');

        $catalogUsage = collect($policyCatalog)
            ->filter(fn ($item) => is_array($item))
            ->groupBy(fn ($item) => (string) ($item['category'] ?? ''))
            ->map(fn ($rows) => $rows->count());

        return collect($policyCategories)
            ->map(function (string $category) use ($policyUsage, $catalogUsage) {
                $policyCount = (int) ($policyUsage[$category] ?? 0);
                $presetCount = (int) ($catalogUsage[$category] ?? 0);
                return [
                    'name' => $category,
                    'policy_count' => $policyCount,
                    'preset_count' => $presetCount,
                    'total_count' => $policyCount + $presetCount,
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
