<?php

namespace App\Http\Controllers\Web\Protection;

use App\Services\Protection\Queries\ProtectionPolicyQuery;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use App\Support\Protection\ProtectionFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Protection Policies. A protection policy is an ordinary policy of the existing policy system whose version carries
 * a `workstation_protection` rule: it is created, versioned and assigned on the existing policy pages (this page links
 * there), and pushed to devices with the `configure` command through ProtectionActionController.
 */
class ProtectionPolicyController extends ProtectionWebController
{
    public function index(Request $request, ProtectionPolicyQuery $policies): View
    {
        $search = mb_substr(trim(\App\Support\QueryText::get($request, 'search', '')), 0, 100);
        $user = $this->actor($request);

        return view('admin.protection.policies', [
            'can' => $this->access($request)->flags(),
            'policies' => $this->paginateArray($policies->policies($search !== '' ? $search : null), $request, 25),
            'search' => $search,
            'groups' => $this->groupOptions(),
            'isSuperAdmin' => $user->roles()->where('slug', 'super-admin')->exists(),
            'validation' => session('protection_validation'),
        ]);
    }

    /**
     * Validates a configuration without saving anything (the same check the policy forms and `configure` apply).
     */
    public function validateConfig(Request $request, WorkstationProtectionRuleValidator $validator): RedirectResponse
    {
        $data = $request->validate(['config' => ['required', 'string', 'max:60000']]);

        $decoded = json_decode($data['config'], true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $result = [
                'valid' => false,
                'errors' => [['path' => 'config', 'code' => 'invalid_json', 'message' => 'The text is not valid JSON: '.json_last_error_msg().'.']],
                'config' => [],
            ];
        } else {
            $result = $validator->validate($decoded);
        }

        return redirect()
            ->route('admin.protection.policies')
            ->withInput()
            ->with('protection_validation', [
                'valid' => $result['valid'],
                'errors' => $result['errors'],
                'normalized' => $result['valid'] ? ProtectionFormat::json($result['config']) : null,
            ]);
    }
}
