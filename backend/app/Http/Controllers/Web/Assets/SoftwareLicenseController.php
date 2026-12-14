<?php

namespace App\Http\Controllers\Web\Assets;

use App\Http\Controllers\Controller;
use App\Models\Assets\SoftwareLicense;
use App\Services\AuditLogger;
use App\Services\Assets\ReplacementPlanner;
use App\Services\Assets\AssetReports;
use App\Services\Assets\SoftwareCompliance;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Installed software (from inventory), licence records and compliance; replacement planning; asset reports. */
class SoftwareLicenseController extends Controller
{
    public function index(Request $request, SoftwareCompliance $software): View
    {
        $installed = $software->installed();

        return view('admin.assets.register.licences', [
            'compliance' => $software->compliance(),
            'titles' => $installed['titles']->take(200),
            'titleCount' => $installed['titles']->count(),
            'devices' => $installed['devices'],
            'can' => ['manage' => (bool) $request->user()?->hasPermission('assets.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        SoftwareLicense::query()->create($this->validated($request, true));

        return back()->with('status', 'License added.');
    }

    public function update(Request $request, string $licenseId): RedirectResponse
    {
        $license = SoftwareLicense::query()->findOrFail($licenseId);
        $data = $this->validated($request, false);
        if (($data['license_key'] ?? null) === null) {
            unset($data['license_key']); // blank keeps the stored key
        }
        if ($request->boolean('clear_key')) {
            $data['license_key'] = null;
        }
        $license->update($data);

        return back()->with('status', 'License saved.');
    }

    public function destroy(string $licenseId): RedirectResponse
    {
        SoftwareLicense::query()->findOrFail($licenseId)->delete();

        return back()->with('status', 'License removed.');
    }

    public function planning(Request $request, ReplacementPlanner $planner): View
    {
        return view('admin.assets.register.planning', [
            'thresholds' => $planner->thresholds(),
            'plan' => $planner->plan(),
            'can' => ['manage' => (bool) $request->user()?->hasPermission('assets.manage')],
        ]);
    }

    public function savePlanning(Request $request, ReplacementPlanner $planner): RedirectResponse
    {
        $request->validate([
            'max_age_years' => ['nullable', 'numeric', 'min:0', 'max:100'], 'warranty_within_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'min_ram_gb' => ['nullable', 'integer', 'min:0', 'max:4096'], 'min_disk_gb' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'license_warn_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ], [], [
            'max_age_years' => trans('validation.labels.field_older_than_years'), 'warranty_within_days' => trans('validation.labels.field_warranty_days'),
            'min_ram_gb' => trans('validation.labels.field_less_ram'), 'min_disk_gb' => trans('validation.labels.field_less_disk'), 'license_warn_days' => trans('validation.labels.field_license_warn_days'),
        ]);
        $planner->save($request->only(ReplacementPlanner::KEYS) + ['flag_expired_warranty' => $request->boolean('flag_expired_warranty')]);

        return back()->with('status', 'Planning thresholds saved.');
    }

    public function reports(AssetReports $reports, SoftwareCompliance $software): View
    {
        $compliance = $software->compliance();

        return view('admin.assets.register.reports', [
            'summary' => $reports->summary(),
            'licenceStatus' => $compliance->countBy('status')->all(),
            'compliance' => $compliance,
        ]);
    }

    /** @return array<string,mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:190'], 'publisher' => ['nullable', 'string', 'max:190'],
            'match_pattern' => ['required', 'string', 'max:190'], 'seats' => ['required', 'integer', 'min:0', 'max:10000000'],
            'license_key' => ['nullable', 'string', 'max:2000'], 'expires_at' => ['nullable', 'date'],
            'supplier' => ['nullable', 'string', 'max:190'], 'cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'invoice_ref' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'name' => trans('validation.labels.field_name'), 'publisher' => trans('validation.labels.field_publisher'), 'match_pattern' => trans('validation.labels.field_match_title'),
            'seats' => trans('validation.labels.field_seats'), 'license_key' => trans('validation.labels.field_license_key'), 'expires_at' => trans('validation.labels.field_expires'),
            'supplier' => trans('validation.labels.field_supplier'), 'cost' => trans('validation.labels.field_cost'), 'invoice_ref' => trans('validation.labels.field_invoice_ref'),
        ]);
        foreach ($v as $k => $x) {
            if (is_string($x) && trim($x) === '') {
                $v[$k] = null;
            }
        }

        return $v;
    }
}
