<?php

use App\Http\Controllers\Web\Lockdown\LockdownDeviceController;
use App\Http\Controllers\Web\Lockdown\LockdownFleetController;
use App\Http\Controllers\Web\Lockdown\LockdownPolicyController;
use Illuminate\Support\Facades\Route;

/*
 | Lockdown (application control + device control). Required from routes/web.php.
 | Viewing needs app_control.view. Changes check their own permission (app_control.audit / enforce / killswitch,
 | device_control.edit); enforce (and allowing an app while enforcing) asks the acting admin for their own password and then runs at once.
 | There is deliberately no API route that creates an approval: only a signed-in person can.
 */
Route::middleware('auth')->prefix('admin/lockdown')->name('admin.lockdown.')->group(function () {
    Route::get('/', [LockdownFleetController::class, 'index'])->middleware('permission:app_control.view')->name('index');
    Route::post('/apps/allow', [LockdownFleetController::class, 'allowApp'])->middleware('permission:app_control.view')->name('apps.allow');

    Route::get('/policies', [LockdownPolicyController::class, 'index'])->middleware('permission:app_control.view')->name('policies');
    Route::post('/policies', [LockdownPolicyController::class, 'store'])->middleware('permission:app_control.view')->name('policies.store');
    Route::get('/policies/{policyId}', [LockdownPolicyController::class, 'show'])->middleware('permission:app_control.view')->name('policies.show');
    Route::post('/policies/{policyId}/request-enforce', [LockdownPolicyController::class, 'requestEnforce'])->middleware('permission:app_control.enforce')->name('policies.request-enforce');
    Route::post('/policies/{policyId}/back-to-audit', [LockdownPolicyController::class, 'backToAudit'])->middleware('permission:app_control.killswitch')->name('policies.back-to-audit');
    Route::post('/approvals/{approvalId}/approve', [LockdownPolicyController::class, 'approve'])->middleware('permission:app_control.enforce')->name('approvals.approve');
    Route::post('/approvals/{approvalId}/reject', [LockdownPolicyController::class, 'reject'])->middleware('permission:app_control.enforce')->name('approvals.reject');

    Route::get('/devices/{deviceId}', [LockdownDeviceController::class, 'show'])->middleware('permission:app_control.view')->name('devices.show');
    Route::post('/devices/{deviceId}/kill-switch', [LockdownDeviceController::class, 'killSwitch'])->middleware('permission:app_control.killswitch')->name('devices.kill-switch');
    Route::post('/devices/{deviceId}/remove', [LockdownDeviceController::class, 'remove'])->middleware('permission:app_control.killswitch')->name('devices.remove');
    Route::post('/devices/{deviceId}/report', [LockdownDeviceController::class, 'report'])->middleware('permission:app_control.view')->name('devices.report');
});
