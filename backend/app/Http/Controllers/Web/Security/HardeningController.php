<?php

namespace App\Http\Controllers\Web\Security;

use App\Http\Controllers\Controller;
use App\Support\Admin\AuthorizesAdminAccess;
use Illuminate\View\View;

class HardeningController extends Controller
{
    use AuthorizesAdminAccess;

    public function securityCommandCenter(): View
    {
        $this->ensureSuperAdminAccess();

        $controls = app(\App\Services\Security\HardeningControls::class)->controls();

        $good = collect($controls)->where('status', 'good')->count();
        $warning = collect($controls)->where('status', 'warning')->count();
        $info = collect($controls)->where('status', 'info')->count();
        $priorityWeights = ['critical' => 25, 'high' => 15, 'medium' => 9, 'low' => 5];
        $totalRiskWeight = (float) collect($controls)->sum(function (array $control) use ($priorityWeights) {
            if (($control['status'] ?? 'info') === 'info') {
                return 0;
            }
            return $priorityWeights[(string) ($control['priority'] ?? 'medium')] ?? 9;
        });
        $currentRiskWeight = (float) collect($controls)->sum(function (array $control) use ($priorityWeights) {
            if (($control['status'] ?? '') !== 'warning') {
                return 0;
            }
            return $priorityWeights[(string) ($control['priority'] ?? 'medium')] ?? 9;
        });
        $warningPressure = $totalRiskWeight > 0
            ? (float) round(($currentRiskWeight / $totalRiskWeight) * 100, 1)
            : 0.0;
        $score = app(\App\Services\Security\HardeningControls::class)->score($controls);

        return view('admin.security-command-center', [
            'controls' => $controls,
            'summary' => [
                'good' => $good,
                'warning' => $warning,
                'info' => $info,
                'score' => $score,
                'checked_at' => now()->format('Y-m-d H:i:s'),
                'warning_pressure' => $warningPressure,
            ],
        ]);
    }
}
