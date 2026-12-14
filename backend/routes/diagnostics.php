<?php

use App\Http\Controllers\Web\Diagnostics\DeviceDiagnosisController;
use App\Http\Controllers\Web\Health\HealthCheckController;
use Illuminate\Support\Facades\Route;

/*
 | Diagnose this PC (device page) and the health check (self-test after an upgrade). Required from routes/web.php.
 | devices.read: look. devices.diagnose: ask a PC to check itself (read only). settings.manage: the health check page, its test PC and Run now.
 */
Route::middleware('auth')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/devices/{deviceId}/diagnose/status', [DeviceDiagnosisController::class, 'status'])->whereUuid('deviceId')->middleware('permission:devices.read')->name('devices.diagnose.status');
    Route::post('/devices/{deviceId}/diagnose', [DeviceDiagnosisController::class, 'request'])->whereUuid('deviceId')->middleware(['permission:devices.diagnose', 'throttle:20,1'])->name('devices.diagnose');

    Route::get('/health-check', [HealthCheckController::class, 'index'])->middleware('permission:settings.manage')->name('health-check');
    Route::post('/health-check/settings', [HealthCheckController::class, 'saveSettings'])->middleware(['permission:settings.manage', 'throttle:30,1'])->name('health-check.settings');
    Route::post('/health-check/run', [HealthCheckController::class, 'run'])->middleware(['permission:settings.manage', 'throttle:6,1'])->name('health-check.run');
    Route::get('/health-check/status', [HealthCheckController::class, 'status'])->middleware('permission:settings.manage')->name('health-check.status');
});
