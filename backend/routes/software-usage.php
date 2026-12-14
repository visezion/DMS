<?php

use App\Http\Controllers\Web\SoftwareUsage\SoftwareUsageController;
use Illuminate\Support\Facades\Route;

/*
 | Software usage (docs/SOFTWARE_USAGE.md). Required from routes/web.php.
 | software_usage.view: look and export. software_usage.manage: add, change and delete licensed programs, set the currency label.
 | Nothing here changes a PC: no program is uninstalled.
 */
Route::middleware('auth')->prefix('admin/software-usage')->name('admin.software-usage.')->group(function () {
    Route::get('/', [SoftwareUsageController::class, 'index'])->middleware('permission:software_usage.view')->name('index');
    Route::get('/all', [SoftwareUsageController::class, 'all'])->middleware('permission:software_usage.view')->name('all');
    Route::get('/export', [SoftwareUsageController::class, 'export'])->middleware(['permission:software_usage.view', 'throttle:30,1'])->name('export');
    Route::get('/programs/new', [SoftwareUsageController::class, 'create'])->middleware('permission:software_usage.manage')->name('create');
    Route::get('/programs/{programId}', [SoftwareUsageController::class, 'show'])->middleware('permission:software_usage.view')->whereUuid('programId')->name('show');
    Route::get('/programs/{programId}/edit', [SoftwareUsageController::class, 'edit'])->middleware('permission:software_usage.manage')->whereUuid('programId')->name('edit');
    Route::post('/programs', [SoftwareUsageController::class, 'store'])->middleware(['permission:software_usage.manage', 'throttle:30,1'])->name('store');
    Route::post('/programs/{programId}', [SoftwareUsageController::class, 'update'])->middleware(['permission:software_usage.manage', 'throttle:30,1'])->whereUuid('programId')->name('update');
    Route::post('/programs/{programId}/delete', [SoftwareUsageController::class, 'destroy'])->middleware(['permission:software_usage.manage', 'throttle:30,1'])->whereUuid('programId')->name('delete');
    Route::post('/settings', [SoftwareUsageController::class, 'updateSettings'])->middleware(['permission:software_usage.manage', 'throttle:30,1'])->name('settings');
});
