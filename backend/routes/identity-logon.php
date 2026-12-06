<?php

use App\Http\Controllers\Web\Identity\AccountLifecycleController;
use App\Http\Controllers\Web\Identity\AuthenticationActivityController;
use App\Http\Controllers\Web\Identity\LogonServiceController;
use App\Http\Controllers\Web\Identity\LogonSettingsController;
use Illuminate\Support\Facades\Route;

/*
 | Windows sign-in (docs/strategy/IDENTITY_LOGON_CONTRACT.md). Required from routes/web.php.
 | identity.logon.view: Authentication Activity, the service page and the settings (read only).
 | identity.logon.manage: change settings and the account lifecycle (preview, run), turn the service on or off, rotate its token, upload the package, send install/configure jobs.
 */
Route::middleware('auth')->prefix('admin/identity/logon')->name('admin.identity.logon.')->group(function () {
    Route::middleware('permission:identity.logon.view')->group(function () {
        Route::get('/activity', [AuthenticationActivityController::class, 'index'])->name('activity');
        Route::get('/service', [LogonServiceController::class, 'index'])->name('service');
        Route::get('/settings', [LogonSettingsController::class, 'index'])->name('settings');
        Route::get('/lifecycle', [AccountLifecycleController::class, 'index'])->name('lifecycle');
    });

    Route::middleware('permission:identity.logon.manage')->group(function () {
        Route::post('/settings', [LogonSettingsController::class, 'update'])->name('settings.update');
        Route::post('/service/rotate', [LogonServiceController::class, 'rotate'])->middleware('throttle:5,1')->name('service.rotate');
        Route::post('/service/revoke', [LogonServiceController::class, 'revoke'])->middleware('throttle:5,1')->name('service.revoke');
        Route::post('/service/key/confirm', [LogonServiceController::class, 'confirmKey'])->middleware('throttle:10,1')->name('service.key.confirm');
        Route::post('/service/legacy', [LogonServiceController::class, 'legacy'])->middleware('throttle:10,1')->name('service.legacy');
        Route::post('/service/packages', [LogonServiceController::class, 'uploadPackage'])->middleware('throttle:10,1')->name('service.packages.store');
        Route::post('/lifecycle', [AccountLifecycleController::class, 'update'])->name('lifecycle.update');
        Route::post('/lifecycle/preview', [AccountLifecycleController::class, 'preview'])->middleware('throttle:10,1')->name('lifecycle.preview');
        Route::post('/lifecycle/run', [AccountLifecycleController::class, 'run'])->middleware('throttle:5,1')->name('lifecycle.run');
        Route::post('/service/deploy', [LogonServiceController::class, 'deploy'])->middleware('throttle:20,1')->name('service.deploy');
    });
});
