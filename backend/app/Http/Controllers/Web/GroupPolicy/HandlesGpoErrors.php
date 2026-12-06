<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Services\GroupPolicy\GroupPolicyAvailability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/** Shared by the Group Policy pages: what every page shows about management, and refused changes back on the page (never a 500). */
trait HandlesGpoErrors
{
    /** @return array{capability:\App\Services\GroupPolicy\GpoCapability,canManage:bool,baseDn:string,integrationUrl:?string} */
    protected function common(Request $request): array
    {
        $availability = app(GroupPolicyAvailability::class);
        $instance = $availability->instance();

        return [
            'capability' => $availability->management(),
            'canManage' => (bool) $request->user()?->hasPermission('gpo.manage'),
            'baseDn' => $availability->baseDn(),
            'integrationUrl' => $instance !== null && \Illuminate\Support\Facades\Route::has('admin.integrations.edit') ? route('admin.integrations.edit', $instance->id) : null,
        ];
    }

    /** @param callable(): RedirectResponse $fn */
    protected function attempt(callable $fn): RedirectResponse
    {
        try {
            return $fn();
        } catch (RuntimeException|InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['gpo' => $e->getMessage()]);
        }
    }
}
