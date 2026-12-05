<?php

use App\Http\Controllers\Web\IntegrationsController;
use App\Http\Controllers\Web\OrganizationSettingsController;
use Illuminate\Support\Facades\Route;

/*
| Settings > Integrations and Settings > Organization. Required from routes/web.php.
| settings.manage: integrations (and viewing Organization). platform.admin: saving Organization (platform-level values).
*/
Route::middleware('auth')->prefix('admin/settings')->name('admin.')->group(function () {
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('/integrations', [IntegrationsController::class, 'index'])->name('integrations.index');
        Route::get('/integrations/new/{connector}', [IntegrationsController::class, 'create'])->where('connector', '[a-z0-9_-]+')->name('integrations.create');
        Route::post('/integrations/new/{connector}', [IntegrationsController::class, 'store'])->where('connector', '[a-z0-9_-]+')->name('integrations.store');
        Route::post('/integrations/routing', [IntegrationsController::class, 'routing'])->name('integrations.routing');
        Route::post('/integrations/outbox/{id}/retry', [IntegrationsController::class, 'retry'])->name('integrations.retry');
        Route::get('/integrations/{id}/edit', [IntegrationsController::class, 'edit'])->name('integrations.edit');
        Route::post('/integrations/{id}', [IntegrationsController::class, 'update'])->name('integrations.update');
        Route::post('/integrations/{id}/test', [IntegrationsController::class, 'test'])->middleware('throttle:20,1')->name('integrations.test');
        Route::post('/integrations/{id}/enable', [IntegrationsController::class, 'enable'])->name('integrations.enable');
        Route::post('/integrations/{id}/disable', [IntegrationsController::class, 'disable'])->name('integrations.disable');
        Route::post('/integrations/{id}/delete', [IntegrationsController::class, 'destroy'])->name('integrations.delete');

        Route::get('/organization', [OrganizationSettingsController::class, 'show'])->name('settings.organization');
    });

    Route::post('/organization', [OrganizationSettingsController::class, 'update'])->middleware('permission:platform.admin')->name('settings.organization.update');
});
