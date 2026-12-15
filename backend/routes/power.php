<?php

use App\Http\Controllers\Web\Power\PowerScheduleController;
use Illuminate\Support\Facades\Route;

/*
 | Power schedules (docs/POWER_SCHEDULES.md). Required from routes/web.php.
 | power.view: look. power.manage: create, change, switch on, delete, run now. Writes that can shut PCs down ask for the admin's password.
 */
Route::middleware('auth')->prefix('admin/power-schedules')->name('admin.power.')->group(function () {
    Route::get('/', [PowerScheduleController::class, 'index'])->middleware('permission:power.view')->name('index');
    Route::get('/new', [PowerScheduleController::class, 'create'])->middleware('permission:power.manage')->name('create');
    Route::get('/{scheduleId}', [PowerScheduleController::class, 'show'])->middleware('permission:power.view')->whereUuid('scheduleId')->name('show');

    Route::middleware('permission:power.manage')->group(function () {
        Route::post('/settings', [PowerScheduleController::class, 'settings'])->middleware('throttle:30,1')->name('settings');
        Route::post('/', [PowerScheduleController::class, 'store'])->middleware('throttle:30,1')->name('store');
        Route::get('/{scheduleId}/edit', [PowerScheduleController::class, 'edit'])->whereUuid('scheduleId')->name('edit');
        Route::post('/{scheduleId}', [PowerScheduleController::class, 'update'])->middleware('throttle:30,1')->whereUuid('scheduleId')->name('update');
        Route::post('/{scheduleId}/toggle', [PowerScheduleController::class, 'toggle'])->middleware('throttle:30,1')->whereUuid('scheduleId')->name('toggle');
        Route::post('/{scheduleId}/delete', [PowerScheduleController::class, 'destroy'])->middleware('throttle:30,1')->whereUuid('scheduleId')->name('delete');
        // Wake-on-LAN readiness: check (read only), prepare and undo (password), one schedule's PCs or one PC; the BIOS password; the wake relay flag.
        Route::post('/{scheduleId}/readiness/{mode}', [PowerScheduleController::class, 'readiness'])->middleware('throttle:20,1')->whereUuid('scheduleId')->whereIn('mode', ['check', 'apply', 'undo'])->name('readiness');
        Route::post('/devices/{deviceId}/readiness/{mode}', [PowerScheduleController::class, 'deviceReadiness'])->middleware('throttle:20,1')->whereUuid('deviceId')->whereIn('mode', ['check', 'apply', 'undo'])->name('device-readiness');
        Route::post('/devices/{deviceId}/relay', [PowerScheduleController::class, 'relay'])->middleware('throttle:30,1')->whereUuid('deviceId')->name('relay');
        Route::post('/bios-password', [PowerScheduleController::class, 'biosPassword'])->middleware('throttle:10,1')->name('bios-password');
        Route::post('/bios-password/clear', [PowerScheduleController::class, 'clearBiosPassword'])->middleware('throttle:10,1')->name('bios-password-clear');
        Route::post('/{scheduleId}/run/{action}', [PowerScheduleController::class, 'run'])->middleware('throttle:10,1')->whereUuid('scheduleId')->whereIn('action', ['wake', 'shutdown'])->name('run');
    });
});
