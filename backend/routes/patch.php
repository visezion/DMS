<?php

use App\Http\Controllers\Web\Patch\PatchController;
use Illuminate\Support\Facades\Route;

/*
 | Updates (patch management). Required from routes/web.php.
 | Viewing needs patch.view. Approving updates and editing rings needs patch.approve; scheduling runs, scans and per-device
 | actions need patch.run. A run that restarts protected PCs needs a second person's approval (patch.approve + protection.operate).
 | There is deliberately no API route that approves or runs: only a signed-in person can.
 */
Route::middleware('auth')->prefix('admin/updates')->name('admin.patch.')->group(function () {
    Route::get('/', [PatchController::class, 'index'])->middleware('permission:patch.view')->name('index');
    Route::get('/list', [PatchController::class, 'updates'])->middleware('permission:patch.view')->name('updates');
    Route::post('/list/{updateId}/decision', [PatchController::class, 'decide'])->middleware('permission:patch.approve')->name('updates.decide');

    Route::get('/rings', [PatchController::class, 'rings'])->middleware('permission:patch.view')->name('rings');
    Route::post('/rings', [PatchController::class, 'saveRing'])->middleware('permission:patch.approve')->name('rings.store');
    Route::post('/rings/{ringId}', [PatchController::class, 'saveRing'])->middleware('permission:patch.approve')->name('rings.update');
    Route::post('/rings/{ringId}/delete', [PatchController::class, 'deleteRing'])->middleware('permission:patch.approve')->name('rings.delete');

    Route::get('/runs', [PatchController::class, 'runs'])->middleware('permission:patch.view')->name('runs');
    Route::post('/runs', [PatchController::class, 'createRun'])->middleware('permission:patch.run')->name('runs.store');
    Route::get('/runs/{runId}', [PatchController::class, 'showRun'])->middleware('permission:patch.view')->name('runs.show');
    Route::post('/runs/{runId}/approve', [PatchController::class, 'approveRun'])->middleware('permission:patch.approve')->name('runs.approve');
    Route::post('/runs/{runId}/reject', [PatchController::class, 'rejectRun'])->middleware('permission:patch.approve')->name('runs.reject');
    Route::post('/runs/{runId}/cancel', [PatchController::class, 'cancelRun'])->middleware('permission:patch.run')->name('runs.cancel');
    Route::post('/runs/{runId}/devices/{rdId}/recheck', [PatchController::class, 'recheck'])->middleware('permission:patch.run')->name('runs.devices.recheck');
    Route::post('/runs/{runId}/devices/{rdId}/refreeze', [PatchController::class, 'refreezeAnyway'])->middleware('permission:patch.run')->name('runs.devices.refreeze');

    Route::get('/devices/{deviceId}', [PatchController::class, 'device'])->middleware('permission:patch.view')->name('devices.show');
    Route::post('/devices/{deviceId}/scan', [PatchController::class, 'scanDevice'])->middleware('permission:patch.run')->name('devices.scan');
});
